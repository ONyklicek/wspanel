package ops

import (
	"context"
	"fmt"
	"io"
	"net"
	"os/user"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

// The standby's tunnels: a listener on loopback per replication source
// (MariaDB, PostgreSQL, each site's Valkey/Redis), each connection carried to
// the primary over the mirror link. nftables lets only the replica that
// needs a tunnel use it (by the connecting process's uid): another local
// process cannot reach the primary's servers through them.

type tunnel struct {
	ln     net.Listener
	addr   string // "": 127.0.0.1
	target string
	uids   []int
}

var tunnels = struct {
	sync.Mutex
	m map[int]*tunnel
}{m: map[int]*tunnel{}}

// ensureTunnel listens on 127.0.0.1:port for the target.
func ensureTunnel(ctx context.Context, env *Env, port int, target string, uids []int) error {
	return ensureTunnelAt(ctx, env, "", port, target, uids)
}

// ensureTunnelAt: on another loopback address (MongoDB: the primary's own
// name in the replica set).
func ensureTunnelAt(ctx context.Context, env *Env, addr string, port int, target string, uids []int) error {
	tunnels.Lock()
	defer tunnels.Unlock()
	if t, ok := tunnels.m[port]; ok {
		if t.target == target && t.addr == addr && slices.Equal(t.uids, uids) {
			return nil
		}
		t.ln.Close()
		delete(tunnels.m, port)
	}
	if env.Cfg.DryRun {
		tunnels.m[port] = &tunnel{ln: nopListener{}, addr: addr, target: target, uids: uids}
		return applyTunnelGuard(ctx, env)
	}
	host := addr
	if host == "" {
		host = "127.0.0.1"
	}
	ln, err := net.Listen("tcp", net.JoinHostPort(host, strconv.Itoa(port)))
	if err != nil {
		return fmt.Errorf("tunnel %s on %d: %w", target, port, err)
	}
	tunnels.m[port] = &tunnel{ln: ln, addr: addr, target: target, uids: uids}
	// The tunnel outlives the sync cycle that opened it (it ends with its
	// listener: stopTunnels, dropTunnel).
	ctx = context.WithoutCancel(ctx)
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go carryTunnel(ctx, env, c, target)
		}
	}()
	return applyTunnelGuard(ctx, env)
}

func dropTunnel(ctx context.Context, env *Env, port int) {
	tunnels.Lock()
	defer tunnels.Unlock()
	if t, ok := tunnels.m[port]; ok {
		t.ln.Close()
		delete(tunnels.m, port)
		_ = applyTunnelGuard(ctx, env)
	}
}

func stopTunnels() {
	tunnels.Lock()
	defer tunnels.Unlock()
	for p, t := range tunnels.m {
		t.ln.Close()
		delete(tunnels.m, p)
	}
}

func tunnelPorts() map[int]string {
	tunnels.Lock()
	defer tunnels.Unlock()
	out := map[int]string{}
	for p, t := range tunnels.m {
		out[p] = t.target
	}
	return out
}

// tunnelFailed: one event a minute for each tunnel; while the primary is down
// the replicas try again every few seconds, and the log keeps 100 events.
func tunnelFailed(target string, err error) {
	tunnelFailures.Lock()
	defer tunnelFailures.Unlock()
	if time.Since(tunnelFailures.at[target]) < time.Minute {
		return
	}
	tunnelFailures.at[target] = time.Now()
	mirrorRuntime.event("warning", "tunel %s: %v", target, err)
}

var tunnelFailures = struct {
	sync.Mutex
	at map[string]time.Time
}{at: map[string]time.Time{}}

func carryTunnel(ctx context.Context, env *Env, local net.Conn, target string) {
	defer local.Close()
	st := currentMirror(env)
	conn, err := peerDial(ctx, env, st)
	if err != nil {
		tunnelFailed(target, err)
		return
	}
	defer conn.Close()
	br, err := peerSend(conn, "tunnel", map[string]any{"target": target}, nil)
	if err != nil {
		tunnelFailed(target, err)
		return
	}
	done := make(chan struct{}, 2)
	go func() {
		_, _ = io.Copy(conn, local)
		_ = conn.CloseWrite()
		done <- struct{}{}
	}()
	go func() {
		_, _ = io.Copy(local, br)
		if tc, ok := local.(*net.TCPConn); ok {
			_ = tc.CloseWrite()
		}
		done <- struct{}{}
	}()
	<-done
	<-done
}

// applyTunnelGuard: only the listed uids may connect to each tunnel port.
func applyTunnelGuard(ctx context.Context, env *Env) error {
	var elems, own []string
	for port, t := range tunnels.m {
		if t.addr != "" {
			var uids []string
			for _, uid := range t.uids {
				uids = append(uids, strconv.Itoa(uid))
			}
			own = append(own, fmt.Sprintf("\t\toifname \"lo\" ip daddr %s tcp dport %d meta skuid != { %s } reject with tcp reset\n", t.addr, port, strings.Join(uids, ", ")))
			continue
		}
		for _, uid := range t.uids {
			elems = append(elems, fmt.Sprintf("%d . %d", port, uid))
		}
	}
	slices.Sort(elems)
	slices.Sort(own)
	var b strings.Builder
	b.WriteString("# Managed by WSPanel agent (mirror tunnels). Do not edit.\n")
	b.WriteString("table inet wspanel_mirror\ndelete table inet wspanel_mirror\ntable inet wspanel_mirror {\n")
	b.WriteString("\tset allowed {\n\t\ttype inet_service . uid\n")
	if len(elems) > 0 {
		b.WriteString("\t\telements = { " + strings.Join(elems, ", ") + " }\n")
	}
	b.WriteString("\t}\n\tchain output {\n\t\ttype filter hook output priority 0; policy accept;\n")
	fmt.Fprintf(&b, "\t\toifname \"lo\" tcp dport . meta skuid @allowed accept\n")
	b.WriteString(strings.Join(own, ""))
	fmt.Fprintf(&b, "\t\toifname \"lo\" tcp dport %d-%d %s reject with tcp reset\n", tunnelPortMariaDB, tunnelPortKVMax, nftNewConnection)
	b.WriteString("\t}\n}\n")
	if err := writeMirrorFile(env, "tunnels.nft", []byte(b.String())); err != nil {
		return err
	}
	if env.Cfg.DryRun {
		return nil
	}
	_, err := env.Exec.Run(ctx, "nft", "-f", mirrorFile(env, "tunnels.nft"))
	return err
}

func uidOf(name string) (int, bool) {
	u, err := user.Lookup(name)
	if err != nil {
		return 0, false
	}
	n, err := strconv.Atoi(u.Uid)
	return n, err == nil
}

// replicaUIDs: root and the account the replica of an engine runs as.
func replicaUIDs(account string) []int {
	out := []int{0}
	if uid, ok := uidOf(account); ok {
		out = append(out, uid)
	}
	return out
}

type nopListener struct{}

func (nopListener) Accept() (net.Conn, error) { return nil, net.ErrClosed }
func (nopListener) Close() error              { return nil }
func (nopListener) Addr() net.Addr            { return &net.TCPAddr{} }

package ops

import (
	"context"
	"crypto/tls"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"net"
	"net/netip"
	"os"
	"os/user"
	"path"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// What a port opened to everyone would show the world: which program listens
// there, as whom, and whether it speaks plain HTTP. An editor running as root
// was once reachable from the internet for weeks because of one rule.

// portListener is one program listening on the port.
type portListener struct {
	Process string `json:"process"`        // "": the kernel's own, or already gone
	Unit    string `json:"unit,omitempty"` // its systemd service
	User    string `json:"user"`
	Root    bool   `json:"root"`
	Address string `json:"address"`
	Local   bool   `json:"local"` // on loopback only: the rule opens nothing
}

type listenSocket struct {
	addr  netip.Addr
	uid   int
	inode string
}

func fwPort(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Port  int    `json:"port"`
		Proto string `json:"proto"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Port < 1 || p.Port > 65535 {
		return nil, protocol.Invalid("port: must be 1-65535")
	}
	if err := validate.OneOf("proto", p.Proto, []string{"tcp", "udp"}); err != nil {
		return nil, err
	}
	listeners := []portListener{}
	plain := false
	if !env.Cfg.DryRun {
		var addrs []netip.Addr
		var err error
		if listeners, addrs, err = portListeners("/proc", p.Port, p.Proto); err != nil {
			return nil, err
		}
		if p.Proto == "tcp" {
			plain = anyPlainHTTP(ctx, addrs, uint16(p.Port))
		}
	}
	return map[string]any{"port": p.Port, "proto": p.Proto, "listeners": listeners, "plain_http": plain}, nil
}

// anyPlainHTTP asks every address at once: different programs may listen on
// the same port of different addresses.
func anyPlainHTTP(ctx context.Context, addrs []netip.Addr, port uint16) bool {
	answers := make(chan bool, len(addrs))
	for _, a := range addrs {
		go func() { answers <- speaksPlainHTTP(ctx, netip.AddrPortFrom(a, port).String()) }()
	}
	plain := false
	for range addrs {
		plain = <-answers || plain
	}
	return plain
}

// portListeners finds who listens on the port, and the addresses to ask those
// on that the rule would open.
func portListeners(proc string, port int, proto string) ([]portListener, []netip.Addr, error) {
	var socks []listenSocket
	for _, f := range []string{proto, proto + "6"} {
		b, err := os.ReadFile(filepath.Join(proc, "net", f))
		if os.IsNotExist(err) { // no IPv6: no table of it
			continue
		}
		if err != nil {
			return nil, nil, err
		}
		socks = append(socks, listenSockets(string(b), port, proto)...)
	}
	out, addrs := []portListener{}, []netip.Addr{}
	if len(socks) == 0 {
		return out, addrs, nil
	}
	slices.SortStableFunc(socks, func(a, b listenSocket) int {
		return boolInt(a.addr.IsLoopback()) - boolInt(b.addr.IsLoopback())
	})
	holders := socketHolders(proc, socks)
	for _, s := range socks {
		l := portListener{Address: s.addr.String(), Local: s.addr.IsLoopback()}
		uid := s.uid
		if h, ok := holders[s.inode]; ok {
			l.Process, l.Unit, uid = h.process, h.unit, h.uid
			l.Root = uid == 0 // not the kernel's own socket (WireGuard)
		}
		l.User = userName(uid)
		// 0.0.0.0 and [::] of one program are one thing to the reader.
		if !slices.ContainsFunc(out, func(o portListener) bool {
			return o.Process == l.Process && o.Unit == l.Unit && o.User == l.User && o.Local == l.Local
		}) {
			out = append(out, l)
		}
		if a := askOn(s.addr); !l.Local && !slices.Contains(addrs, a) && len(addrs) < 16 {
			addrs = append(addrs, a)
		}
	}
	return out, addrs, nil
}

func boolInt(b bool) int {
	if b {
		return 1
	}
	return 0
}

// askOn: a wildcard address is asked on loopback.
func askOn(a netip.Addr) netip.Addr {
	switch {
	case !a.IsUnspecified():
		return a
	case a.Is4():
		return netip.AddrFrom4([4]byte{127, 0, 0, 1})
	default:
		return netip.IPv6Loopback()
	}
}

func userName(uid int) string {
	id := strconv.Itoa(uid)
	if u, err := user.LookupId(id); err == nil {
		return u.Username
	}
	return id
}

// listenSockets reads a kernel socket table: sl, local address:port in hex,
// remote, state (0A: TCP listening, 07: UDP not connected), …, uid, timeout,
// inode.
func listenSockets(table string, port int, proto string) []listenSocket {
	state := "0A"
	if proto == "udp" {
		state = "07"
	}
	var out []listenSocket
	for _, line := range strings.Split(table, "\n") {
		f := strings.Fields(line)
		if len(f) < 10 || f[3] != state {
			continue
		}
		host, p, _ := strings.Cut(f[1], ":")
		if n, err := strconv.ParseUint(p, 16, 16); err != nil || int(n) != port {
			continue
		}
		addr, ok := kernelAddr(host)
		uid, err := strconv.Atoi(f[7])
		if !ok || err != nil {
			continue
		}
		out = append(out, listenSocket{addr: addr, uid: uid, inode: f[9]})
	}
	return out
}

// kernelAddr: the address as 32-bit words in the machine's byte order.
func kernelAddr(s string) (netip.Addr, bool) {
	b, err := hex.DecodeString(s)
	if err != nil || len(b) != 4 && len(b) != 16 {
		return netip.Addr{}, false
	}
	for i := 0; i < len(b); i += 4 {
		binary.NativeEndian.PutUint32(b[i:], binary.BigEndian.Uint32(b[i:]))
	}
	a, ok := netip.AddrFromSlice(b)
	return a.Unmap(), ok
}

type socketHolder struct {
	process, unit string
	uid           int
}

// socketHolders finds the processes with the sockets open. A server whose
// master is root and whose workers are not is told by the workers.
func socketHolders(proc string, socks []listenSocket) map[string]socketHolder {
	want := map[string]string{}
	for _, s := range socks {
		want["socket:["+s.inode+"]"] = s.inode
	}
	out := map[string]socketHolder{}
	dirs, _ := filepath.Glob(filepath.Join(proc, "[0-9]*"))
	for _, dir := range dirs {
		fds, err := os.ReadDir(filepath.Join(dir, "fd"))
		if err != nil {
			continue // it ended meanwhile
		}
		for _, fd := range fds {
			link, err := os.Readlink(filepath.Join(dir, "fd", fd.Name()))
			if err != nil {
				continue
			}
			inode, ok := want[link]
			if !ok {
				continue
			}
			if had, seen := out[inode]; seen && had.uid != 0 {
				continue
			}
			if h, ok := readHolder(dir); ok {
				if _, seen := out[inode]; !seen || h.uid != 0 {
					out[inode] = h
				}
			}
		}
	}
	return out
}

func readHolder(dir string) (socketHolder, bool) {
	comm, err := os.ReadFile(filepath.Join(dir, "comm"))
	if err != nil {
		return socketHolder{}, false
	}
	status, err := os.ReadFile(filepath.Join(dir, "status"))
	if err != nil {
		return socketHolder{}, false
	}
	h := socketHolder{process: strings.TrimSpace(string(comm)), uid: -1}
	for _, line := range strings.Split(string(status), "\n") {
		if f := strings.Fields(line); len(f) >= 3 && f[0] == "Uid:" { // real, effective
			if n, err := strconv.Atoi(f[2]); err == nil {
				h.uid = n
			}
		}
	}
	cgroup, _ := os.ReadFile(filepath.Join(dir, "cgroup"))
	for _, line := range strings.Split(string(cgroup), "\n") {
		if name := path.Base(strings.TrimSpace(line)); strings.HasSuffix(name, ".service") {
			h.unit = name
		}
	}
	return h, h.uid >= 0
}

// speaksPlainHTTP: the server answers HTTP without encryption. TLS is tried
// first, because an HTTPS server answers a plain request too (with a 400).
func speaksPlainHTTP(ctx context.Context, addr string) bool {
	ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	dial := func(wait time.Duration) (net.Conn, error) {
		c, err := (&net.Dialer{Timeout: time.Second}).DialContext(ctx, "tcp", addr)
		if err == nil {
			_ = c.SetDeadline(time.Now().Add(wait))
		}
		return c, err
	}
	c, err := dial(time.Second)
	if err != nil {
		return false
	}
	// Only whether it speaks TLS is asked, nothing is sent over it.
	err = tls.Client(c, &tls.Config{InsecureSkipVerify: true}).HandshakeContext(ctx) //nolint:gosec
	c.Close()
	var alert *net.OpError
	if err == nil || errors.As(err, &alert) && alert.Op == "remote error" {
		return false // TLS, perhaps refusing this client
	}
	if c, err = dial(time.Second); err != nil {
		return false
	}
	defer c.Close()
	if _, err := c.Write([]byte("HEAD / HTTP/1.0\r\n\r\n")); err != nil {
		return false
	}
	head := make([]byte, 5)
	n := 0
	for n < len(head) {
		m, err := c.Read(head[n:])
		n += m
		if err != nil {
			break
		}
	}
	return string(head[:n]) == "HTTP/"
}

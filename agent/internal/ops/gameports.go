package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"net"
	"os"
	"os/user"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"wspanel/agent/internal/protocol"
)

// Further ports of a game server: what its plugins and mods listen on
// themselves (a web map, voice chat, a resource pack server). The unit binds
// nothing that is not listed, so each one is allowed there and opened in the
// firewall, and closed again when it is taken off or the server is deleted.
type gamePort struct {
	Port  int    `json:"port"`
	Proto string `json:"proto"` // tcp | udp
	// The firewall rule is the panel's, as gameState.OwnsFirewall.
	OwnsFirewall bool `json:"owns_firewall,omitempty"`
}

func (p gamePort) rule() string { return fmt.Sprintf("%d/%s", p.Port, p.Proto) }

func (p gamePort) same(o gamePort) bool { return p.Port == o.Port && p.Proto == o.Proto }

const maxGameExtraPorts = 20

// Ports services of the panel's stack use: a game must not take one while
// its service happens to be off (those that run are found by listening).
var reservedExtraPorts = []int{1025, 1433, 2019, 2121, 3306, 3307, 5432, 5433, 5672, 6379, 7443, 7444, 7700, 8025, 8081, 8108, 9000, 9200, 9300, 11211, 15672}

// usesPort: whether the server has the port, as its own, RCON's or a further one.
func (g gameState) usesPort(port int) bool {
	return g.Port == port || g.RconPort == port || slices.ContainsFunc(g.ExtraPorts, func(p gamePort) bool { return p.Port == port })
}

// extraPortFree: whether the server may have the port as a further one.
func extraPortFree(env *Env, g gameState, p gamePort) error {
	switch {
	case p.Proto != "tcp" && p.Proto != "udp":
		return protocol.Invalid("proto: tcp or udp")
	case p.Port < 1025 || p.Port > 65535:
		return protocol.Invalid("port: 1025 to 65535")
	case slices.Contains(env.Cfg.ProtectedPorts, p.Port), p.Port >= env.Cfg.NodePortMin && p.Port <= env.Cfg.NodePortMax,
		slices.Contains(reservedExtraPorts, p.Port), slices.Contains(reservedGamePorts, p.Port),
		p.Port >= 17306 && p.Port <= 17999, p.Port >= 27000 && p.Port <= 27999:
		return protocol.Invalid(fmt.Sprintf("port: %d is the panel's", p.Port))
	// The same number with the other protocol is fine (Minecraft's query).
	case p.Port == g.Port && p.Proto == gameProto(env, g), p.Port == g.RconPort:
		return protocol.Invalid(fmt.Sprintf("port: %d is this server's own already", p.Port))
	}
	for _, o := range allGames(env) {
		if o.ID != g.ID && o.usesPort(p.Port) {
			return protocol.Conflict(fmt.Sprintf("port %d is used by game server %d", p.Port, o.ID))
		}
	}
	if env.Cfg.DryRun || portIsFree(p) || gameListens(g, p) {
		return nil
	}
	return protocol.Conflict(fmt.Sprintf("port %s is in use", p.rule()))
}

func portIsFree(p gamePort) bool {
	addr := ":" + strconv.Itoa(p.Port)
	if p.Proto == "udp" {
		c, err := net.ListenPacket("udp", addr)
		if err != nil {
			return false
		}
		return c.Close() == nil
	}
	ln, err := net.Listen("tcp", addr)
	if err != nil {
		return false
	}
	return ln.Close() == nil
}

// gameListens: whether every socket on the port is the server's own (an
// administrator allowed it in the unit by hand before the panel could).
func gameListens(g gameState, p gamePort) bool {
	u, err := user.Lookup(g.user())
	if err != nil {
		return false
	}
	table := ""
	for _, f := range []string{p.Proto, p.Proto + "6"} {
		b, err := os.ReadFile("/proc/net/" + f)
		if err != nil && !os.IsNotExist(err) { // no IPv6: no table of it
			return false
		}
		table += string(b) + "\n"
	}
	return socketsOwnedBy(table, p, u.Uid)
}

// socketsOwnedBy reads the kernel's socket tables (/proc/net/tcp and the
// like): sl, local address:port in hex, remote, state, …, uid.
func socketsOwnedBy(table string, p gamePort, uid string) bool {
	found := false
	for _, line := range strings.Split(table, "\n") {
		f := strings.Fields(line)
		if len(f) < 8 || p.Proto == "tcp" && f[3] != "0A" { // 0A: listening
			continue
		}
		_, hex, _ := strings.Cut(f[1], ":")
		if n, err := strconv.ParseUint(hex, 16, 16); err != nil || int(n) != p.Port {
			continue
		}
		if f[7] != uid {
			return false
		}
		found = true
	}
	return found
}

// openGamePort opens the port in the firewall; true when the rule is the
// panel's (an administrator's own rule for the port is left as it is).
func openGamePort(ctx context.Context, env *Env, g gameState, p gamePort) (bool, error) {
	if ufwAllows(ctx, env, p.Port, p.Proto) {
		return false, nil
	}
	_, err := env.Exec.Run(ctx, "ufw", "allow", p.rule(), "comment", "wspanel game "+strconv.Itoa(g.ID))
	return err == nil, err
}

func closeGamePort(ctx context.Context, env *Env, p gamePort) {
	if p.OwnsFirewall {
		_, _ = env.Exec.Run(context.WithoutCancel(ctx), "ufw", "delete", "allow", p.rule())
	}
}

// gameSetPorts: the server's further ports, the whole list. The unit and the
// firewall change now; a running server may listen there after its restart.
func gameSetPorts(ctx context.Context, env *Env, raw json.RawMessage) (_ any, err error) {
	var p struct {
		ID    int `json:"id"`
		Ports []struct {
			Port  int    `json:"port"`
			Proto string `json:"proto"`
		} `json:"ports"`
	}
	g, err := decodeGame(env, raw, &p, &p.ID)
	if err != nil {
		return nil, err
	}
	if err := gameBusy(g.ID); err != nil {
		return nil, err
	}
	if len(p.Ports) > maxGameExtraPorts {
		return nil, protocol.Invalid(fmt.Sprintf("ports: at most %d", maxGameExtraPorts))
	}
	old := g
	next := []gamePort{}
	added := []int{} // indexes in next
	for _, w := range p.Ports {
		want := gamePort{Port: w.Port, Proto: w.Proto}
		if slices.ContainsFunc(next, want.same) {
			continue
		}
		if i := slices.IndexFunc(old.ExtraPorts, want.same); i >= 0 {
			next = append(next, old.ExtraPorts[i])
			continue
		}
		if err := extraPortFree(env, g, want); err != nil {
			return nil, err
		}
		added = append(added, len(next))
		next = append(next, want)
	}
	g.ExtraPorts = next
	defer func() {
		if err == nil {
			return
		}
		for _, i := range added {
			closeGamePort(ctx, env, next[i])
		}
		_ = saveGame(env, old)
		_ = writeGameUnit(context.WithoutCancel(ctx), env, old)
	}()
	for _, i := range added {
		if next[i].OwnsFirewall, err = openGamePort(ctx, env, g, next[i]); err != nil {
			return nil, err
		}
	}
	if err = saveGame(env, g); err != nil {
		return nil, err
	}
	if err = writeGameUnit(ctx, env, g); err != nil {
		return nil, err
	}
	for _, o := range old.ExtraPorts {
		if !slices.ContainsFunc(next, o.same) {
			closeGamePort(ctx, env, o)
		}
	}
	return map[string]any{"ports": portsView(next)}, nil
}

func portsView(ports []gamePort) []map[string]any {
	out := []map[string]any{}
	for _, p := range ports {
		out = append(out, map[string]any{"port": p.Port, "proto": p.Proto})
	}
	return out
}

// gamePorts: the server's further ports, and those something in it wanted
// since it started and was refused.
func gamePorts(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p gameIDParams
	g, err := decodeGame(env, raw, &p, &p.ID)
	if err != nil {
		return nil, err
	}
	refused := []gamePort{}
	if res, err := env.Exec.Run(ctx, "systemctl", "show", "--property=InvocationID", "--value", g.unit()); err == nil {
		if id := strings.TrimSpace(res.Stdout); id != "" {
			log, err := env.Exec.Run(ctx, "journalctl", "_SYSTEMD_INVOCATION_ID="+id, "-n", "5000", "-o", "cat", "--no-pager")
			if err == nil {
				refused = refusedPorts(log.Stdout)
			}
		}
	}
	refused = slices.DeleteFunc(refused, func(r gamePort) bool {
		return r.Port == g.RconPort || r.Port == g.Port && r.Proto == gameProto(env, g) || slices.ContainsFunc(g.ExtraPorts, r.same)
	})
	return map[string]any{"ports": portsView(g.ExtraPorts), "refused": portsView(refused)}, nil
}

var (
	bindRefused = regexp.MustCompile(`(?i)operation not permitted`)
	logAddrPort = regexp.MustCompile(`(?i)(?:[0-9a-z\]*]:|\bport\b[^0-9\n]{0,12})(\d{4,5})\b`)
	logUDP      = regexp.MustCompile(`(?i)\budp\b|datagram|voice ?chat`)
)

// refusedPorts reads from a server's log which ports it was not let bind.
// The kernel's refusal (EPERM) names no port, and each plugin words its error
// its own way, so the port is looked for on the line of the refusal and just
// above it. A guess for the administrator to confirm, never applied by itself.
func refusedPorts(log string) []gamePort {
	lines := strings.Split(stripMCColors(log), "\n")
	out := []gamePort{}
	frame := func(l string) bool {
		l = strings.TrimSpace(l)
		return strings.HasPrefix(l, "at ") || strings.HasPrefix(l, "... ")
	}
	for i, l := range lines {
		if !bindRefused.MatchString(l) || frame(l) {
			continue
		}
		// What comes with it: up to three lines above (not stack frames),
		// and the stack trace below, which tells UDP from TCP.
		near := []string{l}
		for j := i - 1; j >= 0 && j >= i-3; j-- {
			if !frame(lines[j]) {
				near = append(near, lines[j])
			}
		}
		for _, n := range near {
			m := logAddrPort.FindStringSubmatch(n)
			if m == nil {
				continue
			}
			port, _ := strconv.Atoi(m[1])
			if port < 1025 || port > 65535 {
				continue
			}
			about := l + "\n" + n
			for j := i + 1; j < len(lines) && j <= i+12 && frame(lines[j]); j++ {
				about += "\n" + lines[j]
			}
			found := gamePort{Port: port, Proto: "tcp"}
			if logUDP.MatchString(about) {
				found.Proto = "udp"
			}
			if !slices.ContainsFunc(out, found.same) && len(out) < maxGameExtraPorts {
				out = append(out, found)
			}
			break
		}
	}
	return out
}

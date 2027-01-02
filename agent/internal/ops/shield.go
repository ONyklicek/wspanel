package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Protection of the sites (an optional module). The edge has no rate limits
// of its own, so the agent follows its access logs (shieldwatch.go) and
// drops who asks too much in the firewall: an nftables table beside UFW's
// with sets whose elements time out by themselves. Only ports 80 and 443
// are ever closed, so SSH stays open to everyone. A site only reports until
// it is told to block.

const (
	shieldOff    = "off"
	shieldReport = "report"
	shieldBlock  = "block"

	// Who was blocked before is blocked four times as long, a day at most.
	shieldStrikes   = 24 * time.Hour
	shieldLongest   = 24 * time.Hour
	shieldMaxBlocks = 10000
	shieldMaxEvents = 500
	// The same address is reported once in this time, not at every request.
	shieldRepeat = time.Hour
)

// shieldLimits: per address and minute; a network may do shieldNetFactor as much.
type shieldLimits struct {
	Requests int `json:"requests"` // pages (a static file counts as a tenth)
	Scans    int `json:"scans"`    // different addresses that do not exist
	Logins   int `json:"logins"`   // attempts to sign in
	Attack   int `json:"attack"`   // pages of the whole site: an attack from many addresses
	Minutes  int `json:"minutes"`  // how long the first block lasts
}

var shieldDefaults = shieldLimits{Requests: 1200, Scans: 40, Logins: 15, Attack: 3000, Minutes: 15}

type shieldConfig struct {
	Enabled bool              `json:"enabled"`
	Sites   map[string]string `json:"sites"` // domain -> off | report | block
	Limits  shieldLimits      `json:"limits"`
	Allow   []string          `json:"allow"` // never blocked (addresses or prefixes)
}

type shieldState struct {
	shieldConfig
	Strict map[string]int64 `json:"strict,omitempty"` // "under attack": domain -> until (unix)
}

type shieldBlocked struct {
	Prefix  string `json:"prefix"`
	Domain  string `json:"domain"`
	Reason  string `json:"reason"` // requests | scans | logins
	Count   int    `json:"count"`
	At      int64  `json:"at"`
	Until   int64  `json:"until"`
	Strikes int    `json:"strikes"`
	Lifted  bool   `json:"lifted,omitempty"`
	over    bool   // it ended and what was counted for it is forgotten
}

type shieldEvent struct {
	At      int64  `json:"at"`
	Domain  string `json:"domain"`
	Kind    string `json:"kind"` // requests | scans | logins | attack
	Prefix  string `json:"prefix,omitempty"`
	Count   int    `json:"count"`
	Blocked bool   `json:"blocked"`
	CDN     bool   `json:"cdn,omitempty"` // came through Cloudflare: its addresses are never blocked
}

type shieldLog struct {
	Blocks []shieldBlocked `json:"blocks"`
	Events []shieldEvent   `json:"events"`
}

// shield is the running protection of one agent.
type shield struct {
	mu    sync.Mutex
	state shieldState
	log   shieldLog
	allow []netip.Prefix
	sites map[string]*siteWatch
	bots  map[netip.Addr]botCheck
}

var (
	shieldsMu sync.Mutex
	shields   = map[string]*shield{}
)

// shieldOf: one per state folder, read from it at the first use.
func shieldOf(env *Env) (*shield, error) {
	shieldsMu.Lock()
	defer shieldsMu.Unlock()
	if s := shields[env.Cfg.StateDir]; s != nil {
		return s, nil
	}
	s := &shield{sites: map[string]*siteWatch{}, bots: map[netip.Addr]botCheck{}}
	s.state.Limits = shieldDefaults
	for path, into := range map[string]any{shieldStatePath(env): &s.state, shieldLogPath(env): &s.log} {
		b, err := os.ReadFile(path)
		if os.IsNotExist(err) {
			continue
		}
		if err != nil {
			return nil, err
		}
		if err := json.Unmarshal(b, into); err != nil {
			return nil, fmt.Errorf("%s: %w", path, err)
		}
	}
	s.allow = parsePrefixes(s.state.Allow)
	shields[env.Cfg.StateDir] = s
	return s, nil
}

func shieldStatePath(env *Env) string { return filepath.Join(env.Cfg.StateDir, "shield.json") }
func shieldLogPath(env *Env) string   { return filepath.Join(env.Cfg.StateDir, "shield-log.json") }

func parsePrefixes(list []string) []netip.Prefix {
	var out []netip.Prefix
	for _, a := range list {
		if p, err := parsePrefix(a); err == nil {
			out = append(out, p)
		}
	}
	return out
}

func writeShieldFile(env *Env, path string, v any) error {
	b, err := json.Marshal(v)
	if err != nil {
		return err
	}
	if err := env.FS.MkdirAll(env.Cfg.StateDir, 0o700, fsx.Root); err != nil {
		return err
	}
	return env.FS.WriteFile(path, b, 0o600, fsx.Root)
}

// mode of a site now, and whether its strict limits apply.
func (s *shield) mode(domain string, now time.Time) (string, bool) {
	if !s.state.Enabled {
		return shieldOff, false
	}
	if s.state.Strict[domain] > now.Unix() || s.state.Strict["*"] > now.Unix() {
		return shieldBlock, true
	}
	if m := s.state.Sites[domain]; m != "" {
		return m, false
	}
	return shieldReport, false
}

func (s *shield) allowed(a netip.Addr) bool {
	return slices.ContainsFunc(s.allow, func(p netip.Prefix) bool { return p.Contains(a) })
}

// shieldSet takes the panel's whole configuration.
func shieldSet(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p shieldConfig
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	for d, m := range p.Sites {
		if err := validate.Domain(d); err != nil {
			return nil, protocol.Invalid("sites: " + err.Error())
		}
		if m != shieldOff && m != shieldReport && m != shieldBlock {
			return nil, protocol.Invalid("sites: off, report or block")
		}
	}
	for _, l := range []struct {
		name            string
		v, lowest, most int
	}{
		{"requests", p.Limits.Requests, 60, 100000}, {"scans", p.Limits.Scans, 10, 10000}, {"logins", p.Limits.Logins, 5, 1000},
		{"attack", p.Limits.Attack, 300, 10000000}, {"minutes", p.Limits.Minutes, 1, 1440},
	} {
		if l.v < l.lowest || l.v > l.most {
			return nil, protocol.Invalid(fmt.Sprintf("limits: %s must be %d to %d", l.name, l.lowest, l.most))
		}
	}
	if len(p.Allow) > 500 {
		return nil, protocol.Invalid("allow: at most 500")
	}
	allow := []string{}
	for _, a := range p.Allow {
		pfx, err := parsePrefix(a)
		if err != nil {
			return nil, protocol.Invalid("allow: not an address or network: " + a)
		}
		allow = append(allow, pfx.String())
	}
	slices.Sort(allow)
	p.Allow = slices.Compact(allow)
	if p.Sites == nil {
		p.Sites = map[string]string{}
	}

	s, err := shieldOf(env)
	if err != nil {
		return nil, err
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	before, allowBefore := s.state, s.allow
	s.state.shieldConfig, s.allow = p, parsePrefixes(p.Allow)
	if !p.Enabled {
		s.state.Strict = nil
	}
	s.again()
	if err := s.apply(ctx, env, time.Now()); err != nil {
		s.state, s.allow = before, allowBefore
		return nil, err
	}
	if err := writeShieldFile(env, shieldStatePath(env), s.state); err != nil {
		return nil, err
	}
	return s.view(time.Now()), nil
}

// again: who was told of under the former setting is looked at anew.
func (s *shield) again() {
	for _, w := range s.sites {
		clear(w.told)
	}
}

func shieldStatus(_ context.Context, env *Env, _ json.RawMessage) (any, error) {
	s, err := shieldOf(env)
	if err != nil {
		return nil, err
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.view(time.Now()), nil
}

// shieldStrict turns the strict limits on for a while (minutes 0: off) for a
// site, or for all of them (domain "*").
func shieldStrict(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string `json:"domain"`
		Minutes int    `json:"minutes"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Domain != "*" {
		if _, _, err := loadSite(env, p.Domain); err != nil {
			return nil, err
		}
	}
	if p.Minutes < 0 || p.Minutes > 1440 {
		return nil, protocol.Invalid("minutes: 0 to 1440")
	}
	s, err := shieldOf(env)
	if err != nil {
		return nil, err
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if !s.state.Enabled {
		return nil, protocol.Conflict("the protection of sites is off")
	}
	now := time.Now()
	strict := maps.Clone(s.state.Strict)
	if strict == nil {
		strict = map[string]int64{}
	}
	maps.DeleteFunc(strict, func(_ string, until int64) bool { return until <= now.Unix() })
	if p.Minutes == 0 {
		delete(strict, p.Domain)
	} else {
		strict[p.Domain] = now.Add(time.Duration(p.Minutes) * time.Minute).Unix()
	}
	s.state.Strict = strict
	s.again()
	// What it blocked on a site that otherwise only reports goes with it.
	if err := s.apply(ctx, env, now); err != nil {
		return nil, err
	}
	if err := writeShieldFile(env, shieldStatePath(env), s.state); err != nil {
		return nil, err
	}
	return s.view(now), nil
}

func shieldUnblock(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Prefix string `json:"prefix"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	pfx, err := parsePrefix(p.Prefix)
	if err != nil {
		return nil, protocol.Invalid("prefix: not an address or network")
	}
	s, err := shieldOf(env)
	if err != nil {
		return nil, err
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	now, found := time.Now(), false
	for i := range s.log.Blocks {
		if b := &s.log.Blocks[i]; b.Prefix == pfx.String() && b.Until > now.Unix() {
			b.Until, b.Lifted, b.Strikes, found = now.Unix(), true, 0, true
		}
	}
	if !found {
		return nil, protocol.NotFound("not blocked: " + pfx.String())
	}
	// It starts from nothing: what it did before would block it again at once.
	for _, w := range s.sites {
		w.forget(pfx)
	}
	if err := s.apply(ctx, env, now); err != nil {
		return nil, err
	}
	return s.view(now), writeShieldFile(env, shieldLogPath(env), s.log)
}

// view is what the panel shows: the configuration, who is blocked, what
// happened lately and which sites are under attack.
func (s *shield) view(now time.Time) map[string]any {
	blocks := []shieldBlocked{}
	for _, b := range s.log.Blocks {
		if b.Until > now.Unix() {
			blocks = append(blocks, b)
		}
	}
	slices.SortFunc(blocks, func(a, b shieldBlocked) int { return int(b.At - a.At) })
	events := append([]shieldEvent{}, s.log.Events...)
	slices.Reverse(events)
	attacks := []shieldAttack{}
	for d, w := range s.sites {
		if w.attack != nil {
			a := *w.attack
			a.Domain = d
			attacks = append(attacks, a)
		}
	}
	slices.SortFunc(attacks, func(a, b shieldAttack) int { return strings.Compare(a.Domain, b.Domain) })
	strict := map[string]int64{}
	for d, until := range s.state.Strict {
		if until > now.Unix() {
			strict[d] = until
		}
	}
	return map[string]any{"config": s.state.shieldConfig, "strict": strict, "blocks": blocks, "events": events, "attacks": attacks}
}

// drops: does this block apply (its site may only report by now).
func (s *shield) drops(b shieldBlocked, now time.Time) bool {
	if b.Until <= now.Unix() {
		return false
	}
	pfx, err := netip.ParsePrefix(b.Prefix)
	if err != nil || (pfx.IsSingleIP() && s.allowed(pfx.Addr())) {
		return false
	}
	m, _ := s.mode(b.Domain, now)
	return m == shieldBlock
}

// apply loads the whole table again, from nothing: what is in the firewall
// is always what the state says. Blocks that no longer apply end here.
func (s *shield) apply(ctx context.Context, env *Env, now time.Time) error {
	for i := range s.log.Blocks {
		if b := &s.log.Blocks[i]; b.Until > now.Unix() && !s.drops(*b, now) {
			b.Until, b.Lifted = now.Unix(), true
		}
	}
	file := filepath.Join(env.Cfg.StateDir, "shield.nft")
	if !s.state.Enabled {
		if _, err := os.Stat(file); os.IsNotExist(err) {
			return nil // never was on: the firewall is not touched
		}
	}
	if err := env.FS.MkdirAll(env.Cfg.StateDir, 0o700, fsx.Root); err != nil {
		return err
	}
	if err := env.FS.WriteFile(file, []byte(s.ruleset(now)), 0o600, fsx.Root); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "nft", "-f", file); err != nil {
		return fmt.Errorf("loading the protection's rules: %w", err)
	}
	return nil
}

func (s *shield) ruleset(now time.Time) string {
	var b strings.Builder
	b.WriteString("# Managed by WSPanel agent (shield.json).\ntable inet wspanel_shield\ndelete table inet wspanel_shield\n")
	if !s.state.Enabled {
		return b.String()
	}
	// Each size apart: an interval set refuses an address or a network that
	// another one of its networks covers.
	elems := map[string][]string{}
	for _, p := range s.allow {
		set := "allow6"
		if p.Addr().Is4() {
			set = "allow4"
		}
		elems[set] = append(elems[set], p.String())
	}
	seen := map[string]bool{}
	for _, bl := range s.log.Blocks {
		if !s.drops(bl, now) || seen[bl.Prefix] {
			continue
		}
		seen[bl.Prefix] = true
		p, _ := netip.ParsePrefix(bl.Prefix)
		set, what := "net4", p.String()
		if p.Addr().Is6() {
			set = "net6"
			if p.Bits() < 64 {
				set = "wide6"
			}
		} else if p.IsSingleIP() {
			set, what = "addr4", p.Addr().String()
		}
		elems[set] = append(elems[set], fmt.Sprintf("%s timeout %ds", what, bl.Until-now.Unix()))
	}
	b.WriteString("table inet wspanel_shield {\n")
	for _, set := range []struct{ name, typ, flags string }{
		{"allow4", "ipv4_addr", "flags interval\n    auto-merge"}, {"allow6", "ipv6_addr", "flags interval\n    auto-merge"},
		{"addr4", "ipv4_addr", "flags timeout"}, {"net4", "ipv4_addr", "flags interval, timeout"}, {"net6", "ipv6_addr", "flags interval, timeout"}, {"wide6", "ipv6_addr", "flags interval, timeout"},
	} {
		fmt.Fprintf(&b, "  set %s {\n    type %s\n    %s\n", set.name, set.typ, set.flags)
		if e := elems[set.name]; len(e) > 0 {
			fmt.Fprintf(&b, "    elements = { %s }\n", strings.Join(e, ", "))
		}
		b.WriteString("  }\n")
	}
	b.WriteString("  chain input {\n    type filter hook input priority -4; policy accept;\n    iif \"lo\" accept\n" +
		"    ip saddr @allow4 accept\n    ip6 saddr @allow6 accept\n")
	for _, m := range []string{"ip saddr @addr4", "ip saddr @net4", "ip6 saddr @net6", "ip6 saddr @wide6"} {
		// Open connections too: an attack goes on over the ones it has.
		fmt.Fprintf(&b, "    %s meta l4proto { tcp, udp } th dport { 80, 443 } drop\n", m)
	}
	b.WriteString("  }\n}\n")
	return b.String()
}

package ops

import (
	"context"
	"fmt"
	"net/netip"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func shieldOn(t *testing.T, env *Env, sites map[string]string, allow ...string) *shield {
	t.Helper()
	if _, err := call(t, env, shieldSet, shieldConfig{Enabled: true, Sites: sites, Limits: shieldDefaults, Allow: allow}); err != nil {
		t.Fatal(err)
	}
	s, err := shieldOf(env)
	if err != nil {
		t.Fatal(err)
	}
	return s
}

type logLine struct {
	ip, method, uri, agent, visitor string
	status                          int
}

func (l logLine) at(t time.Time) string {
	return fmt.Sprintf(`{"ts":%d.5,"status":%d,"request":{"client_ip":%q,"method":%q,"uri":%q,"headers":{"User-Agent":[%q],"Cf-Connecting-Ip":[%q]}}}`+"\n",
		t.Unix(), l.status, l.ip, l.method, l.uri, l.agent, l.visitor)
}

// watch gives back a function that writes requests to a site's log and ticks.
func watch(t *testing.T, env *Env, s *shield, domain string, now time.Time) func(time.Time, ...string) {
	t.Helper()
	log := filepath.Join(t.TempDir(), "access.log")
	if err := os.WriteFile(log, []byte(logLine{ip: "9.9.9.9", method: "GET", uri: "/before", status: 200}.at(now)), 0o600); err != nil {
		t.Fatal(err)
	}
	tick := func(at time.Time, lines ...string) {
		f, err := os.OpenFile(log, os.O_APPEND|os.O_WRONLY, 0)
		if err != nil {
			t.Fatal(err)
		}
		_, _ = f.WriteString(strings.Join(lines, ""))
		_ = f.Close()
		if err := s.tick(context.Background(), env, map[string]string{domain: log}, at); err != nil {
			t.Fatal(err)
		}
	}
	tick(now)
	return tick
}

func many(n int, at time.Time, f func(int) logLine) []string {
	out := make([]string, n)
	for i := range out {
		out[i] = f(i).at(at)
	}
	return out
}

func page(ip string) func(int) logLine {
	return func(i int) logLine { return logLine{ip: ip, method: "GET", uri: "/p", status: 200} }
}

func activeBlocks(s *shield, now time.Time) map[string]string {
	out := map[string]string{}
	for _, b := range s.view(now)["blocks"].([]shieldBlocked) {
		out[b.Prefix] = b.Reason
	}
	return out
}

func TestTheProtectionOnlyReportsUntilToldToBlock(t *testing.T) {
	env, run := testEnv(t)
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldReport})
	now := time.Now().Truncate(time.Minute)
	tick := watch(t, env, s, "a.example.com", now)
	tick(now, many(1300, now, page("203.0.113.7"))...)
	if len(activeBlocks(s, now)) != 0 || len(s.log.Events) != 1 || s.log.Events[0].Blocked || s.log.Events[0].Kind != "requests" {
		t.Fatalf("blocks %v, events %+v", activeBlocks(s, now), s.log.Events)
	}
	s = shieldOn(t, env, map[string]string{"a.example.com": shieldBlock})
	tick(now, many(1, now, page("203.0.113.7"))...)
	if activeBlocks(s, now)["203.0.113.7/32"] != "requests" {
		t.Fatalf("blocks %v", activeBlocks(s, now))
	}
	rules, _ := os.ReadFile(filepath.Join(env.Cfg.StateDir, "shield.nft"))
	if !strings.Contains(string(rules), "203.0.113.7 timeout 900s") || !strings.Contains(string(rules), "th dport { 80, 443 } drop") {
		t.Errorf("rules:\n%s", rules)
	}
	calls := run.Calls()
	if last := calls[len(calls)-1]; last.Name != "nft" {
		t.Errorf("last call: %+v", last)
	}

	// It comes back after the block: four times as long.
	later := now.Add(16 * time.Minute)
	tick(later)
	if len(activeBlocks(s, later)) != 0 {
		t.Error("the block does not end")
	}
	tick(later, many(1300, later, page("203.0.113.7"))...)
	if b := s.view(later)["blocks"].([]shieldBlocked); len(b) != 1 || b[0].Until-later.Unix() != 3600 {
		t.Errorf("second block: %+v", b)
	}

	// Lifted by hand, and not put back for what it did before.
	if _, err := call(t, env, shieldUnblock, map[string]any{"prefix": "203.0.113.7"}); err != nil {
		t.Fatal(err)
	}
	tick(later, many(1, later, page("203.0.113.7"))...)
	if len(activeBlocks(s, later)) != 0 {
		t.Error("blocked again at once")
	}
	if _, err := call(t, env, shieldUnblock, map[string]any{"prefix": "203.0.113.7"}); code(err) != "not_found" {
		t.Errorf("unblocking twice: %v", err)
	}
}

func TestScannersAndPasswordGuessersAreRecognized(t *testing.T) {
	env, _ := testEnv(t)
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldBlock})
	now := time.Now().Truncate(time.Minute)
	tick := watch(t, env, s, "a.example.com", now)
	lines := many(50, now, func(i int) logLine {
		return logLine{ip: "203.0.113.1", method: "GET", uri: fmt.Sprintf("/x%d", i), status: 404}
	})
	// One wrong link asked for all the time is not a scan.
	lines = append(lines, many(200, now, func(int) logLine { return logLine{ip: "203.0.113.2", method: "GET", uri: "/gone", status: 404} })...)
	for _, p := range []string{"/.env", "/.git/config", "/wp-config.php", "/phpinfo.php", "/cgi-bin/luci", "/a/.env", "/b/.env", "/c/.env", "/d/.env"} {
		lines = append(lines, logLine{ip: "203.0.113.3", method: "GET", uri: p, status: 404}.at(now))
	}
	lines = append(lines, many(20, now, func(int) logLine {
		return logLine{ip: "203.0.113.4", method: "POST", uri: "/wp-login.php", status: 200}
	})...)
	lines = append(lines, many(20, now, func(int) logLine { return logLine{ip: "203.0.113.5", method: "GET", uri: "/login", status: 200} })...)
	// Files of a page are not pages.
	lines = append(lines, many(5000, now, func(int) logLine { return logLine{ip: "203.0.113.6", method: "GET", uri: "/a.png", status: 200} })...)
	tick(now, lines...)
	got := activeBlocks(s, now)
	if len(got) != 3 || got["203.0.113.1/32"] != "scans" || got["203.0.113.3/32"] != "scans" || got["203.0.113.4/32"] != "logins" {
		t.Errorf("blocked: %v", got)
	}
}

func TestSomeAreNeverBlocked(t *testing.T) {
	env, _ := testEnv(t)
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldBlock}, "198.51.100.0/24")
	oldAddr, oldHost := lookupAddr, lookupHost
	t.Cleanup(func() { lookupAddr, lookupHost = oldAddr, oldHost })
	lookupAddr = func(_ context.Context, a string) ([]string, error) { return []string{"crawl.googlebot.com."}, nil }
	lookupHost = func(context.Context, string, string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr("203.0.113.50")}, nil
	}
	now := time.Now().Truncate(time.Minute)
	tick := watch(t, env, s, "a.example.com", now)
	var lines []string
	for _, l := range []logLine{
		{ip: "192.168.1.5"}, {ip: "198.51.100.9"}, {ip: "104.16.0.1", visitor: "203.0.113.99"},
		{ip: "203.0.113.50", agent: "Googlebot/2.1"}, {ip: "203.0.113.51", agent: "Googlebot/2.1"}, {ip: "2001:db8:1:2::5"},
	} {
		l.method, l.uri, l.status = "GET", "/", 200
		lines = append(lines, many(1300, now, func(int) logLine { return l })...)
	}
	tick(now, lines...)
	got := activeBlocks(s, now)
	if len(got) != 2 || got["203.0.113.51/32"] == "" || got["2001:db8:1:2::/64"] == "" {
		t.Errorf("blocked: %v", got)
	}
	cdn := false
	for _, e := range s.log.Events {
		cdn = cdn || (e.CDN && !e.Blocked && e.Prefix == "203.0.113.99/32")
	}
	if !cdn {
		t.Errorf("a visitor behind Cloudflare is not reported: %+v", s.log.Events)
	}
	// Allowed later: the block goes.
	s = shieldOn(t, env, map[string]string{"a.example.com": shieldBlock}, "203.0.113.51")
	if got := activeBlocks(s, time.Now()); got["203.0.113.51/32"] != "" {
		t.Errorf("still blocked: %v", got)
	}
}

func TestTheProtectionIsNotGoneRound(t *testing.T) {
	env, _ := testEnv(t)
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldBlock})
	now := time.Now().Truncate(time.Minute)
	tick := watch(t, env, s, "a.example.com", now)
	// A report of what came through Cloudflare does not hide the same address coming directly.
	tick(now, many(1300, now, func(int) logLine {
		return logLine{ip: "104.16.0.1", visitor: "203.0.113.1", method: "GET", uri: "/", status: 200}
	})...)
	if got := activeBlocks(s, now); len(got) != 0 {
		t.Fatalf("blocked: %v", got)
	}
	lines := many(1300, now, page("203.0.113.1"))
	// The same page written another way.
	for i, uri := range []string{"/%6Cogin", "//login", "/x/../login", "/login/", "/wp-login.php/a.css", "/login?a=1"} {
		lines = append(lines, many(3, now, func(int) logLine {
			return logLine{ip: "203.0.113.2", method: "POST", uri: uri, status: 200 + i}
		})...)
	}
	// Files that are not there are answered by the application.
	lines = append(lines, many(1300, now, func(i int) logLine {
		return logLine{ip: "203.0.113.3", method: "GET", uri: fmt.Sprintf("/%d.css", i), status: 404}
	})...)
	// Each request from another /64 of one network.
	lines = append(lines, many(6500, now, func(i int) logLine {
		return logLine{ip: fmt.Sprintf("2001:db8:7:%x::1", i), method: "GET", uri: "/", status: 200}
	})...)
	tick(now, lines...)
	got := activeBlocks(s, now)
	if len(got) != 4 || got["203.0.113.1/32"] != "requests" || got["203.0.113.2/32"] != "logins" || got["203.0.113.3/32"] != "requests" || got["2001:db8:7::/48"] != "requests" {
		t.Errorf("blocked: %v", got)
	}
}

func TestAFullTableForgetsTheLeastBusy(t *testing.T) {
	w := newSiteWatch()
	now := time.Now().Truncate(time.Minute)
	none := func(netip.Addr) bool { return false }
	hit := func(a netip.Addr) shieldHit {
		return shieldHit{at: now, client: a, method: "GET", path: "/", status: 200}
	}
	busy := netip.MustParseAddr("203.0.113.9")
	w.count([]shieldHit{hit(busy), hit(busy), hit(busy)}, shieldDefaults, none)
	var crowd []shieldHit
	for i := range shieldMaxClients + 10 {
		crowd = append(crowd, hit(netip.AddrFrom4([4]byte{100, byte(i >> 16), byte(i >> 8), byte(i)})))
	}
	w.count(crowd, shieldDefaults, none)
	if len(w.clients) > shieldMaxClients || w.clients[clientKey{prefix: clientPrefix(busy)}] == nil {
		t.Errorf("%d clients, the busy one kept: %v", len(w.clients), w.clients[clientKey{prefix: clientPrefix(busy)}] != nil)
	}
}

func TestAnAttackFromManyAddressesIsToldOnce(t *testing.T) {
	env, _ := testEnv(t)
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldReport})
	now := time.Now().Truncate(time.Minute)
	tick := watch(t, env, s, "a.example.com", now)
	spread := func(at time.Time) []string {
		return many(4000, at, func(i int) logLine {
			return logLine{ip: fmt.Sprintf("203.0.%d.%d", i%40, 1+i%200), method: "GET", uri: "/", status: 200}
		})
	}
	tick(now, spread(now)...)
	tick(now.Add(5*time.Second), many(1, now, page("203.0.113.1"))...)
	attacks := s.view(now)["attacks"].([]shieldAttack)
	if len(attacks) != 1 || attacks[0].Domain != "a.example.com" || attacks[0].Clients < attackClients || len(s.log.Events) != 1 || s.log.Events[0].Kind != "attack" {
		t.Fatalf("attacks %+v, events %+v", attacks, s.log.Events)
	}
	for m := 1; m <= 8; m++ {
		tick(now.Add(time.Duration(m) * time.Minute))
	}
	if a := s.view(now)["attacks"].([]shieldAttack); len(a) != 0 {
		t.Errorf("does not end: %+v", a)
	}
}

func TestUnderAttackBlocksSoonerForAWhile(t *testing.T) {
	env, _ := testEnv(t)
	deployedSite(t, env, "a.example.com", "laravel", map[string]string{"php_version": "8.4"})
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldReport})
	now := time.Now()
	tick := watch(t, env, s, "a.example.com", now)
	if _, err := call(t, env, shieldStrict, map[string]any{"domain": "a.example.com", "minutes": 60}); err != nil {
		t.Fatal(err)
	}
	tick(now, many(400, now, page("203.0.113.7"))...)
	if len(activeBlocks(s, now)) != 1 {
		t.Fatalf("blocked: %v", activeBlocks(s, now))
	}
	// Off again: the site only reports, so nobody stays blocked.
	if _, err := call(t, env, shieldStrict, map[string]any{"domain": "a.example.com", "minutes": 0}); err != nil {
		t.Fatal(err)
	}
	if got := activeBlocks(s, time.Now()); len(got) != 0 {
		t.Errorf("stays blocked: %v", got)
	}
	if _, err := call(t, env, shieldStrict, map[string]any{"domain": "none.example.com", "minutes": 5}); code(err) != "not_found" {
		t.Errorf("an unknown site: %v", err)
	}
}

func TestTheLogIsFollowedAcrossARotation(t *testing.T) {
	path := filepath.Join(t.TempDir(), "a.log")
	now := time.Now()
	write := func(flag int, lines string) {
		f, err := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|flag, 0o600)
		if err != nil {
			t.Fatal(err)
		}
		_, _ = f.WriteString(lines)
		_ = f.Close()
	}
	line := func(uri string) string {
		return logLine{ip: "203.0.113.1", method: "GET", uri: uri, status: 200}.at(now)
	}
	write(0, line("/old"))
	w := newSiteWatch()
	defer w.close()
	if got := w.read(path); len(got) != 0 {
		t.Fatalf("reads what was there before: %v", got)
	}
	half := line("/b")
	write(os.O_APPEND, line("/a")+half[:20])
	if got := w.read(path); len(got) != 1 || got[0].path != "/a" {
		t.Fatalf("got %v", got)
	}
	write(os.O_APPEND, half[20:]+line("/c"))
	if err := os.Rename(path, path+".1"); err != nil {
		t.Fatal(err)
	}
	write(0, line("/d"))
	got := w.read(path)
	if len(got) != 3 || got[0].path != "/b" || got[2].path != "/d" {
		t.Errorf("got %v", got)
	}
}

// Checked by nft itself where there is one (Linux, CI); -c changes nothing.
func TestTheFirewallTakesTheRules(t *testing.T) {
	if _, err := exec.LookPath("nft"); err != nil {
		t.Skip("no nft here")
	}
	if exec.Command("sudo", "-n", "nft", "list", "tables").Run() != nil {
		t.Skip("nft needs root")
	}
	env, _ := testEnv(t)
	s := shieldOn(t, env, map[string]string{"a.example.com": shieldBlock}, "198.51.100.0/24", "198.51.100.7", "2001:db8:5::/48")
	now := time.Now()
	for _, p := range []string{"203.0.113.7/32", "203.0.113.0/24", "2001:db8:1:2::/64", "2001:db8:1::/48"} {
		pfx := netip.MustParsePrefix(p)
		s.block("a.example.com", offence{prefix: pfx, addr: pfx.Addr(), reason: "requests", count: 9}, now)
	}
	if err := s.apply(context.Background(), env, now); err != nil {
		t.Fatal(err)
	}
	if out, err := exec.Command("sudo", "-n", "nft", "-c", "-f", filepath.Join(env.Cfg.StateDir, "shield.nft")).CombinedOutput(); err != nil {
		t.Errorf("%v: %s", err, out)
	}
}

func TestTheProtectionRefusesNonsense(t *testing.T) {
	env, run := testEnv(t)
	// Never on: the firewall is left alone.
	if _, err := call(t, env, shieldSet, shieldConfig{Limits: shieldDefaults}); err != nil || len(run.Calls()) != 0 {
		t.Errorf("%v, calls %v", err, run.Calls())
	}
	for _, c := range []shieldConfig{
		{Enabled: true}, {Enabled: true, Limits: shieldDefaults, Allow: []string{"x"}},
		{Enabled: true, Limits: shieldDefaults, Sites: map[string]string{"a.example.com": "maybe"}},
		{Enabled: true, Limits: shieldDefaults, Sites: map[string]string{"../x": shieldBlock}},
	} {
		if _, err := call(t, env, shieldSet, c); code(err) != "invalid" && code(err) != "invalid_params" {
			t.Errorf("%+v: %v", c, err)
		}
	}
}

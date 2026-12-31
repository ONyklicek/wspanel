package ops

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

// Microsoft's ODBC driver binds port 0 for each connection; "any" refuses
// that too, and systemd-run takes no SocketBindAllow for port 0.
func TestSiteCommandsMayTakeAFreePortOnly(t *testing.T) {
	env, _ := testEnv(t)
	args := sandboxRunArgs(env, siteLayout{User: "web_x", Home: "/srv/sites/x"}, "/srv/sites/x", nil)
	if !slices.Contains(args, "SocketBindDeny=1-65535") || slices.Contains(args, "SocketBindDeny=any") {
		t.Errorf("sandbox: %q", args)
	}
	for name, extra := range map[string][]string{"worker": noBindExtra, "app": portUnitExtra(700)} {
		if !slices.Contains(extra, "SocketBindDeny=1-65535") || slices.Contains(extra, "SocketBindDeny=any") {
			t.Errorf("%s: %q", name, extra)
		}
	}
}

func TestExistingUnitsMayTakeAFreePort(t *testing.T) {
	env, _ := testEnv(t)
	dir := env.Cfg.SystemdDir
	_ = os.MkdirAll(dir, 0o755)
	const head = "# Managed by WSPanel agent\n[Service]\n"
	files := map[string]string{
		"wspanel-web_x-horizon@.service":  head + "SocketBindDeny=any\n",
		"wspanel-web_x-app.service":       head + "SocketBindAllow=tcp:700\nSocketBindDeny=any\n",
		"wspanel-web_x-scheduler.service": head + "SocketBindDeny=1-65535\n",
		"wspanel-web_own.service":         "[Service]\nSocketBindDeny=any\n",
		"wspanel-db-1.service":            head + "SocketBindDeny=any\n",
		"wspanel-game-1.service":          head + "SocketBindDeny=any\n",
	}
	for f, s := range files {
		if err := os.WriteFile(filepath.Join(dir, f), []byte(s), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	if n := renderFixedPorts(env); n != 2 {
		t.Fatalf("changed %d, want the two units of the site", n)
	}
	for f, s := range files {
		want := s
		if f == "wspanel-web_x-horizon@.service" || f == "wspanel-web_x-app.service" {
			want = strings.Replace(s, "SocketBindDeny=any", "SocketBindDeny=1-65535", 1)
		}
		if got := read(t, filepath.Join(dir, f)); got != want {
			t.Errorf("%s:\n%s", f, got)
		}
	}
	if n := renderFixedPorts(env); n != 0 {
		t.Errorf("second pass changed %d", n)
	}
}

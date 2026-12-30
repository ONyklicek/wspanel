package ops

import (
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"
)

func TestTheOldestPHPGetsAPoolItKnows(t *testing.T) {
	env, _ := testEnv(t)
	st := siteState{Domain: "old.example.com", Mode: "classic", Framework: "php", PHPVersion: "7.4", Xhprof: &xhprofConfig{Ratio: 100}}
	for v, old := range map[string]bool{"7.4": true, "8.0": false, "8.6": false} {
		st.PHPVersion = v
		l, err := layout(env.Cfg, st)
		if err != nil {
			t.Fatal(err)
		}
		pool, err := render("fpm-pool.conf.tmpl", l)
		if err != nil {
			t.Fatal(err)
		}
		// Unknown to PHP-FPM 7.4, which would not start at all; the panel's
		// own code before the site's does not run there.
		for _, line := range []string{"\npm.status_listen =", "\nphp_admin_value[auto_prepend_file] ="} {
			if strings.Contains(string(pool), line) == old {
				t.Errorf("PHP %s and %q:\n%s", v, line, pool)
			}
		}
		if (l.StatusSocket == l.Socket) != old || !strings.Contains(string(pool), "\npm.status_path = ") {
			t.Errorf("PHP %s: status on %s", v, l.StatusSocket)
		}
		if (notBeforePHP8(l, "x") != nil) != old {
			t.Errorf("PHP %s refused: %v", v, !old)
		}
	}
	st.Xhprof, st.Debug = nil, &debugConfig{ProfilePeriod: 50}
	st.PHPVersion = "7.4"
	l, _ := layout(env.Cfg, st)
	if pool, _ := render("fpm-pool.conf.tmpl", l); strings.Contains(string(pool), "\nphp_admin_value[auto_prepend_file] =") {
		t.Error("profiling before PHP 8")
	}
}

func TestComposerThatRunsOnTheSitesPHP(t *testing.T) {
	env, _ := testEnv(t)
	for v, want := range map[string]string{"7.4": env.Cfg.OldComposer, "8.0": env.Cfg.OldComposer, "8.1": debianComposer, "8.6": debianComposer} {
		l := siteLayout{Mode: "classic", PHPVersion: v, User: "web_x", Home: "/srv/sites/x"}
		if got := composerFor(env, l); got != want {
			t.Errorf("PHP %s: %s", v, got)
		}
		if argv := quickCommands(l)["composer-install"].Argv(env, l); argv[1] != want || argv[2] != "install" {
			t.Errorf("PHP %s: %v", v, argv)
		}
		if err := writeToolLinks(env, l); err != nil {
			t.Fatal(err)
		}
		b, _ := os.ReadFile(filepath.Join(env.Cfg.ToolsDir, l.User, "composer"))
		if strings.Contains(string(b), env.Cfg.OldComposer) != (want != debianComposer) {
			t.Errorf("PHP %s over SSH: %q", v, b)
		}
	}
	// The worker mode's PHP is FrankenPHP's, whatever the site had before.
	if got := composerFor(env, siteLayout{Mode: "worker", PHPVersion: "7.4"}); got != debianComposer {
		t.Error(got)
	}
}

// The installer's table and what the agent can install are kept together.
func TestTheInstallerKnowsTheSameVersions(t *testing.T) {
	b, err := os.ReadFile("../../../provision/runtimes.sh")
	if err != nil {
		t.Fatal(err)
	}
	got := map[string][]string{}
	for _, m := range regexp.MustCompile(`(?m)^(php|node|python) ([0-9.]+) \d{4}-\d{2}-\d{2}$`).FindAllStringSubmatch(string(b), -1) {
		got[m[1]] = append(got[m[1]], m[2])
	}
	if !slices.Equal(got["php"], InstallablePHP) || !slices.Equal(got["python"], InstallablePython) || len(got["node"]) == 0 {
		t.Errorf("%v", got)
	}
	for _, v := range got["node"] {
		if !nodeMajorRe.MatchString(v) || v < "14" {
			t.Error(v)
		}
	}
}

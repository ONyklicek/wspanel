package ops

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestPHPPinKeepsNewerPHPOff(t *testing.T) {
	for ceiling, want := range map[string]string{
		"8.5": "Package: php8.6* php8.7* php8.8* php8.9* php9*\nPin: release *\nPin-Priority: -1\n",
		"8.6": "Package: php8.7* php8.8* php8.9* php9*\n",
		"9.0": "Package: php9.1* php9.2* php9.3* php9.4* php9.5* php9.6* php9.7* php9.8* php9.9*\n",
	} {
		got := string(phpPinContent(ceiling))
		if !strings.Contains(got, want) {
			t.Errorf("ceiling %s:\n%s\nwant %q", ceiling, got, want)
		}
		if !strings.Contains(got, "Package: php php-cli php-fpm") || !strings.Contains(got, "Pin: origin packages.sury.org\nPin-Priority: 100\n") {
			t.Errorf("ceiling %s: sury's metapackages not kept at Debian's:\n%s", ceiling, got)
		}
		if strings.Contains(got, "php-common") {
			t.Errorf("ceiling %s: sury's php-common must stay (its PHP packages need it)", ceiling)
		}
	}
	if c := phpCeiling("8.3", "8.10", "bogus"); c != "8.10" {
		t.Errorf("ceiling of 8.10 installed: %s (8.10 is after 8.9)", c)
	}
	if c := phpCeiling("8.3"); c != InstallablePHP[len(InstallablePHP)-1] {
		t.Errorf("ceiling with nothing newer installed: %s", c)
	}
	path := filepath.Join(t.TempDir(), "preferences.d", "wspanel-php")
	if c, err := WritePHPPin(path, "8.4"); err != nil || c != InstallablePHP[len(InstallablePHP)-1] {
		t.Fatalf("WritePHPPin: %s, %v", c, err)
	}
	if b, _ := os.ReadFile(path); !strings.Contains(string(b), "no PHP newer than "+InstallablePHP[len(InstallablePHP)-1]) {
		t.Fatalf("pin file: %s", b)
	}
}

// sury publishes 8.7 (and an unrelated package): offered as new.
func suryWithNewer(dr *executor.DryRun) {
	prev := dr.Responder
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "apt-cache" && len(c.Args) == 2 && c.Args[0] == "pkgnames" && c.Args[1] == "php" {
			return executor.Result{Stdout: "php8.4-fpm\nphp8.5-fpm\nphp8.7-fpm\nphp8.7-cli\nphp-fpm\nphp8.7-fpm-dbgsym\nphp7.4-fpm\n"}, nil
		}
		return prev(c)
	}
}

func TestPHPStatusOffersANewerVersionSuryPublishes(t *testing.T) {
	env, dr := phpEnv(t)
	suryWithNewer(dr)
	out, err := call(t, env, phpStatus, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(out)
	var st struct {
		Install []string `json:"installable"`
		New     []string `json:"new"`
	}
	_ = json.Unmarshal(b, &st)
	if strings.Join(st.Install, ",") != "7.4,8.0,8.1,8.2,8.5,8.6,8.7" || strings.Join(st.New, ",") != "8.7" {
		t.Fatalf("installable %v, new %v", st.Install, st.New)
	}
}

func TestPHPInstallOfANewerVersionRaisesThePin(t *testing.T) {
	env, dr := phpEnv(t)
	suryWithNewer(dr)
	env.ConfigPath = filepath.Join(t.TempDir(), "agent.json")
	_ = os.WriteFile(env.ConfigPath, []byte(`{"php_versions":["8.3","8.4"]}`), 0o600)
	etc := filepath.Dir(filepath.Dir(strings.ReplaceAll(env.Cfg.FPMPoolDir, "{version}", "8.4")))
	for path, body := range map[string]string{"fpm/conf.d/90-wspanel.ini": "x\n", "cli/conf.d/90-wspanel.ini": "x\n", "fpm/pool.d/00-wspanel-idle.conf": "[idle-8.4]\n"} {
		_ = os.MkdirAll(filepath.Dir(filepath.Join(etc, path)), 0o755)
		_ = os.WriteFile(filepath.Join(etc, path), []byte(body), 0o644)
	}
	if _, err := call(t, env, phpInstall, map[string]string{"version": "8.8"}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("a version sury does not publish was accepted")
	}
	// apt fails: the pin goes back, nothing newer follows by itself.
	failing := dr.Responder
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "apt-get" && len(c.Args) > 0 && c.Args[0] == "install" {
			return executor.Result{}, os.ErrPermission
		}
		return failing(c)
	}
	if _, err := call(t, env, phpInstall, map[string]string{"version": "8.7"}); err == nil {
		t.Fatal("apt failed, the install did not")
	}
	if b, _ := os.ReadFile(env.Cfg.PHPPin); !strings.Contains(string(b), "Package: php8.7* ") {
		t.Fatalf("after a failed install the pin lets 8.7 through:\n%s", b)
	}
	dr.Responder = failing
	if _, err := call(t, env, phpInstall, map[string]string{"version": "8.7"}); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(env.Cfg.PHPPin)
	if !strings.Contains(string(b), "no PHP newer than 8.7") || strings.Contains(string(b), "php8.7*") || !strings.Contains(string(b), "php8.8*") {
		t.Fatalf("pin after installing 8.7:\n%s", b)
	}
	if !strings.Contains(strings.Join(env.Cfg.PHPVersions, ","), "8.7") {
		t.Fatalf("versions: %v", env.Cfg.PHPVersions)
	}
}

func TestPHPRemove(t *testing.T) {
	env, dr := phpEnv(t)
	env.ConfigPath = filepath.Join(t.TempDir(), "agent.json")
	_ = os.WriteFile(env.ConfigPath, []byte(`{"php_versions":["8.3","8.4"]}`), 0o600)
	env.Cfg.DefaultPHPVer = "8.4"
	if _, err := call(t, env, phpRemove, map[string]string{"version": "8.4"}); code(err) != protocol.CodeConflict {
		t.Fatal("the panel's own PHP removed")
	}
	if _, err := call(t, env, phpRemove, map[string]string{"version": "7.4"}); err == nil {
		t.Fatal("a version not on the server")
	}
	// A site on 8.3: refused, named.
	st := siteState{Domain: "shop.example.com", Mode: "classic", PHPVersion: "8.3"}
	if err := saveSiteState(env, st); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, phpRemove, map[string]string{"version": "8.3"}); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "shop.example.com") {
		t.Fatalf("a version a site runs on: %v", err)
	}
	st.PHPVersion = "8.4"
	_ = saveSiteState(env, st)
	// apt would take sury's php-cli (and composer) along: refused.
	pkgs := func(extra string) func(executor.Call) (executor.Result, error) {
		return func(c executor.Call) (executor.Result, error) {
			switch {
			case c.Name == "dpkg-query":
				return executor.Result{Stdout: "php8.3-fpm\tinstalled\nphp8.3-cli\tinstalled\nphp8.3-intl\tinstalled\nphp8.3-gd\tnot-installed\n"}, nil
			case c.Name == "apt-get" && len(c.Args) > 1 && c.Args[1] == "--simulate":
				return executor.Result{Stdout: "Remv php8.3-fpm [8.3.1]\nRemv php8.3-cli [8.3.1]\nRemv php8.3-intl [8.3.1]\n" + extra}, nil
			}
			return executor.Result{}, nil
		}
	}
	dr.Responder = pkgs("Remv php-cli [2:8.3]\nRemv composer [2.8]\n")
	if _, err := call(t, env, phpRemove, map[string]string{"version": "8.3"}); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "composer") {
		t.Fatalf("apt would take composer along: %v", err)
	}
	dr.Responder = pkgs("")
	etc := filepath.Dir(filepath.Dir(strings.ReplaceAll(env.Cfg.FPMPoolDir, "{version}", "8.3")))
	_ = os.MkdirAll(filepath.Join(etc, "fpm/conf.d"), 0o755)
	_ = os.WriteFile(filepath.Join(etc, "fpm/conf.d/90-wspanel.ini"), []byte("x"), 0o644)
	if _, err := call(t, env, phpRemove, map[string]string{"version": "8.3"}); err != nil {
		t.Fatal(err)
	}
	var purge string
	for _, c := range dr.Calls() {
		if c.Name == "apt-get" && len(c.Args) > 0 && c.Args[0] == "purge" {
			purge = c.String()
		}
	}
	if !strings.Contains(purge, "php8.3-fpm") || !strings.Contains(purge, "php8.3-intl") || strings.Contains(purge, "php8.3-gd") {
		t.Fatalf("purge: %q", purge)
	}
	if strings.Join(env.Cfg.PHPVersions, ",") != "8.4" {
		t.Fatalf("versions: %v", env.Cfg.PHPVersions)
	}
	if _, err := os.Stat(etc); !os.IsNotExist(err) {
		t.Fatal("/etc/php/8.3 stays")
	}
	if b, _ := os.ReadFile(env.ConfigPath); !strings.Contains(string(b), `"8.4"`) || strings.Contains(string(b), `"8.3"`) {
		t.Fatalf("agent.json: %s", b)
	}
}

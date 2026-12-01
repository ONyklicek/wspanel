package ops

import (
	"errors"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestComposerExtensions(t *testing.T) {
	composerJSON := []byte(`{"require":{"php":"^8.3","ext-intl":"*","ext-PDO_MySQL":"*","laravel/framework":"^13"}}`)
	composerLock := []byte(`{"packages":[{"name":"a/b","require":{"ext-mbstring":"*","ext-intl":"*"}},{"name":"c/d"}],"platform":{"ext-zend-opcache":"*"}}`)
	got := strings.Join(composerExtensions(composerJSON, composerLock), ",")
	if got != "intl,mbstring,pdo_mysql,zend-opcache" {
		t.Fatalf("got %s", got)
	}
	// An empty platform is a JSON array, a broken lock is ignored.
	if got := strings.Join(composerExtensions(composerJSON, []byte(`{"packages":[],"platform":[]}`)), ","); got != "intl,pdo_mysql" {
		t.Fatalf("got %s", got)
	}
	if got := composerExtensions([]byte("not json"), nil); len(got) != 0 {
		t.Fatalf("got %v", got)
	}
}

func TestPlanExtensions(t *testing.T) {
	loaded := map[string]bool{"core": true, "intl": true, "zend-opcache": true}
	available := []string{"intl", "mysql", "gd", "xdebug", "sqlsrv", "pdo-sqlsrv", "xml"}
	p := planExtensions([]string{"intl", "pdo_mysql", "mysqli", "gd", "dom", "xdebug", "pdo_sqlsrv", "zend-opcache", "frobnicate"}, loaded, available)
	if strings.Join(p.Installable, ",") != "mysql,gd,xml" {
		t.Fatalf("installable: %v (one package per module family)", p.Installable)
	}
	if strings.Join(p.Manual, ",") != "xdebug,pdo-sqlsrv" {
		t.Fatalf("manual: %v", p.Manual)
	}
	if strings.Join(p.Unavailable, ",") != "frobnicate" {
		t.Fatalf("unavailable: %v", p.Unavailable)
	}
}

func TestPHPExtensionsBatch(t *testing.T) {
	env, dr := phpEnv(t)
	for _, bad := range []map[string]any{
		{"versions": []string{}, "install": []string{"imagick"}},
		{"versions": []string{"7.4"}, "install": []string{"imagick"}},
		{"versions": []string{"8.4"}, "install": []string{"fpm"}},
		{"versions": []string{"8.4"}, "install": []string{"imagick"}, "remove": []string{"imagick"}},
		{"versions": []string{"8.4"}},
	} {
		if _, err := call(t, env, phpExtensions, bad); err == nil {
			t.Errorf("%v accepted", bad)
		}
	}
	out, err := call(t, env, phpExtensions, map[string]any{"versions": []string{"8.4"}, "install": []string{"imagick", "intl", "mongodb"}})
	if err != nil {
		t.Fatal(err)
	}
	res := out.(map[string]any)
	if strings.Join(res["skipped"].(map[string][]string)["8.4"], ",") != "mongodb" {
		t.Fatalf("skipped: %v", res["skipped"])
	}
	if !ranLike(dr, "--no-install-recommends install php8.4-imagick") || !ran(dr, "systemctl reload php8.4-fpm.service") {
		t.Fatal("not installed in one apt run / reloaded")
	}

	// The MSSQL drivers: only with Microsoft's licence accepted, driver first.
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch c.Name {
		case "dpkg-query":
			return executor.Result{Stdout: "php8.4-fpm\tinstalled\n"}, nil
		case "apt-cache":
			return executor.Result{Stdout: "php8.4-sqlsrv\nphp8.4-pdo-sqlsrv\n"}, nil
		}
		return executor.Result{}, nil
	}
	mssql := map[string]any{"versions": []string{"8.4"}, "install": []string{"sqlsrv", "pdo-sqlsrv"}}
	if _, err := call(t, env, phpExtensions, mssql); code(err) != protocol.CodeConflict {
		t.Fatalf("installed without the EULA: %v", err)
	}
	mssql["accept_eula"] = true
	if _, err := call(t, env, phpExtensions, mssql); err != nil {
		t.Fatal(err)
	}
	if !ran(dr, "mssql-odbc install") || !ranLike(dr, "install php8.4-sqlsrv php8.4-pdo-sqlsrv") {
		t.Fatal("the ODBC driver or the PHP drivers not installed")
	}
}

func TestMSSQLTestValidatesAndHidesThePassword(t *testing.T) {
	env, dr := testEnv(t)
	for _, bad := range []map[string]any{
		{"host": "db;rm -rf /", "user": "sa", "password": "x", "encrypt": "yes"},
		{"host": "db.example.com", "user": "sa", "password": "", "encrypt": "yes"},
		{"host": "db.example.com", "user": "sa", "password": "x", "encrypt": "maybe"},
		{"host": "db.example.com", "port": 70000, "user": "sa", "password": "x", "encrypt": "yes"},
	} {
		if _, err := call(t, env, mssqlTest, bad); err == nil {
			t.Errorf("%v accepted", bad)
		}
	}
	if _, err := call(t, env, mssqlTest, map[string]any{"host": "db.example.com", "user": `CORP\app`, "password": "s3cret!", "encrypt": "strict", "trust_certificate": true}); err != nil {
		t.Fatal(err)
	}
	if !ran(dr, `mssql-odbc test db.example.com 1433 CORP\app master strict trust`) {
		t.Fatal("not run")
	}
	for _, c := range dr.Calls() {
		if strings.Contains(c.String(), "s3cret") {
			t.Fatal("the password is on the command line")
		}
	}
}

func ranLike(dr *executor.DryRun, part string) bool {
	for _, c := range dr.Calls() {
		if strings.Contains(c.String(), part) {
			return true
		}
	}
	return false
}

func TestASiteTakesItsOwnExtensionsToANewVersion(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DryRun = false
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		arg := strings.Join(c.Args, " ")
		switch {
		case c.Name == "dpkg-query" && strings.HasPrefix(arg, "-L"):
			return executor.Result{}, nil
		case c.Name == "dpkg-query":
			return executor.Result{Stdout: "php8.4-fpm\tinstalled\nphp8.4-intl\tinstalled\n"}, nil
		case c.Name == "apt-cache":
			return executor.Result{Stdout: "php8.4-imagick\nphp8.4-xdebug\nphp8.4-intl\n"}, nil
		case c.Name == "setpriv": // no composer.json
			return executor.Result{}, errors.New("no such file")
		}
		return executor.Result{}, nil
	}
	l := siteLayout{Domain: "a.example.com", User: "a_example_com", Home: t.TempDir(), PHPVersion: "8.3"}
	st := siteState{PHPExtensions: []string{"imagick"}}
	if err := versionExtensions(t.Context(), env, l, &st, "8.4", true); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "--no-install-recommends install php8.4-imagick") || ranLike(dr, "php8.4-xdebug") {
		t.Fatalf("calls: %v", dr.Calls())
	}
	if !ranLike(dr, "phpdismod -v 8.4 -s ALL") && len(st.PHPExtensions) != 1 {
		t.Fatal("not kept off for the other sites / not the site's")
	}
	if strings.Join(st.PHPExtensions, ",") != "imagick" {
		t.Fatalf("state: %v", st.PHPExtensions)
	}
}

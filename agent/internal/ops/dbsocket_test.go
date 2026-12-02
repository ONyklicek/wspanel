package ops

import (
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// sitesOnTCP: a dry run whose site files hold files[path suffix] and whose
// accounts in admits log in over the socket.
func sitesOnTCP(dr *executor.DryRun, files map[string]string, admits ...string) {
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "setpriv" && strings.Contains(c.String(), "/usr/bin/cat") {
			for suffix, content := range files {
				if strings.HasSuffix(c.Args[len(c.Args)-1], suffix) {
					return executor.Result{Stdout: content}, nil
				}
			}
			return executor.Result{Stderr: "No such file"}, errNoFile
		}
		if c.Name == "mariadb" && strings.Contains(c.Stdin, "mysql.user") {
			for _, u := range admits {
				if strings.Contains(c.Stdin, "User = '"+u+"'") {
					return executor.Result{Stdout: "1\n"}, nil
				}
			}
			return executor.Result{Stdout: "0\n"}, nil
		}
		return frankenVersion(c)
	}
}

// writeSince: the last file a site was written since call n.
func writeSince(dr *executor.DryRun, n int) string {
	out := ""
	for _, c := range dr.Calls()[n:] {
		if c.Name == "setpriv" && strings.Contains(c.String(), "/usr/bin/tee") {
			out = c.Stdin
		}
	}
	return out
}

type noFile struct{}

func (noFile) Error() string { return "exit status 1" }

var errNoFile = noFile{}

func TestExistingPHPSitesMoveToTheSocket(t *testing.T) {
	env, dr := dbEnv(t)
	for _, s := range []struct{ domain, fw string }{{"shop.example.com", "laravel"}, {"sf.example.com", "symfony"}, {"wp.example.com", "php"}} {
		if _, err := call(t, env, siteCreate, map[string]string{"domain": s.domain, "framework": s.fw, "php_version": "8.4"}); err != nil {
			t.Fatal(err)
		}
	}
	load := func(d string) siteLayout {
		_, l, err := loadSite(env, d)
		if err != nil {
			t.Fatal(err)
		}
		return l
	}

	n := len(dr.Calls())
	sitesOnTCP(dr, map[string]string{"shop.example.com/shared/.env": "APP_NAME=Shop\nDB_CONNECTION=mariadb\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=shop\nDB_USERNAME=shop\nDB_PASSWORD=pw\n"}, "shop")
	moved, err := moveSiteDBToSocket(t.Context(), env, load("shop.example.com"))
	if err != nil || len(moved) != 1 {
		t.Fatalf("Laravel: %v %v", moved, err)
	}
	if e := writeSince(dr, n); !strings.Contains(e, `DB_HOST="localhost"`) || !strings.Contains(e, `DB_SOCKET="/run/mysqld/mysqld.sock"`) || !strings.Contains(e, "DB_PASSWORD=pw") {
		t.Errorf("Laravel's env:\n%s", e)
	}

	// An account made by hand for TCP alone stays on TCP.
	n = len(dr.Calls())
	sitesOnTCP(dr, map[string]string{"shop.example.com/shared/.env": "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_USERNAME=handmade\n"})
	if moved, err := moveSiteDBToSocket(t.Context(), env, load("shop.example.com")); err != nil || len(moved) != 0 || writeSince(dr, n) != "" {
		t.Errorf("an account without its localhost twin was moved: %v %v", moved, err)
	}
	// Another server, or one already on a socket, is left alone.
	for _, e := range []string{"DB_CONNECTION=mariadb\nDB_HOST=10.0.0.5\nDB_USERNAME=shop\n", "DB_CONNECTION=mariadb\nDB_HOST=127.0.0.1\nDB_PORT=3307\nDB_USERNAME=shop\n",
		"DB_CONNECTION=mariadb\nDB_HOST=localhost\nDB_SOCKET=/run/x.sock\nDB_USERNAME=shop\n", "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_USERNAME=shop\n"} {
		n = len(dr.Calls())
		sitesOnTCP(dr, map[string]string{"shop.example.com/shared/.env": e}, "shop")
		if moved, _ := moveSiteDBToSocket(t.Context(), env, load("shop.example.com")); len(moved) != 0 {
			t.Errorf("moved:\n%s", e)
		}
	}

	n = len(dr.Calls())
	sitesOnTCP(dr, map[string]string{"sf.example.com/shared/.env.local": `DATABASE_URL="mysql://sf:p%40ss@127.0.0.1:3306/sf?serverVersion=11.8.3-MariaDB&charset=utf8mb4"` + "\n"}, "sf")
	if moved, err := moveSiteDBToSocket(t.Context(), env, load("sf.example.com")); err != nil || len(moved) != 1 {
		t.Fatalf("Symfony: %v %v", moved, err)
	}
	if e := writeSince(dr, n); !strings.Contains(e, `DATABASE_URL="mysql://sf:p%40ss@localhost/sf?serverVersion=11.8.3-MariaDB&charset=utf8mb4&unix_socket=/run/mysqld/mysqld.sock"`) {
		t.Errorf("Symfony's env:\n%s", e)
	}

	n = len(dr.Calls())
	sitesOnTCP(dr, map[string]string{"wp.example.com/current/wp-config.php": "<?php\ndefine('DB_NAME', 'wp');\ndefine('DB_USER', 'wp');\ndefine( 'DB_HOST', '127.0.0.1' );\n"}, "wp")
	if moved, err := moveSiteDBToSocket(t.Context(), env, load("wp.example.com")); err != nil || strings.Join(moved, " ") != "wp-config.php" {
		t.Fatalf("WordPress: %v %v", moved, err)
	}
	if e := writeSince(dr, n); !strings.Contains(e, "define('DB_HOST', 'localhost:/run/mysqld/mysqld.sock')") || !strings.Contains(e, "define('DB_USER', 'wp')") {
		t.Errorf("wp-config:\n%s", e)
	}
}

func TestDatabaseURLOverSocket(t *testing.T) {
	for raw, want := range map[string]string{
		"mysql://a:b@127.0.0.1/a":                 "mysql://a:b@localhost/a?unix_socket=/s",
		"mysql://a:b@127.0.0.1:3306/a?charset=x":  "mysql://a:b@localhost/a?charset=x&unix_socket=/s",
		"mysql://a:b@127.0.0.1:3307/a":            "",
		"mysql://a:b@db.example.com/a":            "",
		"postgresql://a:b@127.0.0.1:5432/a":       "",
		"mysql://a:b@localhost/a?unix_socket=/s2": "",
	} {
		got, _, ok := databaseURLOverSocket(raw, "/s")
		if got != want || ok != (want != "") {
			t.Errorf("%s: %q %v", raw, got, ok)
		}
	}
}

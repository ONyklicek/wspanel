package ops

import (
	"errors"
	"fmt"
	"strconv"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

const home = "/srv/sites/shop.example.com"

const phpLog = `[01-Dec-2026 08:00:00 UTC] PHP Warning:  Undefined variable $total in /srv/sites/shop.example.com/releases/20261201080000/app/Cart.php on line 12
[01-Dec-2026 08:00:01 UTC] PHP Deprecated:  strlen(): Passing null in /srv/sites/shop.example.com/releases/20261201080000/app/Cart.php on line 20
[01-Dec-2026 08:00:02 UTC] PHP Fatal error:  Uncaught RuntimeException: Order 1234 not found in /srv/sites/shop.example.com/releases/20261201080000/app/Orders.php:44
Stack trace:
#0 /srv/sites/shop.example.com/releases/20261201080000/public/index.php(8): App\Orders->find()
#1 {main}
  thrown in /srv/sites/shop.example.com/releases/20261201080000/app/Orders.php on line 44
[01-Dec-2026 08:05:02 UTC] PHP Fatal error:  Uncaught RuntimeException: Order 98 not found in /srv/sites/shop.example.com/releases/20261201080000/app/Orders.php:44
Stack trace:
#0 /srv/sites/shop.example.com/releases/20261201080000/public/index.php(8): App\Orders->find()
#1 {main}
  thrown in /srv/sites/shop.example.com/releases/20261201080000/app/Orders.php on line 44
`

const laravelLog = `[2026-12-01 08:10:00] production.ERROR: SQLSTATE[42S02]: Base table or view not found {"userId":5,"exception":"[object] (Illuminate\\Database\\QueryException(code: 42S02): SQLSTATE[42S02]: Base table or view not found: 1146 Table 'shop.carts' doesn't exist at /srv/sites/shop.example.com/releases/20261201080000/vendor/laravel/framework/src/Illuminate/Database/Connection.php:825)
[stacktrace]
#0 /srv/sites/shop.example.com/releases/20261201080000/vendor/laravel/framework/src/Illuminate/Database/Connection.php(779): Illuminate\\Database\\Connection->runQueryCallback()
#1 /srv/sites/shop.example.com/releases/20261201080000/app/Http/Controllers/CartController.php(31): Illuminate\\Database\\Query\\Builder->get()
#2 {main}
"} 
[2026-12-01 08:11:00] production.INFO: Order placed {"id":5} 
[2026-12-01 08:12:00] production.ERROR: Something else {"exception":"[object] (RuntimeException(code: 0): boom at /srv/sites/shop.example.com/releases/20261201080000/app/X.php:3)
[stacktrace]
#0 /srv/sites/shop.example.com/releases/20261201080000/public/index.php(5): x()
`

func TestPHPErrorLogIsGroupedByPlaceNotByMessageValues(t *testing.T) {
	evs, used := parseAppErrors([]byte(phpLog), "php", home, "php")
	if used != len(phpLog) {
		t.Fatalf("used %d of %d", used, len(phpLog))
	}
	if len(evs) != 3 {
		t.Fatalf("deprecations left out: %+v", evs)
	}
	if evs[0].Level != "warning" || evs[0].Location != "~/current/app/Cart.php:12" || evs[0].Release != "20261201080000" {
		t.Fatalf("warning: %+v", evs[0])
	}
	ex := evs[1]
	if ex.Type != "RuntimeException" || ex.Message != "Order 1234 not found" || ex.Location != "~/current/app/Orders.php:44" || len(ex.Trace) != 2 || ex.Trace[0] != "~/current/public/index.php(8): App\\Orders->find()" {
		t.Fatalf("uncaught: %+v", ex)
	}
	issues := groupAppErrors(evs)
	if len(issues) != 2 || issues[1].Count != 2 || issues[1].Message != "Order 98 not found" {
		t.Fatalf("one issue for both orders, newest message: %+v", issues)
	}
}

func TestMonologErrorsOfLaravel(t *testing.T) {
	evs, used := parseAppErrors([]byte(laravelLog), "monolog", home, "laravel")
	if len(evs) != 1 {
		t.Fatalf("INFO skipped, the unfinished last entry waits: %+v", evs)
	}
	if !strings.HasPrefix(laravelLog[used:], "[2026-12-01 08:12:00]") {
		t.Fatalf("the unfinished entry is read again next time: %q", laravelLog[used:])
	}
	e := evs[0]
	if e.Type != `Illuminate\Database\QueryException` || !strings.HasPrefix(e.Message, "SQLSTATE[42S02]") || len(e.Trace) != 3 {
		t.Fatalf("%+v", e)
	}
	if got := appFrameOf(e); got != "~/current/app/Http/Controllers/CartController.php(31)" {
		t.Fatalf("the app's own frame, not vendor: %q", got)
	}
}

func TestMonologExceptionAtAPathWithSpaces(t *testing.T) {
	log := "[2026-12-01 09:39:02] production.ERROR: Payment failed {\"exception\":\"[object] (LogicException(code: 0): Card declined at checkout at /srv/sites/shop.example.com/releases/R/vendor/psy/psysh/src/ExecutionClosure.php(41) : eval()'d code:1)\n[stacktrace]\n#0 {main}\n\"} \n"
	evs, _ := parseAppErrors([]byte(log), "monolog", home, "laravel")
	if len(evs) != 1 || evs[0].Type != "LogicException" || evs[0].Message != "Card declined at checkout" || !strings.HasSuffix(evs[0].Location, "eval()'d code:1") {
		t.Fatalf("%+v", evs)
	}
}

func TestFingerprintsKeepDifferentWarningsApart(t *testing.T) {
	a := appErrorEvent{Type: "Warning", Message: "Undefined variable $total", Location: "~/app/A.php:1"}
	b := appErrorEvent{Type: "Warning", Message: "Undefined variable $sum", Location: "~/app/A.php:1"}
	c := appErrorEvent{Type: "Warning", Message: "Undefined array key 5", Location: "~/app/A.php:1"}
	d := appErrorEvent{Type: "Warning", Message: "Undefined array key 7", Location: "~/app/A.php:1"}
	if fingerprintOf(a) == fingerprintOf(b) || fingerprintOf(c) != fingerprintOf(d) {
		t.Fatal("fingerprints")
	}
}

func TestSiteErrorsReadsOnlyWhatWasAdded(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "shop.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "shop.example.com")
	files := map[string]string{l.Home + "/logs/php-error.log": phpLog, l.Home + "/shared/storage/logs/laravel.log": ""}
	inode := 42
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name != "setpriv" {
			return executor.Result{}, nil
		}
		args := strings.Join(c.Args, " ")
		switch {
		case strings.Contains(args, "/usr/bin/find"):
			return executor.Result{Stdout: "laravel.log\n"}, nil
		case strings.Contains(args, "/usr/bin/stat"):
			path := c.Args[len(c.Args)-1]
			body, ok := files[path]
			if !ok {
				return executor.Result{}, errors.New("no such file")
			}
			return executor.Result{Stdout: fmt.Sprintf("%d %d regular file\n", inode, len(body))}, nil
		case strings.Contains(args, "/usr/bin/dd"):
			var path string
			skip, count := 0, 0
			for _, a := range c.Args {
				if p, ok := strings.CutPrefix(a, "if="); ok {
					path = p
				}
				if s, ok := strings.CutPrefix(a, "skip="); ok {
					skip, _ = strconv.Atoi(s)
				}
				if s, ok := strings.CutPrefix(a, "count="); ok {
					count, _ = strconv.Atoi(s)
				}
			}
			return executor.Result{Stdout: files[path][skip:min(len(files[path]), skip+count)]}, nil
		}
		return executor.Result{}, nil
	}
	out, err := call(t, env, siteErrors, map[string]string{"domain": "shop.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	if is := out.(map[string]any)["issues"].([]appErrorIssue); len(is) != 2 {
		t.Fatalf("first read: %+v", is)
	}
	out, _ = call(t, env, siteErrors, map[string]string{"domain": "shop.example.com"})
	if is := out.(map[string]any)["issues"].([]appErrorIssue); len(is) != 0 {
		t.Fatalf("nothing new: %+v", is)
	}
	files[l.Home+"/shared/storage/logs/laravel.log"] = laravelLog
	out, _ = call(t, env, siteErrors, map[string]string{"domain": "shop.example.com"})
	if is := out.(map[string]any)["issues"].([]appErrorIssue); len(is) != 1 || is[0].Source != "laravel" {
		t.Fatalf("the new Laravel error: %+v", is)
	}
	// The mirror's copy after a takeover: other files, the same logs.
	inode = 43
	out, _ = call(t, env, siteErrors, map[string]string{"domain": "shop.example.com"})
	if is := out.(map[string]any)["issues"].([]appErrorIssue); len(is) != 0 {
		t.Fatalf("a copied log was read again: %+v", is)
	}
	// A rotated log is another one, even when it is longer than what was read.
	inode = 44
	files[l.Home+"/logs/php-error.log"] = "[02-Dec-2026 10:00:00 UTC] PHP Warning:  Undefined variable $x in /srv/x.php on line 3\n" + phpLog
	out, _ = call(t, env, siteErrors, map[string]string{"domain": "shop.example.com"})
	if is := out.(map[string]any)["issues"].([]appErrorIssue); len(is) != 3 {
		t.Fatalf("a rotated log is read whole: %+v", is)
	}
}

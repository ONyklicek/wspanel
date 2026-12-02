package ops

import (
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
)

func TestASiteTurnsExtensionsOnForItselfOnly(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "e.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "e.example.com")
	if _, err := call(t, env, sitePHPExtensions, map[string]any{"domain": "e.example.com", "extensions": []string{"x; rm"}}); err == nil {
		t.Fatal("a bad name accepted")
	}
	out, err := call(t, env, sitePHPExtensions, map[string]any{"domain": "e.example.com", "extensions": []string{"imagick", "gmp", "intl"}})
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(out.(map[string]any)["extensions"].([]string), ","); got != "gmp,imagick" {
		t.Fatalf("the base set is everybody's already: %s", got)
	}
	pool := read2(t, l.PoolFile)
	if !strings.Contains(pool, "php_admin_value[extension] = gmp\nphp_admin_value[extension] = imagick") {
		t.Fatalf("the pool loads them, in order:\n%s", pool)
	}
	wrapper, err := os.ReadFile(filepath.Join(env.Cfg.ToolsDir, l.User, "php"))
	if err != nil || !strings.Contains(string(wrapper), "/usr/bin/php8.4 -d extension=gmp -d extension=imagick \"$@\"") {
		t.Fatalf("the command line too: %s %v", wrapper, err)
	}
	st, l2, _ := loadSite(env, "e.example.com")
	if got := workerPHP(env, l2); got != "/usr/bin/php8.4 -d extension=gmp -d extension=imagick" {
		t.Fatalf("workers: %q", got)
	}
	if strings.Join(st.PHPExtensions, ",") != "gmp,imagick" || !ranLike(dr, "phpdismod -v 8.4 -s ALL") {
		t.Fatal("state / new packages kept off for the other sites")
	}

	if _, err := call(t, env, sitePHPExtensions, map[string]any{"domain": "e.example.com", "extensions": []string{}}); err != nil {
		t.Fatal(err)
	}
	if pool = read2(t, l.PoolFile); strings.Contains(pool, "php_admin_value[extension]") {
		t.Fatal("still loaded")
	}
	if fi, _ := os.Lstat(filepath.Join(env.Cfg.ToolsDir, l.User, "php")); fi.Mode()&os.ModeSymlink == 0 {
		t.Fatal("without own extensions the CLI is the plain PHP again")
	}
}

func TestProfilingTurnsExcimerOnForTheSiteAndOffAgain(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "p.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "p.example.com")
	// The server holds Mutate for a mutating operation all through it: the
	// operation must not take it again (it hung on a live server).
	mu := &sync.Mutex{}
	env.Mutate = mu
	mu.Lock()
	var out any
	var err error
	done := make(chan struct{})
	go func() {
		out, err = call(t, env, siteObserve, map[string]any{"domain": "p.example.com", "profile_period": 20})
		close(done)
	}()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("site.observe waits for the lock its own operation holds")
	}
	mu.Unlock()
	env.Mutate = nil
	if err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "php8.4-excimer") {
		t.Errorf("Excimer was not installed: %v", callLines(dr))
	}
	if got := out.(map[string]any)["extensions"].([]string); strings.Join(got, ",") != "excimer" || out.(map[string]any)["profile_period"] != 20 {
		t.Fatalf("%v", out)
	}
	if pool := read2(t, l.PoolFile); !strings.Contains(pool, "php_admin_value[extension] = excimer") {
		t.Fatalf("the site's pool does not load it:\n%s", pool)
	}
	// Tracing beside it: opentelemetry too; profiling off: Excimer goes, opentelemetry stays.
	if _, err := call(t, env, siteObserve, map[string]any{"domain": "p.example.com", "trace_ratio": 10, "trace_slow": 0}); err != nil {
		t.Fatal(err)
	}
	out, err = call(t, env, siteObserve, map[string]any{"domain": "p.example.com", "profile_period": 0})
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(out.(map[string]any)["extensions"].([]string), ","); got != "opentelemetry" {
		t.Fatalf("after profiling off: %s", got)
	}
	if pool := read2(t, l.PoolFile); strings.Contains(pool, "= excimer") {
		t.Fatal("Excimer still loaded")
	}

	// One the site chose itself stays when the observation stops.
	if _, err := call(t, env, sitePHPExtensions, map[string]any{"domain": "p.example.com", "extensions": []string{"excimer", "opentelemetry"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, siteObserve, map[string]any{"domain": "p.example.com", "trace_ratio": 0, "trace_slow": 0}); err != nil {
		t.Fatal(err)
	}
	st, _, _ := loadSite(env, "p.example.com")
	if strings.Join(st.PHPExtensions, ",") != "excimer" {
		t.Fatalf("what the site keeps: %v (observe %v)", st.PHPExtensions, st.ObserveExt)
	}
}

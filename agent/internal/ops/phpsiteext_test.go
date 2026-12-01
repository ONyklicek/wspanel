package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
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

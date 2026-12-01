package ops

import (
	"net"
	"net/http"
	"net/http/fcgi"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/protocol"
)

func TestFastCGIClientTalksToAFastCGIServer(t *testing.T) {
	dir, err := os.MkdirTemp("/tmp", "fcgi") // a unix socket path is short (104 bytes on macOS)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(dir) })
	sock := filepath.Join(dir, "s.sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	go fcgi.Serve(ln, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		env := fcgi.ProcessEnv(r)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"query":"` + r.URL.RawQuery + `","script":"` + env["SCRIPT_FILENAME"] + `","long":` + strings.Repeat("1", 300) + `}`))
	}))
	body, err := fcgiGet(t.Context(), sock, map[string]string{"SCRIPT_FILENAME": "/wsp-fpm-status", "REQUEST_METHOD": "GET", "QUERY_STRING": "json&full",
		"REQUEST_URI": "/wsp-fpm-status?json&full", "SERVER_PROTOCOL": "HTTP/1.1", "LONG_PARAM": strings.Repeat("x", 500)})
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(string(body), `{"query":"json&full","script":"/wsp-fpm-status"`) {
		t.Fatalf("body: %s", body)
	}
}

const slowSample = `
[01-Dec-2026 08:00:01]  [pool shop_example_com] pid 4242
script_filename = /srv/sites/shop.example.com/current/public/index.php
[0x00007f] curl_exec() /srv/sites/shop.example.com/current/vendor/guzzle/Handler.php:40
[0x00007e] fetchRates() /srv/sites/shop.example.com/current/app/Services/Rates.php:17
[0x00007d] handle() /srv/sites/shop.example.com/current/vendor/laravel/Kernel.php:9

[01-Dec-2026 08:05:09]  [pool shop_example_com] pid 4243
script_filename = /srv/sites/shop.example.com/releases/20261201T080000Z/public/index.php
[0x00007f] sleep() /srv/sites/shop.example.com/releases/20261201T080000Z/app/Http/Report.php:88

[01-Dec-2026 08:07:00]  [pool shop_example_com] pid 4244
script_filename = /srv/sites/shop.example.com/current/public/index.php
[0x00007f] curl_exec() /srv/sites/shop.example.com/current/vendor/guzzle/Handler.php:40
[0x00007e] fetchRates() /srv/sites/shop.example.com/current/app/Services/Rates.php:17
`

func TestSlowLogIsGroupedByTheAppsOwnCode(t *testing.T) {
	path := filepath.Join(t.TempDir(), "slow.log")
	if err := os.WriteFile(path, []byte(slowSample), 0o600); err != nil {
		t.Fatal(err)
	}
	entries, groups, err := readSlowLog(path, "/srv/sites/shop.example.com")
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 3 || entries[0].Time != "01-Dec-2026 08:07:00" || entries[2].Script != "~/current/public/index.php" {
		t.Fatalf("entries (newest first, home shortened): %+v", entries)
	}
	if len(groups) != 2 || groups[0]["place"] != "fetchRates() ~/current/app/Services/Rates.php:17" || groups[0]["count"] != 2 {
		t.Fatalf("groups (vendor frames skipped): %+v", groups)
	}
	if _, _, err := readSlowLog(filepath.Join(t.TempDir(), "none.log"), "/x"); err != nil {
		t.Fatal("a missing log is empty, not an error")
	}
	link := filepath.Join(t.TempDir(), "link.log")
	_ = os.Symlink(path, link)
	if _, _, err := readSlowLog(link, "/x"); err == nil {
		t.Fatal("a symlink was followed")
	}
}

func TestDebugSwitchesSlowLogAndXdebugInThePool(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "d.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "d.example.com")
	pool := read2(t, l.PoolFile)
	if !strings.Contains(pool, "pm.status_listen = "+filepath.Join(env.Cfg.FPMStatusDir, l.User+".sock")) || strings.Contains(pool, "slowlog =") || strings.Contains(pool, "xdebug.mode") {
		t.Fatalf("a new pool: status socket only\n%s", pool)
	}
	if fi, err := os.Stat(env.Cfg.FPMStatusDir); err != nil || fi.Mode().Perm() != 0o700 {
		t.Fatal("the status dir is root only")
	}
	if tmp := read2(t, filepath.Join(env.Cfg.TmpfilesDir, "wspanel-fpm.conf")); !strings.Contains(tmp, "d "+env.Cfg.FPMStatusDir+" 0700 root root") {
		t.Fatalf("recreated after a reboot: %s", tmp)
	}

	for _, bad := range []map[string]any{{"domain": "d.example.com", "slow_after": 61}, {"domain": "d.example.com", "xdebug_minutes": 481}} {
		if _, err := call(t, env, siteDebugSet, bad); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%v accepted", bad)
		}
	}
	out, err := call(t, env, siteDebugSet, map[string]any{"domain": "d.example.com", "slow_after": 3, "xdebug_minutes": 60})
	if err != nil {
		t.Fatal(err)
	}
	trigger := out.(map[string]any)["xdebug_trigger"].(string)
	pool = read2(t, l.PoolFile)
	for _, want := range []string{"slowlog = " + filepath.Join(env.Cfg.FPMSlowLogDir, l.User+".log"), "request_slowlog_timeout = 3s"} {
		if !strings.Contains(pool, want) {
			t.Errorf("pool lacks %q\n%s", want, pool)
		}
	}
	if strings.Contains(pool, "xdebug") {
		t.Error("the version's pool never runs Xdebug")
	}
	if len(trigger) != 24 || !ran(dr, "gpasswd -a "+l.User+" wspanel-xdebug") {
		t.Fatal("trigger / ssh group")
	}

	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "d.example.com", "slow_after": 0, "xdebug_minutes": 0}); err != nil {
		t.Fatal(err)
	}
	if pool = read2(t, l.PoolFile); strings.Contains(pool, "slowlog =") || strings.Contains(pool, "xdebug.mode") || !ran(dr, "gpasswd -d "+l.User+" wspanel-xdebug") {
		t.Fatalf("all off again\n%s", pool)
	}
	if st, _, _ := loadSite(env, "d.example.com"); st.Debug != nil {
		t.Fatal("nothing left in the state")
	}
}

func TestContinuousProfilingLoadsExcimerInThePoolOnly(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "p.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "p.example.com")
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "p.example.com", "profile_period": 7}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("an odd period accepted")
	}
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "p.example.com", "profile_period": 20}); err != nil {
		t.Fatal(err)
	}
	pool := read2(t, l.PoolFile)
	for _, want := range []string{"auto_prepend_file] = " + env.Cfg.ProfilePrepend, "env[WSP_PROFILE_PERIOD] = 20",
		"env[WSP_PROFILE_SPOOL] = " + l.Home + "/tmp/wsp-profile.jsonl", "open_basedir] = " + l.Home + "/:" + env.Cfg.ProfilePrepend} {
		if !strings.Contains(pool, want) {
			t.Errorf("pool lacks %q", want)
		}
	}
	st, _, _ := loadSite(env, "p.example.com")
	st.Xhprof = &xhprofConfig{}
	_ = saveSiteState(env, st)
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "p.example.com", "profile_period": 10}); code(err) != protocol.CodeConflict {
		t.Fatal("profiling next to XHProf")
	}
}

func TestTracingSharesThePrependWithProfiling(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "tr.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "tr.example.com")
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "tr.example.com", "trace_slow": 50}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("a slow limit under 100 ms accepted")
	}
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "tr.example.com", "trace_ratio": 10, "trace_slow": 1000, "profile_period": 20}); err != nil {
		t.Fatal(err)
	}
	pool := read2(t, l.PoolFile)
	if strings.Count(pool, "auto_prepend_file") != 1 || !strings.Contains(pool, "env[WSP_TRACE_RATIO] = 10") || !strings.Contains(pool, "env[WSP_TRACE_SLOW] = 1000") ||
		!strings.Contains(pool, "env[WSP_TRACE_SPOOL] = "+l.Home+"/tmp/wsp-trace.jsonl") || !strings.Contains(pool, "env[WSP_PROFILE_PERIOD] = 20") {
		t.Fatalf("one prepend, both parts:\n%s", pool)
	}
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "tr.example.com", "trace_ratio": 0, "trace_slow": 0, "profile_period": 0}); err != nil {
		t.Fatal(err)
	}
	if pool = read2(t, l.PoolFile); strings.Contains(pool, "auto_prepend_file") {
		t.Fatal("still observed")
	}
}

func TestXdebugRunsInTheSitesOwnPHPFPM(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "x.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "x.example.com")
	out, err := call(t, env, siteDebugSet, map[string]any{"domain": "x.example.com", "xdebug_minutes": 30})
	if err != nil {
		t.Fatal(err)
	}
	trigger := out.(map[string]any)["xdebug_trigger"].(string)
	dir := filepath.Join(env.Cfg.XdebugDir, l.User)
	sock := filepath.Join(env.Cfg.FPMSocketDir, "php8.4-"+l.User+"-own.sock")
	ini := read2(t, filepath.Join(dir, "conf.d", "99-zz-wspanel.ini"))
	for _, want := range []string{"xdebug.mode = debug", "xdebug.trigger_value = " + trigger, "xdebug.client_host = unix://" + l.Home + "/tmp/xdebug.sock"} {
		if !strings.Contains(ini, want) {
			t.Errorf("instance ini lacks %q", want)
		}
	}
	if pool := read2(t, filepath.Join(dir, "pool.conf")); !strings.Contains(pool, "listen = "+sock) || !strings.Contains(pool, "user = "+l.User) ||
		!strings.Contains(pool, "pm.status_listen = "+filepath.Join(env.Cfg.FPMStatusDir, l.User+"-own.sock")) {
		t.Fatalf("the same pool on its own sockets:\n%s", pool)
	}
	unit := read2(t, filepath.Join(env.Cfg.SystemdDir, "wspanel-php-"+l.User+".service"))
	if !strings.Contains(unit, "PHP_INI_SCAN_DIR=") || !strings.Contains(unit, filepath.Join(dir, "conf.d")) || !strings.Contains(unit, "--fpm-config "+filepath.Join(dir, "php-fpm.conf")) {
		t.Fatalf("unit:\n%s", unit)
	}
	if !ran(dr, "systemctl restart wspanel-php-"+l.User+".service") {
		t.Fatal("instance not started")
	}
	if web := read2(t, l.WebFile); !strings.Contains(web, "php_fastcgi unix/"+sock) {
		t.Fatalf("the web tier sends to the instance:\n%s", web)
	}
	if main := read2(t, l.PoolFile); strings.Contains(main, "xdebug") {
		t.Fatal("the version's pool has Xdebug")
	}

	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "x.example.com", "xdebug_minutes": 0}); err != nil {
		t.Fatal(err)
	}
	if web := read2(t, l.WebFile); !strings.Contains(web, "php_fastcgi unix/"+l.Socket) {
		t.Fatalf("back on the version's PHP-FPM:\n%s", web)
	}
	if fsxExists(dir) || fsxExists(filepath.Join(env.Cfg.SystemdDir, "wspanel-php-"+l.User+".service")) || !ran(dr, "systemctl disable --now wspanel-php-"+l.User+".service") {
		t.Fatal("instance left behind")
	}
}

func fsxExists(p string) bool { _, err := os.Stat(p); return err == nil }

func TestAnIsolatedSiteRunsInItsOwnPHPFPMWithLimits(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "iso.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "iso.example.com")
	if _, err := call(t, env, siteIsolation, map[string]any{"domain": "iso.example.com", "isolated": true, "memory_mb": 10}); err == nil {
		t.Fatal("a memory limit under 64 MB accepted")
	}
	if _, err := call(t, env, siteIsolation, map[string]any{"domain": "iso.example.com", "isolated": true, "memory_mb": 512, "cpu_percent": 150}); err != nil {
		t.Fatal(err)
	}
	unitFile := filepath.Join(env.Cfg.SystemdDir, "wspanel-php-"+l.User+".service")
	unit := read2(t, unitFile)
	for _, want := range []string{"MemoryMax=512M", "CPUQuota=150%", "TasksMax="} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q", want)
		}
	}
	if ini := read2(t, filepath.Join(env.Cfg.XdebugDir, l.User, "conf.d", "99-zz-wspanel.ini")); strings.Contains(ini, "xdebug.mode") {
		t.Fatal("isolated, not debugging: no Xdebug")
	}
	sock := filepath.Join(env.Cfg.FPMSocketDir, "php8.4-"+l.User+"-own.sock")
	if !strings.Contains(read2(t, l.WebFile), "php_fastcgi unix/"+sock) {
		t.Fatal("the web tier sends to the own PHP-FPM")
	}
	// A change of the site's pool reaches its instance.
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "iso.example.com", "slow_after": 2}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read2(t, filepath.Join(env.Cfg.XdebugDir, l.User, "pool.conf")), "request_slowlog_timeout = 2s") || !ran(dr, "systemctl reload wspanel-php-"+l.User+".service") {
		t.Fatal("the instance's pool follows the site's")
	}
	// Debugging an isolated site: the same instance, Xdebug on; off again: still isolated.
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "iso.example.com", "xdebug_minutes": 30}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read2(t, filepath.Join(env.Cfg.XdebugDir, l.User, "conf.d", "99-zz-wspanel.ini")), "xdebug.mode = debug") {
		t.Fatal("Xdebug in the isolated instance")
	}
	if _, err := call(t, env, siteDebugSet, map[string]any{"domain": "iso.example.com", "xdebug_minutes": 0}); err != nil {
		t.Fatal(err)
	}
	if !fsxExists(unitFile) || strings.Contains(read2(t, filepath.Join(env.Cfg.XdebugDir, l.User, "conf.d", "99-zz-wspanel.ini")), "xdebug.mode") {
		t.Fatal("debugging over, isolation stays")
	}
	if _, err := call(t, env, siteIsolation, map[string]any{"domain": "iso.example.com", "isolated": false}); err != nil {
		t.Fatal(err)
	}
	if fsxExists(unitFile) || !strings.Contains(read2(t, l.WebFile), "php_fastcgi unix/"+l.Socket) {
		t.Fatal("back in the version's PHP-FPM")
	}
}

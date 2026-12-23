package ops

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
)

// recordRenewals notes each renewal of a site's PHP processes (the release
// whose compiled files stay).
func recordRenewals(t *testing.T) *[]string {
	t.Helper()
	var got []string
	prev := renewFPM
	renewFPM = func(_ context.Context, _ *Env, _ siteLayout, keep string, _ func(string, ...any)) error {
		got = append(got, keep)
		return nil
	}
	t.Cleanup(func() { renewFPM = prev })
	return &got
}

func movedCurrent(calls []executor.Call) bool {
	for _, c := range calls {
		if j := strings.Join(c.Args, " "); c.Name == "setpriv" && strings.Contains(j, "/usr/bin/mv -T -f -- ") {
			return true
		}
	}
	return false
}

// A classic release that fails its try never becomes current; with going
// back automatically off it goes live all the same.
func TestAReleaseThatFailsItsTryIsNotPutIntoService(t *testing.T) {
	prev := tryClassic
	tryClassic = func(context.Context, *deployment) (bool, string) { return false, "HTTP 500" }
	t.Cleanup(func() { tryClassic = prev })
	for _, auto := range []bool{true, false} {
		env := deployEnv(t, "laravel")
		if _, err := call(t, env, deployConfigure, map[string]any{"domain": "app.example.com", "repo": "git@github.com:acme/app.git", "branch": "main", "auto_rollback": auto, "keep": 5}); err != nil {
			t.Fatal(err)
		}
		dr := env.Exec.(*executor.DryRun)
		dr.Responder = fakeRepo([]string{"artisan"}, "")
		renewed := recordRenewals(t)
		before := len(dr.Calls())
		out, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"})
		if err != nil {
			t.Fatal(err)
		}
		rec := out.(deployRecord)
		if want := map[bool]string{true: "rolled_back", false: "success"}[auto]; rec.Status != want {
			t.Errorf("auto=%v: %+v", auto, rec)
		}
		if moved := movedCurrent(dr.Calls()[before:]); moved == auto || (len(*renewed) > 0) == auto {
			t.Errorf("auto=%v: current moved %v, renewed %v", auto, moved, *renewed)
		}
	}
}

func TestLaravelReleaseHasItsOwnCompiledViews(t *testing.T) {
	env := deployEnv(t, "laravel")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"artisan"}, "")
	out, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	want := "--setenv=VIEW_COMPILED_PATH=" + env.Cfg.SitesRoot + "/app.example.com/releases/" + out.(deployRecord).ID + "/bootstrap/cache/views "
	n := 0
	for _, c := range dr.Calls() {
		if j := strings.Join(c.Args, " "); strings.Contains(j, "artisan optimize") {
			n++
			if !strings.Contains(j, want) {
				t.Errorf("optimize without %s: %s", want, j)
			}
		}
	}
	if n != 1 {
		t.Errorf("optimize ran %d times", n)
	}
}

// A worker site: the other slot runs the new release from its own folder and
// its own sockets before anything of the serving one changes.
func TestWorkerSwitchesSlotsPinnedToTheirRelease(t *testing.T) {
	env, dr := testEnv(t)
	dr.Responder = frankenVersion
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "w.example.com", "framework": "laravel", "mode": "worker"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "w.example.com")
	rel := "20261223T100000Z"
	write(t, filepath.Join(l.Home, "releases", rel, "public", "frankenphp-worker.php"), "")
	oldCfg := read2(t, l.InstanceConfig)
	d := &deployment{env: env, l: l, release: rel, log: &strings.Builder{}}
	sw, err := d.startSlot(t.Context(), rel)
	if err != nil {
		t.Fatal(err)
	}
	cfg := read2(t, sw.new.InstanceConfig)
	for _, want := range []string{"root * " + l.Home + "/releases/" + rel + "/public", "/http-b.sock|0220", "/admin-b.sock|0600", "file " + l.Home + "/releases/" + rel + "/public/frankenphp-worker.php"} {
		if !strings.Contains(cfg, want) {
			t.Errorf("the new slot's config lacks %q:\n%s", want, cfg)
		}
	}
	if strings.Contains(cfg, "/current") {
		t.Errorf("the slot must not follow current:\n%s", cfg)
	}
	if unit := read2(t, sw.new.AppUnitFile); !strings.Contains(unit, "WorkingDirectory="+l.Home+"/releases/"+rel+"\n") {
		t.Errorf("unit:\n%s", unit)
	}
	if read2(t, l.InstanceConfig) != oldCfg || strings.Contains(read2(t, l.UpstreamFile), "http-b.sock") {
		t.Error("the serving slot and the edge must not change before the new one answers")
	}
	if err := d.commitSlot(t.Context(), sw); err != nil {
		t.Fatal(err)
	}
	st, nl, _ := loadSite(env, "w.example.com")
	if st.Slot != "b" || read2(t, nl.UpstreamFile) != "unix/"+nl.AppSocket {
		t.Errorf("after the switch: slot %q", st.Slot)
	}
	if cfg, unit := read2(t, nl.InstanceConfig), read2(t, nl.AppUnitFile); strings.Contains(cfg+unit, rel) || !strings.Contains(unit, "WorkingDirectory="+l.Home+"/current\n") {
		t.Errorf("once it serves, its files on disk follow current:\n%s\n%s", cfg, unit)
	}
	if unit, err := (serviceParams{Service: "app", Domain: "w.example.com"}).unit(env.Cfg); err != nil || unit != "wspanel-web_w_example_com-appb.service" {
		t.Errorf("app control: %q %v", unit, err)
	}
	if _, err := call(t, env, siteDelete, map[string]string{"domain": "w.example.com", "confirm": "w.example.com"}); err != nil {
		t.Fatal(err)
	}
	for _, f := range []string{l.UpstreamFile, l.InstanceConfig, nl.InstanceConfig, l.AppUnitFile, nl.AppUnitFile} {
		if fsxExists(f) {
			t.Errorf("left after delete: %s", f)
		}
	}
}

func TestASlotThatDoesNotAnswerIsNeverSwitchedTo(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "n.example.com", "framework": "node", "mode": "node", "node_version": "22"}); err != nil {
		t.Fatal(err)
	}
	prev := probeSlot
	probeSlot = func(context.Context, *Env, siteLayout) map[string]any {
		return map[string]any{"ok": false, "error": "refused"}
	}
	t.Cleanup(func() { probeSlot = prev })
	_, l, _ := loadSite(env, "n.example.com")
	edge := read2(t, l.UpstreamFile)
	ctx, cancel := context.WithTimeout(t.Context(), 1500*time.Millisecond)
	defer cancel()
	if err := (&deployment{env: env, l: l, log: &strings.Builder{}}).blueGreen(ctx); err == nil {
		t.Fatal("want an error")
	}
	if st, _, _ := loadSite(env, "n.example.com"); st.Slot != "" || read2(t, l.UpstreamFile) != edge {
		t.Error("visitors must stay on the old slot")
	}
	if !ran(dr, "systemctl disable --now wspanel-web_n_example_com-appb.service") || ran(dr, "systemctl stop --no-block "+l.AppUnit) {
		t.Error("the new slot stops, the old one runs on")
	}
}

func TestSlotConnections(t *testing.T) {
	tcp := `  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid
   0: 0100007F:0320 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1001
   1: 0100007F:0320 0100007F:C350 01 00000000:00000000 00:00000000 00000000  1001
   2: 0100007F:C350 0100007F:0320 01 00000000:00000000 00:00000000 00000000  1002
   3: 0100007F:0320 0100007F:C351 06 00000000:00000000 00:00000000 00000000  0`
	if n := tcpConnections(tcp, 800); n != 1 {
		t.Errorf("tcp: %d", n)
	}
	unix := `Num       RefCount Protocol Flags    Type St Inode Path
0000000000000000: 00000002 00000000 00010000 0001 01 100 /run/s/http.sock
0000000000000000: 00000003 00000000 00000000 0001 03 101 /run/s/http.sock
0000000000000000: 00000003 00000000 00000000 0001 03 102 /run/s/http-b.sock
0000000000000000: 00000003 00000000 00000000 0001 03 103`
	if n := unixConnections(unix, "/run/s/http.sock"); n != 1 {
		t.Errorf("unix: %d", n)
	}
}

func TestOldAssetsStayForADay(t *testing.T) {
	bash := ""
	for _, b := range []string{"/bin/bash", "/usr/local/bin/bash", "/opt/homebrew/bin/bash"} {
		if exec.Command(b, "-c", "declare -A x").Run() == nil {
			bash = b
			break
		}
	}
	if bash == "" {
		t.Skip("needs bash 4 (the server's)")
	}
	old, now := t.TempDir(), t.TempDir()
	for _, f := range []string{"app-1.js", "app-0.js", "app-00.js", "same.js"} {
		write(t, filepath.Join(old, "public/build/assets", f), "old")
	}
	write(t, filepath.Join(old, oldAssetsList), "1 public/build/assets/app-00.js\n"+itoa(int(time.Now().Unix())-60)+" public/build/assets/app-0.js\n")
	write(t, filepath.Join(now, "public/build/assets/same.js"), "new")
	if out, err := exec.Command(bash, "-c", oldAssetsScript, "x", old, now, "86400", oldAssetsList, "public/build/assets", "public/none").CombinedOutput(); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	has := func(f string) bool {
		_, err := os.Stat(filepath.Join(now, "public/build/assets", f))
		return err == nil
	}
	if !has("app-1.js") || !has("app-0.js") || has("app-00.js") || read2(t, filepath.Join(now, "public/build/assets/same.js")) != "new" {
		t.Error("the last build's files stay, those replaced over a day ago go, new ones are never replaced")
	}
}

// Sites put back on the edge (a promotion, a fence lifted) are sent to the
// slot their state names, whatever an older file said.
func TestSitesBackOnTheEdgeUseTheirSlot(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "n.example.com", "framework": "node", "mode": "node", "node_version": "22"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "n.example.com")
	if err := putEdgesAside(env); err != nil {
		t.Fatal(err)
	}
	write(t, l.UpstreamFile, "127.0.0.1:1")
	restoreFencedEdges(env, nil)
	if !fsxExists(l.EdgeFile) || read2(t, l.UpstreamFile) != l.Upstream {
		t.Errorf("upstream after the return: %q", read2(t, l.UpstreamFile))
	}
}

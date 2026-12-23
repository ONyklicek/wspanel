package ops

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func workerSite(t *testing.T, env *Env, slot, current string, releases ...string) siteLayout {
	t.Helper()
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "w.example.com", "framework": "laravel", "mode": "worker"}); err != nil {
		t.Fatal(err)
	}
	st, l, _ := loadSite(env, "w.example.com")
	for _, r := range releases {
		write(t, filepath.Join(l.Home, "releases", r, "public", "frankenphp-worker.php"), "")
	}
	link := filepath.Join(l.Home, "current")
	_ = os.Remove(link)
	if err := os.Symlink("releases/"+current, link); err != nil {
		t.Fatal(err)
	}
	st.Slot = slot
	if err := saveSiteState(env, st); err != nil {
		t.Fatal(err)
	}
	_, l, _ = loadSite(env, "w.example.com")
	if err := writeUpstream(env, l, &undo{}); err != nil {
		t.Fatal(err)
	}
	return l
}

// The slot of the state runs an old release, the other one was started later
// with the current one: visitors belong there. In every other case the state
// is right.
func TestTheSlotWithTheCurrentReleaseServes(t *testing.T) {
	const v1, v2, v3 = "20261223T100000Z", "20261223T110000Z", "20261223T120000Z"
	for _, c := range []struct {
		name          string
		slot          string
		first, second *slotRun // of the units -app and -appb
		answers       bool
		want          string
	}{
		{"deployed by an older agent", "b", &slotRun{v2, 9}, &slotRun{v1, 5}, true, ""},
		{"its workers restarted in place since", "b", &slotRun{v3, 9}, &slotRun{v1, 5}, true, ""},
		{"a switch cut off after current moved", "", &slotRun{v1, 5}, &slotRun{v2, 9}, true, "b"},
		{"a new release not live yet", "", &slotRun{v1, 5}, &slotRun{v3, 9}, true, ""},
		{"the slot before still finishing", "b", &slotRun{v1, 5}, &slotRun{v2, 9}, true, "b"},
		{"the other one does not answer", "b", &slotRun{v2, 9}, &slotRun{v1, 5}, false, "b"},
		{"only one runs", "b", nil, &slotRun{v1, 5}, true, "b"},
	} {
		t.Run(c.name, func(t *testing.T) {
			env, dr := testEnv(t)
			dr.Responder = frankenVersion
			workerSite(t, env, c.slot, v2, v1, v2, v3)
			prevRun, prevProbe := slotProcess, probeSlot
			t.Cleanup(func() { slotProcess, probeSlot = prevRun, prevProbe })
			slotProcess = func(_ context.Context, _ *Env, l siteLayout) (slotRun, bool) {
				r := c.first
				if strings.HasSuffix(l.AppUnit, "-appb.service") {
					r = c.second
				}
				if r == nil {
					return slotRun{}, false
				}
				return *r, true
			}
			probeSlot = func(context.Context, *Env, siteLayout) map[string]any { return map[string]any{"ok": c.answers} }
			settleSlots(t.Context(), env, t.Logf)
			st, l, _ := loadSite(env, "w.example.com")
			if st.Slot != c.want || read2(t, l.UpstreamFile) != l.Upstream {
				t.Errorf("slot %q, want %q; upstream %s", st.Slot, c.want, read2(t, l.UpstreamFile))
			}
		})
	}
}

// Before an older agent takes over: the first slot serves, its process
// follows current, whichever slot served before.
func TestFirstSlotsForAnOlderAgent(t *testing.T) {
	for _, slot := range []string{"", "b"} {
		env, dr := testEnv(t)
		dr.Responder = frankenVersion
		const rel = "20261223T100000Z"
		workerSite(t, env, slot, rel, rel)
		before := len(dr.Calls())
		var log strings.Builder
		if err := FirstSlots(t.Context(), env, &log); err != nil {
			t.Fatalf("%v\n%s", err, log.String())
		}
		st, l, _ := loadSite(env, "w.example.com")
		if st.Slot != "" || read2(t, l.UpstreamFile) != "unix/"+l.AppSocket || !strings.HasSuffix(l.AppSocket, "/http.sock") {
			t.Errorf("from %q: slot %q, upstream %s", slot, st.Slot, read2(t, l.UpstreamFile))
		}
		if cfg := read2(t, l.InstanceConfig); strings.Contains(cfg, rel) {
			t.Errorf("the process must follow current:\n%s", cfg)
		}
		started := 0
		for _, c := range dr.Calls()[before:] {
			if j := strings.Join(c.Args, " "); c.Name == "systemctl" && (strings.HasPrefix(j, "start ") || strings.HasPrefix(j, "restart ")) && strings.Contains(j, "-app") {
				started++
			}
		}
		if want := map[string]int{"": 2, "b": 1}[slot]; started != want {
			t.Errorf("from %q: %d slot starts, want %d:\n%s", slot, started, want, strings.Join(callLines(dr), "\n"))
		}
	}
}

// A pool PHP-FPM has not read yet (a site restored onto a new server) has no
// processes to renew: PHP-FPM is reloaded.
func TestPHPIsReloadedWhenThePoolDoesNotRun(t *testing.T) {
	prev := renewFPM
	t.Cleanup(func() { renewFPM = prev })
	for _, fails := range []bool{true, false} {
		env, dr := testEnv(t)
		renewFPM = func(context.Context, *Env, siteLayout, string, func(string, ...any)) error {
			if fails {
				return errors.New("no such socket")
			}
			return nil
		}
		if _, err := call(t, env, siteCreate, map[string]string{"domain": "c.example.com", "framework": "laravel", "mode": "classic", "php_version": "8.4"}); err != nil {
			t.Fatal(err)
		}
		_, l, _ := loadSite(env, "c.example.com")
		(&deployment{env: env, l: l, log: &strings.Builder{}}).restartServices(t.Context())
		if got := ran(dr, "systemctl reload-or-restart php8.4-fpm.service"); got != fails {
			t.Errorf("renewal fails %v: reloaded %v", fails, got)
		}
	}
}

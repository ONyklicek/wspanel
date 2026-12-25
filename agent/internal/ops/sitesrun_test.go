package ops

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

// A site's Redis started by hand runs without being enabled in systemd: it
// must start with a takeover and stop with a fence all the same.
func TestASitesRedisIsStartedAndStoppedByItsSettings(t *testing.T) {
	env, dry := testEnv(t)
	for _, st := range []siteState{
		{Domain: "on.example.com", Mode: "classic", PHPVersion: "8.4", Valkey: &valkeyConfig{Port: 600}},
		{Domain: "off.example.com", Mode: "classic", PHPVersion: "8.4", Disabled: true, Valkey: &valkeyConfig{Port: 601}},
	} {
		if err := saveSiteState(env, st); err != nil {
			t.Fatal(err)
		}
		_, l, err := loadSite(env, st.Domain)
		if err != nil {
			t.Fatal(err)
		}
		if err := os.MkdirAll(env.Cfg.SystemdDir, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(env.Cfg.SystemdDir, filepath.Base(valkeyPaths(env, l).UnitFile)), nil, 0o644); err != nil {
			t.Fatal(err)
		}
	}
	const on, off = "wspanel-web_on_example_com-valkey.service", "wspanel-web_off_example_com-valkey.service"
	startSites(context.Background(), env, "restart", []string{"wspanel-a-queue@1.service"}, &RestoreReport{})
	calls := callStrings(dry)
	redis, worker := slices.Index(calls, "systemctl restart "+on), slices.Index(calls, "systemctl restart wspanel-a-queue@1.service")
	if redis < 0 || worker < redis {
		t.Errorf("Redis first, then the workers: %v", calls)
	}
	if !slices.Contains(calls, "systemctl enable "+on) {
		t.Error("not enabled for the next start of the system")
	}
	if strings.Contains(strings.Join(calls, "\n"), off) {
		t.Error("a switched off site's Redis was started")
	}
	if !slices.Contains(servingUnits(env), on) {
		t.Error("a fence would leave it running")
	}
}

// A disk that was off on the node taken over from is not among its enabled
// units: the site has it all the same.
func TestATakeoverMountsTheSitesDisks(t *testing.T) {
	env, dry := testEnv(t)
	st := siteState{Domain: "shop.example.com", Mode: "classic", PHPVersion: "8.4",
		Mounts: []siteMount{{Name: "nas", Type: "smb", Host: "192.0.2.5", Share: "data"}, {Name: "gone", Type: "smb", Host: "192.0.2.5", Share: "old"}}}
	if err := saveSiteState(env, st); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(env.Cfg.SystemdDir, 0o755); err != nil {
		t.Fatal(err)
	}
	unit := mountUnit("web_shop_example_com", "nas")
	if err := os.WriteFile(filepath.Join(env.Cfg.SystemdDir, unit), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if got := disksLeftOff(env); !slices.Equal(got, []string{unit}) {
		t.Errorf("not enabled, so left off: %v", got)
	}
	if _, err := updateMirror(env, func(s *mirrorState) error { s.Role = roleStandby; return nil }); err != nil {
		t.Fatal(err)
	}
	if got := disksLeftOff(env); got != nil {
		t.Errorf("a standby connects no disks: %v", got)
	}
	startSites(context.Background(), env, "restart", nil, &RestoreReport{})
	calls := callStrings(dry)
	if !slices.Contains(calls, "systemctl enable "+unit) || !slices.Contains(calls, "systemctl restart "+unit) {
		t.Errorf("the disk was not mounted: %v", calls)
	}
	if strings.Contains(strings.Join(calls, "\n"), ".gone.service") {
		t.Error("a disk without a unit was started")
	}
	if !slices.Contains(servingUnits(env), unit) {
		t.Error("a fence would leave it mounted")
	}
}

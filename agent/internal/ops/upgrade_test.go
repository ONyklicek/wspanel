package ops

import (
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

func TestPanelUpgradeRunsInAUnitOfItsOwn(t *testing.T) {
	env, dr := testEnv(t)
	state := "inactive"
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch {
		case strings.HasPrefix(c.String(), "systemctl show"):
			return executor.Result{Stdout: "ActiveState=" + state + "\nSubState=start\nResult=success\nInvocationID=0123456789abcdef0123456789abcdef\n"}, nil
		case c.Name == "journalctl":
			return executor.Result{Stdout: "WSPANEL-UPGRADE start 1.2.0\n==> Done.\n"}, nil
		}
		return executor.Result{}, nil
	}
	for _, bad := range []string{"", "latest", "1.2", "1.2.0; reboot", "--help"} {
		if _, err := call(t, env, panelUpgrade, map[string]string{"version": bad}); code(err) != "invalid_params" {
			t.Errorf("%q must be refused: %v", bad, err)
		}
	}
	if _, err := call(t, env, panelUpgrade, map[string]string{"version": "v1.2.0"}); err != nil {
		t.Fatal(err)
	}
	last := dr.Calls()[len(dr.Calls())-1]
	if last.Name != "systemd-run" || !strings.Contains(last.String(), "--unit=wspanel-upgrade.service") || !strings.HasSuffix(last.String(), "-- /usr/lib/wspanel/panel-upgrade.sh 1.2.0") {
		t.Errorf("start: %v", last)
	}
	state = "activating"
	if _, err := call(t, env, panelUpgrade, map[string]string{"version": "1.2.1"}); code(err) != "conflict" {
		t.Errorf("a second upgrade while one runs: %v", err)
	}
	out, err := call(t, env, panelUpgradeStatus, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	if m := out.(map[string]any); m["state"] != "running" || m["version"] != "1.2.0" || len(m["log"].([]string)) != 2 {
		t.Errorf("status: %v", m)
	}
	state = "failed"
	if out, _ := call(t, env, panelUpgradeStatus, map[string]any{}); out.(map[string]any)["state"] != "failed" {
		t.Errorf("failed: %v", out)
	}
}

func TestAnUpgradeNeverGoesBack(t *testing.T) {
	env, dr := testEnv(t)
	old := Version
	Version = "1.33.0-rc9"
	t.Cleanup(func() { Version = old })
	for _, v := range []string{"1.32.4", "1.33.0-rc8", "1.7.1"} {
		if _, err := call(t, env, panelUpgrade, map[string]any{"version": v, "force": true}); code(err) != "conflict" {
			t.Errorf("%s over 1.33.0-rc9: %v", v, err)
		}
	}
	for _, c := range dr.Calls() {
		if c.Name == "systemd-run" {
			t.Errorf("started: %v", c)
		}
	}
	for _, v := range []string{"1.33.0-rc9", "1.33.0-rc10", "1.33.0"} {
		if _, err := call(t, env, panelUpgrade, map[string]string{"version": v}); err != nil {
			t.Errorf("%s over 1.33.0-rc9: %v", v, err)
		}
	}
}

func TestThePrimaryWaitsForItsStandbysUpgrade(t *testing.T) {
	env, _ := testEnv(t)
	m := mirrorRuntime
	old := m.Peer
	t.Cleanup(func() { m.Peer = old })
	for _, c := range []struct {
		role, peer, target string
		force, refused     bool
	}{
		{rolePrimary, "1.33.0-rc9", "1.33.0-rc10", false, true},
		{rolePrimary, "1.33.0-rc9", "1.33.0-rc10", true, false},
		{rolePrimary, "v1.33.0-rc10", "1.33.0", false, true},
		{rolePrimary, "1.33.0-rc10", "1.33.0-rc10", false, false},
		{rolePrimary, "1.33.1", "1.33.0", false, false},
		{rolePrimary, "dev", "1.33.0", false, false},
		{rolePrimary, "", "1.33.0", false, false},
		{roleStandby, "1.32.0", "1.33.0", false, false},
		{roleNone, "1.32.0", "1.33.0", false, false},
	} {
		m.Peer = &helloInfo{NodeID: "node-b", Version: c.peer}
		if err := saveMirror(env, &mirrorState{Role: c.role}); err != nil {
			t.Fatal(err)
		}
		_, err := call(t, env, panelUpgrade, map[string]any{"version": c.target, "force": c.force})
		if (code(err) == "conflict") != c.refused || !c.refused && err != nil {
			t.Errorf("%+v: %v", c, err)
		}
	}
	m.Peer = nil
	if standbyBehind(env, "1.33.0") != "" {
		t.Error("a standby nobody heard of")
	}
}

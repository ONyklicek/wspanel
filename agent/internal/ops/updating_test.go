package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
)

func TestAnUpdateIsSeenWhileItRunsAndAMomentAfter(t *testing.T) {
	env, dr := testEnv(t)
	old := dpkgLog
	dpkgLog = filepath.Join(t.TempDir(), "dpkg.log")
	t.Cleanup(func() { dpkgLog = old })
	up, now := uptimeSeconds, 1e6
	uptimeSeconds = func() float64 { return now }
	t.Cleanup(func() { uptimeSeconds = up })
	units := ""
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Args[0] == "list-units" {
			return executor.Result{Stdout: units}, nil
		}
		return executor.Result{Stdout: "0\n"}, nil
	}
	for _, c := range []struct {
		units string
		want  bool
	}{
		{"", false},
		{"wspanel-upgrade.service loaded active exited WSPanel upgrade to 1.33.0", false}, // finished long ago
		{"wspanel-upgrade.service loaded activating start WSPanel upgrade to 1.33.0", true},
		{"wspanel-upgrade-17.service loaded active running WSPanel: server update.", true},
		{"apt-daily-upgrade.service loaded activating start Daily apt upgrade", true},
	} {
		if units = c.units; readUpdating(t.Context(), env) != c.want {
			t.Errorf("%q: want %v", c.units, c.want)
		}
	}
	units = ""
	if err := os.WriteFile(dpkgLog, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if !readUpdating(t.Context(), env) {
		t.Error("packages were installed just now")
	}
	past := time.Now().Add(-updateSettles - time.Second)
	if err := os.Chtimes(dpkgLog, past, past); err != nil {
		t.Fatal(err)
	}
	if readUpdating(t.Context(), env) {
		t.Error("the last package is long installed")
	}
	if now = 60; !readUpdating(t.Context(), env) {
		t.Error("the server has just started")
	}
	now = 1e6
	for ago, want := range map[time.Duration]bool{time.Minute: true, time.Hour: false} {
		if err := saveMirror(env, &mirrorState{Role: rolePrimary, Since: time.Now().Add(-ago)}); err != nil {
			t.Fatal(err)
		}
		if readUpdating(t.Context(), env) != want {
			t.Errorf("a role taken %s ago: want %v", ago, want)
		}
	}
}

func TestAPeerThatRestartsIsRemembered(t *testing.T) {
	m := mirrorRuntime
	old := m.Peer
	t.Cleanup(func() { m.Peer = old })
	m.Peer = &helloInfo{NodeID: "node-b"}
	seen := m.Peer
	peerSettles(helloInfo{NodeID: "node-c", Updating: true, Leaving: true})
	if m.Peer.Updating {
		t.Error("another node's word")
	}
	peerSettles(helloInfo{NodeID: "node-b", Updating: true, Leaving: true})
	if !m.Peer.Updating || !peerLeft() || seen.Updating {
		t.Error("the peer's word, without writing into what others read")
	}
}

func TestTheDatabasesStopAfterTheWorkers(t *testing.T) {
	env, dr := testEnv(t)
	if err := os.MkdirAll(env.Cfg.SystemdDir, 0o755); err != nil {
		t.Fatal(err)
	}
	valkey := filepath.Join(env.Cfg.SystemdDir, "wspanel-web_a-valkey.service")
	foreign := filepath.Join(env.Cfg.SystemdDir, "wspanel-web_b-valkey.service")
	_ = os.WriteFile(valkey, []byte("# Managed by WSPanel agent. x\n[Unit]\nAfter=network.target\n[Service]\n"), 0o644)
	_ = os.WriteFile(foreign, []byte("[Unit]\nAfter=network.target\n"), 0o644)
	reloads := func() (n int) {
		for _, c := range dr.Calls() {
			if c.String() == "systemctl daemon-reload" {
				n++
			}
		}
		return n
	}
	for range 2 { // the second time there is nothing to change
		if err := renderWorkersFinish(t.Context(), env); err != nil {
			t.Fatal(err)
		}
	}
	b, _ := os.ReadFile(valkey)
	f, _ := os.ReadFile(foreign)
	if strings.Count(string(b), "After=network.target\n"+finishBefore+"\n") != 1 || strings.Contains(string(f), finishBefore) || reloads() != 1 {
		t.Errorf("%s\n%s\n%d reloads", b, f, reloads())
	}
	unit, err := render("unit.service.tmpl", unitData{Before: finishUnit})
	if err != nil || !strings.Contains(string(unit), "After=network.target\n"+finishBefore+"\n") {
		t.Errorf("a new Valkey: %v\n%s", err, unit)
	}
}

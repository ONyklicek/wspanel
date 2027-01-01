package ops

import (
	"bytes"
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// quietRuntime: a test's own view of the other node and the copy.
func quietRuntime(t *testing.T) {
	t.Helper()
	m := mirrorRuntime
	m.mu.Lock()
	peer, layers, action, switching := m.Peer, m.Layers, m.Action, m.Switching
	m.Peer, m.Layers, m.Action, m.Switching = nil, map[string]*layerStatus{}, "", false
	m.mu.Unlock()
	retry := switchRetry
	switchRetry = time.Millisecond
	t.Cleanup(func() {
		m.mu.Lock()
		m.Peer, m.Layers, m.Action, m.Switching = peer, layers, action, switching
		m.mu.Unlock()
		switchRetry = retry
		lastDumps = time.Time{}
	})
}

func dumps(content string, fail *bool) func(executor.Call) (executor.Result, error) {
	return func(c executor.Call) (executor.Result, error) {
		if c.Name == "mongodump" {
			if *fail {
				return executor.Result{Stdout: content[:len(content)/2]}, errors.New("the server went away")
			}
			return executor.Result{Stdout: content}, nil
		}
		return executor.Result{}, nil
	}
}

// A MongoDB dump taken over the mirror's link can be restored; one cut short
// is refused and the last good one stays.
func TestMirrorDumpsAreCompleteAndRestorable(t *testing.T) {
	quietRuntime(t)
	primary, standby, _ := pairedMirror(t)
	primary.Cfg.DBEngines, standby.Cfg.DBEngines = []string{"mongodb"}, []string{"mongodb"}
	const archive = "mongo-archive-bytes"
	fail := false
	primary.Exec.(*executor.DryRun).Responder = dumps(archive, &fail)
	man := serverManifest{Databases: []dbRef{{Engine: "mongodb", Name: "shop"}}}
	dumpOthers(t.Context(), standby, man, func(dbRef) bool { return false })
	file := filepath.Join(dumpsDir(standby), "mongodb--shop.archive.gz")
	restored := func() string {
		t.Helper()
		if err := restoreDump(t.Context(), standby, mongo{}, "shop", file); err != nil {
			t.Fatalf("the copy cannot be restored: %v", err)
		}
		in := ""
		for _, c := range standby.Exec.(*executor.DryRun).Calls() {
			if c.Name == "mongorestore" {
				in = c.Stdin
			}
		}
		return in
	}
	if got := restored(); got != archive {
		t.Fatalf("restored %q", got)
	}
	fail = true
	dumpOthers(t.Context(), standby, man, func(dbRef) bool { return false })
	if l := mirrorRuntime.Layers["dumps"]; l == nil || l.OK {
		t.Fatalf("a dump cut short passes: %+v", l)
	}
	if got := restored(); got != archive {
		t.Fatalf("the last good dump is gone: %q", got)
	}
	// Gone on the primary: gone here.
	dumpOthers(t.Context(), standby, serverManifest{Databases: []dbRef{{Engine: "mongodb", Name: "other"}}}, func(dbRef) bool { return false })
	if fsx.Exists(file) {
		t.Error("the dump of a dropped database stayed")
	}
}

func TestSaveDump(t *testing.T) {
	// From an older primary: plain, whatever the extension says.
	var b bytes.Buffer
	if err := saveDump(&b, strings.NewReader("plain"), ".sql.gz", false); err != nil || b.String()[:2] != "\x1f\x8b" {
		t.Fatalf("%v %q", err, b.String())
	}
	packed := b.Bytes()
	var out bytes.Buffer
	if err := saveDump(&out, bytes.NewReader(packed), ".sql.gz", true); err != nil || !bytes.Equal(out.Bytes(), packed) {
		t.Fatalf("a packed dump is kept as it came: %v (%d of %d bytes)", err, out.Len(), len(packed))
	}
	out.Reset()
	if err := saveDump(&out, bytes.NewReader(packed), ".pgdump", true); err != nil || out.String() != "plain" {
		t.Fatalf("pg_restore reads it unpacked: %v %q", err, out.String())
	}
	for _, n := range []int{0, 5, len(packed) - 1} {
		if err := saveDump(&out, bytes.NewReader(packed[:n]), ".sql.gz", true); err == nil {
			t.Errorf("%d of %d bytes pass for a whole dump", n, len(packed))
		}
	}
	if err := saveDump(&out, strings.NewReader(""), ".pgdump", false); err == nil {
		t.Error("an empty dump passes")
	}
}

func TestCopyProblems(t *testing.T) {
	quietRuntime(t)
	env, _ := testEnv(t)
	recordPeer(&helloInfo{Mail: true, DBEngines: []string{"mariadb"}}, nil)
	if p := copyProblems(env, time.Time{}); len(p) != 6 {
		t.Fatalf("nothing copied yet: %v", p)
	}
	start := time.Now().UTC()
	for _, l := range []string{"state", "accounts", "software", "sites", "mail", "mariadb"} {
		mirrorRuntime.layer(l, nil, "", nil)
	}
	mirrorRuntime.layer("settings", errors.New("differ"), "", nil)
	if p := copyProblems(env, start); len(p) != 0 {
		t.Fatalf("complete: %v", p)
	}
	if p := copyProblems(env, time.Now().Add(time.Second)); len(p) != 6 {
		t.Fatalf("checked before the primary stopped only: %v", p)
	}
	mirrorRuntime.layer("dumps", errors.New("mongodb/shop: gone away"), "", nil)
	if p := copyProblems(env, start); len(p) != 1 || !strings.Contains(p[0], "mongodb/shop") {
		t.Fatalf("a failed dump: %v", p)
	}
	lag := 45.0
	mirrorRuntime.layer("mariadb", nil, "", &lag)
	if b := replicasBehind(); len(b) != 1 {
		t.Fatalf("45 s behind: %v", b)
	}
}

// The primary is not even stopped for a switchover whose copy is broken, and
// serves again at once when it breaks after the primary stopped.
func TestSwitchoverNeverRunsOnAnIncompleteCopy(t *testing.T) {
	quietRuntime(t)
	primary, standby, _ := pairedMirror(t)
	for _, e := range []*Env{primary, standby} {
		e.Cfg.DBEngines = nil
	}
	if err := writeMirrorFile(standby, "snapshot.wspbak", []byte("x")); err != nil {
		t.Fatal(err)
	}
	fenced, resumed := false, false
	breakWhen := func() bool { return true }
	standby.Exec.(*executor.DryRun).Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "rsync" {
			if currentMirror(primary).Role == roleFenced {
				fenced = true
			}
			if breakWhen() {
				return executor.Result{ExitCode: 23}, errors.New("rsync: exit status 23")
			}
		}
		return executor.Result{}, nil
	}
	_, err := promotePlanned(t.Context(), standby, "test")
	if err == nil || !strings.Contains(err.Error(), "nothing was switched") || !strings.Contains(err.Error(), "exit status 23") {
		t.Fatalf("a broken copy: %v", err)
	}
	if fenced || currentMirror(primary).Role != rolePrimary || currentMirror(standby).Role != roleStandby {
		t.Fatal("the primary was stopped for a switchover that could not work")
	}

	breakWhen = func() bool { return currentMirror(primary).Role == roleFenced }
	_, err = promotePlanned(t.Context(), standby, "test")
	resumed = currentMirror(primary).Role == rolePrimary
	if err == nil || !fenced || !resumed || currentMirror(standby).Role != roleStandby {
		t.Fatalf("broken after the primary stopped: %v, fenced %v, serving again %v", err, fenced, resumed)
	}
	if mirrorRuntime.currentAction() != "" {
		t.Error("the standby still reports a switchover")
	}
}

func TestAFenceForASwitchoverKeepsTheDataServers(t *testing.T) {
	for reason, want := range map[string]bool{"switchover": true, "replaced": false} {
		env, dr := testEnv(t)
		env.Cfg.DBEngines = nil
		mirrorAs(t, env, rolePrimary, "n1", "n2")
		wants := filepath.Join(env.Cfg.SystemdDir, "multi-user.target.wants")
		if err := os.MkdirAll(wants, 0o755); err != nil {
			t.Fatal(err)
		}
		for _, u := range []string{"wspanel-db-1.service", "wspanel-web_a-valkey.service", "wspanel-web_a-horizon.service"} {
			if err := os.WriteFile(filepath.Join(wants, u), nil, 0o644); err != nil {
				t.Fatal(err)
			}
		}
		if err := fenceLocal(context.Background(), env, reason); err != nil {
			t.Fatal(err)
		}
		stopped := map[string]bool{}
		for _, c := range dr.Calls() {
			if c.Name == "systemctl" && c.Args[0] == "stop" {
				stopped[c.Args[1]] = true
			}
		}
		if !stopped["wspanel-web_a-horizon.service"] || stopped["wspanel-db-1.service"] == want || stopped["wspanel-web_a-valkey.service"] == want ||
			stopped["wspanel-*-cron-*.service"] != want {
			t.Errorf("%s: stopped %v", reason, stopped)
		}
	}
}

// A server that comes back from a restart as the standby stops its sites'
// disks while they still connect: they are off on purpose, not failed.
func TestADiskTheFenceStoppedIsNotAFailure(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = nil
	mirrorAs(t, env, rolePrimary, "n1", "n2")
	wants := filepath.Join(env.Cfg.SystemdDir, "multi-user.target.wants")
	if err := os.MkdirAll(wants, 0o755); err != nil {
		t.Fatal(err)
	}
	const disk = "wspanel-mount-web_a.nas.service"
	if err := os.WriteFile(filepath.Join(wants, disk), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if err := fenceLocal(t.Context(), env, reasonStarting); err != nil {
		t.Fatal(err)
	}
	stopped, forgotten := -1, -1
	for i, c := range dr.Calls() {
		if c.Name != "systemctl" {
			continue
		}
		switch {
		case c.Args[0] == "stop" && c.Args[1] == disk:
			stopped = i
		case c.Args[0] == "reset-failed" && slices.ContainsFunc(c.Args[1:], func(p string) bool { ok, _ := filepath.Match(p, disk); return ok }):
			forgotten = i
		}
	}
	if stopped < 0 || forgotten < stopped {
		t.Errorf("stopped at %d, its failure forgotten at %d", stopped, forgotten)
	}
}

// Only a node fenced for a switchover resumes, and not once the other node
// has a newer epoch (it took over).
func TestResumeAfterASwitchoverThatDidNotHappen(t *testing.T) {
	env, _ := testEnv(t)
	for _, c := range []struct {
		role, fenced string
		epoch        int64
		ok           bool
	}{
		{roleFenced, "switchover", 5, true},
		{roleFenced, "switchover", 6, false},
		{roleFenced, "replaced", 5, false},
		{roleFenced, "isolated", 5, false},
		{roleStandby, "", 5, false},
		{rolePrimary, "", 5, true},
	} {
		_ = saveMirror(env, &mirrorState{Role: c.role, Fenced: c.fenced, Epoch: 5, NodeID: "n1", Peer: &mirrorPeer{NodeID: "n2"}})
		_, err := peerResume(t.Context(), env, mustJSON(map[string]any{"epoch": c.epoch}))
		if (err == nil) != c.ok || (c.ok && currentMirror(env).Role != rolePrimary) || (!c.ok && currentMirror(env).Role != c.role) {
			t.Errorf("%+v: %v, now %s", c, err, currentMirror(env).Role)
		}
	}
}

// What a node copied as a standby long ago is never applied when it becomes
// one again.
func TestANewStandbyForgetsItsOldCopies(t *testing.T) {
	env, _ := testEnv(t)
	aside := t.TempDir()
	mirrorAs(t, env, roleFenced, "n1", "n2")
	for _, f := range []string{"snapshot.wspbak", "copied"} {
		if err := writeMirrorFile(env, f, []byte("old")); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.MkdirAll(dumpsDir(env), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dumpsDir(env), "mongodb--shop.archive.gz"), []byte("old"), 0o600); err != nil {
		t.Fatal(err)
	}
	lastDumps = time.Now()
	if err := forgetCopies(env, aside); err != nil {
		t.Fatal(err)
	}
	if hasPrimaryState(env) || copiedOnce(env) || fsx.Exists(dumpsDir(env)) || !lastDumps.IsZero() {
		t.Error("old copies still count")
	}
	if b, _ := os.ReadFile(filepath.Join(aside, "standby-dumps", "mongodb--shop.archive.gz")); string(b) != "old" {
		t.Error("they were deleted, not put aside")
	}
	if err := forgetCopies(env, aside); err != nil {
		t.Errorf("nothing to forget: %v", err)
	}
}

func TestManualPromotionBeforeTheFirstCopy(t *testing.T) {
	quietRuntime(t)
	env, _ := testEnv(t)
	env.Cfg.DBEngines = nil
	mirrorAs(t, env, roleStandby, "n2", "n1")
	if err := writeMirrorFile(env, "snapshot.wspbak", []byte("x")); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, mirrorPromote, map[string]any{"confirm": "n2"}); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "allow_unseeded") {
		t.Fatalf("half-copied sites: %v", err)
	}
}

package ops

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
)

// Both nodes name the same two addresses, whichever of them asks.
func TestMongoAddresses(t *testing.T) {
	a := &mirrorState{NodeID: "n1", Peer: &mirrorPeer{NodeID: "n2"}}
	b := &mirrorState{NodeID: "n2", Peer: &mirrorPeer{NodeID: "n1"}}
	aOwn, aPeer, err := mongoAddrs(a)
	bOwn, bPeer, err2 := mongoAddrs(b)
	if err != nil || err2 != nil || aOwn != bPeer || aPeer != bOwn || aOwn == aPeer {
		t.Fatalf("%s %s / %s %s (%v %v)", aOwn, aPeer, bOwn, bPeer, err, err2)
	}
	if mongoSetKey(a) != mongoSetKey(b) || len(mongoSetKey(a)) < 32 {
		t.Error("the members' key differs, or is too short")
	}
	if _, _, err := mongoAddrs(&mirrorState{NodeID: "n1"}); err == nil {
		t.Error("an address without a peer")
	}
}

func TestParseMongoState(t *testing.T) {
	s, err := parseMongoState("2\t1\t1.5\n")
	if err != nil || s.state != 2 || !s.sourceUp || s.lag != 1.5 {
		t.Fatalf("%+v %v", s, err)
	}
	for _, bad := range []string{"", "x\t1\t0", "MongoServerError: no"} {
		if _, err := parseMongoState(bad); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

// A dedicated MariaDB carries the replication settings only in a mirror,
// read-only as the standby's, and one setting of each.
func TestInstanceMirrorConf(t *testing.T) {
	env, _ := testEnv(t)
	i := dbInstance{ID: 4, Engine: "mariadb", Domain: "a.example.com", MemoryMB: 256}
	if c := mariadbInstanceConf(env, i); strings.Contains(c, "server_id") {
		t.Errorf("replication outside a mirror:\n%s", c)
	}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	if c := mariadbInstanceConf(env, i); !strings.Contains(c, "read_only = ON") {
		t.Errorf("a replica that takes writes:\n%s", c)
	}
	if err := os.MkdirAll(env.Cfg.DBInstancesConf, 0o755); err != nil {
		t.Fatal(err)
	}
	for _, replica := range []bool{true, false} {
		if _, err := setInstanceConf(env, i, replica); err != nil {
			t.Fatal(err)
		}
		b, _ := os.ReadFile(i.mariadbConf(env))
		if strings.Count(string(b), "server_id") != 1 || strings.Contains(string(b), "read_only = ON") != replica || !strings.Contains(string(b), "[client]") {
			t.Errorf("replica %v:\n%s", replica, b)
		}
	}
	mirrorAs(t, env, rolePrimary, "n2", "n1")
	if changed, err := setInstanceConf(env, i, false); err != nil || changed {
		t.Errorf("the primary's own configuration differs from the promoted one: %v %v", changed, err)
	}
}

// The tunnels lead to a dedicated server's socket, to nothing else.
func TestStreamTunnelTargets(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.DBEngines = []string{"mongodb"}
	for _, i := range []dbInstance{{ID: 4, Engine: "mariadb"}, {ID: 5, Engine: "postgresql"}} {
		if err := saveDBInstance(env, i); err != nil {
			t.Fatal(err)
		}
	}
	for target, want := range map[string]string{
		"mongodb":    "127.0.0.1:27017",
		"instance:4": filepath.Join(env.Cfg.DBInstancesRun, "4", "mysqld.sock"),
		"instance:5": filepath.Join(env.Cfg.DBInstancesRun, "5", ".s.PGSQL.6005"),
	} {
		if _, addr, err := tunnelTarget(env, target); err != nil || addr != want {
			t.Errorf("%s: %s %v", target, addr, err)
		}
	}
	for _, bad := range []string{"instance:6", "instance:../4", "instance:"} {
		if _, _, err := tunnelTarget(env, bad); err == nil {
			t.Errorf("%s accepted", bad)
		}
	}
}

// A promotion uses the replica or the dumps, whichever is newer.
func TestStreamInPlace(t *testing.T) {
	env, _ := testEnv(t)
	dump := filepath.Join(t.TempDir(), "mongodb--shop.archive.gz")
	if streamInPlace(env, "mongodb", nil) {
		t.Error("a replica that was never complete")
	}
	if err := writeMirrorFile(env, "seeded-mongodb", []byte("x\n")); err != nil {
		t.Fatal(err)
	}
	if !streamInPlace(env, "mongodb", []string{dump}) {
		t.Error("no dump: the replica")
	}
	if err := os.WriteFile(dump, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	at := func(d time.Duration) {
		if err := os.Chtimes(dump, time.Now().Add(d), time.Now().Add(d)); err != nil {
			t.Fatal(err)
		}
	}
	if at(-time.Minute); !streamInPlace(env, "mongodb", []string{dump}) {
		t.Error("an older dump wins")
	}
	if at(time.Minute); streamInPlace(env, "mongodb", []string{dump}) {
		t.Error("a replica broken before the dump wins")
	}
}

// Dumps are taken only of what no working replica holds, and the old ones
// go: a promotion must not put them over newer data.
func TestReplicatedDatabasesAreNotDumped(t *testing.T) {
	env, dr := testEnv(t)
	quietRuntime(t)
	env.Cfg.DBEngines = []string{"mongodb"}
	if err := os.MkdirAll(dumpsDir(env), 0o700); err != nil {
		t.Fatal(err)
	}
	old := filepath.Join(dumpsDir(env), "mongodb--shop.archive.gz")
	if err := os.WriteFile(old, []byte("old"), 0o600); err != nil {
		t.Fatal(err)
	}
	man := serverManifest{Databases: []dbRef{{Engine: "mongodb", Name: "shop"}}}
	mirrorRuntime.layer("dumps", nil, "", nil)
	dumpOthers(t.Context(), env, man, func(dbRef) bool { return true })
	if fsx.Exists(old) || mirrorRuntime.Layers["dumps"] != nil || len(dr.Calls()) != 0 {
		t.Errorf("dump kept %v, layer %v, calls %v", fsx.Exists(old), mirrorRuntime.Layers["dumps"], dr.Calls())
	}
}

// The promoted replica takes writes in place: its folder is not touched, no
// dump is read, and its configuration is not read-only after a restart.
func TestPromotionTakesAReplicaOverInPlace(t *testing.T) {
	env, dr := testEnv(t)
	quietRuntime(t)
	env.Cfg.DBEngines = []string{"mariadb"}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	i := dbInstance{ID: 4, Engine: "mariadb", Domain: "a.example.com", MemoryMB: 256, Databases: []string{"shop"}}
	if err := saveDBInstance(env, i); err != nil {
		t.Fatal(err)
	}
	for _, d := range []string{i.home(env), env.Cfg.DBInstancesConf} {
		if err := os.MkdirAll(d, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	if err := writeMirrorFile(env, "seeded-instance-4", []byte("x\n")); err != nil {
		t.Fatal(err)
	}
	rep := &RestoreReport{}
	got := promoteStreams(t.Context(), env, rep)
	if len(rep.Problems) != 0 || !got.instances[4] {
		t.Fatalf("%+v %+v", got, rep)
	}
	if b, _ := os.ReadFile(i.mariadbConf(env)); strings.Contains(string(b), "read_only = ON") {
		t.Error("read-only after the next start")
	}
	if fsx.Exists(seededMark(env, instanceMark(4))) {
		t.Error("the primary still takes itself for a replica")
	}
	users := t.TempDir()
	if err := os.WriteFile(filepath.Join(users, "instance-4-users.sql"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	done := rebuildInstances(t.Context(), env, users, []string{"mariadb/shop"}, got.instances, rep)
	if len(rep.Problems) != 0 || !done["mariadb/shop"] || !fsx.Exists(i.home(env)) {
		t.Errorf("set up again: %+v %v", rep, done)
	}
	if slices.ContainsFunc(dr.Calls(), func(c executor.Call) bool { return c.Name == "mariadb-install-db" }) {
		t.Error("the server was built again")
	}
}

// MongoDB's own first copy: a planned switchover waits for it; an outage
// does not (there are dumps).
func TestAFirstMongoCopyHoldsAPlannedSwitchover(t *testing.T) {
	env, _ := testEnv(t)
	quietRuntime(t)
	env.Cfg.DBEngines = []string{"mongodb"}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	if err := writeMirrorFile(env, mongoSeedMark, []byte("x\n")); err != nil {
		t.Fatal(err)
	}
	if got := seedingReplicas(env); !slices.Equal(got, []string{"mongodb"}) {
		t.Errorf("planned: %v", got)
	}
	if got := unseededReplicas(env); len(got) != 0 {
		t.Errorf("outage: %v", got)
	}
}

// Replicas the standby has not looked at yet are not taken for copied.
func TestStreamsNotCopiedYetHoldASwitchover(t *testing.T) {
	env, _ := testEnv(t)
	quietRuntime(t)
	mirrorRuntime.Peer = &helloInfo{DBEngines: []string{"mongodb"}, Continuous: true, Instances: 1}
	got := strings.Join(copyProblems(env, time.Time{}), "; ")
	if !strings.Contains(got, "mongodb: not copied yet") || !strings.Contains(got, "instances: not copied yet") {
		t.Error(got)
	}
	mirrorRuntime.Peer.Continuous = false // an older primary: dumps only
	if got := strings.Join(copyProblems(env, time.Time{}), "; "); strings.Contains(got, "mongodb") || strings.Contains(got, "instances") {
		t.Error(got)
	}
}

// Filling a dedicated server does not hold the sync cycle; a promotion ends
// it; the next try says why the last one failed.
func TestInstanceSeedsRunBesideTheCycle(t *testing.T) {
	env, dr := testEnv(t)
	quietRuntime(t)
	mirrorAs(t, env, roleStandby, "n2", "n1")
	wait := instanceSeedWait
	instanceSeedWait = 20 * time.Millisecond
	t.Cleanup(func() { instanceSeedWait = wait })
	s := &instanceSeeder{failed: map[int]string{}}
	block := make(chan struct{})
	dr.Responder = func(executor.Call) (executor.Result, error) { <-block; return executor.Result{}, nil }
	i := dbInstance{ID: 4, Engine: "mariadb", Domain: "a.example.com", MemoryMB: 256}
	st := currentMirror(env)
	s.id, s.done, s.cancel = 4, make(chan struct{}), func() {} // under way
	if err := s.start(t.Context(), env, st, i, "web_a", 17500); err == nil || !strings.Contains(err.Error(), "first copy is running") {
		t.Errorf("the cycle waits: %v", err)
	}
	other := i
	other.ID = 5
	if err := s.start(t.Context(), env, st, other, "web_a", 17501); err == nil || !strings.Contains(err.Error(), "another") {
		t.Errorf("two at a time: %v", err)
	}
	cancelled := false
	done := s.done
	s.cancel = func() { cancelled = true; close(done) }
	s.stop()
	if !cancelled {
		t.Error("a promotion does not end the seed")
	}
	close(block)
	s.id, s.failed[4] = 0, "no space left on device"
	// (No primary to seed from in a test: this try fails too.)
	if err := s.start(t.Context(), env, st, i, "web_a", 17500); err == nil || !strings.Contains(err.Error(), "no space left") {
		t.Errorf("the reason is lost: %v", err)
	}
	s.stop()
}

// A node that must stop serving takes its sites off before it turns to
// servers that may take long to answer.
func TestTheFenceTakesTheSitesOffFirst(t *testing.T) {
	env, dr := testEnv(t)
	quietRuntime(t)
	env.Cfg.DBEngines = []string{"mongodb"}
	mirrorAs(t, env, rolePrimary, "n1", "n2")
	for _, d := range []string{env.Cfg.ProxySitesDir, filepath.Dir(mongoDropIn(env))} {
		if err := os.MkdirAll(d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	edge := filepath.Join(env.Cfg.ProxySitesDir, "a.example.com.caddy")
	for _, f := range []string{edge, mongoDropIn(env)} {
		if err := os.WriteFile(f, nil, 0o644); err != nil {
			t.Fatal(err)
		}
	}
	asked := false
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "mongosh" {
			asked = true
			if fsx.Exists(edge) {
				t.Error("MongoDB is asked while the sites are still served")
			}
		}
		return executor.Result{}, nil
	}
	if err := fenceLocal(t.Context(), env, "replaced"); err != nil {
		t.Fatal(err)
	}
	if !asked {
		t.Error("MongoDB was not told to refuse writes")
	}
}

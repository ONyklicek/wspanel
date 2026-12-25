package ops

import (
	"context"
	"encoding/hex"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
)

// After a promotion a site's dedicated server is set up here again: its
// accounts from the primary, its data from the dump, what was here before
// aside; one the primary deleted meanwhile does not come back.
func TestPromotionRebuildsDedicatedServers(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb"}
	if _, err := call(t, env, siteCreate, map[string]any{"domain": "a.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, err := loadSite(env, "a.example.com")
	if err != nil {
		t.Fatal(err)
	}
	i := dbInstance{ID: 4, Engine: "mariadb", Domain: "a.example.com", SiteUser: l.User, MemoryMB: 256, Databases: []string{"shop"}}
	gone := dbInstance{ID: 5, Engine: "mariadb", Domain: "a.example.com", SiteUser: l.User, MemoryMB: 256, Databases: []string{"dropped"}}
	for _, x := range []dbInstance{i, gone} {
		if err := saveDBInstance(env, x); err != nil {
			t.Fatal(err)
		}
	}
	must := func(err error) {
		t.Helper()
		if err != nil {
			t.Fatal(err)
		}
	}
	must(os.MkdirAll(i.dataDir(env), 0o700))
	must(os.WriteFile(filepath.Join(i.dataDir(env), "ibdata1"), []byte("old"), 0o600))
	users := t.TempDir()
	must(os.WriteFile(filepath.Join(users, "instance-4-users.sql"), []byte("CREATE USER shop"), 0o600))

	// Without the dump nothing is touched.
	rep := &RestoreReport{}
	rebuildInstances(t.Context(), env, users, []string{"mariadb/shop"}, nil, rep)
	if len(rep.Problems) != 1 || !fsx.Exists(filepath.Join(i.dataDir(env), "ibdata1")) {
		t.Fatalf("no dump: %+v", rep)
	}
	if fsx.Exists(dbInstancePath(env, 5)) {
		t.Error("a server deleted on the primary is still listed")
	}

	must(os.MkdirAll(dumpsDir(env), 0o700))
	f, err := os.Create(filepath.Join(dumpsDir(env), "mariadb--shop.sql.gz"))
	must(err)
	must(saveDump(f, strings.NewReader("INSERT the rows"), ".sql.gz", false))
	must(f.Close())
	rep = &RestoreReport{}
	done := rebuildInstances(t.Context(), env, users, []string{"mariadb/shop"}, nil, rep)
	if len(rep.Problems) != 0 || !done["mariadb/shop"] {
		t.Fatalf("%+v %v", rep, done)
	}
	if b, _ := os.ReadFile(filepath.Join(i.home(env)+".before-promotion", "data", "ibdata1")); string(b) != "old" {
		t.Error("the node's old data were not kept aside")
	}
	var order []string
	for _, c := range dr.Calls() {
		switch {
		case c.Name == "mariadb-install-db":
			order = append(order, "install")
		case c.Name == "mariadb" && c.Stdin == "CREATE USER shop":
			order = append(order, "users")
		case c.Name == "mariadb" && c.Stdin == "INSERT the rows":
			if !slices.ContainsFunc(c.Args, func(a string) bool { return strings.Contains(a, i.runDir(env)) }) {
				t.Errorf("restored into another server: %v", c.Args)
			}
			order = append(order, "data")
		}
	}
	if !slices.Equal(order, []string{"install", "users", "data"}) {
		t.Errorf("order: %v", order)
	}
	// And the shared server does not get a second copy.
	n := len(dr.Calls())
	restoreMirrorDumps(t.Context(), env, done, false, rep)
	if len(dr.Calls()) != n {
		t.Errorf("restored twice: %v", dr.Calls()[n:])
	}
}

// Nobody may write any more when the last position is read: a position that
// still moves, or a server that is not read-only, stops the switchover.
func TestLastPositionsWaitUntilNobodyWrites(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines, env.Cfg.DryRun = []string{"mariadb"}, false
	answers := []string{"0\t0-1-5", "1\t0-1-6", "1\t0-1-7", "1\t0-1-7"}
	n := 0
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "mariadb" && strings.Contains(c.Stdin, "gtid_binlog_pos") {
			n++
			return executor.Result{Stdout: answers[min(n, len(answers))-1] + "\n"}, nil
		}
		return executor.Result{}, nil
	}
	p, err := lastPositions(t.Context(), env)
	if err != nil || p.MariaDB != "0-1-7" || n != 4 {
		t.Fatalf("%+v %v after %d reads", p, err, n)
	}
	answers, n = []string{"0\t0-1-5"}, 0
	if _, err := lastPositions(t.Context(), env); err == nil {
		t.Error("a server that still takes writes passes")
	}
}

// The state of the other server must not lock the agent out of the MongoDB
// that runs here; a server without one takes the password over.
func TestRestoredStateKeepsThisMongoAdministrator(t *testing.T) {
	src, _ := testEnv(t)
	src.Cfg.DBEngines = nil
	must := func(err error) {
		t.Helper()
		if err != nil {
			t.Fatal(err)
		}
	}
	must(os.MkdirAll(src.Cfg.StateDir, 0o700))
	must(os.WriteFile(mongoAdminPath(src), []byte("theirs"), 0o600))
	b, err := makeServerArchive(t.Context(), src, t.TempDir(), "snapshot-", true)
	must(err)
	hexKey, err := RecoveryKey(src)
	must(err)
	key, err := hex.DecodeString(strings.TrimSpace(hexKey))
	must(err)
	for _, own := range []string{"ours", ""} {
		_ = os.Remove(mongoAdminPath(src))
		want := "theirs"
		if own != "" {
			want = own
			must(os.WriteFile(mongoAdminPath(src), []byte(own), 0o600))
		}
		if _, _, err := restoreServerStateWith(t.Context(), src, b.Path, key, restoreOpts{}); err != nil {
			t.Fatal(err)
		}
		if got, _ := os.ReadFile(mongoAdminPath(src)); string(got) != want {
			t.Errorf("password here %q: now %q", own, got)
		}
	}
}

// A dedicated server that hangs while stopping holds the takeover up for a
// minute at most, and its folder is not touched while it still runs.
func TestAHangingInstanceIsKilledBeforeItsFolderMoves(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DryRun = false
	i := dbInstance{ID: 4, Engine: "mariadb"}
	killed, dies := false, true
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch {
		case c.Name == "systemctl" && c.Args[0] == "kill":
			killed = true
		case c.Name == "systemctl" && c.Args[0] == "show":
			state := "deactivating"
			if killed && dies {
				state = "failed"
			}
			return executor.Result{Stdout: "Id=" + i.unit() + "\nActiveState=" + state + "\nSubState=x\n"}, nil
		}
		return executor.Result{}, nil
	}
	if err := stopInstance(t.Context(), env, i); err != nil || !killed {
		t.Fatalf("%v, killed %v", err, killed)
	}
	dies = false
	ctx, cancel := context.WithTimeout(t.Context(), time.Second)
	defer cancel()
	if err := stopInstance(ctx, env, i); err == nil {
		t.Error("a server that still runs passes for stopped")
	}
}

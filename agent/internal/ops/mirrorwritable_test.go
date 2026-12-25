package ops

import (
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/executor"
)

// startingDB: a MariaDB that refuses connections at first, and then starts
// read-only until it is told otherwise.
type startingDB struct {
	executor.DryRun
	down     int
	writable bool
}

func (d *startingDB) RunIO(_ context.Context, in io.Reader, out io.Writer, _ string, _ ...string) (executor.Result, error) {
	q, _ := io.ReadAll(in)
	if d.down > 0 {
		d.down--
		return executor.Result{}, errors.New("can't connect")
	}
	if strings.Contains(string(q), "read_only = OFF") {
		d.writable = true
	}
	if strings.Contains(string(q), "SELECT @@read_only") {
		v := "1"
		if d.writable {
			v = "0"
		}
		_, _ = io.WriteString(out, v+"\n")
	}
	return executor.Result{}, nil
}

func TestSitesWaitForADatabaseThatIsStillStarting(t *testing.T) {
	env := &Env{Cfg: config.Config{DBEngines: []string{"mariadb"}}}
	wait, every := writableWait, writableEvery
	t.Cleanup(func() { writableWait, writableEvery = wait, every })
	writableWait, writableEvery = 5*time.Second, time.Millisecond

	db := &startingDB{down: 5}
	env.Exec = db
	databasesWritable(context.Background(), env)
	if !db.writable {
		t.Fatal("went on before the database took writes")
	}

	// One that never comes up does not keep the sites down for good.
	writableWait = 20 * time.Millisecond
	env.Exec = &startingDB{down: 1 << 30}
	done := make(chan struct{})
	go func() { databasesWritable(context.Background(), env); close(done) }()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("waits for ever")
	}
}

// fencedMeanwhile: a database whose first answer comes after the other node
// took over.
type fencedMeanwhile struct {
	executor.DryRun
	during func()
	calls  []string
}

func (d *fencedMeanwhile) RunIO(ctx context.Context, in io.Reader, out io.Writer, name string, args ...string) (executor.Result, error) {
	if in != nil {
		q, _ := io.ReadAll(in)
		d.calls = append(d.calls, string(q))
		if d.during != nil {
			d.during()
			d.during = nil
		}
	}
	return executor.Result{}, nil
}

func TestATakeoverDuringTheWaitKeepsTheFence(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb"}
	if err := os.MkdirAll(env.Cfg.ProxySitesDir, 0o755); err != nil {
		t.Fatal(err)
	}
	edge := filepath.Join(env.Cfg.ProxySitesDir, "shop.example.com.caddy")
	if err := os.WriteFile(edge, []byte("shop.example.com {}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := saveMirror(env, &mirrorState{Role: rolePrimary, NodeID: "n1", Epoch: 3}); err != nil {
		t.Fatal(err)
	}
	if err := fenceLocal(context.Background(), env, "isolated"); err != nil {
		t.Fatal(err)
	}
	db := &fencedMeanwhile{during: func() {
		_, _ = updateMirror(env, func(s *mirrorState) error {
			s.Fenced, s.Since = "replaced", time.Now().UTC().Add(time.Second)
			return nil
		})
	}}
	env.Exec = db
	if err := unfenceToPrimary(context.Background(), env, serveDecision{currentMirror(env), time.Now(), nil}); !errors.Is(err, errFenceStays) {
		t.Errorf("served over a new fence: %v", err)
	}
	if st := currentMirror(env); st.Role != roleFenced || st.Fenced != "replaced" {
		t.Errorf("state: %s %s", st.Role, st.Fenced)
	}
	if _, err := os.Stat(edge); err == nil {
		t.Error("the site is on the edge")
	}
	if !mirrorSuppressesSites(env) {
		t.Error("the fence's marker is gone")
	}
	if last := db.calls[len(db.calls)-1]; !strings.Contains(last, "read_only = ON") {
		t.Errorf("the database was left open: %q", last)
	}
}

// The other node was asked a while ago: it is asked again, and its silence
// is not a yes.
func TestAnOldDecisionToServeIsMadeAgain(t *testing.T) {
	for _, yes := range []bool{true, false} {
		env, _ := testEnv(t)
		if err := saveMirror(env, &mirrorState{Role: roleFenced, Fenced: "isolated", NodeID: "n1", Epoch: 3}); err != nil {
			t.Fatal(err)
		}
		asked := 0
		err := unfenceToPrimary(context.Background(), env, serveDecision{currentMirror(env), time.Now().Add(-time.Minute),
			func(context.Context) bool { asked++; return yes }})
		if asked != 1 || (err == nil) != yes || (currentMirror(env).Role == rolePrimary) != yes {
			t.Errorf("answer %v: asked %d, %v, %s", yes, asked, err, currentMirror(env).Role)
		}
	}

	// A decision about a fence that is another one by now.
	env, _ := testEnv(t)
	if err := saveMirror(env, &mirrorState{Role: roleFenced, Fenced: "replaced", NodeID: "n1", Epoch: 4}); err != nil {
		t.Fatal(err)
	}
	old := &mirrorState{Role: roleFenced, Fenced: "isolated", NodeID: "n1", Epoch: 3}
	if err := unfenceToPrimary(context.Background(), env, serveDecision{old, time.Now(), nil}); !errors.Is(err, errFenceStays) {
		t.Errorf("an old fence was lifted: %v", err)
	}
	if (peerStillStands(env, old))(context.Background()) {
		t.Error("a node that does not answer counts as a yes")
	}
}

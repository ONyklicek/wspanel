package ops

import (
	"context"
	"errors"
	"io"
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

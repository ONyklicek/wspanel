package ops

import (
	"context"
	"encoding/json"
	"os"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

// Whether this server is being updated, starts after a restart or changes its
// role in a mirror, or did a moment ago: what stops and starts meanwhile is no
// problem to report. The panel asks (sys.updating),
// and the other node of a mirror is told in the hello.

// updateSettles: afterwards the replicas reconnect and the checks come round.
const updateSettles = 5 * time.Minute

// dpkgLog changes with every package installed, whoever did it (the panel,
// the daily security updates, an administrator in a terminal).
var dpkgLog = "/var/log/dpkg.log"

var updatingSeen struct {
	mu  sync.Mutex
	at  time.Time
	yes bool
}

func sysUpdating(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	return map[string]any{"updating": updating(ctx, env)}, nil
}

// updating: asked at most every ten seconds, the mirror's hello comes often.
func updating(ctx context.Context, env *Env) bool {
	s := &updatingSeen
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.at.IsZero() || time.Since(s.at) > 10*time.Second {
		ctx, cancel := context.WithTimeout(ctx, 2*time.Second)
		defer cancel()
		s.yes, s.at = readUpdating(ctx, env), time.Now()
	}
	return s.yes
}

func readUpdating(ctx context.Context, env *Env) bool {
	up := uptimeSeconds()
	if up > 0 && up < updateSettles.Seconds() || mirrorRuntime.currentAction() != "" {
		return true
	}
	if st := currentMirror(env); st.Role != roleNone && time.Since(st.Since) < updateSettles {
		return true
	}
	if fi, err := os.Stat(dpkgLog); err == nil && time.Since(fi.ModTime()) < updateSettles {
		return true
	}
	if res, err := env.Exec.Run(ctx, "systemctl", "list-units", "--plain", "--no-legend", "--no-pager", upgradeUnit, "wspanel-upgrade-*.service", "apt-daily-upgrade.service"); err == nil {
		for _, line := range strings.Split(res.Stdout, "\n") {
			// unit, loaded, active, sub: a finished wspanel-upgrade stays active (exited).
			if f := strings.Fields(line); len(f) >= 4 && (f[2] == "activating" || f[3] == "running") {
				return true
			}
		}
	}
	res, err := env.Exec.Run(ctx, "systemctl", "show", "-p", "ExecMainExitTimestampMonotonic", "--value", upgradeUnit)
	if err != nil {
		return false
	}
	ended, _ := strconv.ParseInt(strings.TrimSpace(res.Stdout), 10, 64)
	return ended > 0 && up > 0 && up-float64(ended)/1e6 < updateSettles.Seconds()
}

// leaving: this server shuts down or restarts, by a command.
var leaving atomic.Bool

// MirrorGoodbye: an agent that ends because its server shuts down or restarts
// says so to the other node, which then does not report it as gone at once.
// (Whether it takes over is not changed by it, only that it was no outage.)
func MirrorGoodbye(env *Env) {
	st := currentMirror(env)
	if env.Cfg.DryRun || st.Peer == nil {
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	// Its exit status is not zero then: the word is what counts.
	if res, _ := env.Exec.Run(ctx, "systemctl", "is-system-running"); strings.TrimSpace(res.Stdout) != "stopping" {
		return
	}
	leaving.Store(true) // also in what the other node still asks
	_ = peerCall(ctx, env, "hello", localHello(env), nil)
}

// peerSettles: the other node said it is being updated or restarts.
func peerSettles(said helloInfo) {
	m := mirrorRuntime
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.Peer != nil && m.Peer.NodeID == said.NodeID {
		them := *m.Peer
		them.Updating, them.Leaving = true, said.Leaving
		m.Peer = &them
	}
}

// peerLeft: the other node went down by a command, it did not fail.
func peerLeft() bool {
	m := mirrorRuntime
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.Peer != nil && m.Peer.Leaving
}

package ops

import (
	"context"
	"io"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Whether the standby could take over now. It alone knows; its hello tells
// the primary, so both panels say it before anybody starts a switchover that
// would be refused.

const (
	blockFirstSync = "first_sync" // no copy of the primary's state yet
	blockSeed      = "seed"       // a replica does not hold all its data
	blockAction    = "action"     // another change of role runs
	blockCopy      = "copy"       // something is not copied, or a replica is behind
)

type switchBlock struct {
	Code   string `json:"code"`
	Engine string `json:"engine,omitempty"` // seed: mariadb | postgresql | mongodb | instances
	// Since and Bytes: a seed under way (when it began, what has come).
	// Without them it waits for its turn, or failed and is tried again.
	Since time.Time `json:"since,omitzero"`
	Bytes int64     `json:"bytes,omitempty"`
	Error string    `json:"error,omitempty"` // why the last try failed
}

type switchReadiness struct {
	Ready  bool          `json:"ready"`
	Blocks []switchBlock `json:"blocks"`
}

// standbyReadiness: nil when this node is not a standby, or has not heard of
// the primary yet (which databases it has is not known).
func standbyReadiness(env *Env) *switchReadiness {
	if currentMirror(env).Role != roleStandby {
		return nil
	}
	m := mirrorRuntime
	m.mu.Lock()
	known, busy := m.Peer != nil, m.Switching || m.Action != ""
	failed := map[string]string{}
	for k, l := range m.Layers {
		if !l.OK {
			failed[k] = l.Error
		}
	}
	m.mu.Unlock()
	if !known {
		return nil
	}
	r := &switchReadiness{Blocks: []switchBlock{}}
	if busy {
		r.Blocks = append(r.Blocks, switchBlock{Code: blockAction})
	}
	if !hasPrimaryState(env) {
		r.Blocks = append(r.Blocks, switchBlock{Code: blockFirstSync, Error: failed["state"]})
	}
	for _, e := range seedingReplicas(env) {
		b := switchBlock{Code: blockSeed, Engine: e}
		if s := seeds.get(e); s != nil {
			b.Since, b.Bytes = s.since, s.bytes.Load()
		} else {
			b.Error = failed[e]
		}
		r.Blocks = append(r.Blocks, b)
	}
	if len(r.Blocks) == 0 {
		for _, p := range append(copyProblems(env, time.Time{}), replicasBehind()...) {
			r.Blocks = append(r.Blocks, switchBlock{Code: blockCopy, Error: p})
		}
	}
	r.Ready = len(r.Blocks) == 0
	return r
}

// copyStatus is the standby's sync as the primary shows it.
type copyStatus struct {
	Layers   map[string]layerStatus `json:"layers"`
	Syncing  bool                   `json:"syncing"`
	LastSync time.Time              `json:"last_sync,omitzero"`
	KVUp     map[string]bool        `json:"kv_up,omitempty"` // domains whose Valkey/Redis replica is connected
}

// helloErrorMax: a layer's error goes along with every hello; what does not
// fit is in the standby's own panel.
const helloErrorMax = 1000

// standbyCopy: nil when this node is not a standby.
func standbyCopy(env *Env) *copyStatus {
	if currentMirror(env).Role != roleStandby {
		return nil
	}
	m := mirrorRuntime
	m.mu.Lock()
	defer m.mu.Unlock()
	c := &copyStatus{Layers: map[string]layerStatus{}, Syncing: m.Syncing, LastSync: m.LastSync, KVUp: m.kvUp}
	for k, l := range m.Layers {
		s := *l
		if len(s.Error) > helloErrorMax {
			s.Error = strings.ToValidUTF8(s.Error[:helloErrorMax], "") + "…"
		}
		c.Layers[k] = s
	}
	return c
}

func hasPrimaryState(env *Env) bool { return fsx.Exists(mirrorFile(env, "snapshot.wspbak")) }

// refusal: the error a switchover to a standby that is not ready ends with.
// A block that may pass within seconds (blockCopy) refuses nothing: the
// switchover itself checks the copy again before the primary stops.
func (r *switchReadiness) refusal() error {
	if r == nil || r.Ready {
		return nil
	}
	var seeding []string
	for _, b := range r.Blocks {
		switch b.Code {
		case blockFirstSync:
			return errNoPrimaryState()
		case blockAction:
			return errRoleChanging()
		case blockSeed:
			seeding = append(seeding, b.Engine)
		}
	}
	if len(seeding) == 0 {
		return nil
	}
	return errSeeding(seeding)
}

func errNoPrimaryState() error {
	return protocol.Conflict("this standby has no copy of the primary's state yet (the first sync has not finished)")
}

func errRoleChanging() error { return protocol.Conflict("another change of role is running") }

func errSeeding(engines []string) error {
	return protocol.Conflict("the standby's replica of " + strings.Join(engines, ", ") + " is being seeded from the primary: switch over once the seed is done")
}

// ---------------------------------------------------------------- progress

// seedRun is a replica being filled.
type seedRun struct {
	since time.Time
	bytes atomic.Int64
}

// seedRuns: the seeds under way, by engine.
type seedRuns struct {
	mu   sync.Mutex
	runs map[string]*seedRun
}

var seeds = &seedRuns{runs: map[string]*seedRun{}}

func (s *seedRuns) get(engine string) *seedRun {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.runs[engine]
}

// begin: the engine's seed runs until the returned function is called.
func (s *seedRuns) begin(engine string) (*seedRun, func()) {
	run := &seedRun{since: time.Now().UTC()}
	s.mu.Lock()
	defer s.mu.Unlock()
	s.runs[engine] = run
	return run, func() {
		s.mu.Lock()
		defer s.mu.Unlock()
		delete(s.runs, engine)
	}
}

// reader counts what passes through.
func (r *seedRun) reader(in io.Reader) io.Reader { return &seedReader{in, &r.bytes} }

type seedReader struct {
	io.Reader
	n *atomic.Int64
}

func (c *seedReader) Read(p []byte) (int, error) {
	n, err := c.Reader.Read(p)
	c.n.Add(int64(n))
	return n, err
}

// watchDir measures a directory another program fills, until ctx ends.
func (r *seedRun) watchDir(ctx context.Context, dir string, every time.Duration) {
	t := time.NewTicker(every)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			r.bytes.Store(dirSize(dir))
		}
	}
}

// peerNotReady: what the standby's hello says against a switchover (nil from
// an agent that does not report it: the standby itself refuses then).
func peerNotReady(them *helloInfo) error {
	if them == nil || them.Readiness == nil {
		return nil
	}
	return them.Readiness.refusal()
}

package ops

import (
	"bufio"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A planned switchover loses nothing, or it does not happen. The copy is
// proven twice: before the primary stops (whatever is wrong costs no outage
// then) and after it took its last write. Anything that cannot be proven
// ends the switchover and the primary serves on.

const (
	// Both together stay under the 30 minutes the primary waits for the
	// answer (peerSend).
	switchPrepareTimeout = 12 * time.Minute
	switchCatchUpTimeout = 10 * time.Minute
	// switchMaxLag: how far behind a replica may be when the primary stops.
	switchMaxLag = 30.0
)

// copyLayers: the layers that hold data or what serving it needs. "version",
// "settings" and "vip" say something about the pair, not about the copy.
var copyLayers = []string{"state", "accounts", "software", "sites", "mail", "mariadb", "postgresql", "mongodb", "instances", "dumps", "kv"}

// copyProblems: what keeps the copy from being complete. Every layer a sync
// cycle checks must be in order and checked since then (zero: whenever).
func copyProblems(env *Env, since time.Time) []string {
	m := mirrorRuntime
	m.mu.Lock()
	defer m.mu.Unlock()
	need := []string{"state", "accounts", "software", "sites"}
	if m.Peer != nil {
		if m.Peer.Mail {
			need = append(need, "mail")
		}
		for _, e := range []string{"mariadb", "postgresql"} {
			if slices.Contains(m.Peer.DBEngines, e) {
				need = append(need, e)
			}
		}
		if m.Peer.Continuous && slices.Contains(m.Peer.DBEngines, "mongodb") {
			need = append(need, "mongodb")
		}
		if m.Peer.Continuous && m.Peer.Instances > 0 {
			need = append(need, "instances")
		}
	}
	var out []string
	for _, k := range copyLayers {
		l := m.Layers[k]
		switch {
		case l == nil && slices.Contains(need, k):
			out = append(out, k+": not copied yet")
		case l == nil:
		case !l.OK:
			out = append(out, k+": "+l.Error)
		case l.At.Before(since):
			out = append(out, k+": not checked by the last sync")
		}
	}
	return out
}

// replicasBehind: replicas too far behind to stop the primary for.
func replicasBehind() []string {
	m := mirrorRuntime
	m.mu.Lock()
	defer m.mu.Unlock()
	var out []string
	for _, e := range []string{"mariadb", "postgresql", "mongodb", "instances"} {
		if l := m.Layers[e]; l != nil && l.Lag != nil && *l.Lag > switchMaxLag {
			out = append(out, fmt.Sprintf("%s: %.0f s behind the primary", e, *l.Lag))
		}
	}
	return out
}

// fullCycle: one sync cycle with everything in it, also what a regular one
// takes only every few minutes, and proof that all of it arrived.
func fullCycle(ctx context.Context, env *Env) error {
	stopSyncCycle()
	select {
	case syncRunning <- struct{}{}:
	case <-time.After(2 * time.Minute):
		return errors.New("a sync cycle did not stop")
	case <-ctx.Done():
		return ctx.Err()
	}
	defer func() { <-syncRunning }()
	start := time.Now().UTC()
	if err := syncCycle(ctx, env, true); err != nil {
		return err
	}
	if p := copyProblems(env, start); len(p) > 0 {
		return errors.New(strings.Join(p, "; "))
	}
	return nil
}

// prepareSwitch: the copy is complete and the replicas keep up, while the
// primary still serves. What passes by itself (a replica connecting) gets a
// few tries.
func prepareSwitch(ctx context.Context, env *Env) error {
	ctx, cancel := context.WithTimeout(ctx, switchPrepareTimeout)
	defer cancel()
	var err error
	for try := range 4 {
		if try > 0 {
			select {
			case <-ctx.Done():
				return notCopied(err)
			case <-time.After(switchRetry):
			}
		}
		if err = fullCycle(ctx, env); err == nil {
			if behind := replicasBehind(); len(behind) > 0 {
				err = errors.New(strings.Join(behind, "; "))
			}
		}
		if err == nil {
			if e := seedingReplicas(env); len(e) > 0 {
				return errSeeding(e)
			}
			return nil
		}
	}
	return notCopied(err)
}

var switchRetry = 10 * time.Second

func notCopied(err error) error {
	return protocol.Conflict("the standby's copy is not complete, nothing was switched and the primary serves on: " + err.Error())
}

// switchPositions: where the primary's data ended when it stopped.
type switchPositions struct {
	MariaDB  string           `json:"mariadb_gtid,omitempty"`
	Postgres string           `json:"postgres_lsn,omitempty"`
	KV       map[string]int64 `json:"kv_offsets,omitempty"` // site → replication offset
	MongoDB  string           `json:"mongodb_optime,omitempty"`
	// Instances: the dedicated servers' (id → GTID or LSN).
	Instances map[string]string `json:"instances,omitempty"`
}

// lastPositions: read after the fence; one that cannot be read stops the
// switchover (without it nobody knows whether the standby has everything).
func lastPositions(ctx context.Context, env *Env) (*switchPositions, error) {
	p := &switchPositions{KV: map[string]int64{}, Instances: map[string]string{}}
	// PostgreSQL takes a reloaded setting over with a delay, MariaDB's
	// read_only does not bind administrators: only a position that stands
	// still says that nobody writes.
	settled := func(read func() (string, bool, error)) (string, error) {
		last := ""
		for range 20 {
			pos, readOnly, err := read()
			if err != nil {
				return "", err
			}
			if env.Cfg.DryRun || (readOnly && pos != "" && pos == last) {
				return pos, nil
			}
			if last = pos; !readOnly {
				last = ""
			}
			select {
			case <-ctx.Done():
				return "", ctx.Err()
			case <-time.After(500 * time.Millisecond):
			}
		}
		return "", errors.New("it still takes writes, or has no position")
	}
	mariadbPos := func(m mariadb) func() (string, bool, error) {
		return func() (string, bool, error) {
			v, err := m.sql(ctx, env, "SELECT @@read_only, @@gtid_binlog_pos")
			ro, pos, _ := strings.Cut(strings.TrimSpace(v), "\t")
			return pos, ro == "1", err
		}
	}
	postgresPos := func(e postgres) func() (string, bool, error) {
		return func() (string, bool, error) {
			v, err := e.psql(ctx, env, "postgres", "SELECT current_setting('default_transaction_read_only'), pg_current_wal_lsn()")
			ro, pos, _ := strings.Cut(strings.TrimSpace(v), "|")
			return pos, ro == "on", err
		}
	}
	if slices.Contains(env.Cfg.DBEngines, "mariadb") {
		pos, err := settled(mariadbPos(mariadb{}))
		if err != nil {
			return nil, fmt.Errorf("MariaDB's last position: %w", err)
		}
		p.MariaDB = pos
	}
	if slices.Contains(env.Cfg.DBEngines, "postgresql") {
		pos, err := settled(postgresPos(postgres{}))
		if err != nil {
			return nil, fmt.Errorf("PostgreSQL's last position: %w", err)
		}
		p.Postgres = pos
	}
	// Those the standby replicates; the others it takes as fresh dumps.
	for _, i := range allDBInstances(env) {
		if !instanceIsSource(env, i) {
			continue
		}
		read := mariadbPos(mariadb{})
		switch e := i.engine(env).(type) {
		case mariadb:
			read = mariadbPos(e)
		case postgres:
			read = postgresPos(e)
		}
		pos, err := settled(read)
		if err != nil {
			return nil, fmt.Errorf("the last position of the dedicated %s server of %s: %w", i.Engine, i.Domain, err)
		}
		p.Instances[strconv.Itoa(i.ID)] = pos
	}
	if mongoIsMember(env) {
		pos, err := settled(func() (string, bool, error) { return mongoPosition(ctx, env) })
		if err != nil {
			return nil, fmt.Errorf("MongoDB's last position: %w", err)
		}
		p.MongoDB = pos
	}
	for _, st := range mirroredOnly(allSiteStates(env.Cfg)) {
		if st.Valkey == nil {
			continue
		}
		l, err := layout(env.Cfg, st)
		if err != nil {
			return nil, err
		}
		v := valkeyPaths(env, l)
		b, err := os.ReadFile(v.AuthFile)
		m := requirepassRe.FindSubmatch(b)
		if err != nil || m == nil {
			return nil, fmt.Errorf("%s of %s: no password", kvLabel(st.Valkey.server()), st.Domain)
		}
		info, err := valkeyCLIAt(ctx, env, l.User, v.Socket, string(m[1]), "INFO", "replication")
		if err != nil {
			return nil, fmt.Errorf("%s of %s: %w", kvLabel(st.Valkey.server()), st.Domain, err)
		}
		if off, ok := infoInt(info, "master_repl_offset"); ok {
			p.KV[st.Domain] = off
		} else if !env.Cfg.DryRun {
			return nil, fmt.Errorf("%s of %s: no replication offset", kvLabel(st.Valkey.server()), st.Domain)
		}
	}
	return p, nil
}

// infoInt: a number of the INFO command's answer.
func infoInt(info, key string) (int64, bool) {
	for _, line := range strings.Split(info, "\n") {
		if v, ok := strings.CutPrefix(strings.TrimSpace(line), key+":"); ok {
			n, err := strconv.ParseInt(v, 10, 64)
			return n, err == nil
		}
	}
	return 0, false
}

// kvBehind: the site whose replica here is not at the offset yet ("" none).
func kvBehind(ctx context.Context, env *Env, offsets map[string]int64) string {
	if len(offsets) == 0 {
		return ""
	}
	sites, err := snapshotSites(env)
	if err != nil {
		return err.Error()
	}
	for _, d := range sortedKeys(offsets) {
		i := slices.IndexFunc(sites, func(s siteState) bool { return s.Domain == d })
		if i < 0 {
			return d
		}
		l, err := layout(env.Cfg, sites[i])
		if err != nil {
			return d
		}
		_, conf, _, socket := kvReplicaPaths(env, l.User)
		b, _ := os.ReadFile(conf)
		m := requirepassRe.FindSubmatch(b)
		if m == nil {
			return d
		}
		info, err := valkeyCLIAt(ctx, env, l.User, socket, string(m[1]), "INFO", "replication")
		if off, ok := infoInt(info, "slave_repl_offset"); err != nil || !ok || off < offsets[d] {
			return d
		}
	}
	return ""
}

// isDataUnit: a server the standby copies from until it took over: a
// dedicated database server, a site's Valkey. A fence for a switchover
// leaves them running (nobody writes any more: the sites are stopped).
func isDataUnit(unit string) bool {
	return strings.HasPrefix(unit, "wspanel-db-") || strings.HasSuffix(unit, "-valkey.service")
}

// stopWriters: what may still write after the sites went off the edge: a
// PHP request under way, a cron task under way (its timer is stopped, the
// task is not), an open PostgreSQL transaction.
func stopWriters(ctx context.Context, env *Env) {
	_, _ = env.Exec.Run(ctx, "systemctl", "stop", "wspanel-*-cron-*.service")
	for _, v := range env.Cfg.PHPVersions {
		_, _ = env.Exec.Run(ctx, "systemctl", "restart", config.ForVersion(env.Cfg.FPMUnit, v))
	}
	// Every client, administrators too (read_only does not bind them); the
	// replication to the standby stays.
	killMariaDB := func(m mariadb) {
		out, _ := m.sql(ctx, env, "SELECT id FROM information_schema.processlist WHERE id <> CONNECTION_ID() AND command NOT IN ('Binlog Dump', 'Daemon') AND user NOT IN ('system user', 'event_scheduler')")
		for _, id := range strings.Fields(out) {
			if _, err := strconv.ParseUint(id, 10, 64); err == nil {
				_, _ = m.sql(ctx, env, "KILL "+id) // one that left meanwhile is no error
			}
		}
	}
	killPostgres := func(e postgres) {
		_, _ = e.psql(ctx, env, "postgres", "SELECT count(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()")
	}
	if slices.Contains(env.Cfg.DBEngines, "mariadb") {
		killMariaDB(mariadb{})
	}
	if slices.Contains(env.Cfg.DBEngines, "postgresql") {
		killPostgres(postgres{})
	}
	for _, i := range allDBInstances(env) {
		switch e := i.engine(env).(type) {
		case mariadb:
			killMariaDB(e)
		case postgres:
			killPostgres(e)
		}
	}
}

// resumePrimary: the switchover did not happen: the primary serves again at
// once instead of waiting out switchoverGrace (an older one does that).
func resumePrimary(ctx context.Context, env *Env) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Minute)
	defer cancel()
	if err := peerCall(ctx, env, "resume", map[string]any{"epoch": currentMirror(env).Epoch}, nil); err != nil {
		mirrorRuntime.event("warning", "přepnutí se neuskutečnilo; primár znovu převezme provoz do %s", switchoverGrace)
	}
}

// peerResume: the standby says it did not take over.
func peerResume(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Epoch int64 `json:"epoch"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		return nil, err
	}
	st := currentMirror(env)
	if st.Role == rolePrimary {
		return map[string]any{"serving": true}, nil
	}
	if st.Role != roleFenced || st.Fenced != "switchover" || p.Epoch > st.Epoch {
		return nil, errors.New("this node is not waiting for a switchover")
	}
	if err := unfenceToPrimary(context.WithoutCancel(ctx), env, serveDecision{st, time.Now(), peerStillStands(env, st)}); err != nil {
		return nil, err
	}
	return map[string]any{"serving": true}, nil
}

// ---------------------------------------------------------------- a new standby

// copiedMark: the sites' files and mail were copied completely at least once
// since this node became the standby. Without it an automatic failover would
// serve half-empty sites.
func copiedMark(env *Env) string { return mirrorFile(env, "copied") }

func copiedOnce(env *Env) bool { return fsx.Exists(copiedMark(env)) }

// forgetCopies: this node becomes a standby (again): what it copied as one
// before belongs to another time. The state and the dumps of then must not
// be what a promotion applies; they go to aside ("": next to where they
// were, under a name nothing reads; only the newest are kept there).
func forgetCopies(env *Env, aside string) error {
	lastDumps = time.Time{}
	mirrorRuntime.mu.Lock()
	mirrorRuntime.Layers = map[string]*layerStatus{}
	mirrorRuntime.mu.Unlock()
	if err := os.Remove(copiedMark(env)); err != nil && !os.IsNotExist(err) {
		return err
	}
	for _, name := range []string{"snapshot.wspbak", "dumps"} {
		src := mirrorFile(env, name)
		if !fsx.Exists(src) {
			continue
		}
		dst := src + ".old"
		if aside != "" {
			dst = filepath.Join(aside, "standby-"+name)
		}
		if err := os.RemoveAll(dst); err != nil {
			return err
		}
		if err := moveTree(src, dst); err != nil {
			return fmt.Errorf("putting the old copy aside: %w", err)
		}
	}
	return nil
}

// moveTree: moveFile, for a folder of files too.
func moveTree(src, dst string) error {
	fi, err := os.Lstat(src)
	if err != nil {
		return err
	}
	if !fi.IsDir() {
		return moveFile(src, dst)
	}
	if err := os.Mkdir(dst, 0o700); err != nil {
		return err
	}
	entries, err := os.ReadDir(src)
	if err != nil {
		return err
	}
	for _, e := range entries {
		if e.IsDir() || strings.HasPrefix(e.Name(), ".") {
			continue // an unfinished dump
		}
		if err := moveFile(filepath.Join(src, e.Name()), filepath.Join(dst, e.Name())); err != nil {
			return err
		}
	}
	return os.RemoveAll(src)
}

// ---------------------------------------------------------------- dumps

// saveDump writes a database's dump as restoreDump reads it (compressed when
// its extension says so). packed: the primary sent a gzip stream, whose
// checksum proves that all of it came; an older one sends it as it is.
func saveDump(w io.Writer, r io.Reader, ext string, packed bool) error {
	compressed := strings.HasSuffix(ext, ".gz")
	if packed {
		var src io.Reader = r
		if compressed {
			src = io.TeeReader(r, w)
		}
		br := bufio.NewReader(src)
		gz, err := gzip.NewReader(br)
		if err != nil {
			return fmt.Errorf("the dump is not complete: %w", err)
		}
		gz.Multistream(false)
		out := w
		if compressed {
			out = io.Discard
		}
		if _, err := io.Copy(out, gz); err != nil {
			return fmt.Errorf("the dump is not complete: %w", err)
		}
		return gz.Close()
	}
	n := int64(0)
	var err error
	if compressed {
		gz := gzip.NewWriter(w)
		if n, err = io.Copy(gz, r); err == nil {
			err = gz.Close()
		}
	} else {
		n, err = io.Copy(w, r)
	}
	if err == nil && n == 0 {
		err = errors.New("the dump is empty")
	}
	return err
}

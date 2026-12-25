package ops

import (
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Continuous replication of what is not in the shared servers: MongoDB
// (mirrormongo.go) and the sites' dedicated MariaDB and PostgreSQL servers.
// A dedicated server's replica is the same server on the standby (its
// account, unit, limits), following the primary's through a tunnel to its
// socket; a promotion makes it take writes in place. The dumps
// (dumpOthers) cover a replica that is not in order, and a promotion takes
// whichever of the two is newer.

func instanceMark(id int) string { return "instance-" + strconv.Itoa(id) }

// ---------------------------------------------------------------- the source

// prepareSource: repl_prepare; what: "" the shared servers, "mongodb", or
// "instance" with its id.
func prepareSource(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		What string `json:"what"`
		ID   int    `json:"id"`
	}
	if len(raw) > 0 {
		if err := json.Unmarshal(raw, &p); err != nil {
			return nil, err
		}
	}
	switch p.What {
	case "":
		return prepareReplicationSource(ctx, env)
	case "mongodb":
		if !slices.Contains(env.Cfg.DBEngines, "mongodb") {
			return nil, errors.New("MongoDB is not installed")
		}
		conf, err := mongoAsSource(ctx, env, currentMirror(env))
		if err != nil {
			return nil, fmt.Errorf("MongoDB: %w", err)
		}
		return map[string]any{"mongodb": conf}, nil
	case "instance":
		i, err := loadDBInstance(env, p.ID)
		if err != nil {
			return nil, err
		}
		if err := instanceAsSource(ctx, env, i); err != nil {
			return nil, fmt.Errorf("the dedicated %s server of %s: %w", i.Engine, i.Domain, err)
		}
		return map[string]any{"instance": i.ID}, nil
	}
	return nil, protocol.Invalid("what: mongodb or instance")
}

// instanceMirrorConf: the replication part of a dedicated MariaDB's
// configuration ("" outside a mirror).
func instanceMirrorConf(env *Env) string {
	st := currentMirror(env)
	if st.NodeID == "" || st.Peer == nil || st.Role == roleNone {
		return ""
	}
	return instanceMirrorLines(st.NodeID, st.Role != rolePrimary)
}

func instanceMirrorLines(nodeID string, replica bool) string {
	return "\n" + string(mariadbMirrorConfig(nodeID, replica))
}

// setInstanceConf writes a dedicated MariaDB's configuration in the given
// role. True when it changed.
func setInstanceConf(env *Env, i dbInstance, replica bool) (bool, error) {
	base, _, _ := strings.Cut(mariadbInstanceConf(env, i), "\n# Managed by WSPanel agent (mirror)")
	body := strings.TrimRight(base, "\n") + "\n"
	if st := currentMirror(env); st.NodeID != "" {
		body += instanceMirrorLines(st.NodeID, replica)
	}
	return writeFileIfChanged(env, i.mariadbConf(env), []byte(body), 0o644, fsx.Root)
}

func pgInstanceMirrorConf(env *Env, i dbInstance) string {
	return filepath.Join(i.pgConfDir(env), "conf.d", pgMirrorConf)
}

// instanceIsSource: the standby replicates this server (it has asked for it).
func instanceIsSource(env *Env, i dbInstance) bool {
	return fsx.Exists(mirrorFile(env, "source-"+instanceMark(i.ID)))
}

// pgInstanceFiles: the settings and the replication line of a dedicated
// PostgreSQL (either node may be the source). True: it has to start again.
func pgInstanceFiles(ctx context.Context, env *Env, i dbInstance) (bool, error) {
	conf := "# Managed by WSPanel agent (mirror). Do not edit.\nwal_level = replica\nmax_wal_senders = 5\n" +
		"max_replication_slots = 5\nwal_keep_size = 256MB\nhot_standby = on\nhot_standby_feedback = on\n"
	restart, err := writeFileIfChanged(env, pgInstanceMirrorConf(env, i), []byte(conf), 0o644, fsx.Root)
	if err != nil {
		return false, err
	}
	owner, err := lookupOwner(env, i.user())
	if err != nil {
		return false, err
	}
	hba := filepath.Join(i.pgConfDir(env), "pg_hba.conf")
	next := replaceManagedBlock(pgInstanceHBA(i), pgHBAMirrorBeg, pgHBAMirrorEnd, []string{"local replication " + replUser + " scram-sha-256"})
	changed, err := writeFileIfChanged(env, hba, []byte(next), 0o640, owner)
	if err != nil {
		return false, err
	}
	if changed && !restart {
		_, _ = i.engine(env).(postgres).psql(ctx, env, "postgres", "SELECT pg_reload_conf()")
	}
	return restart, nil
}

// instanceAsSource: the first time the server starts again (a few seconds).
func instanceAsSource(ctx context.Context, env *Env, i dbInstance) error {
	st := currentMirror(env)
	var restart bool
	var err error
	if i.Engine == "postgresql" {
		restart, err = pgInstanceFiles(ctx, env, i)
	} else {
		restart, err = setInstanceConf(env, i, st.Role != rolePrimary)
	}
	if err != nil {
		return err
	}
	if restart {
		if _, err := env.Exec.Run(ctx, "systemctl", "restart", i.unit()); err != nil {
			return err
		}
	}
	if err := waitDBInstance(ctx, env, i); err != nil {
		return err
	}
	switch e := i.engine(env).(type) {
	case mariadb:
		// (Through the socket every client is @localhost.)
		_, err = e.sql(ctx, env, fmt.Sprintf("CREATE USER IF NOT EXISTS '%[1]s'@'localhost' IDENTIFIED BY '%[2]s'; "+
			"ALTER USER '%[1]s'@'localhost' IDENTIFIED BY '%[2]s'; GRANT REPLICATION SLAVE ON *.* TO '%[1]s'@'localhost';", replUser, sqlQuote(st.Repl.MariaDB)))
	case postgres:
		pw := sqlQuote(st.Repl.Postgres)
		if _, err = e.psql(ctx, env, "postgres", fmt.Sprintf(`DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '%[1]s') THEN CREATE ROLE %[1]s WITH REPLICATION LOGIN PASSWORD '%[2]s'; `+
			`ELSE ALTER ROLE %[1]s WITH REPLICATION LOGIN PASSWORD '%[2]s'; END IF; END $$;`, replUser, pw)); err == nil {
			_, err = e.psql(ctx, env, "postgres", fmt.Sprintf(`SELECT pg_create_physical_replication_slot('%s') WHERE NOT EXISTS (SELECT 1 FROM pg_replication_slots WHERE slot_name = '%[1]s')`, pgSlot))
		}
	}
	if err != nil {
		return err
	}
	return writeMirrorFile(env, "source-"+instanceMark(i.ID), []byte("\n"))
}

// peerInstanceSeed streams a whole dedicated MariaDB with its GTID position
// (PostgreSQL's replica takes a base backup through the tunnel).
func peerInstanceSeed(ctx context.Context, env *Env, conn net.Conn, id int) {
	i, err := loadDBInstance(env, id)
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	m, ok := i.engine(env).(mariadb)
	if !ok {
		peerReply(conn, nil, errors.New("not a MariaDB server"))
		return
	}
	dbs, err := m.sql(ctx, env, "SHOW DATABASES")
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	args := slices.Clone(mariadbSeedArgs)
	for _, d := range strings.Fields(dbs) {
		if !slices.Contains([]string{"information_schema", "performance_schema", "sys"}, d) {
			args = append(args, d)
		}
	}
	peerReply(conn, map[string]any{}, nil)
	gz := gzip.NewWriter(conn)
	if _, err = env.Exec.RunIO(ctx, nil, gz, "mariadb-dump", m.args(args...)...); err == nil {
		err = gz.Close()
	}
	if err != nil {
		_ = conn.Close() // without the stream's end: the receiver refuses it
	}
}

// ---------------------------------------------------------------- the standby

// snapshotInstances: the primary's dedicated servers, from its state.
func snapshotInstances(env *Env) ([]dbInstance, error) {
	dir := dbInstanceDir(env) + "/"
	files, err := snapshotFiles(env, func(p string) bool {
		return strings.HasPrefix(p, dir) && strings.HasSuffix(p, ".json") && !strings.Contains(strings.TrimPrefix(p, dir), "/")
	})
	if err != nil {
		return nil, err
	}
	var out []dbInstance
	for _, b := range files {
		var i dbInstance
		if json.Unmarshal(b, &i) == nil && i.ID > 0 {
			out = append(out, i)
		}
	}
	slices.SortFunc(out, func(a, b dbInstance) int { return a.ID - b.ID })
	return out, nil
}

// syncStreams keeps the replicas of MongoDB and the dedicated servers.
// Returns which databases a working replica holds.
func syncStreams(ctx context.Context, env *Env, st *mirrorState, peer *helloInfo) func(dbRef) bool {
	mongoOK := false
	inOrder := map[string]bool{}
	gone := func(layer string) { mirrorRuntime.dropLayers(func(k string) bool { return k != layer }) }

	if peer.Continuous && slices.Contains(peer.DBEngines, "mongodb") && slices.Contains(env.Cfg.DBEngines, "mongodb") {
		lag, detail, err := mongoReplica(ctx, env, st)
		mirrorRuntime.layer("mongodb", err, detail, lag)
		mongoOK = err == nil
	} else {
		gone("mongodb")
	}

	list, err := snapshotInstances(env)
	switch {
	case !peer.Continuous:
		gone("instances")
	case err != nil:
		mirrorRuntime.layer("instances", err, "", nil)
	default:
		dropOldInstances(ctx, env, list)
		if len(list) == 0 {
			gone("instances")
			break
		}
		names := make([]string, len(list))
		for n, i := range list {
			names[n] = strconv.Itoa(i.ID)
		}
		ports, err := tunnelPortsFor(env, "instance-ports.json", names, tunnelPortDBBase, tunnelPortDBMax)
		if err != nil {
			mirrorRuntime.layer("instances", err, "", nil)
			break
		}
		sites, err := snapshotSites(env)
		if err != nil {
			mirrorRuntime.layer("instances", err, "", nil)
			break
		}
		var failed []string
		var worst *float64
		for _, i := range list {
			lag, err := instanceReplica(ctx, env, st, i, sites, ports[strconv.Itoa(i.ID)])
			if err != nil {
				failed = append(failed, fmt.Sprintf("%s (%s): %v", i.Domain, i.Engine, err))
				continue
			}
			if lag != nil && (worst == nil || *lag > *worst) {
				worst = lag
			}
			for _, n := range i.Databases {
				inOrder[i.Engine+"/"+n] = true
			}
		}
		err = nil
		if len(failed) > 0 {
			err = errors.New(strings.Join(failed, "; "))
		}
		mirrorRuntime.layer("instances", err, fmt.Sprintf("%d dedicated servers", len(list)), worst)
	}
	return func(d dbRef) bool {
		if d.Engine == "mongodb" {
			return mongoOK
		}
		return inOrder[d.Engine+"/"+d.Name]
	}
}

// dropOldInstances: replicas of servers deleted on the primary go. One that
// is no replica (this node was the primary once) is only stopped and put
// out of the list, its data stay.
func dropOldInstances(ctx context.Context, env *Env, list []dbInstance) {
	for _, i := range allDBInstances(env) {
		if slices.ContainsFunc(list, func(p dbInstance) bool { return p.ID == i.ID }) {
			continue
		}
		if fsx.Exists(seededMark(env, instanceMark(i.ID))) {
			teardownDBInstance(ctx, env, i, true)
			_ = os.Remove(seededMark(env, instanceMark(i.ID)))
			continue
		}
		_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", i.unit())
		p := dbInstancePath(env, i.ID)
		_ = os.Rename(p, p+".stale")
	}
}

func instanceReplica(ctx context.Context, env *Env, st *mirrorState, i dbInstance, sites []siteState, port int) (*float64, error) {
	if err := stillStandby(env); err != nil {
		return nil, err
	}
	n := slices.IndexFunc(sites, func(s siteState) bool { return s.Domain == i.Domain })
	if n < 0 {
		return nil, errors.New("its site is not in the primary's state")
	}
	l, err := layout(env.Cfg, sites[n])
	if err != nil {
		return nil, err
	}
	mark := seededMark(env, instanceMark(i.ID))
	if !fsx.Exists(mark) {
		if err := instanceSeeds.start(ctx, env, st, i, l.User, port); err != nil {
			return nil, err
		}
		// What the seed found out here (the cluster's version) is saved.
		if have, err := loadDBInstance(env, i.ID); err == nil {
			i.PGVersion = have.PGVersion
		}
	} else {
		if have, err := loadDBInstance(env, i.ID); err == nil {
			i.PGVersion = have.PGVersion
			if have.MemoryMB != i.MemoryMB || have.CPUPercent != i.CPUPercent {
				if err := instanceLimits(ctx, env, i); err != nil {
					return nil, err
				}
			}
		}
		if err := ensureTunnel(ctx, env, port, "instance:"+strconv.Itoa(i.ID), replicaUIDs(i.user())); err != nil {
			return nil, err
		}
		// (The start of the system leaves it stopped.)
		if _, err := env.Exec.Run(ctx, "systemctl", "start", i.unit()); err != nil {
			return nil, err
		}
	}
	if err := saveDBInstance(env, i); err != nil {
		return nil, err
	}
	return instanceInOrder(ctx, env, i)
}

// instanceInOrder: the replica follows the primary (noted in its mark).
func instanceInOrder(ctx context.Context, env *Env, i dbInstance) (*float64, error) {
	mark := seededMark(env, instanceMark(i.ID))
	var lag *float64
	var err error
	if !env.Cfg.DryRun {
		// Right after the seed it is still connecting.
		for try := range 10 {
			if lag, err = instanceLag(ctx, env, i); err == nil || try == 9 {
				break
			}
			select {
			case <-ctx.Done():
				return nil, ctx.Err()
			case <-time.After(time.Second):
			}
		}
	}
	if errors.Is(err, errInstanceDiverged) {
		mirrorRuntime.event("warning", "vyhrazený server webu %s (%s): replika nemůže pokračovat, naplní se znovu: %v", i.Domain, i.Engine, err)
		_ = os.Remove(mark)
	}
	if err != nil {
		return nil, err
	}
	// Its time says when the replica was last in order (streamInPlace).
	return lag, writeMirrorFile(env, "seeded-"+instanceMark(i.ID), []byte(time.Now().UTC().Format(time.RFC3339)+"\n"))
}

// instanceSeeds: dedicated servers are filled one at a time beside the sync
// cycles: a big database takes hours, the sites' files and state must not
// wait for it.
var instanceSeeds = &instanceSeeder{failed: map[int]string{}}

type instanceSeeder struct {
	mu     sync.Mutex
	id     int // the one being filled (0 none)
	cancel context.CancelFunc
	done   chan struct{}
	failed map[int]string // why the last try failed
}

// start fills the replica in the background. nil: it is filled already (a
// small one is done while the cycle waits a moment).
func (s *instanceSeeder) start(ctx context.Context, env *Env, st *mirrorState, i dbInstance, siteUser string, port int) error {
	s.mu.Lock()
	if s.id != 0 && s.id != i.ID {
		s.mu.Unlock()
		return errors.New("it waits for the first copy of another dedicated server")
	}
	if s.id == 0 {
		last := s.failed[i.ID]
		delete(s.failed, i.ID)
		bctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 12*time.Hour)
		done := make(chan struct{})
		s.id, s.cancel, s.done = i.ID, cancel, done
		go func() {
			defer close(done)
			defer cancel()
			err := seedInstance(bctx, env, st, &i, siteUser, port)
			if err == nil {
				err = saveDBInstance(env, i)
			}
			if err == nil {
				err = writeMirrorFile(env, "seeded-"+instanceMark(i.ID), []byte(time.Now().UTC().Format(time.RFC3339)+"\n"))
			}
			s.mu.Lock()
			s.id = 0
			if err != nil {
				s.failed[i.ID] = err.Error()
			}
			s.mu.Unlock()
			if err == nil {
				mirrorNudged() // the next one, and the state of this one
			}
		}()
		if last != "" {
			s.mu.Unlock()
			return errors.New("seeding the replica (trying again): " + last)
		}
	}
	done := s.done
	s.mu.Unlock()
	select {
	case <-done:
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(instanceSeedWait):
		return errors.New("the first copy is running")
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if e := s.failed[i.ID]; e != "" {
		return errors.New("seeding the replica: " + e)
	}
	return nil
}

var instanceSeedWait = 2 * time.Second

// stop ends a seed under way and waits until it let go of the server.
func (s *instanceSeeder) stop() {
	s.mu.Lock()
	id, cancel, done := s.id, s.cancel, s.done
	s.mu.Unlock()
	if id == 0 {
		return
	}
	cancel()
	select {
	case <-done:
	case <-time.After(2 * time.Minute):
	}
}

// instanceLimits: the primary's new memory and CPU limits.
func instanceLimits(ctx context.Context, env *Env, i dbInstance) error {
	var err error
	if i.Engine == "postgresql" {
		err = writePGInstanceLimits(ctx, env, i)
	} else if _, err = setInstanceConf(env, i, true); err == nil {
		err = writeMariaDBInstanceUnit(ctx, env, i)
	}
	if err != nil {
		return err
	}
	_, err = env.Exec.Run(ctx, "systemctl", "restart", i.unit())
	return err
}

var errInstanceDiverged = errors.New("the replica is not a copy of the primary any more")

func instanceLag(ctx context.Context, env *Env, i dbInstance) (*float64, error) {
	if m, ok := i.engine(env).(mariadb); ok {
		rs, err := mariadbSlaveStatus(ctx, env, m)
		if err != nil {
			return nil, err
		}
		if rs["Master_Host"] == "" {
			return nil, fmt.Errorf("%w (it follows nobody)", errInstanceDiverged)
		}
		if errant, err := mariadbErrantGTIDs(ctx, env, m); err == nil && errant != "" {
			return nil, fmt.Errorf("%w (written here: GTID %s)", errInstanceDiverged, errant)
		}
		if rs["Slave_IO_Running"] == "Connecting" {
			return nil, errors.New("the replica is connecting to the primary " + rs["Last_IO_Error"])
		}
		if rs["Slave_IO_Running"] != "Yes" || rs["Slave_SQL_Running"] != "Yes" {
			msg := strings.TrimSpace(rs["Last_IO_Error"] + " " + rs["Last_SQL_Error"])
			if rs["Last_IO_Errno"] == "1236" { // the primary's log no longer reaches back to here
				return nil, fmt.Errorf("%w: %s", errInstanceDiverged, msg)
			}
			_, _ = m.sql(ctx, env, "START SLAVE")
			return nil, fmt.Errorf("replication stopped (IO %s, SQL %s) %s", rs["Slave_IO_Running"], rs["Slave_SQL_Running"], msg)
		}
		if s, err := strconv.ParseFloat(rs["Seconds_Behind_Master"], 64); err == nil {
			return &s, nil
		}
		return nil, nil
	}
	out, err := i.engine(env).(postgres).psql(ctx, env, "postgres", `SELECT pg_is_in_recovery(), coalesce((SELECT status FROM pg_stat_wal_receiver), 'none'), `+
		`CASE WHEN pg_last_wal_receive_lsn() = pg_last_wal_replay_lsn() THEN 0 `+
		`ELSE coalesce(extract(epoch FROM now() - pg_last_xact_replay_timestamp()), -1) END`)
	if err != nil {
		return nil, err
	}
	f := strings.Split(strings.TrimSpace(out), "|")
	switch {
	case len(f) != 3:
		return nil, fmt.Errorf("unexpected replica state %q", out)
	case f[0] != "t":
		return nil, fmt.Errorf("%w (it is no replica)", errInstanceDiverged)
	case f[1] != "streaming":
		return nil, errors.New("the replica is not streaming from the primary (" + f[1] + ")")
	}
	if s, err := strconv.ParseFloat(f[2], 64); err == nil && s >= 0 {
		return &s, nil
	}
	return nil, nil
}

// seedInstance sets the server up here as a copy that follows the primary's.
func seedInstance(ctx context.Context, env *Env, st *mirrorState, i *dbInstance, siteUser string, port int) error {
	run, end := seeds.begin("instances")
	defer end()
	mirrorRuntime.event("info", "vyhrazený server webu %s (%s): plnění repliky z primáru", i.Domain, i.Engine)
	if err := peerCall(ctx, env, "repl_prepare", map[string]any{"what": "instance", "id": i.ID}, nil); err != nil {
		return err
	}
	suffix, rejoin := ".before-mirror", mirrorFile(env, "rejoin-"+instanceMark(i.ID))
	if fsx.Exists(rejoin) {
		// It may hold writes nobody else has: never removed by a later seed.
		suffix = ".before-rejoin-" + time.Now().UTC().Format("20060102T150405Z")
		mirrorRuntime.event("info", "vyhrazený server webu %s: data před připojením zpět jsou uložena v %s", i.Domain, i.home(env)+suffix)
	}
	if err := freshInstance(ctx, env, i, siteUser, suffix); err != nil {
		return err
	}
	_ = os.Remove(rejoin) // what it had is aside; another try only has a half-made copy
	if err := ensureTunnel(ctx, env, port, "instance:"+strconv.Itoa(i.ID), replicaUIDs(i.user())); err != nil {
		return err
	}
	var err error
	if i.Engine == "postgresql" {
		err = seedPGInstance(ctx, env, st, *i, port, run)
	} else {
		err = seedMariaDBInstance(ctx, env, st, *i, port, run)
	}
	return err
}

func seedMariaDBInstance(ctx context.Context, env *Env, st *mirrorState, i dbInstance, port int, run *seedRun) error {
	m := i.engine(env).(mariadb)
	if _, err := setInstanceConf(env, i, true); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "restart", i.unit()); err != nil {
		return err
	}
	if err := waitDBInstance(ctx, env, i); err != nil {
		return err
	}
	// Setting it up wrote GTIDs of its own: they go, or strict mode stops.
	if _, err := m.sql(ctx, env, "RESET MASTER;"); err != nil {
		return err
	}
	r, closer, err := peerStream(ctx, env, "dump", map[string]any{"kind": "instance-seed", "id": i.ID}, nil)
	if err != nil {
		return err
	}
	defer closer.Close()
	gz, err := gzip.NewReader(r)
	if err != nil {
		return err
	}
	if _, err := env.Exec.RunIO(ctx, io.MultiReader(strings.NewReader("SET SESSION sql_log_bin = 0;\n"), run.reader(gz)), nil, "mariadb", m.args("--binary-mode")...); err != nil {
		return err
	}
	_, err = m.sql(ctx, env, fmt.Sprintf("CHANGE MASTER TO MASTER_HOST='127.0.0.1', MASTER_PORT=%d, MASTER_USER='%s', MASTER_PASSWORD='%s', "+
		"MASTER_USE_GTID=slave_pos, MASTER_CONNECT_RETRY=10; START SLAVE;", port, replUser, sqlQuote(st.Repl.MariaDB)))
	return err
}

func seedPGInstance(ctx context.Context, env *Env, st *mirrorState, i dbInstance, port int, run *seedRun) error {
	e := i.engine(env).(postgres)
	owner, err := lookupOwner(env, i.user())
	if err != nil {
		return err
	}
	if _, err := pgInstanceFiles(ctx, env, i); err != nil {
		return err
	}
	pass := filepath.Join(i.home(env), ".mirror.pgpass")
	line := fmt.Sprintf("127.0.0.1:%d:*:%s:%s\n", port, replUser, strings.NewReplacer(`\`, `\\`, ":", `\:`).Replace(st.Repl.Postgres))
	if err := env.FS.WriteFile(pass, []byte(line), 0o600, owner); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "stop", i.unit()); err != nil {
		return err
	}
	if !env.Cfg.DryRun {
		if err := clearDir(i.dataDir(env)); err != nil { // the empty one just made
			return err
		}
	}
	bctx, cancel := context.WithTimeout(ctx, 6*time.Hour)
	defer cancel()
	go run.watchDir(bctx, i.dataDir(env), 5*time.Second)
	conninfo := fmt.Sprintf("host=127.0.0.1 port=%d user=%s passfile=%s application_name=%s", port, replUser, pass, st.NodeID)
	if _, err := env.Exec.RunIO(bctx, nil, nil, "setpriv", postgres{osUser: e.osUser}.as("/usr/lib/postgresql/"+i.PGVersion+"/bin/pg_basebackup",
		"-d", conninfo, "-D", i.dataDir(env), "-X", "stream", "-S", pgSlot, "-R", "-c", "fast")...); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "start", i.unit()); err != nil {
		return err
	}
	return waitDBInstance(ctx, env, i)
}

// ---------------------------------------------------------------- roles

// seedingReplicas: unseededReplicas, and MongoDB and the dedicated servers
// while they are filled (their dumps would do for an outage; a planned
// switchover waits).
func seedingReplicas(env *Env) []string {
	out := unseededReplicas(env)
	if currentMirror(env).Role == roleStandby && fsx.Exists(mirrorFile(env, mongoSeedMark)) {
		out = append(out, "mongodb")
	}
	if seeds.get("instances") != nil {
		out = append(out, "instances")
	}
	return out
}

// streamsBehind: what has not reached the primary's last position ("" none).
func streamsBehind(ctx context.Context, env *Env, pos switchPositions) string {
	if pos.MongoDB != "" && fsx.Exists(seededMark(env, "mongodb")) && !mongoReached(ctx, env, pos.MongoDB) {
		return "mongodb"
	}
	for _, i := range allDBInstances(env) {
		at := pos.Instances[strconv.Itoa(i.ID)]
		if at == "" || !fsx.Exists(seededMark(env, instanceMark(i.ID))) {
			continue
		}
		ok := false
		switch e := i.engine(env).(type) {
		case mariadb:
			out, err := e.sql(ctx, env, fmt.Sprintf("SELECT MASTER_GTID_WAIT('%s', 1)", sqlQuote(at)))
			ok = err == nil && strings.TrimSpace(out) == "0"
		case postgres:
			out, err := e.psql(ctx, env, "postgres", fmt.Sprintf("SELECT pg_last_wal_replay_lsn() >= '%s'::pg_lsn", sqlQuote(at)))
			ok = err == nil && strings.TrimSpace(out) == "t"
		}
		if !ok {
			return instanceMark(i.ID)
		}
	}
	return ""
}

// promotedStreams: what a promotion took over from replicas.
type promotedStreams struct {
	mongo     bool
	instances map[int]bool
}

func (p promotedStreams) accounts() []string {
	if p.mongo {
		return []string{"mongodb"}
	}
	return nil
}

// streamInPlace: the replica is what a promotion uses: complete, and no dump
// of its databases is newer than the last time it was in order.
func streamInPlace(env *Env, mark string, dumps []string) bool {
	seeded, err := os.Stat(seededMark(env, mark))
	if err != nil {
		return false
	}
	for _, f := range dumps {
		if d, err := os.Stat(f); err == nil && d.ModTime().After(seeded.ModTime()) {
			return false
		}
	}
	return true
}

// promoteStreams: the replicas take writes. What cannot be used is left to
// the dumps (rebuildInstances, restoreMirrorDumps).
func promoteStreams(ctx context.Context, env *Env, rep *RestoreReport) promotedStreams {
	instanceSeeds.stop()
	out := promotedStreams{instances: map[int]bool{}}
	if slices.Contains(env.Cfg.DBEngines, "mongodb") {
		dumps, _ := filepath.Glob(filepath.Join(dumpsDir(env), "mongodb--*"))
		switch {
		case fsx.Exists(mirrorFile(env, mongoSeedMark)):
			mongoPutBack(ctx, env)
		case fsx.Exists(seededMark(env, "mongodb")):
			if err := promoteMongo(ctx, env); err != nil {
				rep.problem("MongoDB: %v", err)
			} else if out.mongo = streamInPlace(env, "mongodb", dumps); out.mongo {
				rep.ok("MongoDB takes writes")
			}
		}
	}
	for _, i := range allDBInstances(env) {
		var dumps []string
		for _, n := range i.Databases {
			dumps = append(dumps, filepath.Join(dumpsDir(env), i.Engine+"--"+n+i.engine(env).ext()))
		}
		if !streamInPlace(env, instanceMark(i.ID), dumps) {
			continue
		}
		if err := promoteInstance(ctx, env, i); err != nil {
			rep.problem("the dedicated %s server of %s: %v", i.Engine, i.Domain, err)
			continue
		}
		out.instances[i.ID] = true
		rep.ok("the dedicated %s server of %s takes writes", i.Engine, i.Domain)
	}
	dropStreamMarks(env)
	return out
}

func promoteInstance(ctx context.Context, env *Env, i dbInstance) error {
	if _, err := env.Exec.Run(ctx, "systemctl", "start", i.unit()); err != nil {
		return err
	}
	if err := waitDBInstance(ctx, env, i); err != nil {
		return err
	}
	switch e := i.engine(env).(type) {
	case mariadb:
		if _, err := e.sql(ctx, env, "STOP SLAVE; RESET SLAVE ALL; SET GLOBAL read_only = OFF;"); err != nil {
			return err
		}
		_, err := setInstanceConf(env, i, false)
		return err
	case postgres:
		out, err := e.psql(ctx, env, "postgres", "SELECT pg_is_in_recovery()")
		if err != nil {
			return err
		}
		if strings.TrimSpace(out) == "t" {
			if out, err = e.psql(ctx, env, "postgres", "SELECT pg_promote(true, 120)"); err != nil {
				return err
			} else if strings.TrimSpace(out) != "t" {
				return errors.New("the replica was not promoted within 2 minutes")
			}
		}
		_, err = e.psql(ctx, env, "postgres", "ALTER SYSTEM RESET default_transaction_read_only; SELECT pg_reload_conf();")
		return err
	}
	return nil
}

// streamsReadOnly: databasesReadOnly for the dedicated servers and MongoDB.
func streamsReadOnly(ctx context.Context, env *Env, on bool) {
	ctx, cancel := context.WithTimeout(ctx, 90*time.Second)
	defer cancel()
	instancesReadOnly(ctx, env, on)
	mongoReadOnly(ctx, env, on)
}

func instancesReadOnly(ctx context.Context, env *Env, on bool) {
	for _, i := range allDBInstances(env) {
		if fsx.Exists(seededMark(env, instanceMark(i.ID))) {
			continue // a replica takes no writes anyway
		}
		instanceReadOnly(ctx, env, i, on)
	}
}

func instanceReadOnly(ctx context.Context, env *Env, i dbInstance, on bool) {
	switch e := i.engine(env).(type) {
	case mariadb:
		v := "OFF"
		if on {
			v = "ON"
		}
		_, _ = e.sql(ctx, env, "SET GLOBAL read_only = "+v)
	case postgres:
		q := "ALTER SYSTEM RESET default_transaction_read_only; SELECT pg_reload_conf();"
		if on {
			q = "ALTER SYSTEM SET default_transaction_read_only = on; SELECT pg_reload_conf();"
		}
		_, _ = e.psql(ctx, env, "postgres", q)
	}
}

var streamsChecked time.Time

// checkStreams: like the shared servers' check every tick, once a minute:
// a server that started again in the wrong mode is put right.
func checkStreams(ctx context.Context, env *Env, readOnly bool) {
	if env.Cfg.DryRun || time.Since(streamsChecked) < time.Minute {
		return
	}
	streamsChecked = time.Now()
	for _, i := range allDBInstances(env) {
		var out string
		var err error
		switch e := i.engine(env).(type) {
		case mariadb:
			out, err = e.sql(ctx, env, "SELECT @@read_only")
		case postgres:
			out, err = e.psql(ctx, env, "postgres", "SELECT (current_setting('default_transaction_read_only') = 'on')::int")
		}
		if err == nil && (strings.TrimSpace(out) == "1") != readOnly {
			instanceReadOnly(ctx, env, i, readOnly)
		}
	}
	if mongoIsMember(env) {
		out, err := (mongo{}).eval(ctx, env, `print(admin.hello().isWritablePrimary ? 0 : 1);`)
		if err == nil && (strings.TrimSpace(out) == "1") != readOnly {
			mongoReadOnly(ctx, env, readOnly)
		}
	}
}

func dropStreamMarks(env *Env) {
	for _, g := range []string{"seeded-mongodb", "seeded-instance-*", "source-instance-*"} {
		m, _ := filepath.Glob(mirrorFile(env, g))
		for _, f := range m {
			_ = os.Remove(f)
		}
	}
}

// rejoinStreams: an old primary becomes the standby: its MongoDB and
// dedicated servers are filled again, what they hold is kept for good.
func rejoinStreams(env *Env) error {
	dropStreamMarks(env)
	if slices.Contains(env.Cfg.DBEngines, "mongodb") {
		if err := writeMirrorFile(env, "rejoin-mongodb", []byte("\n")); err != nil {
			return err
		}
	}
	for _, i := range allDBInstances(env) {
		if err := writeMirrorFile(env, "rejoin-"+instanceMark(i.ID), []byte("\n")); err != nil {
			return err
		}
	}
	return nil
}

// stopStreams: the standby leaves the mirror; its copies take writes.
func stopStreams(ctx context.Context, env *Env) {
	instanceSeeds.stop()
	for _, i := range allDBInstances(env) {
		if fsx.Exists(seededMark(env, instanceMark(i.ID))) {
			if err := promoteInstance(ctx, env, i); err != nil {
				mirrorRuntime.event("warning", "vyhrazený server webu %s (%s): %v", i.Domain, i.Engine, err)
			}
		}
	}
	mongoAlone(ctx, env)
	dropStreamMarks(env)
}

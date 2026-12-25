package ops

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
)

// MongoDB in a mirror: a replica set of the two nodes. The primary is its
// only voter (it serves whether or not the standby is there); the standby
// is a hidden member without a vote, promoted by the agent (a forced
// reconfiguration), never by MongoDB itself.
//
//   - Each node has an address of its own in the set, on loopback:
//     127.87.0.1 and 127.87.0.2. On the standby the primary's leads through
//     the tunnel; the primary never connects to the standby.
//   - The standby therefore gets the set's configuration from the agent
//     (mongodb-mirror.sh), then MongoDB copies everything itself.
//   - The accounts are part of the data, the panel's administrator too: the
//     standby takes its password over from the primary's state.
//   - An application connects as before (127.0.0.1); a driver that follows
//     the set finds the serving node's own address, which leads to the same
//     server.

const (
	mongoSet      = "wspanel"
	mongoKeyFile  = "/etc/mongod-wspanel-mirror.key"
	mongoDataDir  = "/var/lib/mongodb"
	mongoOplogMB  = 2048
	mongoSeedMark = "seeding-mongodb" // MongoDB's own first copy runs
	// mongoStuck: a replica in RECOVERING this long has lost its place in
	// the primary's log and is filled again.
	mongoStuck = 5 * time.Minute
)

func mongoDropIn(env *Env) string {
	return filepath.Join(env.Cfg.SystemdDir, "mongod.service.d", "wspanel-mirror.conf")
}

// mongoIsMember: this node's MongoDB runs as a member of the mirror's set.
func mongoIsMember(env *Env) bool {
	return slices.Contains(env.Cfg.DBEngines, "mongodb") && fsx.Exists(mongoDropIn(env))
}

// mongoAddrs: this node's address in the set and the other's (the same on
// both nodes).
func mongoAddrs(st *mirrorState) (own, peer string, err error) {
	if st.Peer == nil || st.NodeID == "" || st.Peer.NodeID == "" {
		return "", "", errors.New("the mirror is not paired")
	}
	if st.NodeID < st.Peer.NodeID {
		return "127.87.0.1", "127.87.0.2", nil
	}
	return "127.87.0.2", "127.87.0.1", nil
}

func mongoHost(addr string) string { return addr + ":" + strconv.Itoa(mongo{}.port()) }

// mongoSetKey: what the members know each other by, from the secrets both
// nodes have since the pairing.
func mongoSetKey(st *mirrorState) string {
	h := hmac.New(sha256.New, []byte(st.Repl.MariaDB+"\n"+st.Repl.Postgres))
	h.Write([]byte("wspanel mongodb replica set"))
	return hex.EncodeToString(h.Sum(nil))
}

// mongoMemberFiles: mongod's settings as a member of the set. True when it
// has to start again.
func mongoMemberFiles(ctx context.Context, env *Env, st *mirrorState) (bool, error) {
	own, _, err := mongoAddrs(st)
	if err != nil {
		return false, err
	}
	owner, err := lookupOwner(env, "mongodb")
	if err != nil {
		return false, err
	}
	keyChanged, err := writeFileIfChanged(env, mongoKeyFile, []byte(mongoSetKey(st)+"\n"), 0o600, owner)
	if err != nil {
		return false, err
	}
	if err := env.FS.MkdirAll(filepath.Dir(mongoDropIn(env)), 0o755, fsx.Root); err != nil {
		return false, err
	}
	body := fmt.Sprintf("# Managed by WSPanel agent (mirror). Do not edit.\n[Service]\nExecStart=\n"+
		"ExecStart=/usr/bin/mongod --config /etc/mongod.conf --replSet %s --keyFile %s --bind_ip 127.0.0.1,%s --oplogSize %d\n",
		mongoSet, mongoKeyFile, own, mongoOplogMB)
	changed, err := writeFileIfChanged(env, mongoDropIn(env), []byte(body), 0o644, fsx.Root)
	if err != nil {
		return false, err
	}
	if changed {
		_, err = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	}
	return changed || keyChanged, err
}

// mongoWait: mongod answers the administrator.
func mongoWait(ctx context.Context, env *Env, limit time.Duration) error {
	deadline := time.Now().Add(limit)
	for {
		_, err := (mongo{}).version(ctx, env)
		if err == nil || env.Cfg.DryRun {
			return nil
		}
		if time.Now().After(deadline) || ctx.Err() != nil {
			return fmt.Errorf("mongod does not answer: %w", err)
		}
		time.Sleep(500 * time.Millisecond)
	}
}

// mongoMembersJS: this node is the set's voter, the others (hidden, without
// a vote) are exactly those given; nothing changes when it is so already.
// Then it waits until this node takes writes.
func mongoMembersJS(own string, others ...string) string {
	quoted := make([]string, len(others))
	for i, o := range others {
		quoted[i] = strconv.Quote(mongoHost(o))
	}
	return fmt.Sprintf(`const own = %[1]q, others = [%[2]s];
const conf = () => admin.getSiblingDB("local").getCollection("system.replset").findOne();
const ok = r => { if (!r.ok) throw new Error(r.errmsg); };
if (!conf()) ok(admin.adminCommand({replSetInitiate: {_id: %[3]q, members: [{_id: 0, host: own}]}}));
const c = conf();
const good = c.members.length === 1 + others.length &&
  c.members.every(m => m.host === own ? m.votes === 1 && m.priority > 0 : others.includes(m.host) && m.votes === 0);
if (!good) {
  let next = Math.max(...c.members.map(m => m._id)) + 1;
  const id = h => { const m = c.members.find(x => x.host === h); return m ? m._id : next++; };
  c.members = [{_id: id(own), host: own, priority: 1, votes: 1}]
    .concat(others.map(h => ({_id: id(h), host: h, priority: 0, votes: 0, hidden: true})));
  c.version = Number(c.version) + 1;
  ok(admin.adminCommand({replSetReconfig: c, force: true}));
}
`, mongoHost(own), strings.Join(quoted, ", "), mongoSet) + mongoWritableJS
}

// mongoWritableJS: a member put to rest (replSetStepDown) is woken too.
const mongoWritableJS = `const until = Date.now() + 60000;
while (!admin.hello().isWritablePrimary) {
  if (Date.now() > until) throw new Error("MongoDB does not take writes");
  try { admin.adminCommand({replSetFreeze: 0}); } catch (e) {}
  sleep(100);
}
`

// mongoAsSource: the primary's MongoDB is a set with the standby in it.
// Returns the set's configuration (EJSON) for the standby. The first time
// mongod starts again (a few seconds).
func mongoAsSource(ctx context.Context, env *Env, st *mirrorState) (string, error) {
	own, peer, err := mongoAddrs(st)
	if err != nil {
		return "", err
	}
	changed, err := mongoMemberFiles(ctx, env, st)
	if err != nil {
		return "", err
	}
	if changed {
		if _, err := env.Exec.Run(ctx, "systemctl", "restart", "mongod.service"); err != nil {
			return "", err
		}
	}
	if err := mongoWait(ctx, env, time.Minute); err != nil {
		return "", err
	}
	js := mongoMembersJS(own, peer)
	if st.Role != rolePrimary { // fenced for a switchover: it stays at rest
		js = `const conf = () => admin.getSiblingDB("local").getCollection("system.replset").findOne();` + "\n"
	}
	out, err := (mongo{}).eval(ctx, env, js+`print(EJSON.stringify(conf(), {relaxed: false}));`)
	return strings.TrimSpace(out), err
}

// ---------------------------------------------------------------- the standby

// mongoFilling: the replica's first copy under way (its progress in the panel).
var mongoFilling struct {
	run   *seedRun
	end   func()
	stuck time.Time // since when it is RECOVERING
}

func mongoFillingDone() {
	if mongoFilling.end != nil {
		mongoFilling.end()
	}
	mongoFilling.run, mongoFilling.end = nil, nil
}

func mongoReplica(ctx context.Context, env *Env, st *mirrorState) (*float64, string, error) {
	if err := stillStandby(env); err != nil {
		return nil, "", err
	}
	_, peer, err := mongoAddrs(st)
	if err != nil {
		return nil, "", err
	}
	if err := ensureTunnelAt(ctx, env, peer, mongo{}.port(), "mongodb", replicaUIDs("mongodb")); err != nil {
		return nil, "", err
	}
	filling := fsx.Exists(mirrorFile(env, mongoSeedMark))
	if !filling && !fsx.Exists(seededMark(env, "mongodb")) {
		mirrorRuntime.event("info", "MongoDB: plnění repliky z primáru")
		if err := seedMongo(ctx, env, st); err != nil {
			return nil, "", fmt.Errorf("seeding the replica: %w", err)
		}
		filling = true
	} else if changed, err := mongoMemberFiles(ctx, env, st); err != nil {
		return nil, "", err
	} else if changed {
		if _, err := env.Exec.Run(ctx, "systemctl", "restart", "mongod.service"); err != nil {
			return nil, "", err
		}
	}
	// (Running already: nothing happens. One that failed is tried again.)
	if _, err := env.Exec.Run(ctx, "systemctl", "start", "mongod.service"); err != nil {
		return nil, "", err
	}
	if env.Cfg.DryRun {
		return nil, "", writeMirrorFile(env, "seeded-mongodb", []byte("dry run\n"))
	}
	if filling {
		if mongoFilling.run == nil { // also after the agent started again
			mongoFilling.run, mongoFilling.end = seeds.begin("mongodb")
		}
		mongoFilling.run.bytes.Store(dirSize(mongoDataDir))
		// A small one is done within seconds: this cycle can say so.
		for range 20 {
			if s, err := mongoState(ctx, env); err == nil && s.state == 2 {
				break
			}
			select {
			case <-ctx.Done():
				return nil, "", ctx.Err()
			case <-time.After(500 * time.Millisecond):
			}
		}
	}
	s, err := mongoState(ctx, env)
	if err != nil {
		if filling {
			return nil, "", fmt.Errorf("the first copy is running: %w", err)
		}
		return nil, "", err
	}
	if s.state != 3 {
		mongoFilling.stuck = time.Time{}
	}
	switch {
	case s.state == 2 && s.sourceUp:
	case s.state == 2:
		mongoAskSource(ctx, env)
		return nil, "connecting", errors.New("the replica is connecting to the primary")
	case s.state == 3 && !filling:
		if mongoFilling.stuck.IsZero() {
			mongoFilling.stuck = time.Now()
		}
		if time.Since(mongoFilling.stuck) > mongoStuck && s.sourceUp {
			mirrorRuntime.event("warning", "MongoDB: replika už nemůže navázat na primár, naplní se znovu")
			mongoFilling.stuck = time.Time{}
			_ = os.Remove(seededMark(env, "mongodb"))
		}
		return nil, "", errors.New("the replica is recovering")
	default:
		if !s.sourceUp {
			mongoAskSource(ctx, env)
		}
		return nil, "", fmt.Errorf("the first copy is running (%d MB)", dirSize(mongoDataDir)>>20)
	}
	if filling {
		if err := os.Remove(mirrorFile(env, mongoSeedMark)); err != nil {
			return nil, "", err
		}
		mongoFillingDone()
		mirrorRuntime.event("info", "MongoDB: replika je naplněná")
	}
	// Its time says when the replica was last in order (streamInPlace).
	if err := writeMirrorFile(env, "seeded-mongodb", []byte(time.Now().UTC().Format(time.RFC3339)+"\n")); err != nil {
		return nil, "", err
	}
	return &s.lag, "streaming", nil
}

type mongoMemberState struct {
	state    int // 1 primary, 2 secondary, 3 recovering, 0/5 starting
	sourceUp bool
	lag      float64
}

func mongoState(ctx context.Context, env *Env) (mongoMemberState, error) {
	out, err := (mongo{}).eval(ctx, env, `const s = admin.adminCommand({replSetGetStatus: 1});
const self = s.members.find(m => m.self), other = s.members.find(m => !m.self && m.health === 1 && m.optimeDate);
print([s.myState, other ? 1 : 0, other && self.optimeDate ? Math.max(0, (other.optimeDate - self.optimeDate) / 1000) : 0].join("\t"));`)
	if err != nil {
		return mongoMemberState{}, err
	}
	return parseMongoState(out)
}

func parseMongoState(out string) (mongoMemberState, error) {
	f := strings.Split(strings.TrimSpace(out), "\t")
	if len(f) != 3 {
		return mongoMemberState{}, fmt.Errorf("unexpected replica state %q", out)
	}
	state, err := strconv.Atoi(f[0])
	if err != nil {
		return mongoMemberState{}, fmt.Errorf("unexpected replica state %q", out)
	}
	lag, _ := strconv.ParseFloat(f[2], 64)
	return mongoMemberState{state: state, sourceUp: f[1] == "1", lag: lag}, nil
}

// mongoAskSource: the primary may have lost its part (its MongoDB was set up
// again): it puts it back.
func mongoAskSource(ctx context.Context, env *Env) {
	if err := peerCall(ctx, env, "repl_prepare", map[string]any{"what": "mongodb"}, nil); err != nil {
		mirrorRuntime.event("warning", "MongoDB: primár nepřipravil replikaci: %v", err)
	}
}

func mongoAside(env *Env) string { return mirrorFile(env, "mongodb-aside") }

// seedMongo: an empty MongoDB joins the primary's set and starts copying.
// What this node had is kept aside, with its administrator's password.
func seedMongo(ctx context.Context, env *Env, st *mirrorState) error {
	var ans struct {
		MongoDB string `json:"mongodb"`
	}
	if err := peerCall(ctx, env, "repl_prepare", map[string]any{"what": "mongodb"}, &ans); err != nil {
		return err
	}
	if ans.MongoDB == "" && !env.Cfg.DryRun {
		return errors.New("the primary did not send the replica set's configuration")
	}
	files, err := snapshotFiles(env, func(p string) bool { return p == mongoAdminPath(env) })
	if err != nil {
		return err
	}
	pw := files[mongoAdminPath(env)]
	if len(pw) == 0 && !env.Cfg.DryRun {
		return errors.New("the primary's state has no MongoDB administrator")
	}
	owner, err := lookupOwner(env, "mongodb")
	if err != nil {
		return err
	}
	if err := stillStandby(env); err != nil {
		return err
	}
	// Whatever fails from here on (or a switchover that cancels the cycle)
	// ends with a running server that holds what it held before.
	fail := func(err error) error {
		mongoPutBack(context.WithoutCancel(ctx), env)
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "stop", "mongod.service"); err != nil {
		return fail(err)
	}
	aside := mongoDataDir + ".before-mirror"
	if fsx.Exists(mirrorFile(env, "rejoin-mongodb")) {
		// It may hold writes nobody else has: never removed by a later seed.
		aside = mongoDataDir + ".before-rejoin-" + time.Now().UTC().Format("20060102T150405Z")
		mirrorRuntime.event("info", "MongoDB: data tohoto serveru před připojením zpět jsou uložena v %s", aside)
	}
	if !env.Cfg.DryRun {
		if err := os.RemoveAll(aside); err != nil {
			return fail(err)
		}
		if fsx.Exists(mongoDataDir) {
			if old, err := os.ReadFile(mongoAdminPath(env)); err == nil {
				if err := writeMirrorFile(env, "mongodb-admin.pw.aside", old); err != nil {
					return fail(err)
				}
			}
			if _, err := moveAside(ctx, env, mongoDataDir, aside); err != nil {
				return fail(err)
			}
			if err := writeMirrorFile(env, "mongodb-aside", []byte(aside+"\n")); err != nil {
				return fail(err)
			}
		}
	}
	if err := env.FS.MkdirAll(mongoDataDir, 0o755, owner); err != nil {
		return fail(err)
	}
	if _, err := env.Exec.RunIO(ctx, strings.NewReader(ans.MongoDB), nil, "mongodb-mirror", "seed", mongoDataDir); err != nil {
		return fail(err)
	}
	if _, err := mongoMemberFiles(ctx, env, st); err != nil {
		return fail(err)
	}
	if err := env.FS.WriteFile(mongoAdminPath(env), pw, 0o600, fsx.Root); err != nil {
		return fail(err)
	}
	if err := writeMirrorFile(env, mongoSeedMark, []byte(time.Now().UTC().Format(time.RFC3339)+"\n")); err != nil {
		return fail(err)
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "start", "mongod.service"); err != nil {
		return fail(err)
	}
	_ = os.Remove(mirrorFile(env, "rejoin-mongodb"))
	return nil
}

// mongoPutBack: the replica never got complete: MongoDB as it was before,
// a server on its own that takes writes (the dumps go into it).
func mongoPutBack(ctx context.Context, env *Env) {
	mongoFillingDone()
	_ = os.Remove(mirrorFile(env, mongoSeedMark))
	_ = os.Remove(seededMark(env, "mongodb"))
	if env.Cfg.DryRun {
		return
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "stop", "mongod.service")
	_ = os.Remove(mongoDropIn(env))
	_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	if b, err := os.ReadFile(mongoAside(env)); err == nil {
		if aside := strings.TrimSpace(string(b)); fsx.Exists(aside) {
			// (A mount point cannot be renamed over: copied back.)
			_ = clearDir(mongoDataDir)
			putBack(ctx, env, mongoDataDir, aside, os.Remove(mongoDataDir) != nil)
			if pw, err := os.ReadFile(mirrorFile(env, "mongodb-admin.pw.aside")); err == nil {
				_ = env.FS.WriteFile(mongoAdminPath(env), pw, 0o600, fsx.Root)
			}
		}
		_ = os.Remove(mongoAside(env))
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "start", "mongod.service"); err == nil {
		_ = mongoWait(ctx, env, time.Minute)
	}
}

// ---------------------------------------------------------------- roles

// promoteMongo: this node becomes the set's only member and takes writes.
func promoteMongo(ctx context.Context, env *Env) error {
	own, _, err := mongoAddrs(currentMirror(env))
	if err != nil {
		return err
	}
	if _, err := (mongo{}).eval(ctx, env, mongoMembersJS(own)); err != nil {
		return err
	}
	_ = os.Remove(mongoAside(env))
	_ = os.Remove(mirrorFile(env, "mongodb-admin.pw.aside"))
	return nil
}

// mongoAlone: the mirror ends; the set goes on with this node only.
func mongoAlone(ctx context.Context, env *Env) {
	if !mongoIsMember(env) {
		return
	}
	if fsx.Exists(mirrorFile(env, mongoSeedMark)) {
		mongoPutBack(ctx, env)
		return
	}
	if err := promoteMongo(ctx, env); err != nil {
		mirrorRuntime.event("warning", "MongoDB: ukončení replikace: %v", err)
	}
}

// mongoReadOnly: the serving member steps down (it refuses every write, an
// administrator's too, and still hands its log out), or serves again.
func mongoReadOnly(ctx context.Context, env *Env, on bool) {
	if !mongoIsMember(env) || (!on && currentMirror(env).Role == roleStandby) {
		return
	}
	js := mongoWritableJS
	if on {
		js = `if (admin.hello().isWritablePrimary) admin.adminCommand({replSetStepDown: 86400, force: true});`
	}
	if _, err := (mongo{}).eval(ctx, env, js); err != nil {
		mirrorRuntime.event("warning", "MongoDB: změna režimu zápisu: %v", err)
	}
}

// mongoLastJS: the last write in the log (its own marks left out), t:i.
const mongoLastJS = `const last = admin.getSiblingDB("local").getCollection("oplog.rs").find({op: {$ne: "n"}}).sort({$natural: -1}).limit(1).next().ts;
`

// mongoPosition: the last write, and whether further ones are refused.
func mongoPosition(ctx context.Context, env *Env) (pos string, readOnly bool, err error) {
	out, err := (mongo{}).eval(ctx, env, mongoLastJS+`print(last.t + ":" + last.i + "\t" + (admin.hello().isWritablePrimary ? 0 : 1));`)
	pos, ro, _ := strings.Cut(strings.TrimSpace(out), "\t")
	return pos, ro == "1", err
}

// mongoReached: this replica has the write at pos.
func mongoReached(ctx context.Context, env *Env, pos string) bool {
	t, i, ok := strings.Cut(pos, ":")
	tn, terr := strconv.ParseUint(t, 10, 32)
	in, ierr := strconv.ParseUint(i, 10, 32)
	if !ok || terr != nil || ierr != nil {
		return false
	}
	out, err := (mongo{}).eval(ctx, env, fmt.Sprintf(`const at = admin.adminCommand({replSetGetStatus: 1}).optimes.appliedOpTime.ts;
print(at.t > %[1]d || (at.t === %[1]d && at.i >= %[2]d) ? 1 : 0);`, tn, in))
	return err == nil && strings.TrimSpace(out) == "1"
}

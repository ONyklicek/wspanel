package ops

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// localSite: a classic site's state (no files needed for these checks).
func localSite(t *testing.T, env *Env, domain, node string, dbs ...string) siteState {
	t.Helper()
	st := siteState{Domain: domain, Mode: "classic", Framework: "php", PHPVersion: "8.4", Node: node}
	for _, d := range dbs {
		st.NodeDBs = append(st.NodeDBs, dbRef{Engine: "mariadb", Name: d})
	}
	if err := saveSiteState(env, st); err != nil {
		t.Fatal(err)
	}
	return st
}

func mirrorAs(t *testing.T, env *Env, role, self, peer string) {
	t.Helper()
	if err := saveMirror(env, &mirrorState{Role: role, NodeID: self, Peer: &mirrorPeer{NodeID: peer, Address: "192.168.222.6"}}); err != nil {
		t.Fatal(err)
	}
}

func TestSiteLeftOutOfTheMirror(t *testing.T) {
	env, _ := testEnv(t)
	localSite(t, env, "a.example.com", "")
	set := func(mirrored bool, dbs ...dbRef) (any, error) {
		raw, _ := json.Marshal(map[string]any{"domain": "a.example.com", "mirrored": mirrored, "databases": dbs})
		return siteMirrorSet(context.Background(), env, raw)
	}

	// Not in a mirror (or a standby): nothing to leave out of.
	if _, err := set(false); code(err) != protocol.CodeConflict {
		t.Fatalf("outside a mirror: %v", err)
	}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	if _, err := set(false); code(err) != protocol.CodeConflict {
		t.Fatalf("standby: %v", err)
	}

	mirrorAs(t, env, rolePrimary, "n1", "n2")
	// PostgreSQL replicates the whole server: refused.
	if _, err := set(false, dbRef{Engine: "postgresql", Name: "a_db"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("postgresql: %v", err)
	}
	// A database shared with a site that is copied: refused.
	if err := saveDBLinks(env, []dbLink{{Engine: "mariadb", DB: "a_db", User: "x", Domain: "b.example.com"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := set(false, dbRef{Engine: "mariadb", Name: "a_db"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("shared database: %v", err)
	}
	_ = saveDBLinks(env, nil)

	if _, err := set(false, dbRef{Engine: "mariadb", Name: "a_db"}); err != nil {
		t.Fatal(err)
	}
	st, _, err := loadSite(env, "a.example.com")
	if err != nil || st.Node != "n1" || len(st.NodeDBs) != 1 || st.NodeDBs[0].Name != "a_db" {
		t.Fatalf("left out: %+v %v", st, err)
	}
	// A database created for it later joins the list; a dropped one leaves it.
	if err := noteSiteDB(env, "a.example.com", dbRef{Engine: "mariadb", Name: "a_two"}, true); err != nil {
		t.Fatal(err)
	}
	forgetSiteDB(env, dbRef{Engine: "mariadb", Name: "a_db"})
	if st, _, _ = loadSite(env, "a.example.com"); len(st.NodeDBs) != 1 || st.NodeDBs[0].Name != "a_two" {
		t.Fatalf("databases: %+v", st.NodeDBs)
	}

	// Back into the mirror.
	if _, err := set(true); err != nil {
		t.Fatal(err)
	}
	if st, _, _ = loadSite(env, "a.example.com"); st.Node != "" || st.NodeDBs != nil {
		t.Fatalf("mirrored again: %+v", st)
	}
}

// The standby's copy: the primary's sites left out are hidden (the copy
// here goes), this node's own are excluded (never deleted).
func TestSiteSyncFilters(t *testing.T) {
	env, _ := testEnv(t)
	mirrorAs(t, env, roleStandby, "n2", "n1")
	localSite(t, env, "own.example.com", "n2")
	primary := []siteState{
		{Domain: "shared.example.com"},
		{Domain: "theirs.example.com", Node: "n1"},
		{Domain: "own.example.com", Node: "n2"}, // parked over there
	}
	got := siteSyncFilters(env, primary)
	want := []string{"--filter=H /theirs.example.com/", "--filter=- /own.example.com/"}
	for _, e := range siteSyncExcludes {
		want = append(want, "--exclude="+e)
	}
	if !slices.Equal(got, want) {
		t.Fatalf("filters\n got %v\nwant %v", got, want)
	}
	if m := mirroredOnly(primary); len(m) != 1 || m[0].Domain != "shared.example.com" {
		t.Fatalf("mirrored: %+v", m)
	}
	if got := siteNodeDBNames([]siteState{{Node: "n1", NodeDBs: []dbRef{{Engine: "mariadb", Name: "b"}, {Engine: "mariadb", Name: "a"}}}, {Node: "n2", NodeDBs: []dbRef{{Engine: "mariadb", Name: "a"}}}, {NodeDBs: []dbRef{{Engine: "mariadb", Name: "c"}}}}); !slices.Equal(got, []string{"a", "b"}) {
		t.Fatalf("databases kept out: %v", got)
	}
}

func TestReplicationFilterPatterns(t *testing.T) {
	// "_" is a wildcard in the pattern: shop_db must not cover shopXdb.
	if got := mariadbIgnorePatterns([]string{"shop_db", "abc"}); !slices.Equal(got, []string{`abc.%`, `shop\_db.%`}) {
		t.Fatalf("patterns: %v", got)
	}
	cf := string(mariadbFilterConfig([]string{"shop_db"}))
	if !strings.Contains(cf, "[mariadbd]\nreplicate_wild_ignore_table = shop\\_db.%\n") {
		t.Fatalf("config:\n%s", cf)
	}
}

// After a promotion the primary's sites left out of the mirror are parked:
// none of their files, none of their units; known (ports, domains), not
// served; this node's own come back.
func TestPromotionParksTheOtherNodesSites(t *testing.T) {
	env, _ := testEnv(t)
	mirrorAs(t, env, rolePrimary, "n2", "n1")
	theirs := siteState{Domain: "theirs.example.com", Mode: "classic", Framework: "php", PHPVersion: "8.4", Node: "n1", Port: 9123}
	user := validate.SiteUser(theirs.Domain)
	skip := foreignFile(env.Cfg, []siteState{theirs})
	l, _ := layout(env.Cfg, theirs)
	for _, p := range []string{
		siteStatePath(env.Cfg, theirs.Domain), l.EdgeFile, l.WebFile, l.PoolFile, l.TmpfilesFile,
		filepath.Join(env.Cfg.SystemdDir, "wspanel-"+user+"-app.service"),
		filepath.Join(env.Cfg.SystemdDir, "wspanel-"+user+"-queue@.service"),
		filepath.Join(env.Cfg.SystemdDir, "wspanel-"+user+"-cron-3.timer"),
		filepath.Join(env.Cfg.SystemdDir, "timers.target.wants", "wspanel-"+user+"-cron-3.timer"),
	} {
		if !skip(p) {
			t.Errorf("not left out: %s", p)
		}
	}
	other := validate.SiteUser("other.example.com")
	for _, p := range []string{
		siteStatePath(env.Cfg, "other.example.com"),
		filepath.Join(env.Cfg.SystemdDir, "wspanel-"+other+"-app.service"),
		filepath.Join(env.Cfg.SystemdDir, "panel-web.service"),
	} {
		if skip(p) {
			t.Errorf("left out: %s", p)
		}
	}

	// A stale copy of its state here goes; a parked site no longer in the
	// archive goes; this node's own parked copy goes when its state is here.
	_ = env.FS.MkdirAll(filepath.Dir(siteStatePath(env.Cfg, "x")), 0o700, fsx.Root)
	b, _ := json.Marshal(theirs)
	_ = os.WriteFile(siteStatePath(env.Cfg, theirs.Domain), b, 0o600)
	_ = env.FS.MkdirAll(parkedDir(env.Cfg), 0o700, fsx.Root)
	b, _ = json.Marshal(siteState{Domain: "gone.example.com", Node: "n1"})
	_ = os.WriteFile(parkedPath(env.Cfg, "gone.example.com"), b, 0o600)
	localSite(t, env, "mine.example.com", "n2")
	b, _ = json.Marshal(siteState{Domain: "mine.example.com", Node: "n2"})
	_ = os.WriteFile(parkedPath(env.Cfg, "mine.example.com"), b, 0o600)

	var rep RestoreReport
	settleParked(env, []siteState{theirs}, &rep)
	if fsx.Exists(siteStatePath(env.Cfg, theirs.Domain)) || parkedSite(env.Cfg, theirs.Domain) == nil {
		t.Fatal("not parked")
	}
	if parkedSite(env.Cfg, "gone.example.com") != nil || parkedSite(env.Cfg, "mine.example.com") != nil {
		t.Fatalf("parked: %+v", parkedSiteStates(env.Cfg))
	}
	if !fsx.Exists(siteStatePath(env.Cfg, "mine.example.com")) {
		t.Fatal("own site lost")
	}

	// Parked: no loop sees it, its operations are refused, its domain and
	// ports stay taken, it is listed.
	for _, st := range allSiteStates(env.Cfg) {
		if st.Domain == theirs.Domain {
			t.Fatal("a parked site among this node's sites")
		}
	}
	if _, _, err := loadSite(env, theirs.Domain); code(err) != protocol.CodeConflict {
		t.Fatalf("operation on a parked site: %v", err)
	}
	if !slices.ContainsFunc(knownSiteStates(env.Cfg), func(st siteState) bool { return st.Port == 9123 }) {
		t.Fatal("its port is free")
	}
	ns := nodeSites(env)
	if len(ns) != 2 || ns[0].Domain != "mine.example.com" || !ns[0].Here || ns[1].Domain != theirs.Domain || ns[1].Here {
		t.Fatalf("listed: %+v", ns)
	}
	// Its node is gone for good: deleting it drops the parked state only.
	raw, _ := json.Marshal(map[string]any{"domain": theirs.Domain, "confirm": theirs.Domain})
	if _, err := siteDelete(context.Background(), env, raw); err != nil || parkedSite(env.Cfg, theirs.Domain) != nil {
		t.Fatalf("delete parked: %v", err)
	}
}

// A site set up here is never parked, whatever the other node's state says.
func TestSetUpSiteNeverParked(t *testing.T) {
	env, _ := testEnv(t)
	mirrorAs(t, env, rolePrimary, "n2", "n1")
	localSite(t, env, "a.example.com", "")
	_ = os.MkdirAll(filepath.Join(env.Cfg.SitesRoot, "a.example.com"), 0o755)
	var rep RestoreReport
	if f := foreignInSnapshot(env, []siteState{{Domain: "a.example.com", Node: "n1"}, {Domain: "b.example.com", Node: "n1"}}, &rep); len(f) != 1 || f[0].Domain != "b.example.com" {
		t.Fatalf("foreign: %+v", f)
	}
	if len(rep.Problems) != 1 {
		t.Fatalf("problems: %v", rep.Problems)
	}
}

// Rejoining as a standby disables every unit; this node's own sites left
// out of the mirror get theirs back when it serves again.
func TestOwnSiteUnitsComeBack(t *testing.T) {
	env, _ := testEnv(t)
	mirrorAs(t, env, roleFenced, "n1", "n2")
	localSite(t, env, "mine.example.com", "n1")
	localSite(t, env, "shared.example.com", "")
	mine, shared := validate.SiteUser("mine.example.com"), validate.SiteUser("shared.example.com")
	wants := filepath.Join(env.Cfg.SystemdDir, "multi-user.target.wants")
	_ = os.MkdirAll(wants, 0o755)
	for _, u := range []string{"wspanel-" + mine + "-app.service", "wspanel-" + mine + "-queue@.service", "wspanel-" + shared + "-app.service"} {
		_ = os.WriteFile(filepath.Join(env.Cfg.SystemdDir, u), []byte("[Unit]\n"), 0o644)
	}
	for _, u := range []string{"wspanel-" + mine + "-app.service", "wspanel-" + mine + "-queue@r1.service", "wspanel-" + shared + "-app.service"} {
		_ = os.Symlink("../x", filepath.Join(wants, u))
	}
	saveOwnLocalUnits(env)
	domains, units := ownLocalServing(env)
	slices.Sort(units)
	if !slices.Equal(domains, []string{"mine.example.com"}) || !slices.Equal(units, []string{"wspanel-" + mine + "-app.service", "wspanel-" + mine + "-queue@r1.service"}) {
		t.Fatalf("own: %v %v", domains, units)
	}
}

// A standby takes the primary's word: a site it parked while it served,
// that the primary copies again (or deleted), is no longer parked.
func TestStandbyDropsStaleParkedSites(t *testing.T) {
	env, _ := testEnv(t)
	mirrorAs(t, env, roleStandby, "n2", "n1")
	_ = env.FS.MkdirAll(parkedDir(env.Cfg), 0o700, fsx.Root)
	for _, d := range []string{"again.example.com", "gone.example.com", "still.example.com"} {
		b, _ := json.Marshal(siteState{Domain: d, Node: "n1", NodeDBs: []dbRef{{Engine: "mariadb", Name: strings.Split(d, ".")[0]}}})
		_ = os.WriteFile(parkedPath(env.Cfg, d), b, 0o600)
	}
	pruneParkedOnStandby(env, []siteState{{Domain: "again.example.com"}, {Domain: "still.example.com", Node: "n1"}})
	var left []string
	for _, st := range parkedSiteStates(env.Cfg) {
		left = append(left, st.Domain)
	}
	if !slices.Equal(left, []string{"still.example.com"}) {
		t.Fatalf("parked: %v", left)
	}
	if got := siteNodeDBNames(ownLocalStates(env)); len(got) != 0 {
		t.Fatalf("own: %v", got)
	}
	if ns := nodeSites(env); ns == nil {
		t.Fatal("nil list (JSON null)")
	}
}

// A replica being seeded holds part of the data: never promoted by the
// watch, a switchover refused, a manual promotion only when confirmed.
func TestUnseededReplicaIsNotPromoted(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb", "postgresql"}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	mirrorRuntime.mu.Lock()
	old := mirrorRuntime.Peer
	mirrorRuntime.Peer = &helloInfo{DBEngines: []string{"mariadb"}}
	mirrorRuntime.mu.Unlock()
	t.Cleanup(func() {
		mirrorRuntime.mu.Lock()
		mirrorRuntime.Peer = old
		mirrorRuntime.mu.Unlock()
	})
	if got := unseededReplicas(env); !slices.Equal(got, []string{"mariadb"}) {
		t.Fatalf("unseeded: %v", got)
	}
	if _, err := promotePlanned(context.Background(), env, "test"); code(err) != protocol.CodeConflict {
		t.Fatalf("switchover: %v", err)
	}
	if err := writeMirrorFile(env, "seeded-mariadb", []byte("x\n")); err != nil {
		t.Fatal(err)
	}
	if got := unseededReplicas(env); len(got) != 0 {
		t.Fatalf("seeded: %v", got)
	}
}

// The primary shows its standby's sync: every hello of the standby says it.
func TestHelloCarriesTheCopy(t *testing.T) {
	env, _ := testEnv(t)
	mirrorAs(t, env, rolePrimary, "n1", "n2")
	if c := localHello(env).Copy; c != nil {
		t.Fatalf("a primary copies nothing: %+v", c)
	}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	last := time.Now().UTC().Truncate(time.Second)
	m := mirrorRuntime
	m.mu.Lock()
	layers, syncing, lastSync := m.Layers, m.Syncing, m.LastSync
	m.Layers, m.Syncing, m.LastSync = map[string]*layerStatus{}, true, last
	m.mu.Unlock()
	t.Cleanup(func() {
		m.mu.Lock()
		m.Layers, m.Syncing, m.LastSync = layers, syncing, lastSync
		m.mu.Unlock()
	})
	lag := 1.5
	m.layer("mariadb", nil, "GTID 0-1-42", &lag)
	m.layer("sites", errors.New(strings.Repeat("ž", helloErrorMax)), "", nil)

	raw, err := json.Marshal(localHello(env))
	if err != nil {
		t.Fatal(err)
	}
	var them helloInfo
	if err := json.Unmarshal(raw, &them); err != nil {
		t.Fatal(err)
	}
	c := them.Copy
	if c == nil || !c.Syncing || !c.LastSync.Equal(last) {
		t.Fatalf("the sync: %+v", c)
	}
	if l := c.Layers["mariadb"]; !l.OK || l.Detail != "GTID 0-1-42" || l.Lag == nil || *l.Lag != lag {
		t.Errorf("mariadb: %+v", l)
	}
	if l := c.Layers["sites"]; l.OK || len(l.Error) > helloErrorMax+len("…") || !strings.HasSuffix(l.Error, "ž…") {
		t.Errorf("a long error is cut: %d bytes", len(l.Error))
	}
}

// The standby says what stands in the way of a switchover, with how far a
// seed is, and the primary refuses before it hands anything over.
func TestSwitchReadiness(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb"}
	mirrorAs(t, env, rolePrimary, "n1", "n2")
	if r := localHello(env).Readiness; r != nil {
		t.Fatalf("a primary has none: %+v", r)
	}
	mirrorAs(t, env, roleStandby, "n2", "n1")
	mirrorRuntime.mu.Lock()
	oldPeer, oldLayers := mirrorRuntime.Peer, mirrorRuntime.Layers
	mirrorRuntime.Peer, mirrorRuntime.Layers = nil, map[string]*layerStatus{}
	mirrorRuntime.mu.Unlock()
	t.Cleanup(func() {
		mirrorRuntime.mu.Lock()
		mirrorRuntime.Peer, mirrorRuntime.Layers = oldPeer, oldLayers
		mirrorRuntime.mu.Unlock()
	})
	if r := standbyReadiness(env); r != nil {
		t.Fatalf("before the primary answered nothing is known: %+v", r)
	}
	recordPeer(&helloInfo{DBEngines: []string{"mariadb"}}, nil)

	r := standbyReadiness(env)
	if r.Ready || len(r.Blocks) != 2 || r.Blocks[0].Code != blockFirstSync || r.Blocks[1].Code != blockSeed || r.Blocks[1].Engine != "mariadb" {
		t.Fatalf("no state, no replica: %+v", r)
	}
	if _, err := promotePlanned(context.Background(), env, "test"); err == nil || !strings.Contains(err.Error(), "the first sync has not finished") {
		t.Fatalf("a switchover without the primary's state: %v", err)
	}
	if err := writeMirrorFile(env, "snapshot.wspbak", []byte("x")); err != nil {
		t.Fatal(err)
	}

	run, end := seeds.begin("mariadb")
	if _, err := io.Copy(io.Discard, run.reader(strings.NewReader("12345"))); err != nil {
		t.Fatal(err)
	}
	r = standbyReadiness(env)
	if len(r.Blocks) != 1 || r.Blocks[0].Bytes != 5 || r.Blocks[0].Since.IsZero() {
		t.Fatalf("a seed under way: %+v", r)
	}
	// As the primary gets it, over the wire.
	raw, _ := json.Marshal(helloInfo{Role: roleStandby, Readiness: r})
	var them helloInfo
	if err := json.Unmarshal(raw, &them); err != nil {
		t.Fatal(err)
	}
	if err := peerNotReady(&them); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "replica of mariadb is being seeded") {
		t.Fatalf("the primary refuses: %v", err)
	}
	if err := peerNotReady(&helloInfo{Role: roleStandby}); err != nil {
		t.Fatalf("an older standby does not report it: %v", err)
	}
	end()

	mirrorRuntime.layer("mariadb", errors.New("seeding the replica: no space left"), "", nil)
	if b := standbyReadiness(env).Blocks[0]; !b.Since.IsZero() || b.Error != "seeding the replica: no space left" {
		t.Fatalf("a failed seed says why: %+v", b)
	}
	if err := writeMirrorFile(env, "seeded-mariadb", []byte("x\n")); err != nil {
		t.Fatal(err)
	}
	// The replica is whole, the rest of the copy is not in order yet: not
	// offered, but nothing the switchover itself could not wait for.
	if r := standbyReadiness(env); r.Ready || r.Blocks[0].Code != blockCopy || r.refusal() != nil {
		t.Fatalf("an unfinished copy: %+v", r)
	}
	for _, l := range []string{"state", "accounts", "software", "sites", "mariadb"} {
		mirrorRuntime.layer(l, nil, "", nil)
	}
	if r := standbyReadiness(env); !r.Ready || r.refusal() != nil {
		t.Fatalf("ready: %+v", r)
	}
}

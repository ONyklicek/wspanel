package ops

import (
	"bufio"
	"bytes"
	"context"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Roles change here: the standby is promoted (by hand, by the watch, or in
// a planned switchover), the old primary is fenced (it serves nothing: its
// sites' edge blocks are put aside, its mail stops, its databases are
// read-only, its sites' processes stop) and later rejoins as the standby of
// the new primary.

// node-local keys of the panel's .env: the promoted node keeps its own.
var localEnvKeys = []string{"PANEL_PUBLIC_IPV4", "PANEL_PUBLIC_IPV6", "PANEL_SITES_HTTPS_PORT", "PANEL_SSH_PORT", "PANEL_PORT",
	"PANEL_VERSION", "PANEL_INSTALL_METHOD", "PANEL_RELEASE_REPO", "APP_URL"}

const hookDir = "/etc/wspanel/mirror/hooks"

func fenceMarker(env *Env) string { return mirrorFile(env, "fenced") }

// fencedEdgeDir: beside the edge's sites (one filesystem: a rename, never a
// copy; the agent's state directory is a mount of its own). The edge imports
// sites/*.caddy only.
func fencedEdgeDir(env *Env) string {
	return filepath.Join(filepath.Dir(env.Cfg.ProxySitesDir), "sites-fenced")
}

// mirrorSuppressesSites: this node must not serve the sites (fenced, or a
// standby that holds sites' configuration).
func mirrorSuppressesSites(env *Env) bool {
	r := currentMirror(env).Role
	return r == roleFenced || r == roleStandby
}

// ---------------------------------------------------------------- promotion

// mirrorPromote (panel / CLI on the standby): with the primary reachable it
// is a planned switchover (nothing is lost); without it, the standby takes
// over with what it has.
func mirrorPromote(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Confirm string `json:"confirm"` // this node's id
		// AllowVersionMismatch: promote although the primary runs another
		// version (its state may be newer than this code understands).
		AllowVersionMismatch bool `json:"allow_version_mismatch"`
		// AllowUnseeded: promote although a replica is being seeded (its
		// data are incomplete).
		AllowUnseeded bool `json:"allow_unseeded"`
		// AllowPrimaryUp: promote although the primary's web server still
		// answers (only the mirror's link is down).
		AllowPrimaryUp bool `json:"allow_primary_up"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st := currentMirror(env)
	if st.Role != roleStandby {
		return nil, protocol.Conflict("only a standby can be promoted (this node is " + orNone(st.Role) + ")")
	}
	if p.Confirm != st.NodeID {
		return nil, protocol.Invalid("confirm: this node's id (" + st.NodeID + ")")
	}
	if v := peerVersionMismatch(); v != "" && !p.AllowVersionMismatch {
		return nil, protocol.Conflict("the primary runs another version of WSPanel: upgrade the older node first, or confirm the promotion despite it (allow_version_mismatch)")
	}
	if !hasPrimaryState(env) {
		return nil, errNoPrimaryState()
	}
	if _, err := helloPeer(ctx, env); err == nil {
		return promotePlanned(ctx, env, "ručně, primár předal provoz")
	}
	if e := unseededReplicas(env); len(e) > 0 && !p.AllowUnseeded {
		return nil, protocol.Conflict("the replica of " + strings.Join(e, ", ") + " is being seeded from the primary and does not hold all its data: wait for the seed, or confirm the promotion despite it (allow_unseeded)")
	}
	if !copiedOnce(env) && !p.AllowUnseeded {
		return nil, protocol.Conflict("the first copy of the sites' files has not finished: wait for it, or confirm the promotion despite it (allow_unseeded)")
	}
	// Two serving nodes: what visitors write on the old one from now on
	// would be lost.
	for _, port := range []string{"443", "80"} {
		if probePrimary(ctx, st)[port] && !p.AllowPrimaryUp {
			return nil, protocol.Conflict("the primary's web server still answers (port " + port + "), only the mirror's link is down: stop the primary first, or confirm the promotion despite it (allow_primary_up)")
		}
	}
	return promoteLocal(ctx, env, "ručně: primár neodpovídá", false, !p.AllowPrimaryUp)
}

func orNone(s string) string {
	if s == "" {
		return "not in a mirror"
	}
	return s
}

// promotePlanned: the primary stops taking writes, this node catches up
// with it (databases, files, state) and takes over.
func promotePlanned(ctx context.Context, env *Env, reason string) (any, error) {
	st := currentMirror(env)
	// The primary would be read-only while a first sync, or a replica that
	// cannot catch up, runs for minutes.
	if !hasPrimaryState(env) {
		return nil, errNoPrimaryState()
	}
	if e := seedingReplicas(env); len(e) > 0 {
		return nil, errSeeding(e)
	}
	// The hello reports the switchover from here on: the primary must not
	// take this node for a mere standby while it catches up.
	mirrorRuntime.mu.Lock()
	if mirrorRuntime.Switching || mirrorRuntime.Action != "" {
		mirrorRuntime.mu.Unlock()
		return nil, errRoleChanging()
	}
	mirrorRuntime.Switching = true
	mirrorRuntime.mu.Unlock()
	defer func() {
		mirrorRuntime.mu.Lock()
		mirrorRuntime.Switching = false
		mirrorRuntime.mu.Unlock()
	}()
	mirrorRuntime.event("info", "přepnutí: ověřuje se, že je kopie úplná (primár zatím obsluhuje)")
	if err := prepareSwitch(ctx, env); err != nil {
		mirrorRuntime.event("warning", "přepnutí se neuskutečnilo, primár obsluhuje dál: %v", err)
		return nil, err
	}
	giveUp := func(err error) (any, error) {
		mirrorRuntime.mu.Lock()
		mirrorRuntime.Switching = false
		mirrorRuntime.mu.Unlock()
		mirrorRuntime.event("warning", "přepnutí se neuskutečnilo, primár se vrací do provozu: %v", err)
		resumePrimary(ctx, env)
		return nil, err
	}
	var pos switchPositions
	if err := peerCall(ctx, env, "fence", map[string]any{"epoch": st.Epoch + 1, "reason": "switchover", "positions": true}, &pos); err != nil {
		return giveUp(fmt.Errorf("the primary did not hand over: %w", err))
	}
	mirrorRuntime.event("info", "přepnutí: primár je jen pro čtení, dohánění")
	if err := catchUp(ctx, env, pos); err != nil {
		return giveUp(err)
	}
	return promoteLocal(ctx, env, reason, false, false)
}

// catchUp: a last full cycle, proven complete, and every replica at the
// primary's last position.
func catchUp(ctx context.Context, env *Env, pos switchPositions) error {
	ctx, cancel := context.WithTimeout(ctx, switchCatchUpTimeout)
	defer cancel()
	peer := mirrorRuntime.peerInfo()
	shared := func(e string) bool {
		return slices.Contains(env.Cfg.DBEngines, e) && peer != nil && slices.Contains(peer.DBEngines, e)
	}
	// (A primary of an older version leaves out a position it could not read.)
	if (shared("mariadb") && pos.MariaDB == "") || (shared("postgresql") && pos.Postgres == "") {
		if !env.Cfg.DryRun {
			return errors.New("the primary did not say where its databases ended")
		}
	}
	if err := fullCycle(ctx, env); err != nil {
		return fmt.Errorf("the last sync: %w", err)
	}
	if e := seedingReplicas(env); len(e) > 0 {
		return errSeeding(e)
	}
	deadline := time.Now().Add(5 * time.Minute)
	for {
		ok := true
		if pos.MariaDB != "" && shared("mariadb") {
			out, err := (mariadb{}).sql(ctx, env, fmt.Sprintf("SELECT MASTER_GTID_WAIT('%s', 1)", sqlQuote(pos.MariaDB)))
			ok = ok && err == nil && strings.TrimSpace(out) == "0"
		}
		if pos.Postgres != "" && shared("postgresql") {
			out, err := (postgres{}).psql(ctx, env, "postgres", fmt.Sprintf("SELECT pg_last_wal_replay_lsn() >= '%s'::pg_lsn", sqlQuote(pos.Postgres)))
			ok = ok && err == nil && strings.TrimSpace(out) == "t"
		}
		ok = ok && kvBehind(ctx, env, pos.KV) == "" && streamsBehind(ctx, env, pos) == ""
		if ok {
			return nil
		}
		if time.Now().After(deadline) || ctx.Err() != nil {
			return errors.New("the databases did not catch up with the primary within 5 minutes")
		}
		time.Sleep(time.Second)
	}
}

// promoteLocal makes this standby the primary: its replicas take writes,
// the primary's state is applied, the sites start, DNS follows.
func promoteLocal(ctx context.Context, env *Env, reason string, auto, outage bool) (*RestoreReport, error) {
	if !mirrorRuntime.setAction("promoting") {
		return nil, protocol.Conflict("another change of role is running")
	}
	defer mirrorRuntime.setAction("")
	st := currentMirror(env)
	if st.Role != roleStandby {
		return nil, protocol.Conflict("only a standby can be promoted")
	}
	key, err := peerRecoveryKey(env)
	if err != nil {
		return nil, err
	}
	snap := mirrorFile(env, "snapshot.wspbak")
	if !fsx.Exists(snap) {
		return nil, protocol.Conflict("no copy of the primary's state yet")
	}
	restart := peerLeft()
	mirrorRuntime.event("danger", "povýšení tohoto serveru: %s", reason)
	stopSyncCycle()
	epoch := st.Epoch + 1
	if _, err := updateMirror(env, func(s *mirrorState) error { s.Epoch = epoch; return nil }); err != nil {
		return nil, err
	}
	// The old primary steps down if it can still hear us.
	fctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	_ = peerCall(fctx, env, "fence", map[string]any{"epoch": epoch, "reason": "replaced"}, nil)
	cancel()

	rep := &RestoreReport{}
	promoteDatabases(ctx, env, st, rep)
	streams := promoteStreams(ctx, env, rep)
	promoteKVReplicas(ctx, env, rep)
	stopTunnels()

	// The panel stops while its database and configuration are replaced.
	for _, u := range []string{"panel-scheduler.service", "panel-queue.service", "panel-web.service"} {
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", u)
	}
	local := readEnvKeys(filepath.Join(panelShared, ".env"), localEnvKeys)
	// This node's own rows of the panel's database (its game servers) are
	// kept across the replacement of the database.
	nodeLocal := filepath.Join(panelShared, "mirror-node-local.json")
	_ = os.Remove(nodeLocal)
	exported := artisanOK(ctx, env, rep, "panel:mirror-node-local", "export", nodeLocal)
	// The primary's sites left out of the mirror are parked here, nothing
	// of them is set up (mirrorlocal.go).
	// (Mid-promotion nothing returns early: an unreadable list is reported,
	// the restore below then fails on the same archive.)
	snapSites, err := snapshotSites(env)
	if err != nil {
		rep.problem("the primary's sites left out of the mirror: %v", err)
	}
	foreign := foreignInSnapshot(env, snapSites, rep)
	skipForeign := foreignFile(env.Cfg, foreign)
	instanceUsers, err := os.MkdirTemp("", "wspanel-instances-")
	if err != nil {
		rep.problem("the dedicated database servers: %v", err)
	}
	defer os.RemoveAll(instanceUsers)
	man, srep, err := restoreServerStateWith(ctx, env, snap, key, restoreOpts{
		instanceUsers:  instanceUsers,
		skipPaths:      []string{installFlags},
		skipAccountsOf: append([]string{"mariadb", "postgresql"}, streams.accounts()...), // they came with replication
		// The node's own certificate authority (--local-certs): the
		// certificates its panel's clients trust stay valid (the sites have
		// the mirror's shared one, sitesca.go). Parked sites are
		// written below.
		skipUnder: []string{authorityDir(env.Cfg, "local"), parkedDir(env.Cfg)},
		skip:      skipForeign,
	})
	settleParked(env, foreign, rep)
	man.Enabled = slices.DeleteFunc(man.Enabled, func(u string) bool { return skipForeign(filepath.Join(env.Cfg.SystemdDir, u)) })
	rep.Restored = append(rep.Restored, srep.Restored...)
	rep.Problems = append(rep.Problems, srep.Problems...)
	restoreErr := err
	if err != nil {
		rep.problem("applying the primary's state: %v", err)
	}
	if err := writeEnvKeys(env, filepath.Join(panelShared, ".env"), local); err != nil {
		rep.problem("the panel's own settings: %v", err)
	}
	rebuilt := map[string]bool{}
	if restoreErr == nil && instanceUsers != "" {
		rebuilt = rebuildInstances(ctx, env, instanceUsers, man.Dedicated, streams.instances, rep)
	}
	restoreMirrorDumps(ctx, env, rebuilt, streams.mongo, rep)
	artisan(ctx, env, rep, "migrate", "--force")
	// Before the import: it encrypts with the primary's APP_KEY, and the
	// cached configuration still has this node's old one.
	artisan(ctx, env, rep, "optimize")
	if exported {
		if artisanOK(ctx, env, rep, "panel:mirror-node-local", "import", nodeLocal) {
			_ = os.Remove(nodeLocal)
		}
	} else {
		rep.problem("this node's game servers could not be kept in the panel (export failed): they run, the panel lists the primary's")
	}

	// Roles first: from here on the edge may serve the sites. The visitors
	// (the floating IP, DNS) come only once it does.
	takingOver.Store(true)
	defer takingOver.Store(false)
	_, _ = updateMirror(env, func(s *mirrorState) error {
		s.Role, s.Since, s.PromotedAt, s.Fenced, s.Rejoin = rolePrimary, time.Now().UTC(), time.Now().UTC(), "", false
		s.tookOver(outage, restart, s.Since)
		return nil
	})
	promotedEpoch.Store(epoch)
	_ = os.Remove(fenceMarker(env))
	// The old primary may have come back while this ran (minutes): it is
	// told once more, right before this node serves.
	fctx, cancel = context.WithTimeout(ctx, 5*time.Second)
	_ = peerCall(fctx, env, "fence", map[string]any{"epoch": epoch, "reason": "replaced"}, nil)
	cancel()
	// Only with the primary's state applied: its list of sites is the truth,
	// with this node's own sites left out of the mirror (they never left)
	// and without the primary's (parked here).
	var keep map[string]bool
	ownDomains, ownUnits := ownLocalServing(env)
	if restoreErr == nil {
		current := slices.DeleteFunc(slices.Clone(man.Sites), func(d string) bool {
			return slices.ContainsFunc(foreign, func(st siteState) bool { return st.Domain == d })
		})
		current = append(current, ownDomains...)
		pruneStaleSites(ctx, env, current, rep)
		keep = map[string]bool{}
		for _, d := range current {
			keep[d] = true
		}
	}
	if len(ownDomains) > 0 {
		rep.ok("%d sites of this server left out of the mirror serve again", len(ownDomains))
	}
	// What the sites say of the server is this one's (envrefs.go).
	_, refProblems, refreshRefs := rewriteAllEnvRefs(ctx, env, refersTo("server."))
	for _, p := range refProblems {
		rep.problem("references in the environment: %s", p)
	}
	startServing(ctx, env, append(man.Enabled, ownUnits...), keep, rep)
	refreshRefs()
	_ = os.Remove(ownUnitsFile(env))
	// The floating IP right when the sites serve: the LAN follows in a second.
	takingOver.Store(false)
	reconcileVIP(ctx, env)
	dropStaleKVData(ctx, env)
	artisan(ctx, env, rep, "panel:sync")
	renewSitePrinting(ctx, env, rep)
	runHooks(ctx, env, "promote", rep)
	go reconcileWinDNS(context.WithoutCancel(ctx), env, func(string, ...any) {})
	mirrorRuntime.event("info", "tento server je teď primár (epocha %d)%s", epoch, problemsSuffix(rep))
	_ = auto
	mirrorWake()
	return rep, nil
}

func problemsSuffix(rep *RestoreReport) string {
	if len(rep.Problems) == 0 {
		return ""
	}
	return "; problémy: " + strings.Join(rep.Problems, "; ")
}

// takingOver: this node is already the primary, its sites do not run yet.
var takingOver atomic.Bool

// mountStartWait: how long a takeover waits for a site's network disk. Its
// unit goes on trying by itself (a NAS that is down, or was the old
// primary): the sites do not stay down with it.
const mountStartWait = 10 * time.Second

// sitesUnits: what runs for the sites served here, by what they are set up
// with: each one's Valkey or Redis, its disks, its application and its
// workers. The units enabled in systemd alone are not enough: a server
// started by hand runs without being enabled, and was missing after the
// takeover; so was a disk that was off on the node taken over from.
func sitesUnits(env *Env) []string {
	var out []string
	for _, st := range allSiteStates(env.Cfg) {
		l, err := layout(env.Cfg, st)
		if err != nil || st.Disabled || (st.Node != "" && st.Node != currentMirror(env).NodeID) {
			continue
		}
		if v := valkeyPaths(env, l); st.Valkey != nil && fsx.Exists(v.UnitFile) {
			out = append(out, v.Unit)
		}
		out = append(out, siteMountUnits(env, st, l)...)
		if _, err := currentRelease(l); err == nil {
			out = append(out, siteWorkerInstances(env, l)...)
		}
	}
	return out
}

// servingUnits: everything to stop when this node stops serving: what starts
// with the system, and what the sites have running besides.
func servingUnits(env *Env) []string {
	out := append(enabledUnits(env), sitesUnits(env)...)
	slices.Sort(out)
	return slices.Compact(out)
}

// startSites starts the given units and what the sites are set up with: the
// data servers first (the workers fail without them), and looks a moment
// later whether everything runs.
func startSites(ctx context.Context, env *Env, verb string, units []string, rep *RestoreReport) int {
	for _, u := range sitesUnits(env) {
		if !slices.Contains(units, u) {
			units = append(units, u)
		}
	}
	var data, rest []string
	for _, u := range units {
		if isDataUnit(u) {
			data = append(data, u)
		} else {
			rest = append(rest, u)
		}
	}
	n := startUnits(ctx, env, verb, data, rep) + startUnits(ctx, env, verb, rest, rep)
	go checkSitesRun(context.WithoutCancel(ctx), env, sitesUnits(env))
	return n
}

// sitesRunCheck: when the units are looked at after a takeover. A worker that
// failed while its database was starting has had time to come back.
var sitesRunCheck = []time.Duration{10 * time.Second, 50 * time.Second}

// checkSitesRun starts again what did not stay up, and says what will not.
func checkSitesRun(ctx context.Context, env *Env, units []string) {
	if env.Cfg.DryRun || len(units) == 0 {
		return
	}
	for i, wait := range sitesRunCheck {
		time.Sleep(wait)
		if currentMirror(env).Role != rolePrimary {
			return
		}
		procs, err := processStates(ctx, env, units)
		if err != nil {
			continue
		}
		var down []string
		for _, p := range procs {
			if p.Active != "active" {
				down = append(down, p.Unit)
			}
		}
		if len(down) == 0 {
			return
		}
		if i == len(sitesRunCheck)-1 {
			mirrorRuntime.event("danger", "po převzetí neběží: %s (web → Procesy, tlačítko Log ukáže důvod)", strings.Join(down, ", "))
			return
		}
		mirrorRuntime.event("warning", "po převzetí neběží, spouští se znovu: %s", strings.Join(down, ", "))
		startUnits(ctx, env, "start", down, &RestoreReport{})
	}
}

// startUnits enables the units and starts them (verb: start or restart), a
// few at a time: one after another, every slow one kept all the sites off
// the edge. Returns how many started.
func startUnits(ctx context.Context, env *Env, verb string, units []string, rep *RestoreReport) int {
	errs := make([]error, len(units))
	slots := make(chan struct{}, 8)
	var wg sync.WaitGroup
	for i, u := range units {
		wg.Add(1)
		slots <- struct{}{}
		go func() {
			defer wg.Done()
			defer func() { <-slots }()
			_, _ = env.Exec.Run(ctx, "systemctl", "enable", u)
			if strings.HasPrefix(u, "wspanel-mount-") {
				mctx, cancel := context.WithTimeout(ctx, mountStartWait)
				defer cancel()
				_, errs[i] = env.Exec.Run(mctx, "systemctl", verb, u)
				return
			}
			_, errs[i] = env.Exec.Run(ctx, "systemctl", verb, u)
		}()
	}
	wg.Wait()
	started := 0
	for i, u := range units {
		if errs[i] != nil {
			rep.problem("unit %s: %v", u, errs[i])
		} else {
			started++
		}
	}
	return started
}

// startServing: the sites' units, PHP-FPM, the web tiers, the edge, mail.
func startServing(ctx context.Context, env *Env, enabled []string, keep map[string]bool, rep *RestoreReport) {
	_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	restoreFencedEdges(env, keep)
	for _, v := range env.Cfg.PHPVersions {
		_, _ = env.Exec.Run(ctx, "systemctl", "restart", config.ForVersion(env.Cfg.FPMUnit, v))
	}
	units := slices.DeleteFunc(slices.Clone(enabled), func(u string) bool { return strings.HasPrefix(u, "wspanel-mirror-") })
	started := startSites(ctx, env, "restart", units, rep)
	rep.ok("%d units of the sites started", started)
	for _, u := range []string{"panel-static.service", "panel-web.service", env.Cfg.ProxyUnit} {
		if _, err := env.Exec.Run(ctx, "systemctl", "restart", u); err != nil {
			rep.problem("%s: %v", u, err)
		}
	}
	for _, s := range []string{"postfix", "dovecot", "rspamd", "opendkim"} {
		if res, err := env.Exec.Run(ctx, "systemctl", "is-enabled", s+".service"); err == nil && strings.TrimSpace(res.Stdout) == "enabled" {
			_, _ = env.Exec.Run(ctx, "systemctl", "restart", s+".service")
		}
	}
	for _, u := range []string{"panel-scheduler.service", "panel-queue.service"} {
		_, _ = env.Exec.Run(ctx, "systemctl", "start", u)
	}
}

// restoreMirrorDumps: MongoDB's databases from the newest dumps, and those
// of dedicated servers that were not set up again (rebuilt: done already)
// into the shared server, as a server restore does. mongoReplica: MongoDB
// was replicated, its dumps are older than what it holds.
func restoreMirrorDumps(ctx context.Context, env *Env, rebuilt map[string]bool, mongoReplica bool, rep *RestoreReport) {
	entries, _ := os.ReadDir(dumpsDir(env))
	n := 0
	for _, e := range entries {
		engine, rest, ok := strings.Cut(e.Name(), "--")
		if !ok || strings.HasPrefix(e.Name(), ".") {
			continue
		}
		eng, err := engineFor(env, engine)
		if err != nil {
			rep.problem("database %s: %v", e.Name(), err)
			continue
		}
		name := strings.TrimSuffix(rest, eng.ext())
		if rebuilt[engine+"/"+name] || (engine == "mongodb" && mongoReplica) {
			continue
		}
		d := dbRef{Engine: engine, Name: name}
		if err := ensureDatabase(ctx, env, d); err != nil {
			rep.problem("database %s/%s: %v", engine, name, err)
			continue
		}
		if err := restoreDump(ctx, env, eng, name, filepath.Join(dumpsDir(env), e.Name())); err != nil {
			rep.problem("database %s/%s: %v", engine, name, err)
			continue
		}
		n++
	}
	if n > 0 {
		rep.ok("%d databases from the newest dumps", n)
	}
}

// artisanOK: artisan, reporting whether it succeeded.
func artisanOK(ctx context.Context, env *Env, rep *RestoreReport, args ...string) bool {
	n := len(rep.Problems)
	artisan(ctx, env, rep, args...)
	return len(rep.Problems) == n
}

// artisan runs a panel command as the panel's user.
func artisan(ctx context.Context, env *Env, rep *RestoreReport, args ...string) {
	php := "/usr/bin/php" // the panel's PHP (install.sh points the alternative at it)
	full := append([]string{"--reuid=panel", "--regid=panel", "--init-groups", "--reset-env", "--", php, "/srv/panel/current/artisan"}, args...)
	actx, cancel := context.WithTimeout(ctx, 10*time.Minute)
	defer cancel()
	if _, err := env.Exec.RunIO(actx, nil, nil, "setpriv", full...); err != nil {
		rep.problem("artisan %s: %v", args[0], err)
	}
}

// runHooks: the administrator's own scripts (a router's port forward, a
// load balancer): root's executables in hooks/<event>.d, run in name order.
func runHooks(ctx context.Context, env *Env, event string, rep *RestoreReport) {
	dir := filepath.Join(hookDir, event+".d")
	entries, err := os.ReadDir(dir)
	if err != nil {
		return
	}
	st := currentMirror(env)
	for _, e := range entries {
		path := filepath.Join(dir, e.Name())
		fi, err := os.Lstat(path)
		if err != nil || !fi.Mode().IsRegular() || fi.Mode()&0o111 == 0 || fi.Mode()&0o022 != 0 {
			continue
		}
		if sys, ok := fi.Sys().(*syscall.Stat_t); !ok || sys.Uid != 0 {
			continue
		}
		hctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
		_, err = env.Exec.RunIO(hctx, nil, nil, "mirror-hook", path, event, st.NodeID, st.LANAddress, st.PublicIPv4)
		cancel()
		if err != nil {
			rep.problem("hook %s: %v", e.Name(), err)
		} else {
			rep.ok("hook %s", e.Name())
		}
	}
}

// ---------------------------------------------------------------- the panel's .env

func readEnvKeys(path string, keys []string) map[string]string {
	out := map[string]string{}
	b, err := readPanelFile(path)
	if err != nil {
		return out
	}
	sc := bufio.NewScanner(bytes.NewReader(b))
	for sc.Scan() {
		k, v, ok := strings.Cut(sc.Text(), "=")
		if ok && slices.Contains(keys, k) {
			out[k] = v
		}
	}
	return out
}

// writeEnvKeys puts the given keys back into the .env (owner panel, 0600).
func writeEnvKeys(env *Env, path string, values map[string]string) error {
	if len(values) == 0 {
		return nil
	}
	b, err := readPanelFile(path)
	if err != nil {
		return err
	}
	lines := strings.Split(strings.TrimRight(string(b), "\n"), "\n")
	seen := map[string]bool{}
	for i, l := range lines {
		k, _, ok := strings.Cut(l, "=")
		if v, has := values[k]; ok && has {
			lines[i], seen[k] = k+"="+v, true
		}
	}
	for _, k := range sortedKeys(values) {
		if !seen[k] && envKeyRe.MatchString(k) {
			lines = append(lines, k+"="+values[k])
		}
	}
	owner, err := lookupOwner(env, "panel")
	if err != nil {
		owner = fsx.Root
	}
	return writePanelFile(env, path, []byte(strings.Join(lines, "\n")+"\n"), 0o600, owner)
}

// ---------------------------------------------------------------- fencing

// peerFence: the other node took over (or asks for a switchover).
func peerFence(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Epoch     int64  `json:"epoch"`
		Reason    string `json:"reason"`
		Positions bool   `json:"positions"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		return nil, err
	}
	st := currentMirror(env)
	if st.Role != rolePrimary && st.Role != roleFenced {
		return map[string]any{"fenced": false}, nil
	}
	if p.Epoch <= st.Epoch {
		return nil, fmt.Errorf("epoch %d is not newer than this node's %d", p.Epoch, st.Epoch)
	}
	reason := "replaced"
	if p.Reason == "switchover" {
		reason = "switchover"
	}
	if st.Role == roleFenced && st.Fenced == reason && !p.Positions {
		return map[string]any{"fenced": true}, nil // told again (the promotion's last word)
	}
	if err := fenceLocal(ctx, env, reason); err != nil {
		return nil, err
	}
	if !p.Positions {
		return map[string]any{"fenced": true}, nil
	}
	return lastPositions(ctx, env)
}

// fenceLocal: this node stops serving (role fenced).
func fenceLocal(ctx context.Context, env *Env, reason string) error {
	st, err := updateMirror(env, func(s *mirrorState) error {
		if s.Role != rolePrimary && s.Role != roleFenced {
			return protocol.Conflict("only a primary is fenced")
		}
		// The other node says it took over what this one handed to it.
		s.Rejoin = s.Role == roleFenced && reason == "replaced" && (s.Fenced == "switchover" || s.Rejoin)
		s.Role, s.Fenced, s.Since = roleFenced, reason, time.Now().UTC()
		return nil
	})
	if err != nil {
		return err
	}
	// The floating IP goes first and at once: not after the loop's check
	// for a conflict (it may hold vipMu for a couple of seconds); the loop
	// never takes it again now that the role is fenced, and announces it
	// only while serving.
	if err := releaseVIP(ctx, env, st.VIP); err != nil {
		mirrorRuntime.event("danger", "plovoucí IP se nepodařilo uvolnit: %v", err)
	}
	promotedEpoch.Store(0)
	if reason == reasonStarting {
		mirrorRuntime.event("info", "po startu čeká na potvrzení zrcadla, do té doby neobsluhuje weby")
	} else {
		mirrorRuntime.event("danger", "tento server přestal obsluhovat weby (%s)", reason)
	}
	_ = writeMirrorFile(env, "fenced", []byte(reason+"\n"))
	enforceFence(ctx, env)
	return nil
}

// fenceMu: enforcing a fence and lifting it never interleave. At a start
// the edge's renderer enforces the fence in a goroutine of its own while
// the loop may already lift it (the standby confirmed): unserialized, the
// late enforcement left a serving primary with read-only databases and its
// sites' units stopped.
var fenceMu sync.Mutex

// enforceFence: also at the agent's start (the units started with the
// system). Only while the node must not serve, checked under fenceMu.
func enforceFence(ctx context.Context, env *Env) {
	fenceMu.Lock()
	defer fenceMu.Unlock()
	if r := currentMirror(env).Role; r != roleFenced && r != roleStandby {
		return // lifted meanwhile
	}
	// The floating IP first: clients stop reaching this node at once.
	reconcileVIP(ctx, env)
	if slices.Contains(env.Cfg.DBEngines, "mariadb") {
		// Read-only also when MariaDB starts again (a reboot).
		_, _ = writeFileIfChanged(env, filepath.Join(env.Cfg.MariaDBConfDir, mariadbMirrorCf), mariadbMirrorConfig(currentMirror(env).NodeID, true), 0o644, fsx.Root)
	}
	databasesReadOnly(ctx, env, true)
	if err := putEdgesAside(env); err != nil {
		mirrorRuntime.event("warning", "weby se nepodařilo stáhnout z edge: %v", err)
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "reload", env.Cfg.ProxyUnit)
	for _, s := range []string{"postfix", "dovecot"} {
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", s+".service")
	}
	handingOver, standby := currentMirror(env).Fenced == "switchover", currentMirror(env).Role == roleStandby
	for _, u := range servingUnits(env) {
		if !strings.HasPrefix(u, "wspanel-mirror-") && u != "wspanel-site-guard.service" && !(handingOver && isDataUnit(u)) &&
			!(standby && strings.HasPrefix(u, "wspanel-db-")) { // a replica of the primary's
			_, _ = env.Exec.Run(ctx, "systemctl", "stop", u)
		}
	}
	forgetStopped(ctx, env)
	// After the sites are off: MongoDB and the dedicated servers may take
	// seconds to answer, and nothing may be served meanwhile. (A primary
	// that only waits for the standby's word after its start may serve
	// again in a moment: not then.)
	if st := currentMirror(env); st.Role == roleFenced && st.Fenced != reasonStarting {
		streamsReadOnly(ctx, env, true)
	}
	if handingOver {
		stopWriters(ctx, env)
	}
}

// keepFenced: cheap checks every tick of a fenced node; acts only when
// something came back.
func keepFenced(ctx context.Context, env *Env) {
	// A hung database must not stall the loop (the node could not come back).
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	fenceMu.Lock()
	defer fenceMu.Unlock()
	if currentMirror(env).Role != roleFenced {
		return // lifted meanwhile (the panel's Znovu obsluhovat)
	}
	keepSitesOff(ctx, env)
	if slices.Contains(env.Cfg.DBEngines, "mariadb") {
		if out, err := (mariadb{}).sql(ctx, env, "SELECT @@read_only"); err == nil && strings.TrimSpace(out) == "0" {
			databasesReadOnly(ctx, env, true)
		}
	}
	if slices.Contains(env.Cfg.DBEngines, "postgresql") {
		if out, err := (postgres{}).psql(ctx, env, "postgres", "SHOW default_transaction_read_only"); err == nil && strings.TrimSpace(out) == "off" {
			databasesReadOnly(ctx, env, true)
		}
	}
	checkStreams(ctx, env, true)
}

// keepServing: the serving primary's databases take writes, every tick.
// Lifting a fence sets them writable, but at a boot the database may not
// be up yet when that happens (the edge's gate made it start read-only):
// whatever the path, a primary with a read-only database is put right here
// and it is reported.
func keepServing(ctx context.Context, env *Env) {
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	fenceMu.Lock()
	defer fenceMu.Unlock()
	if currentMirror(env).Role != rolePrimary {
		return
	}
	if slices.Contains(env.Cfg.DBEngines, "mariadb") {
		if out, err := (mariadb{}).sql(ctx, env, "SELECT @@read_only"); err == nil && strings.TrimSpace(out) == "1" {
			_, _ = writeFileIfChanged(env, filepath.Join(env.Cfg.MariaDBConfDir, mariadbMirrorCf), mariadbMirrorConfig(currentMirror(env).NodeID, false), 0o644, fsx.Root)
			if _, err := (mariadb{}).sql(ctx, env, "SET GLOBAL read_only = OFF"); err == nil {
				mirrorRuntime.event("warning", "MariaDB primáru byla jen pro čtení: znovu přijímá zápisy")
			}
		}
	}
	if slices.Contains(env.Cfg.DBEngines, "postgresql") {
		if out, err := (postgres{}).psql(ctx, env, "postgres", "SHOW default_transaction_read_only"); err == nil && strings.TrimSpace(out) == "on" {
			if _, err := (postgres{}).psql(ctx, env, "postgres", "ALTER SYSTEM RESET default_transaction_read_only; SELECT pg_reload_conf();"); err == nil {
				mirrorRuntime.event("warning", "PostgreSQL primáru byl jen pro čtení: znovu přijímá zápisy")
			}
		}
	}
	checkStreams(ctx, env, false)
}

// keepSitesOff: a node that must not serve (fenced, standby) takes the
// sites' edge blocks off whenever they appear (rendered at its start).
func keepSitesOff(ctx context.Context, env *Env) {
	if files, _ := filepath.Glob(filepath.Join(env.Cfg.ProxySitesDir, "*.caddy")); len(files) > 0 {
		if err := putEdgesAside(env); err != nil {
			mirrorRuntime.event("warning", "weby se nepodařilo stáhnout z edge: %v", err)
		}
		_, _ = env.Exec.Run(ctx, "systemctl", "reload", env.Cfg.ProxyUnit)
	}
}

// putEdgesAside: the sites' edge blocks leave the edge (the panel stays).
func putEdgesAside(env *Env) error {
	files, err := filepath.Glob(filepath.Join(env.Cfg.ProxySitesDir, "*.caddy"))
	if err != nil || len(files) == 0 {
		return err
	}
	if err := env.FS.MkdirAll(fencedEdgeDir(env), 0o700, fsx.Root); err != nil {
		return err
	}
	for _, f := range files {
		if err := os.Rename(f, filepath.Join(fencedEdgeDir(env), filepath.Base(f))); err != nil {
			return err
		}
	}
	return nil
}

// restoreFencedEdges puts the edge blocks put aside back. keep (nil: all)
// limits it to the sites that exist: at a promotion the primary's, so a
// site deleted there does not come back from this node's old blocks.
func restoreFencedEdges(env *Env, keep map[string]bool) {
	files, _ := filepath.Glob(filepath.Join(fencedEdgeDir(env), "*.caddy"))
	for _, f := range files {
		dst := filepath.Join(env.Cfg.ProxySitesDir, filepath.Base(f))
		if fsx.Exists(dst) || (keep != nil && !keep[strings.TrimSuffix(filepath.Base(f), ".caddy")]) {
			_ = os.Remove(f) // a newer one is in place (the promotion wrote it), or the site is gone
			continue
		}
		_ = os.Rename(f, dst)
	}
	// The slot each site's edge block reads, as the site's state has it.
	for _, st := range allSiteStates(env.Cfg) {
		if l, err := layout(env.Cfg, st); err == nil && fsx.Exists(l.EdgeFile) {
			_ = writeUpstream(env, l, &undo{})
		}
	}
}

// moveFile: a rename, or (another filesystem: the agent's state directory
// is a mount of its own) a copy with the same mode, then the original goes.
func moveFile(src, dst string) error {
	err := os.Rename(src, dst)
	if err == nil || !errors.Is(err, syscall.EXDEV) {
		return err
	}
	fi, err := os.Lstat(src)
	if err != nil {
		return err
	}
	if !fi.Mode().IsRegular() {
		return fmt.Errorf("%s: not a regular file", src)
	}
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()
	out, err := os.OpenFile(dst, os.O_CREATE|os.O_EXCL|os.O_WRONLY, fi.Mode().Perm())
	if err != nil {
		return err
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		_ = os.Remove(dst)
		return err
	}
	if err := out.Close(); err != nil {
		_ = os.Remove(dst)
		return err
	}
	return os.Remove(src)
}

// staleSitesWait: how long a promotion waits for a move of the backups.
const staleSitesWait = 20 * time.Second

// pruneStaleSites: at a promotion, what this node has of sites the
// primary no longer has (deleted while this node was the standby, or
// fenced): their state and generated configuration go aside (into the
// backup folder; their files stay where they are), so the edge does not
// serve, and the next archive does not list, a site the panel lost.
func pruneStaleSites(ctx context.Context, env *Env, current []string, rep *RestoreReport) {
	keep := map[string]bool{}
	for _, d := range current {
		keep[d] = true
	}
	var aside string
	n := 0
	for _, st := range allSiteStates(env.Cfg) {
		if keep[st.Domain] {
			continue
		}
		if aside == "" {
			// A promotion never waits long for the backups, nor fails without
			// their disk: it keeps these few files in its own folder then.
			parent := filepath.Join(env.Cfg.BackupDir, "mirror")
			lctx, cancel := context.WithTimeout(ctx, staleSitesWait)
			done, err := useBackups(lctx, env, "backups")
			cancel()
			if err != nil {
				parent = mirrorDir(env)
			} else {
				defer done()
			}
			aside = filepath.Join(parent, "stale-sites-"+time.Now().UTC().Format("20060102T150405Z"))
			if err := env.FS.MkdirAll(aside, 0o700, fsx.Root); err != nil {
				rep.problem("stale sites: %v", err)
				return
			}
		}
		files := []string{siteStatePath(env.Cfg, st.Domain)}
		if l, err := layout(env.Cfg, st); err == nil {
			files = append(files, l.EdgeFile, l.UpstreamFile, l.WebFile, l.PoolFile, l.AppUnitFile, l.InstanceConfig, l.TmpfilesFile)
		}
		dir := filepath.Join(aside, st.Domain)
		_ = env.FS.MkdirAll(dir, 0o700, fsx.Root)
		for i, f := range files {
			if f == "" || !fsx.Exists(f) {
				continue
			}
			// The edge's and the web tier's blocks share a name.
			dst := filepath.Join(dir, fmt.Sprintf("%d-%s", i, filepath.Base(f)))
			if err := moveFile(f, dst); err != nil {
				rep.problem("stale site %s: %v", st.Domain, err)
			}
		}
		n++
	}
	if n > 0 {
		rep.ok("%d sites the primary no longer has: their configuration moved to %s", n, aside)
	}
}

// unfenceLocal: serving again (edge blocks, mail, writes).
func unfenceLocal(ctx context.Context, env *Env) error {
	fenceMu.Lock()
	defer fenceMu.Unlock()
	return unfenceLocked(ctx, env, func() error { return nil })
}

// unfenceLocked: unfenceLocal's work, fenceMu held. still: whether the node
// may serve after all, asked once the databases are ready and before anything
// is served.
func unfenceLocked(ctx context.Context, env *Env, still func() error) error {
	mariadbStarts := func(readOnly bool) {
		if slices.Contains(env.Cfg.DBEngines, "mariadb") {
			_, _ = writeFileIfChanged(env, filepath.Join(env.Cfg.MariaDBConfDir, mariadbMirrorCf), mariadbMirrorConfig(currentMirror(env).NodeID, readOnly), 0o644, fsx.Root)
		}
	}
	// The sites come after their databases: right after a boot those are
	// still starting, and a site served before them could not write.
	mariadbStarts(false)
	databasesWritable(ctx, env)
	if err := still(); err != nil {
		mariadbStarts(true)
		databasesReadOnly(ctx, env, true)
		return err
	}
	_ = os.Remove(fenceMarker(env))
	streamsReadOnly(ctx, env, false)
	restoreFencedEdges(env, nil)
	startSites(ctx, env, "start", slices.DeleteFunc(enabledUnits(env), func(u string) bool { return strings.HasPrefix(u, "wspanel-mirror-") }), &RestoreReport{})
	for _, s := range []string{"postfix", "dovecot"} {
		if res, err := env.Exec.Run(ctx, "systemctl", "is-enabled", s+".service"); err == nil && strings.TrimSpace(res.Stdout) == "enabled" {
			_, _ = env.Exec.Run(ctx, "systemctl", "start", s+".service")
		}
	}
	_, err := env.Exec.Run(ctx, "systemctl", "reload", env.Cfg.ProxyUnit)
	return err
}

// errFenceStays: while this node was getting ready to serve, the fence it was
// lifting became another one.
var errFenceStays = protocol.Conflict("the other server took over meanwhile or does not answer: this one stays fenced")

// sameFence: the fence is the one it was.
func (s *mirrorState) sameFence(was *mirrorState) bool {
	return s.Role == roleFenced && s.Fenced == was.Fenced && s.Since.Equal(was.Since) && s.Epoch == was.Epoch
}

// serveDecision: why a fenced node may serve again.
type serveDecision struct {
	fence *mirrorState // the fence it was made about
	at    time.Time    // when the other node was asked
	// still asks everything once more, when time has passed since.
	still func(ctx context.Context) bool
}

// peerStillStands: the other node answers and did not take over. Silence is
// no answer: the loop tries again.
func peerStillStands(env *Env, fence *mirrorState) func(context.Context) bool {
	return func(ctx context.Context) bool {
		them, err := helloPeer(ctx, env)
		return err == nil && them.Role != rolePrimary && !peerTookOver(fence, *them)
	}
}

func unfenceToPrimary(ctx context.Context, env *Env, d serveDecision) error {
	err := liftFence(ctx, env, d)
	if errors.Is(err, errFenceStays) {
		enforceFence(ctx, env) // whatever was lifted by then goes back
	}
	return err
}

func liftFence(ctx context.Context, env *Env, d serveDecision) error {
	// The role changes under the same lock: an enforcement waiting for it
	// must find the node serving, not fenced.
	fenceMu.Lock()
	defer fenceMu.Unlock()
	st := currentMirror(env)
	if st.Role != roleFenced {
		return nil // it serves already, or follows another
	}
	if !st.sameFence(d.fence) {
		return errFenceStays
	}
	if err := unfenceLocked(ctx, env, func() error {
		// Waiting for the lock and for the databases takes time, in which
		// the other node may have taken over.
		if time.Since(d.at) > 2*time.Second {
			hctx, cancel := context.WithTimeout(ctx, 10*time.Second)
			defer cancel()
			if !d.still(hctx) {
				return errFenceStays
			}
		}
		if !currentMirror(env).sameFence(d.fence) {
			return errFenceStays
		}
		return nil
	}); err != nil {
		return err
	}
	_, err := updateMirror(env, func(s *mirrorState) error {
		if !s.sameFence(d.fence) {
			return errFenceStays
		}
		s.Role, s.Fenced, s.Since, s.Rejoin = rolePrimary, "", time.Now().UTC(), false
		return nil
	})
	if err == nil {
		mirrorRuntime.event("info", "tento server znovu obsluhuje weby (zrcadlo provoz nepřevzalo)")
	}
	return err
}

// mirrorUnfence (panel / CLI): a fenced node serves again, e.g. after a
// switchover that did not complete. Refused while the peer is primary.
func mirrorUnfence(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st := currentMirror(env)
	if st.Role != roleFenced {
		return nil, protocol.Conflict("this node is not fenced")
	}
	asked := time.Now()
	if them, err := helloPeer(ctx, env); err == nil && (them.Role == rolePrimary || them.Action != "" || them.Epoch > st.Epoch) {
		return nil, protocol.Conflict("the other node is the primary now or is taking over: rejoin as its standby instead")
	} else if err != nil {
		return nil, protocol.Conflict("the other node does not answer, so it cannot be told it is not primary: " + err.Error())
	}
	if err := unfenceToPrimary(ctx, env, serveDecision{st, asked, peerStillStands(env, st)}); err != nil {
		return nil, err
	}
	return map[string]any{"role": rolePrimary}, nil
}

// ---------------------------------------------------------------- rejoin and switchover

// mirrorRejoin: the old (fenced) primary becomes the standby of the new
// one. Its databases are seeded again (what it had is dumped aside first),
// its files follow the new primary (what only it had goes to a backup dir).
func mirrorRejoin(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	rejoinMu.Lock()
	defer rejoinMu.Unlock()
	st := currentMirror(env)
	if st.Role != roleFenced {
		return nil, protocol.Conflict("only a fenced node rejoins")
	}
	them, err := helloPeer(ctx, env)
	if err != nil {
		return nil, protocol.Conflict("the other node does not answer: " + err.Error())
	}
	if them.Role != rolePrimary {
		return nil, protocol.Conflict("the other node is not the primary (" + orNone(them.Role) + ")")
	}
	// The new primary took this node's state with its recovery key when it
	// was promoted: its snapshots open with this node's own key.
	if !fsx.Exists(mirrorFile(env, "peer-recovery.key")) {
		key, err := signingKey(env)
		if err != nil {
			return nil, err
		}
		if err := writeMirrorFile(env, "peer-recovery.key", []byte(hex.EncodeToString(key)+"\n")); err != nil {
			return nil, err
		}
	}
	backup := filepath.Join(env.Cfg.BackupDir, "mirror", "rejoin-"+time.Now().UTC().Format("20060102T150405Z"))
	if err := env.FS.MkdirAll(backup, 0o700, fsx.Root); err != nil {
		return nil, err
	}
	// Its own state as it is now (the panel's database, settings, what it
	// changed while cut off): the next promotion would replace it.
	if _, err := makeServerArchive(ctx, env, backup, "before-rejoin-", false); err != nil {
		return nil, fmt.Errorf("saving this server's state before the rejoin: %w", err)
	}
	if err := writeMirrorFile(env, "rejoin-backup", []byte(backup+"\n")); err != nil {
		return nil, err
	}
	// The databases are seeded later in the cycle than the files: their
	// own marker (PostgreSQL keeps its data aside under a name of its own).
	if err := writeMirrorFile(env, "rejoin-db", []byte(backup+"\n")); err != nil {
		return nil, err
	}
	// What it copied as a standby before is not the new primary's.
	if err := forgetCopies(env, backup); err != nil {
		return nil, err
	}
	// The sites' processes stay off on a standby, also after a reboot.
	// Those of its own sites left out of the mirror are enabled again when
	// it serves (a switchover back).
	saveOwnLocalUnits(env)
	for _, u := range servingUnits(env) {
		if !strings.HasPrefix(u, "wspanel-mirror-") && u != "wspanel-site-guard.service" {
			_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", u)
		}
	}
	for _, e := range []string{"mariadb", "postgresql"} {
		_ = os.Remove(seededMark(env, e))
	}
	if err := rejoinStreams(env); err != nil {
		return nil, err
	}
	if _, err := updateMirror(env, func(s *mirrorState) error {
		s.Role, s.Fenced, s.Since, s.Epoch, s.Rejoin = roleStandby, "", time.Now().UTC(), them.Epoch, false
		s.ReturnDue, s.ReturnFailed = false, 0
		return nil
	}); err != nil {
		return nil, err
	}
	promotedEpoch.Store(0)
	reconcileVIP(ctx, env)
	mirrorRuntime.event("info", "připojeno zpět jako zrcadlo serveru %s; co měl jen tento server, je uloženo v %s", them.Name, backup)
	mirrorWake()
	return map[string]any{"role": roleStandby, "backup": backup}, nil
}

// rejoinMu: the switchover's own rejoin, the loop's and the panel's button
// never run at once.
var rejoinMu sync.Mutex

const rejoinRetry = 30 * time.Second

// rejoinTried: when the loop last tried, and what it last reported (one
// event per reason, not one per try). The loop only.
var (
	rejoinTried    time.Time
	rejoinReported string
)

// rejoinAfterSwitchover: a node that handed over as planned follows the new
// primary, whichever of the two the switchover was started on, and tries
// again when it did not work (the new primary is busy, a restart).
func rejoinAfterSwitchover(ctx context.Context, env *Env, st *mirrorState, them *helloInfo, logf func(string, ...any)) {
	// (Still "switchover": the new primary's last word did not arrive.)
	if !(st.Rejoin || st.Fenced == "switchover" || homeRejoins(st, them)) || them.Role != rolePrimary || them.Action != "" || time.Since(rejoinTried) < rejoinRetry {
		return
	}
	rejoinTried = time.Now()
	if _, err := mirrorRejoin(context.WithoutCancel(ctx), env, json.RawMessage("{}")); err != nil {
		if currentMirror(env).Role != roleFenced {
			return // the switchover's own came first
		}
		logf("mirror: rejoining after the switchover: %v", err)
		if err.Error() != rejoinReported {
			rejoinReported = err.Error()
			mirrorRuntime.event("warning", "připojení zpět jako zrcadlo se zatím nepovedlo, zkouší se dál: %v", err)
		}
		return
	}
	rejoinReported = ""
}

// mirrorSwitchover (panel / CLI on the primary): the standby takes over
// without losing anything, this node becomes its standby.
func mirrorSwitchover(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st := currentMirror(env)
	if st.Role != rolePrimary || st.Peer == nil {
		return nil, protocol.Conflict("a switchover starts on the primary of a paired mirror")
	}
	them, err := helloPeer(ctx, env)
	if err != nil || them.Role != roleStandby {
		return nil, protocol.Conflict("the standby does not answer or is not a standby")
	}
	if err := peerNotReady(them); err != nil {
		return nil, err
	}
	var out map[string]any
	if err := peerCall(ctx, env, "promote", map[string]any{"reason": "planned switchover from " + st.Name}, &out); err != nil {
		return nil, fmt.Errorf("the standby did not take over: %w", err)
	}
	// This node was fenced during the handover; now it follows the new primary.
	// (The loop does the same: it may have been first, and it tries again.)
	if _, err := mirrorRejoin(ctx, env, nil); err != nil && currentMirror(env).Role != roleStandby {
		return map[string]any{"switched": true, "rejoin_error": err.Error()}, nil
	}
	return map[string]any{"switched": true, "standby": out}, nil
}

// peerPromote: the primary asks this standby to take over (switchover).
func peerPromote(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Reason string `json:"reason"`
	}
	_ = json.Unmarshal(raw, &p)
	if p.Reason == "" {
		p.Reason = "planned switchover"
	}
	rep, err := promotePlanned(ctx, env, p.Reason)
	if err != nil {
		return nil, err
	}
	return rep, nil
}

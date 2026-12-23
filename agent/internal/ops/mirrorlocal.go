package ops

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Sites left out of the mirror. Such a site belongs to the node it was
// marked on (siteState.Node, that node's mirror id) and runs there only,
// while that node serves the sites:
//
//   - its files are not copied (the standby's copy goes; on its own node,
//     while a standby, they are protected from the copy);
//   - its databases (the shared MariaDB only: PostgreSQL replicates the
//     whole server) are kept out of replication and out of a seed, on both
//     sides;
//   - on the other node, after a promotion, it is parked: its state is kept
//     in StateDir/sites-elsewhere (so the panel and a later promotion of
//     its own node know it), nothing of it is set up (no edge, no pool, no
//     units). Every loop over the sites reads StateDir/sites only, so a
//     parked site is in none of them;
//   - back on its own node (a switchover back), it serves again with what
//     it had: its state, files, databases and units never left.

func parkedDir(cfg config.Config) string { return filepath.Join(cfg.StateDir, "sites-elsewhere") }

func parkedPath(cfg config.Config, domain string) string {
	return filepath.Join(parkedDir(cfg), domain+".json")
}

// parkedSiteStates: the sites of the other node kept here.
func parkedSiteStates(cfg config.Config) []siteState {
	files, _ := filepath.Glob(filepath.Join(parkedDir(cfg), "*.json"))
	out := make([]siteState, 0, len(files))
	for _, f := range files {
		var st siteState
		if b, err := os.ReadFile(f); err == nil && json.Unmarshal(b, &st) == nil && st.Domain != "" {
			out = append(out, st)
		}
	}
	return out
}

// knownSiteStates: this node's sites and those parked here (what a new
// site must not collide with: its domain, its ports).
func knownSiteStates(cfg config.Config) []siteState {
	return append(allSiteStates(cfg), parkedSiteStates(cfg)...)
}

// parkedSite: the state of a site parked here (nil: none).
func parkedSite(cfg config.Config, domain string) *siteState {
	b, err := os.ReadFile(parkedPath(cfg, domain))
	if err != nil {
		return nil
	}
	var st siteState
	if json.Unmarshal(b, &st) != nil || st.Domain != domain {
		return nil
	}
	return &st
}

// errParked: an operation on a site that runs on the other node only.
func errParked(st *siteState) error {
	return protocol.Conflict(fmt.Sprintf("site %s is left out of the mirror and runs only on the other server (node %s); manage it there while that server serves the sites", st.Domain, st.Node))
}

// localOwned: a site left out of the mirror that belongs to this node.
func localOwned(env *Env, st siteState) bool {
	return st.Node != "" && st.Node == currentMirror(env).NodeID
}

// siteUnitFile: a systemd unit (or tmpfiles entry) of the site's user.
func siteUnitFile(user, base string) bool {
	return strings.HasPrefix(base, "wspanel-"+user+"-") || strings.HasPrefix(base, "wspanel-"+user+"@") ||
		base == "wspanel-"+user+".conf" || base == "wspanel-"+user+".service"
}

// siteConfigFiles: the files the agent generated for the site on this node
// (what a parked site must not have).
func siteConfigFiles(cfg config.Config, st siteState) []string {
	var out []string
	if l, err := layout(cfg, st); err == nil {
		out = append(out, l.EdgeFile, l.UpstreamFile, l.WebFile, l.PoolFile, l.AppUnitFile, l.InstanceConfig, l.TmpfilesFile)
	}
	out = append(out, filepath.Join(filepath.Dir(cfg.ProxySitesDir), "sites-fenced", st.Domain+".caddy"))
	for _, v := range cfg.PHPVersions {
		out = append(out, filepath.Join(config.ForVersion(cfg.FPMPoolDir, v), validate.SiteUser(st.Domain)+".conf"))
	}
	return out
}

// foreignFile: a file of the archive that belongs to a site parked here.
func foreignFile(cfg config.Config, foreign []siteState) func(string) bool {
	files := map[string]bool{}
	var users []string
	for _, st := range foreign {
		files[siteStatePath(cfg, st.Domain)] = true
		for _, f := range siteConfigFiles(cfg, st) {
			files[f] = true
		}
		users = append(users, validate.SiteUser(st.Domain))
	}
	return func(path string) bool {
		if files[path] {
			return true
		}
		dir, base := filepath.Dir(path), filepath.Base(path)
		if dir != cfg.SystemdDir && dir != cfg.TmpfilesDir && !strings.HasPrefix(dir, cfg.SystemdDir+"/") {
			return false
		}
		for _, u := range users {
			if siteUnitFile(u, base) {
				return true
			}
		}
		return false
	}
}

// siteNodeDBNames: the MariaDB databases kept out of replication (sites
// left out of the mirror, of either node).
func siteNodeDBNames(sites []siteState) []string {
	var out []string
	for _, st := range sites {
		if st.Node == "" {
			continue
		}
		for _, d := range st.NodeDBs {
			if d.Engine == "mariadb" && !slices.Contains(out, d.Name) {
				out = append(out, d.Name)
			}
		}
	}
	slices.Sort(out)
	return out
}

// ---------------------------------------------------------------- the op

// siteMirrorSet (panel, on the serving primary): the site is copied to the
// mirror (mirrored), or left out of it and kept on this node. databases:
// all the site's databases (shared MariaDB only when left out).
func siteMirrorSet(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain    string  `json:"domain"`
		Mirrored  bool    `json:"mirrored"`
		Databases []dbRef `json:"databases"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if st := parkedSite(env.Cfg, p.Domain); st != nil {
		return nil, errParked(st)
	}
	st, _, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	ms := currentMirror(env)
	if !p.Mirrored {
		if ms.Role != rolePrimary || ms.NodeID == "" {
			return nil, protocol.Conflict("a site is left out of the mirror on the serving primary of a mirror")
		}
		if err := checkNodeDBs(ctx, env, p.Domain, p.Databases); err != nil {
			return nil, err
		}
		if st.Node != "" && st.Node != ms.NodeID {
			return nil, protocol.Conflict("the site belongs to the other node")
		}
		st.Node, st.NodeDBs = ms.NodeID, slices.Clone(p.Databases)
	} else {
		if st.Node != "" && ms.Role != "" && ms.Role != rolePrimary {
			return nil, protocol.Conflict("a site is put back into the mirror on the serving primary")
		}
		st.Node, st.NodeDBs = "", nil
	}
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": st.Domain, "node": st.Node, "databases": st.NodeDBs}, nil
}

// checkNodeDBs: databases a site left out of the mirror may have. The shared
// MariaDB only (PostgreSQL replicates the whole server, MongoDB and the
// dedicated servers are dumped whole), not shared with another site (that
// one would lose it on the other node).
func checkNodeDBs(ctx context.Context, env *Env, domain string, dbs []dbRef) error {
	for _, d := range dbs {
		if d.Engine != "mariadb" {
			return protocol.Invalid(fmt.Sprintf("database %s (%s): a site left out of the mirror can have MariaDB databases (or SQLite) only; PostgreSQL and MongoDB are copied whole", d.Name, d.Engine))
		}
		if err := validate.DBName("databases", d.Name); err != nil {
			return err
		}
		if _, ok := instanceOf(env, d.Engine, d.Name); ok {
			return protocol.Invalid("database " + d.Name + " is on the site's dedicated server: a site left out of the mirror uses the shared MariaDB")
		}
		for _, l := range loadDBLinks(env) {
			if l.Engine == d.Engine && l.DB == d.Name && l.Domain != "" && l.Domain != domain {
				return protocol.Invalid("database " + d.Name + " is shared with " + l.Domain + ": that site is copied to the mirror and would lose it there")
			}
		}
	}
	return nil
}

// noteSiteDB: a database created for (or dropped from) a site; one left out
// of the mirror keeps its list.
func noteSiteDB(env *Env, domain string, d dbRef, add bool) error {
	if domain == "" {
		return nil
	}
	st, _, err := loadSite(env, domain)
	if err != nil || st.Node == "" {
		return err
	}
	has := slices.Contains(st.NodeDBs, d)
	switch {
	case add && !has:
		st.NodeDBs = append(st.NodeDBs, d)
	case !add && has:
		st.NodeDBs = slices.DeleteFunc(st.NodeDBs, func(x dbRef) bool { return x == d })
	default:
		return nil
	}
	return saveSiteState(env, st)
}

// forgetSiteDB: a dropped database leaves every list it was on.
func forgetSiteDB(env *Env, d dbRef) {
	for _, st := range allSiteStates(env.Cfg) {
		if slices.Contains(st.NodeDBs, d) {
			_ = noteSiteDB(env, st.Domain, d, false)
		}
	}
}

// ---------------------------------------------------------------- the copy

// siteSyncFilters: rsync rules for the copy of the sites on a standby: the
// primary's sites left out of the mirror are hidden (not copied, the copy
// here goes), this node's own are excluded (not copied, never deleted).
func siteSyncFilters(env *Env, primarySites []siteState) []string {
	self := currentMirror(env).NodeID
	var out []string
	seen := map[string]bool{}
	for _, st := range primarySites {
		if st.Node != "" && st.Node != self && validate.Domain(st.Domain) == nil && !seen[st.Domain] {
			seen[st.Domain] = true
			out = append(out, "--filter=H /"+st.Domain+"/")
		}
	}
	for _, st := range knownSiteStates(env.Cfg) {
		if st.Node != "" && st.Node == self && validate.Domain(st.Domain) == nil && !seen[st.Domain] {
			seen[st.Domain] = true
			out = append(out, "--filter=- /"+st.Domain+"/")
		}
	}
	for _, e := range siteSyncExcludes {
		out = append(out, "--exclude="+e)
	}
	return out
}

// mirroredOnly: the sites that are copied.
func mirroredOnly(sites []siteState) []siteState {
	return slices.DeleteFunc(slices.Clone(sites), func(st siteState) bool { return st.Node != "" })
}

// ---------------------------------------------------------------- promotion

// foreignInSnapshot: the sites of the archive that belong to another node
// (they are parked here, not set up), from both of its folders.
// A site whose state and files are here is never parked (whatever the
// archive says of it): it is reported and kept.
func foreignInSnapshot(env *Env, sites []siteState, rep *RestoreReport) []siteState {
	self := currentMirror(env).NodeID
	var out []siteState
	for _, st := range sites {
		if st.Node == "" || st.Node == self || validate.Domain(st.Domain) != nil {
			continue
		}
		if fsx.Exists(siteStatePath(env.Cfg, st.Domain)) && fsx.Exists(filepath.Join(env.Cfg.SitesRoot, st.Domain)) {
			rep.problem("site %s: the other server lists it as its own (left out of the mirror), but it is set up here: kept, not parked", st.Domain)
			continue
		}
		out = append(out, st)
	}
	return out
}

// settleParked after a promotion applied the other node's state: the
// other node's sites left out of the mirror are parked here (exactly
// those), this node's own come back from being parked over there.
func settleParked(env *Env, foreign []siteState, rep *RestoreReport) {
	if err := env.FS.MkdirAll(parkedDir(env.Cfg), 0o700, fsx.Root); err != nil {
		rep.problem("parked sites: %v", err)
		return
	}
	want := map[string]bool{}
	for _, st := range foreign {
		want[st.Domain] = true
		b, _ := json.MarshalIndent(st, "", "  ")
		if err := env.FS.WriteFile(parkedPath(env.Cfg, st.Domain), b, 0o600, fsx.Root); err != nil {
			rep.problem("parking %s: %v", st.Domain, err)
		}
		// A state of its own here (an older copy) would set it up.
		_ = os.Remove(siteStatePath(env.Cfg, st.Domain))
	}
	for _, st := range parkedSiteStates(env.Cfg) {
		if want[st.Domain] {
			continue
		}
		if localOwned(env, st) && !fsx.Exists(siteStatePath(env.Cfg, st.Domain)) {
			rep.problem("site %s belongs to this server but its state is not here: kept parked", st.Domain)
			continue
		}
		_ = os.Remove(parkedPath(env.Cfg, st.Domain))
	}
	if len(foreign) > 0 {
		rep.ok("%d sites of the other server left out of the mirror (parked, not served here)", len(foreign))
	}
}

// ownLocalUnits: the enabled units of this node's sites left out of the
// mirror (saved when it rejoins as a standby, which disables every unit;
// enabled again when it serves).
func ownLocalUnits(env *Env) []string {
	var users []string
	for _, st := range allSiteStates(env.Cfg) {
		if localOwned(env, st) {
			users = append(users, validate.SiteUser(st.Domain))
		}
	}
	var out []string
	for _, u := range enabledUnits(env) {
		for _, user := range users {
			if siteUnitFile(user, u) {
				out = append(out, u)
			}
		}
	}
	return out
}

func ownUnitsFile(env *Env) string { return mirrorFile(env, "own-site-units.json") }

func saveOwnLocalUnits(env *Env) {
	units := ownLocalUnits(env)
	if len(units) == 0 {
		_ = os.Remove(ownUnitsFile(env))
		return
	}
	b, _ := json.Marshal(units)
	_ = writeMirrorFile(env, "own-site-units.json", b)
}

// ownLocalServing: this node's own sites left out of the mirror, served
// again after a promotion: their domains (their edge blocks come back)
// and the units they had enabled.
func ownLocalServing(env *Env) (domains []string, units []string) {
	users := map[string]bool{}
	for _, st := range allSiteStates(env.Cfg) {
		if localOwned(env, st) {
			domains = append(domains, st.Domain)
			users[validate.SiteUser(st.Domain)] = true
		}
	}
	// Saved at a rejoin (which disabled them), or still enabled (a
	// switchover only stops them).
	var saved []string
	if b, err := os.ReadFile(ownUnitsFile(env)); err == nil {
		_ = json.Unmarshal(b, &saved)
	}
	saved = append(saved, ownLocalUnits(env)...)
	slices.Sort(saved)
	saved = slices.Compact(saved)
	for _, u := range saved {
		for user := range users {
			if siteUnitFile(user, u) && unitFileExists(env, u) {
				units = append(units, u)
			}
		}
	}
	return domains, units
}

// unitFileExists: the unit's file, or its template's ("name@x.service" →
// "name@.service").
func unitFileExists(env *Env, u string) bool {
	if fsx.Exists(filepath.Join(env.Cfg.SystemdDir, u)) {
		return true
	}
	name, rest, ok := strings.Cut(u, "@")
	return ok && fsx.Exists(filepath.Join(env.Cfg.SystemdDir, name+"@"+filepath.Ext(rest)))
}

// ---------------------------------------------------------------- status

type nodeSite struct {
	Domain    string  `json:"domain"`
	Node      string  `json:"node"`
	Here      bool    `json:"here"` // set up and served by this node (while it serves)
	Databases []dbRef `json:"databases,omitempty"`
}

// nodeSites: the sites left out of the mirror that this node knows of.
func nodeSites(env *Env) []nodeSite {
	out := []nodeSite{}
	for _, st := range allSiteStates(env.Cfg) {
		if st.Node != "" {
			out = append(out, nodeSite{Domain: st.Domain, Node: st.Node, Here: true, Databases: st.NodeDBs})
		}
	}
	for _, st := range parkedSiteStates(env.Cfg) {
		out = append(out, nodeSite{Domain: st.Domain, Node: st.Node, Databases: st.NodeDBs})
	}
	slices.SortFunc(out, func(a, b nodeSite) int { return strings.Compare(a.Domain, b.Domain) })
	return out
}

// deleteParked: a parked site deleted (its node is gone for good).
func deleteParked(env *Env, domain string) (bool, error) {
	if parkedSite(env.Cfg, domain) == nil {
		return false, nil
	}
	if err := os.Remove(parkedPath(env.Cfg, domain)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return true, err
	}
	return true, nil
}

// ownLocalStates: this node's own sites left out of the mirror.
func ownLocalStates(env *Env) []siteState {
	var out []siteState
	for _, st := range knownSiteStates(env.Cfg) {
		if localOwned(env, st) {
			out = append(out, st)
		}
	}
	return out
}

// pruneParkedOnStandby: on a standby the primary is the truth about its own
// sites. A site parked here while this node served that the primary now
// copies to the mirror, or deleted, is not parked any more (its copy comes
// with the next cycles); one it still keeps to itself stays parked.
func pruneParkedOnStandby(env *Env, primarySites []siteState) {
	self := currentMirror(env).NodeID
	theirs := map[string]bool{}
	for _, st := range primarySites {
		if st.Node != "" && st.Node != self {
			theirs[st.Domain] = true
		}
	}
	for _, st := range parkedSiteStates(env.Cfg) {
		if !theirs[st.Domain] && !localOwned(env, st) {
			_ = os.Remove(parkedPath(env.Cfg, st.Domain))
		}
	}
}

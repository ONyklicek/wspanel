package ops

import (
	"path/filepath"
	"slices"
	"strings"

	"wspanel/agent/internal/validate"
)

// What the mirror holds of each site, for the panel: the layers say how the
// copy is doing as a whole, this says what it consists of and what it lacks.

type mirroredSite struct {
	Domain   string `json:"domain"`
	Disabled bool   `json:"disabled,omitempty"`
	// KV: valkey | redis, empty = none.
	KV string `json:"kv,omitempty"`
	// Workers start on the standby with a takeover.
	Workers []string `json:"workers"`
	// Mounts: network disks. Their content is not copied; a takeover mounts
	// them on the other server.
	Mounts []string `json:"mounts"`
	// LocalDisks: disks of the primary itself; not available after a takeover.
	LocalDisks []string `json:"local_disks"`
}

func mirroredSitesOf(sites []siteState, hasUnit func(name string) bool) []mirroredSite {
	out := []mirroredSite{}
	for _, st := range mirroredOnly(sites) {
		s := mirroredSite{Domain: st.Domain, Disabled: st.Disabled, Workers: []string{}, Mounts: []string{}, LocalDisks: []string{}}
		if st.Valkey != nil {
			s.KV = st.Valkey.server()
		}
		user := validate.SiteUser(st.Domain)
		for _, typ := range WorkerTypes {
			if hasUnit(workerTemplate(user, typ)) || hasUnit(legacyWorkerUnit(user, typ)) {
				s.Workers = append(s.Workers, typ)
			}
		}
		custom := []string{}
		for w := range st.Workers {
			if isCustomWorker(w) && hasUnit(workerTemplate(user, w)) {
				custom = append(custom, w)
			}
		}
		slices.Sort(custom)
		s.Workers = append(s.Workers, custom...)
		for _, m := range st.Mounts {
			if m.Type == "local" {
				s.LocalDisks = append(s.LocalDisks, m.Name)
			} else {
				s.Mounts = append(s.Mounts, m.Name)
			}
		}
		out = append(out, s)
	}
	slices.SortFunc(out, func(a, b mirroredSite) int { return strings.Compare(a.Domain, b.Domain) })
	return out
}

// mirroredSites: on the primary from its own state, on the standby from the
// primary's (as of the last sync); nil = not known.
func mirroredSites(env *Env) []mirroredSite {
	switch currentMirror(env).Role {
	case rolePrimary:
		return mirroredSitesOf(allSiteStates(env.Cfg), func(name string) bool { return fileIn(env.Cfg.SystemdDir, name) })
	case roleStandby:
		mirrorRuntime.mu.Lock()
		defer mirrorRuntime.mu.Unlock()
		return mirrorRuntime.sites
	}
	return nil
}

// recordMirroredSites: the standby's list, once a sync (the snapshot is an
// encrypted archive, too slow to read for every look at the page).
func recordMirroredSites(env *Env, sites []siteState) {
	units, err := snapshotFiles(env, func(p string) bool {
		return filepath.Dir(p) == filepath.Clean(env.Cfg.SystemdDir) && strings.HasPrefix(filepath.Base(p), "wspanel-")
	})
	if err != nil {
		return
	}
	list := mirroredSitesOf(sites, func(name string) bool {
		_, ok := units[filepath.Join(env.Cfg.SystemdDir, name)]
		return ok
	})
	mirrorRuntime.mu.Lock()
	mirrorRuntime.sites = list
	mirrorRuntime.mu.Unlock()
}

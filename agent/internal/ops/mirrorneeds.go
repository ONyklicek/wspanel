package ops

import (
	"context"
	"encoding/json"
	"path/filepath"
	"slices"
	"strings"
	"sync"
)

// What the primary's sites, mail and backups need installed. On the primary
// each of these came with the setting that uses it; the standby gets only the
// setting, copied, and would miss the program at a takeover.

type standbyNeeds struct {
	node        []string // Node majors the sites run on
	mounts      []string // kinds of network disks: smb, sftp, ...
	meilisearch bool
	typesense   bool
	smbclient   bool // backups stored on an SMB share
	getmail     bool // a mailbox downloads from elsewhere
	printers    *printerCopies
}

type standbyTool struct {
	name, bin string
	install   func(context.Context, *Env) error
}

func (n standbyNeeds) tools() []standbyTool {
	var out []standbyTool
	have := map[string]bool{}
	for _, typ := range n.mounts {
		bin, pkgs := mountTools(typ)
		if have[bin] {
			continue
		}
		have[bin] = true
		out = append(out, standbyTool{pkgs[0], bin, func(ctx context.Context, env *Env) error { return ensureMountTools(ctx, env, typ) }})
	}
	if n.smbclient {
		out = append(out, standbyTool{"smbclient", "/usr/bin/smbclient", ensureSMBClient})
	}
	if n.getmail {
		out = append(out, standbyTool{"getmail6", "/usr/bin/getmail", ensureGetmail})
	}
	return out
}

// needsOf reads them from the primary's settings. Sites left out of the
// mirror do not run here.
func needsOf(sites []siteState, off offsiteConfig, mail mailState) standbyNeeds {
	var n standbyNeeds
	for _, st := range mirroredOnly(sites) {
		if st.NodeVersion != "" && !slices.Contains(n.node, st.NodeVersion) {
			n.node = append(n.node, st.NodeVersion)
		}
		for _, m := range st.Mounts {
			if m.Type != "local" && !slices.Contains(n.mounts, m.Type) {
				n.mounts = append(n.mounts, m.Type)
			}
		}
		n.meilisearch = n.meilisearch || st.Meilisearch != nil
		n.typesense = n.typesense || st.Typesense != nil
	}
	slices.Sort(n.node)
	slices.Sort(n.mounts)
	n.smbclient = off.Enabled && off.Type == "smb"
	for _, d := range mail.Domains {
		if d == nil {
			continue
		}
		for _, mb := range d.Mailboxes {
			n.getmail = n.getmail || mb.Fetch != nil
		}
	}
	return n
}

func snapshotNeeds(env *Env) (standbyNeeds, error) {
	sites := filepath.Join(env.Cfg.StateDir, "sites")
	files, err := snapshotFiles(env, func(p string) bool {
		return p == offsitePath(env, storeMain) || p == offsitePath(env, storeSecond) || p == printerCopiesPath(env) || filepath.Dir(p) == printerPPDDir(env) || p == mailStatePath(env) || (filepath.Dir(p) == sites && strings.HasSuffix(p, ".json"))
	})
	if err != nil {
		return standbyNeeds{}, err
	}
	var off offsiteConfig
	_ = json.Unmarshal(files[offsitePath(env, storeMain)], &off)
	// Only what the storage needs installed matters here, and only SMB needs something.
	var second offsiteConfig
	if json.Unmarshal(files[offsitePath(env, storeSecond)], &second) == nil && second.Enabled && second.Type == "smb" {
		off = second
	}
	var mail mailState
	_ = json.Unmarshal(files[mailStatePath(env)], &mail)
	var list []siteState
	for p, b := range files {
		var st siteState
		if filepath.Dir(p) == sites && json.Unmarshal(b, &st) == nil && st.Domain != "" {
			list = append(list, st)
		}
	}
	n := needsOf(list, off, mail)
	n.printers = copiesFrom(env, files)
	return n, nil
}

// saidOnce: a problem that lasts is said when it appears, not at every sync.
type saidOnce struct {
	mu   sync.Mutex
	said string
}

var missingTools, printersNotRead saidOnce

func (s *saidOnce) say(now, format string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if now != "" && now != s.said {
		mirrorRuntime.event("warning", format, now)
	}
	s.said = now
}

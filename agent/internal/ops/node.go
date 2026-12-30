package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"wspanel/agent/internal/protocol"
)

// Node versions from the panel (Server → Moduly), as install.sh's --node=:
// fnm installs the newest release of a major into /opt/fnm, readable by every
// site user, and the agent finds it there (nodeVersions). The installer's saved
// choice follows, so an upgrade neither brings a removed major back nor drops
// an added one.

var nodeMajorRe = regexp.MustCompile(`^[1-9][0-9]$`)

// fnmDir: fnm's own directory, the parent of node-versions.
func fnmDir(env *Env) string { return filepath.Dir(env.Cfg.NodeDir) }

// saveNodeFlag writes the installed majors as the installer's --node=.
func saveNodeFlag(env *Env) error {
	if err := dropInstallFlag(env, "--node=", ""); err != nil {
		return err
	}
	return addInstallFlag(env, "--node="+strings.Join(nodeMajors(env.Cfg), ","))
}

// nodeInstall installs the newest release of a Node major (async: a download).
func nodeInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Version string `json:"version"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !nodeMajorRe.MatchString(p.Version) {
		return nil, protocol.Invalid("version: a Node major, e.g. 24")
	}
	if n, _ := strconv.Atoi(p.Version); n < 14 {
		return nil, protocol.Invalid("version: Node 14 or newer")
	}
	if slices.Contains(nodeMajors(env.Cfg), p.Version) {
		return map[string]any{"version": p.Version, "changed": false}, nil
	}
	out := map[string]any{"version": p.Version, "changed": true}
	if env.Cfg.DryRun {
		out["dry_run"] = true
		return out, nil
	}
	if err := ensureLibatomic(ctx, env); err != nil {
		return nil, err
	}
	if _, err := env.Exec.RunIO(ctx, nil, nil, "fnm", "--fnm-dir", fnmDir(env), "install", p.Version); err != nil {
		return nil, err
	}
	if _, ok := nodeVersions(env.Cfg)[p.Version]; !ok {
		return nil, fmt.Errorf("fnm installed Node %s, but no binary turned up in %s", p.Version, env.Cfg.NodeDir)
	}
	// Readable by the site users, as install.sh leaves it (chmod -R a+rX).
	_ = filepath.WalkDir(fnmDir(env), func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.Type()&fs.ModeSymlink != 0 {
			return nil
		}
		if info, err := d.Info(); err == nil {
			mode := info.Mode().Perm() | 0o044
			if d.IsDir() || info.Mode().Perm()&0o100 != 0 {
				mode |= 0o011
			}
			_ = os.Chmod(path, mode)
		}
		return nil
	})
	if err := saveNodeFlag(env); err != nil {
		return nil, err
	}
	out["installed"] = nodeMajors(env.Cfg)
	return out, nil
}

var libDir = "/usr/lib"

// ensureLibatomic: newer Node (26 for one) does not start without it, and a
// server without a compiler does not have it.
func ensureLibatomic(ctx context.Context, env *Env) error {
	if found, _ := filepath.Glob(filepath.Join(libDir, "*", "libatomic.so.1")); len(found) > 0 {
		return nil
	}
	_, err := aptRun(ctx, env, "--no-install-recommends", "install", "libatomic1")
	return err
}

// nodeRemove removes a Node major. Refused for a major sites chose, and for
// the newest one: it is what sites' shells (node, npm over SSH) and the
// panel's build use when no version is chosen, so a newer one comes first.
func nodeRemove(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Version string `json:"version"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	majors := nodeMajors(env.Cfg)
	if !slices.Contains(majors, p.Version) {
		return nil, protocol.Invalid("version: Node " + p.Version + " is not installed")
	}
	if p.Version == majors[len(majors)-1] {
		return nil, protocol.Conflict("Node " + p.Version + " is the newest installed: sites' shells and the panel use it; install a newer one first")
	}
	var on []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.NodeVersion == p.Version {
			on = append(on, st.Domain)
		}
	}
	if len(on) > 0 {
		slices.Sort(on)
		return nil, protocol.Conflict("Node " + p.Version + " runs " + strings.Join(on, ", ") + ": move them to another version first")
	}
	out := map[string]any{"version": p.Version, "changed": true}
	if env.Cfg.DryRun {
		out["dry_run"] = true
		return out, nil
	}
	dirs, _ := filepath.Glob(filepath.Join(env.Cfg.NodeDir, "v"+p.Version+".*"))
	for _, d := range dirs {
		if m := nodeDirRe.FindStringSubmatch(filepath.Base(d)); m != nil && m[1] == p.Version { // 2 must not take 22
			if err := os.RemoveAll(d); err != nil {
				return nil, err
			}
		}
	}
	if err := saveNodeFlag(env); err != nil {
		return nil, err
	}
	out["installed"] = nodeMajors(env.Cfg)
	return out, nil
}

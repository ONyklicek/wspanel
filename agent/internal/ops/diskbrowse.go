package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"sort"
	"strings"

	"wspanel/agent/internal/protocol"
)

// diskBrowse (the panel's forms for a site's disk and the backup storage):
// this server's data disks, and the folders in one of them. Only names of
// folders, never files, and never the system disk or WSPanel's own folders.
func diskBrowse(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Path string `json:"path"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	return browseDisks(env, localDisks(env), p.Path)
}

type takenFolder struct {
	Name string `json:"name"`
	By   string `json:"by"` // the site's domain, empty = the backups
}

const browseLimit = 1000

func browseDisks(env *Env, disks []fsInfo, dir string) (any, error) {
	if dir == "" {
		return map[string]any{"disks": disks}, nil
	}
	dir = strings.TrimRight(dir, "/")
	if len(dir) > 500 || !localPathRe.MatchString(dir) {
		return nil, protocol.Invalid("folder: a full path such as /mnt/data/web (letters, digits, . _ -)")
	}
	var disk *fsInfo
	for i, d := range disks {
		if (dir == d.Mount || strings.HasPrefix(dir, d.Mount+"/")) && (disk == nil || len(d.Mount) > len(disk.Mount)) {
			disk = &disks[i]
		}
	}
	if disk == nil {
		return nil, protocol.Invalid("folder " + dir + " is not on a data disk of this server")
	}
	// Every step a real folder: a symlink would lead elsewhere.
	for p := dir; ; p = filepath.Dir(p) {
		fi, err := os.Lstat(p)
		if errors.Is(err, os.ErrNotExist) {
			return nil, protocol.Invalid("folder " + p + " does not exist: create it first")
		}
		if err != nil {
			return nil, err
		}
		if !fi.IsDir() {
			return nil, protocol.Invalid("folder " + p + " is not a folder (a symlink is refused)")
		}
		if p == disk.Mount {
			break
		}
	}
	used := map[string]string{}
	for _, s := range knownSiteStates(env.Cfg) {
		for _, m := range s.Mounts {
			if m.Type == "local" {
				used[m.Path] = s.Domain
			}
		}
	}
	if c := loadOffsite(env); c.Type == "local" && c.Path != "" {
		used[c.Path] = ""
	}
	moved, err := movedFolders(env)
	if err != nil {
		return nil, err
	}
	sources, err := dataSources(env)
	if err != nil {
		return nil, err
	}
	for _, f := range append(moved, sources...) {
		used[filepath.Clean(f)] = ""
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	dirs, taken, skipped := []string{}, []takenFolder{}, 0
	for _, e := range entries {
		n := e.Name()
		if !e.IsDir() || strings.HasPrefix(n, ".") || n == "lost+found" || n == dataFolder {
			continue
		}
		if by, ok := used[filepath.Join(dir, n)]; ok {
			taken = append(taken, takenFolder{n, by})
		} else if !localPathRe.MatchString("/" + n) {
			skipped++ // a name a mount unit would not take
		} else {
			dirs = append(dirs, n)
		}
	}
	sort.Slice(dirs, func(i, j int) bool { return strings.ToLower(dirs[i]) < strings.ToLower(dirs[j]) })
	more := len(dirs) > browseLimit
	if more {
		dirs = dirs[:browseLimit]
	}
	return map[string]any{"path": dir, "disk": disk.Mount, "free": disk.Free, "dirs": dirs, "taken": taken, "skipped": skipped, "more": more}, nil
}

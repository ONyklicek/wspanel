package ops

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/fileop"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// The files on the server's data disks, for its administrator. Unlike a
// site's files these belong to anybody, so the work is done as root, and
// that is why it is narrow:
//   - only the disks localDisks knows, never the system one;
//   - the path is walked folder by folder, each opened inside the one above
//     and compared with what was looked at: no link is followed, not even one
//     a site user swaps in meanwhile, and no other disk is entered;
//   - the folders WSPanel keeps its own data in (databases, backups, mail)
//     are neither opened nor moved nor deleted, and those a site uses are
//     not moved or deleted;
//   - nothing is written until writing is switched on for that disk.

type diskFilesConfig struct {
	Write []string `json:"write"` // where the disks are mounted
}

func diskFilesPath(env *Env) string { return filepath.Join(env.Cfg.StateDir, "disk-files.json") }

func loadDiskFiles(env *Env) diskFilesConfig {
	var c diskFilesConfig
	if b, err := os.ReadFile(diskFilesPath(env)); err == nil {
		_ = json.Unmarshal(b, &c)
	}
	return c
}

type diskFilesParams struct {
	Disk    string `json:"disk"`
	Action  string `json:"action"` // list | size | download | upload | mkdir | rename
	Path    string `json:"path"`   // under the disk
	To      string `json:"to,omitempty"`
	Upload  string `json:"upload,omitempty"`
	Replace bool   `json:"replace,omitempty"`
}

// diskFolders: what on the data disks is somebody's.
type diskFolders struct {
	own   []string          // WSPanel's data
	sites map[string]string // folder => the site that has it connected
}

func usedDiskFolders(env *Env) (diskFolders, error) {
	u := diskFolders{own: backupFolders(env), sites: map[string]string{}}
	moved, err := movedFolders(env)
	if err != nil {
		return u, err
	}
	sources, err := dataSources(env)
	if err != nil {
		return u, err
	}
	u.own = append(append(u.own, moved...), sources...)
	for i := range u.own {
		u.own[i] = filepath.Clean(u.own[i])
	}
	for _, s := range knownSiteStates(env.Cfg) {
		for _, m := range s.Mounts {
			if m.Type == "local" {
				u.sites[filepath.Clean(m.Path)] = s.Domain
			}
		}
	}
	return u, nil
}

// diskAccess: one request's view of one disk.
type diskAccess struct {
	env   *Env
	mount string
	dev   uint64
	used  diskFolders
	own   []fs.FileInfo // u.own and the folders every disk may have
}

func openDisk(env *Env, disks []fsInfo, mount string) (*diskAccess, error) {
	if !slices.ContainsFunc(disks, func(d fsInfo) bool { return d.Mount == mount }) {
		return nil, protocol.Invalid("disk: not a data disk of this server")
	}
	used, err := usedDiskFolders(env)
	if err != nil {
		return nil, err
	}
	fi, err := os.Lstat(mount)
	if err != nil {
		return nil, err
	}
	a := &diskAccess{env: env, mount: mount, dev: deviceOf(fi), used: used}
	a.used.own = append(a.used.own, filepath.Join(mount, dataFolder), filepath.Join(mount, "lost+found"))
	for _, p := range a.used.own {
		if fi, err := os.Lstat(p); err == nil {
			a.own = append(a.own, fi)
		}
	}
	return a, nil
}

func deviceOf(fi fs.FileInfo) uint64 {
	if st, ok := fi.Sys().(*syscall.Stat_t); ok {
		return uint64(st.Dev) //nolint:unconvert // int32 on a Mac
	}
	return 0
}

// isOwn: by what the folder is, not by how the path to it was written.
func (a *diskAccess) isOwn(fi fs.FileInfo) bool {
	return slices.ContainsFunc(a.own, func(o fs.FileInfo) bool { return os.SameFile(o, fi) })
}

func errOwnFolder(name string) error {
	return protocol.Forbidden("folder " + name + " holds data of WSPanel: it cannot be opened or changed here")
}

// folder opens a folder of the disk ("." = the disk itself).
func (a *diskAccess) folder(rel string) (*os.Root, error) {
	root, err := os.OpenRoot(a.mount)
	if err != nil {
		return nil, err
	}
	if fi, err := root.Stat("."); err != nil || deviceOf(fi) != a.dev {
		root.Close()
		return nil, protocol.Conflict("disk " + a.mount + " was disconnected meanwhile")
	}
	if rel == "." {
		return root, nil
	}
	for _, name := range strings.Split(rel, "/") {
		next, err := a.step(root, name)
		root.Close()
		if err != nil {
			return nil, err
		}
		root = next
	}
	return root, nil
}

func (a *diskAccess) step(root *os.Root, name string) (*os.Root, error) {
	li, err := root.Lstat(name)
	if err != nil {
		return nil, notFoundOr(err, name)
	}
	switch {
	case !li.IsDir():
		return nil, protocol.Invalid("folder " + name + " is not a folder (a symlink is refused)")
	case a.isOwn(li):
		return nil, errOwnFolder(name)
	case deviceOf(li) != a.dev:
		return nil, protocol.Invalid("folder " + name + " is another disk: open it there")
	}
	next, err := root.OpenRoot(name)
	if err != nil {
		return nil, err
	}
	// The same folder that was just looked at, not a link put there since.
	if fi, err := next.Stat("."); err != nil || !os.SameFile(li, fi) {
		next.Close()
		return nil, protocol.Conflict("folder " + name + " changed meanwhile")
	}
	return next, nil
}

func notFoundOr(err error, name string) error {
	if errors.Is(err, fs.ErrNotExist) {
		return protocol.NotFound(name + " does not exist")
	}
	return err
}

// movable refuses to move or delete what somebody uses, or what has it inside.
func (a *diskAccess) movable(rel string) error {
	full := filepath.Join(a.mount, rel)
	if rel == "." {
		return protocol.Invalid("the disk itself cannot be moved or deleted")
	}
	for _, p := range a.used.own {
		if sameOrBelow(p, full) && fsx.Exists(p) {
			return errOwnFolder(filepath.Base(p))
		}
	}
	for p, domain := range a.used.sites {
		if sameOrBelow(p, full) {
			return protocol.Conflict("folder " + p + " is connected to site " + domain + ": disconnect it there first")
		}
	}
	for _, m := range mountPoints() {
		if sameOrBelow(m, full) {
			return protocol.Conflict("another disk is connected at " + m)
		}
	}
	return nil
}

// sameOrBelow without regard to case: there are disks that do not know it.
func sameOrBelow(p, dir string) bool {
	p, dir = strings.ToLower(filepath.Clean(p)), strings.ToLower(filepath.Clean(dir))
	return p == dir || strings.HasPrefix(p, dir+"/")
}

// mountPoints: everything mounted, folders bound elsewhere included.
func mountPoints() []string {
	b, err := os.ReadFile("/proc/self/mounts")
	if err != nil {
		return nil
	}
	var out []string
	for _, l := range strings.Split(string(b), "\n") {
		if f := strings.Fields(l); len(f) > 1 {
			out = append(out, strings.NewReplacer(`\040`, " ", `\011`, "\t", `\012`, "\n", `\134`, `\`).Replace(f[1]))
		}
	}
	return out
}

func diskFiles(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p diskFilesParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	return diskFilesOn(ctx, env, localDisks(env), p)
}

func diskFilesOn(ctx context.Context, env *Env, disks []fsInfo, p diskFilesParams) (any, error) {
	a, err := openDisk(env, disks, p.Disk)
	if err != nil {
		return nil, err
	}
	rel := fileop.Clean(p.Path)
	writable := slices.Contains(loadDiskFiles(env).Write, a.mount)
	switch p.Action {
	case "list":
		out, err := a.list(rel)
		if err != nil {
			return nil, err
		}
		out["writable"] = writable
		return out, nil
	case "size":
		return a.size(ctx, rel)
	case "download":
		return a.download(rel)
	case "upload", "mkdir", "rename":
	default:
		return nil, protocol.Invalid("action: one of list, size, download, upload, mkdir, rename")
	}
	if !writable {
		return nil, errDiskReadOnly(a.mount)
	}
	if rel == "." {
		return nil, protocol.Invalid("path: a name is required")
	}
	if p.Action == "rename" {
		return a.move(rel, fileop.Clean(p.To))
	}
	return a.create(p, rel)
}

func errDiskReadOnly(mount string) error {
	return protocol.Forbidden("writing to disk " + mount + " is not switched on")
}

func (a *diskAccess) list(rel string) (map[string]any, error) {
	dir, err := a.folder(rel)
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	sink := &responseSplitter{}
	if err := fileop.ServeRoot(dir, a.mount, fileop.Request{Action: "list"}, nil, sink); err != nil {
		return nil, err
	}
	out, err := filesAnswer(a.env, sink.head, "")
	if err != nil {
		return nil, err
	}
	locked, sites := []string{}, map[string]string{}
	entries, _ := out["entries"].([]fileop.Entry)
	for _, e := range entries {
		if e.Type != "dir" {
			continue
		}
		if fi, err := dir.Lstat(e.Name); err == nil && (a.isOwn(fi) || deviceOf(fi) != a.dev) {
			locked = append(locked, e.Name)
		}
		if d, ok := a.used.sites[filepath.Join(a.mount, rel, e.Name)]; ok {
			sites[e.Name] = d
		}
	}
	return map[string]any{"path": rel, "entries": entries, "locked": locked, "sites": sites}, nil
}

// size adds up what a folder takes; a big one is not waited for to the end.
func (a *diskAccess) size(ctx context.Context, rel string) (any, error) {
	dir, err := a.folder(rel)
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	var total int64
	files := 0
	err = fs.WalkDir(dir.FS(), ".", func(name string, d fs.DirEntry, err error) error {
		if ctx.Err() != nil {
			return ctx.Err()
		}
		if err != nil {
			return nil //nolint:nilerr // what cannot be read is left out
		}
		fi, err := d.Info()
		if err != nil {
			return nil //nolint:nilerr // gone meanwhile
		}
		if d.IsDir() && deviceOf(fi) != a.dev {
			return fs.SkipDir
		}
		if fi.Mode().IsRegular() {
			total += fi.Size()
			files++
		}
		return nil
	})
	if err != nil && ctx.Err() == nil {
		return nil, err
	}
	return map[string]any{"size": total, "files": files, "partial": err != nil}, nil
}

func (a *diskAccess) download(rel string) (any, error) {
	dir, err := a.folder(filepath.Dir(rel))
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	name := filepath.Base(rel)
	fi, err := dir.Lstat(name)
	if err != nil {
		return nil, notFoundOr(err, name)
	}
	if !fi.Mode().IsRegular() {
		return nil, protocol.Invalid(name + " is not a regular file")
	}
	// It goes through the system disk.
	if !a.env.Cfg.DryRun {
		if err := checkRoom(a.env.Cfg.ArtifactDir, fi.Size()); err != nil {
			return nil, protocol.Conflict("the file is too large to download here: it does not fit on the system disk, use SFTP")
		}
	}
	dl, dlName, err := newDownload(a.env)
	if err != nil {
		return nil, err
	}
	defer dl.Close()
	sink := &responseSplitter{rest: io.Writer(&growGuard{w: dl, left: fi.Size()})}
	if err := fileop.ServeRoot(dir, a.mount, fileop.Request{Action: "download", Path: name}, nil, sink); err != nil {
		cleanupDownload(a.env, dlName)
		return nil, err
	}
	return filesAnswer(a.env, sink.head, dlName)
}

// growGuard: a file that grows while it is read takes no more room than checked.
type growGuard struct {
	w    io.Writer
	left int64
}

func (c *growGuard) Write(b []byte) (int, error) {
	n := len(b)
	if int64(n) > c.left {
		b = b[:c.left]
	}
	c.left -= int64(len(b))
	if _, err := c.w.Write(b); err != nil {
		return 0, err
	}
	return n, nil
}

// create uploads a file or makes a folder. It belongs to whom the folder
// around it does: a site's file put into its folder stays usable to it.
func (a *diskAccess) create(p diskFilesParams, rel string) (any, error) {
	dir, err := a.folder(filepath.Dir(rel))
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	name := filepath.Base(rel)
	if fi, err := dir.Lstat(name); err == nil && a.isOwn(fi) {
		return nil, errOwnFolder(name)
	}
	req := fileop.Request{Action: p.Action, Path: name, Replace: p.Replace}
	var payload io.Reader = bytes.NewReader(nil)
	if p.Action == "upload" {
		f, size, err := openPanelFile(a.env, p.Upload, uploadNameRe)
		if err != nil {
			return nil, err
		}
		defer func() {
			f.Close()
			_ = os.Remove(filepath.Join(a.env.Cfg.ArtifactDir, p.Upload))
		}()
		if !a.env.Cfg.DryRun {
			if _, free, err := diskRoom(a.mount); err == nil && free < size {
				return nil, protocol.Conflict("not enough room on disk " + a.mount)
			}
		}
		req.Size, payload = size, f
	}
	if fi, err := dir.Stat("."); err == nil {
		if st, ok := fi.Sys().(*syscall.Stat_t); ok {
			req.Own = func(f *os.File) error {
				_ = f.Chown(int(st.Uid), int(st.Gid)) // exFAT and NTFS have no owners
				return nil
			}
		}
	}
	sink := &responseSplitter{}
	if err := fileop.ServeRoot(dir, a.mount, req, payload, sink); err != nil {
		return nil, err
	}
	out, err := filesAnswer(a.env, sink.head, "")
	if err != nil {
		return nil, err
	}
	out["path"] = rel
	return out, nil
}

func (a *diskAccess) move(rel, to string) (any, error) {
	if to == "." {
		return nil, protocol.Invalid("to: a name is required")
	}
	if err := a.movable(rel); err != nil {
		return nil, err
	}
	if sameOrBelow(to, rel) && !strings.EqualFold(to, rel) {
		return nil, protocol.Invalid("a folder cannot be moved into itself")
	}
	from, err := a.folder(filepath.Dir(rel))
	if err != nil {
		return nil, err
	}
	defer from.Close()
	if _, err := from.Lstat(filepath.Base(rel)); err != nil {
		return nil, notFoundOr(err, filepath.Base(rel))
	}
	target, err := a.folder(filepath.Dir(to))
	if err != nil {
		return nil, err
	}
	defer target.Close()
	if _, err := target.Lstat(filepath.Base(to)); err == nil {
		return nil, protocol.Conflict("already exists")
	}
	if err := moveBetween(from, filepath.Base(rel), target, filepath.Base(to)); err != nil {
		return nil, err
	}
	return map[string]any{"ok": true, "path": to}, nil
}

func diskFileDelete(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Disk string `json:"disk"`
		Path string `json:"path"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	return deleteDiskFile(env, localDisks(env), p.Disk, p.Path)
}

func deleteDiskFile(env *Env, disks []fsInfo, mount, path string) (any, error) {
	a, err := openDisk(env, disks, mount)
	if err != nil {
		return nil, err
	}
	if !slices.Contains(loadDiskFiles(env).Write, mount) {
		return nil, errDiskReadOnly(mount)
	}
	rel := fileop.Clean(path)
	if err := a.movable(rel); err != nil {
		return nil, err
	}
	dir, err := a.folder(filepath.Dir(rel))
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	name := filepath.Base(rel)
	if _, err := dir.Lstat(name); err != nil {
		return nil, notFoundOr(err, name)
	}
	if err := dir.RemoveAll(name); err != nil {
		return nil, fmt.Errorf("deleting %s failed: %w", name, err)
	}
	return map[string]any{"deleted": rel}, nil
}

// diskFilesWrite switches writing to a disk on or off.
func diskFilesWrite(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Disk string `json:"disk"`
		On   bool   `json:"on"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	return setDiskWrite(env, localDisks(env), p.Disk, p.On)
}

func setDiskWrite(env *Env, disks []fsInfo, mount string, on bool) (any, error) {
	if on && !slices.ContainsFunc(disks, func(d fsInfo) bool { return d.Mount == mount }) {
		return nil, protocol.Invalid("disk: not a data disk of this server")
	}
	c := loadDiskFiles(env)
	c.Write = slices.DeleteFunc(c.Write, func(m string) bool { return m == mount })
	if on {
		c.Write = append(c.Write, mount)
	}
	b, _ := json.MarshalIndent(c, "", "  ")
	if err := env.FS.WriteFile(diskFilesPath(env), b, 0o600, fsx.Root); err != nil {
		return nil, err
	}
	return map[string]any{"disk": mount, "writable": on}, nil
}

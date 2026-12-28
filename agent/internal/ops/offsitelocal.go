package ops

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/protocol"
)

// Backup copies on another disk of this server (type "local"). The folder is
// root's: subfolders 0700, files 0600, because the copies hold every site's
// .env. When the disk is not mounted the copy fails; it is never written to
// the system disk under the empty mount point.

var errNoPermissions = errors.New("the disk's filesystem cannot keep files private: use ext4, XFS or Btrfs")

// normalizeLocal keeps only what a local folder has.
func (c *offsiteConfig) normalizeLocal() {
	*c = offsiteConfig{Enabled: c.Enabled, Type: "local", Path: strings.TrimRight(strings.TrimSpace(c.Path), "/"), KeepDays: c.KeepDays}
}

func (c offsiteConfig) validateLocal(env *Env) error {
	if len(c.Path) > 500 || !localPathRe.MatchString(c.Path) {
		return protocol.Invalid("folder: a full path such as /mnt/data/web (letters, digits, . _ -)")
	}
	for _, p := range localNever(env) {
		if p != "" && overlaps(c.Path, filepath.Clean(p)) {
			return protocol.Invalid("folder " + c.Path + " is in use by the system or WSPanel")
		}
	}
	if err := notMovedBackups(env, c.Path); err != nil {
		return err
	}
	if err := notServerData(env, c.Path); err != nil {
		return err
	}
	for _, s := range knownSiteStates(env.Cfg) {
		for _, m := range s.Mounts {
			if m.Type == "local" && overlaps(c.Path, m.Path) {
				return protocol.Conflict("folder " + c.Path + " overlaps the disk " + m.Name + " of " + s.Domain + ": choose another for the backups")
			}
		}
	}
	return nil
}

// prepareBackupFolder checks the folder, creates it when only it is missing
// and records which disk it is on.
func prepareBackupFolder(env *Env, c *offsiteConfig) error {
	if env.Cfg.DryRun {
		return nil
	}
	created := false
	if _, err := os.Lstat(c.Path); os.IsNotExist(err) {
		// The disk first: nothing is made under an empty mount point.
		root, err := localDiskRoot(filepath.Dir(c.Path))
		if err != nil {
			return err
		}
		if root == "" {
			return protocol.Invalid("folder " + c.Path + " is on the system disk: mount the disk first")
		}
		if err := os.Mkdir(c.Path, 0o700); err != nil {
			return err
		}
		created = true
	}
	root, err := localDiskRoot(c.Path)
	if err == nil && root == "" {
		err = protocol.Invalid("folder " + c.Path + " is on the system disk: mount the disk first")
	}
	if err != nil {
		if created {
			_ = os.Remove(c.Path)
		}
		return err
	}
	c.Root = root
	return nil
}

// localStore works through os.Root: a name never leads out of the folder,
// and the open folder keeps the disk it was checked on.
type localStore struct{ r *os.Root }

func openLocalStore(env *Env, c offsiteConfig) (offsiteStore, error) {
	if !env.Cfg.DryRun {
		// A folder left on the system disk under an unmounted disk is not it.
		if root, err := localDiskRoot(c.Path); err != nil || root == "" || root != c.Root {
			if c.Root != "" && !isMountPoint(c.Root) {
				return nil, fmt.Errorf("the disk %s is not mounted on this server", c.Root)
			}
			if err != nil {
				return nil, err
			}
			return nil, fmt.Errorf("folder %s is on another disk than when it was set up: save the storage again", c.Path)
		}
	}
	r, err := os.OpenRoot(c.Path)
	if err != nil {
		return nil, err
	}
	return localStore{r}, nil
}

func (s localStore) Close() { _ = s.r.Close() }

type ctxReader struct {
	ctx context.Context
	r   io.Reader
}

func (c ctxReader) Read(p []byte) (int, error) {
	if err := c.ctx.Err(); err != nil {
		return 0, err
	}
	return c.r.Read(p)
}

// keepPrivate closes the subfolders that were there before (copied by hand):
// in one others may write to, a copy could be deleted or replaced. From the
// top, so nobody can swap a folder below one already closed. Another user's
// folder is refused, its owner could open it again.
func (s localStore) keepPrivate(dir string, uid int) error {
	p := ""
	for _, name := range strings.Split(dir, "/") {
		p = path.Join(p, name)
		fi, err := s.r.Lstat(p)
		if errors.Is(err, os.ErrNotExist) {
			return nil // MkdirAll makes the rest
		}
		if err != nil {
			return err
		}
		if !fi.IsDir() {
			return fmt.Errorf("%s in the backup folder is not a folder (a symlink is refused)", p)
		}
		if st, ok := fi.Sys().(*syscall.Stat_t); !ok || int(st.Uid) != uid {
			return fmt.Errorf("folder %s in the backup folder belongs to another user: give it to root or move it away", p)
		}
		if fi.Mode().Perm()&0o077 != 0 {
			if err := s.r.Chmod(p, 0o700); err != nil {
				return err
			}
		}
	}
	return nil
}

const localPart = ".part"

// write puts a whole file under its name or nothing at all.
func (s localStore) write(ctx context.Context, key string, src io.Reader) error {
	dir := path.Dir(key)
	if dir != "." {
		if err := s.keepPrivate(dir, os.Geteuid()); err != nil {
			return err
		}
		if err := s.r.MkdirAll(dir, 0o700); err != nil {
			return err
		}
	}
	s.dropParts(dir)
	tmp := path.Join(dir, "."+path.Base(key)+"."+randomHex(4)+localPart)
	f, err := s.r.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	fi, err := f.Stat()
	if err == nil && fi.Mode().Perm()&0o077 != 0 {
		err = errNoPermissions
	}
	if err == nil {
		_, err = io.Copy(f, ctxReader{ctx, src})
	}
	if err == nil {
		err = f.Sync()
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		err = s.r.Rename(tmp, key)
	}
	if err != nil {
		_ = s.r.Remove(tmp)
	}
	return err
}

// dropParts removes what an interrupted copy (a restart, a power cut) left.
func (s localStore) dropParts(dir string) {
	entries, _ := s.entries(dir)
	for _, e := range entries {
		if !strings.HasPrefix(e.Name(), ".") || !strings.HasSuffix(e.Name(), localPart) {
			continue
		}
		if fi, err := e.Info(); err == nil && fi.Mode().IsRegular() && time.Since(fi.ModTime()) > 24*time.Hour {
			_ = s.r.Remove(path.Join(dir, e.Name()))
		}
	}
}

func (s localStore) Put(ctx context.Context, key string, f *os.File, size int64) error {
	return s.write(ctx, key, io.NewSectionReader(f, 0, size))
}

func (s localStore) PutBytes(ctx context.Context, key string, b []byte) error {
	return s.write(ctx, key, strings.NewReader(string(b)))
}

func (s localStore) Fetch(ctx context.Context, key string, dst io.Writer, max int64) (int64, error) {
	fi, err := s.r.Lstat(key)
	if err != nil {
		return 0, err
	}
	if !fi.Mode().IsRegular() {
		return 0, errors.New("not a regular file")
	}
	if fi.Size() > max {
		return 0, errTooLarge
	}
	f, err := s.r.Open(key)
	if err != nil {
		return 0, err
	}
	defer f.Close()
	return io.Copy(&capWriter{w: dst, max: max}, ctxReader{ctx, f})
}

func (s localStore) Delete(_ context.Context, key string) error { return s.r.Remove(key) }

func (s localStore) entries(dir string) ([]os.DirEntry, error) {
	if dir == "" {
		dir = "."
	}
	d, err := s.r.Open(dir)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	defer d.Close()
	return d.ReadDir(-1)
}

func (s localStore) List(_ context.Context, dir string) ([]remoteObject, error) {
	entries, err := s.entries(dir)
	if err != nil {
		return nil, err
	}
	var out []remoteObject
	for _, e := range entries {
		if fi, err := e.Info(); err == nil && fi.Mode().IsRegular() {
			out = append(out, remoteObject{Name: e.Name(), Size: fi.Size(), Modified: fi.ModTime()})
		}
	}
	return out, nil
}

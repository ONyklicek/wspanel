// Package fsx wraps the few filesystem operations the agent performs.
// In dry-run mode ownership changes are skipped (no root on a dev machine);
// paths themselves come from config, which points into a scratch tree.
package fsx

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

type FS struct {
	DryRun bool
}

// Owner identifies a uid/gid pair; -1 leaves the value unchanged.
type Owner struct{ UID, GID int }

var Root = Owner{0, 0}

func (f *FS) chown(path string, o Owner) error {
	if f.DryRun || (o.UID < 0 && o.GID < 0) {
		return nil
	}
	return os.Lchown(path, o.UID, o.GID)
}

// Mkdir creates a single directory (parent must exist) with exact mode and owner.
func (f *FS) Mkdir(path string, perm os.FileMode, o Owner) error {
	parent, err := os.OpenRoot(filepath.Dir(path))
	if err != nil {
		return err
	}
	defer parent.Close()
	return f.mkdirIn(parent, filepath.Base(path), perm, o)
}

// mkdirIn creates name in root and gives the directory it made, held open,
// its mode and owner: in a directory of a site's user the name may by then
// be a link, which os.Root does not follow out of root.
func (f *FS) mkdirIn(root *os.Root, name string, perm os.FileMode, o Owner) error {
	if err := root.Mkdir(name, perm.Perm()); err != nil {
		return err
	}
	d, err := root.Open(name)
	if err != nil {
		return err
	}
	defer d.Close()
	if fi, err := d.Stat(); err != nil {
		return err
	} else if !fi.IsDir() {
		return fmt.Errorf("%s was replaced while it was created", name)
	}
	if err := d.Chmod(perm); err != nil { // defeat umask
		return err
	}
	if f.DryRun || (o.UID < 0 && o.GID < 0) {
		return nil
	}
	return d.Chown(o.UID, o.GID)
}

// MkdirBeneath is MkdirAll for rel under root, where somebody else may write:
// no component of rel may lead out of root through a link.
func (f *FS) MkdirBeneath(root, rel string, perm os.FileMode, o Owner) error {
	r, err := os.OpenRoot(root)
	if err != nil {
		return err
	}
	defer r.Close()
	at := ""
	for _, part := range strings.Split(filepath.Clean(rel), string(filepath.Separator)) {
		at = filepath.Join(at, part)
		if fi, err := r.Lstat(at); err == nil {
			if !fi.IsDir() {
				return fmt.Errorf("%s exists and is not a directory", filepath.Join(root, at))
			}
			continue
		}
		if err := f.mkdirIn(r, at, perm, o); err != nil {
			return err
		}
	}
	return nil
}

// RemoveBeneath removes the file or empty directory rel under root, never
// through a link that leads out of root.
func RemoveBeneath(root, rel string) error {
	r, err := os.OpenRoot(root)
	if err != nil {
		return err
	}
	defer r.Close()
	return r.Remove(rel)
}

// MkdirAll creates path and missing parents; each created dir gets perm and owner.
func (f *FS) MkdirAll(path string, perm os.FileMode, o Owner) error {
	if fi, err := os.Lstat(path); err == nil {
		if !fi.IsDir() {
			return fmt.Errorf("%s exists and is not a directory", path)
		}
		return nil
	}
	if err := f.MkdirAll(filepath.Dir(path), perm, o); err != nil {
		return err
	}
	return f.Mkdir(path, perm, o)
}

// WriteFile writes data atomically (temp file + rename) with exact mode and owner.
func (f *FS) WriteFile(path string, data []byte, perm os.FileMode, o Owner) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), "."+filepath.Base(path)+".tmp-*")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	defer os.Remove(tmpName) // no-op after a successful rename
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	// On the open file, not by name: where somebody else may write to the
	// directory, the name could be a link by now.
	if err := tmp.Chmod(perm); err != nil {
		tmp.Close()
		return err
	}
	if !f.DryRun && (o.UID >= 0 || o.GID >= 0) {
		if err := tmp.Chown(o.UID, o.GID); err != nil {
			tmp.Close()
			return err
		}
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmpName, path)
}

func (f *FS) Symlink(target, link string, o Owner) error {
	if err := os.Symlink(target, link); err != nil {
		return err
	}
	return f.chown(link, o)
}

func Exists(path string) bool {
	_, err := os.Lstat(path)
	return err == nil
}

// Within reports whether path is strictly inside root (after cleaning).
func Within(root, path string) bool {
	rel, err := filepath.Rel(filepath.Clean(root), filepath.Clean(path))
	return err == nil && rel != "." && rel != ".." && !strings.HasPrefix(rel, ".."+string(filepath.Separator)) && !filepath.IsAbs(rel)
}

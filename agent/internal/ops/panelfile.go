package ops

import (
	"fmt"
	"io"
	"os"
	"path/filepath"

	"wspanel/agent/internal/fsx"
)

// The panel's directory belongs to the panel user, whom the agent does not
// trust: a link there must not make root read or write another file. These
// two reach a file of <panel>/shared through os.Root of <panel>, whose own
// parent is root's: no component may lead out of it.

const panelFileMax = 1 << 20

func openPanelRoot(path string) (*os.Root, string, error) {
	shared := filepath.Dir(path)
	r, err := os.OpenRoot(filepath.Dir(shared))
	if err != nil {
		return nil, "", err
	}
	return r, filepath.Join(filepath.Base(shared), filepath.Base(path)), nil
}

func readPanelFile(path string) ([]byte, error) {
	r, name, err := openPanelRoot(path)
	if err != nil {
		return nil, err
	}
	defer r.Close()
	// Lstat first: opening a pipe would wait for its writer.
	if fi, err := r.Lstat(name); err != nil {
		return nil, err
	} else if !fi.Mode().IsRegular() {
		return nil, fmt.Errorf("%s is not a regular file", path)
	}
	f, err := r.Open(name)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	if !fi.Mode().IsRegular() || fi.Size() > panelFileMax {
		return nil, fmt.Errorf("%s is not a regular file of the panel", path)
	}
	return io.ReadAll(io.LimitReader(f, panelFileMax))
}

// writePanelFile replaces the file at once, with exact mode and owner.
func writePanelFile(env *Env, path string, data []byte, perm os.FileMode, o fsx.Owner) error {
	r, name, err := openPanelRoot(path)
	if err != nil {
		return err
	}
	defer r.Close()
	tmp := name + ".tmp-" + randomHex(8)
	f, err := r.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	defer func() { _ = r.Remove(tmp) }() // gone after a successful rename
	_, err = f.Write(data)
	if err == nil {
		err = f.Chmod(perm)
	}
	if err == nil && !env.FS.DryRun && (o.UID >= 0 || o.GID >= 0) {
		err = f.Chown(o.UID, o.GID)
	}
	if err == nil {
		err = f.Sync()
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return err
	}
	return r.Rename(tmp, name)
}

//go:build !linux

package ops

import (
	"os"
	"path/filepath"
)

// moveBetween: by the path, for development only.
func moveBetween(from *os.Root, name string, to *os.Root, newName string) error {
	return os.Rename(filepath.Join(from.Name(), name), filepath.Join(to.Name(), newName))
}

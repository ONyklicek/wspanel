package ops

import (
	"os"
	"syscall"
)

// moveBetween renames a file from one open folder to another.
func moveBetween(from *os.Root, name string, to *os.Root, newName string) error {
	a, err := from.Open(".")
	if err != nil {
		return err
	}
	defer a.Close()
	b, err := to.Open(".")
	if err != nil {
		return err
	}
	defer b.Close()
	return syscall.Renameat(int(a.Fd()), name, int(b.Fd()), newName)
}

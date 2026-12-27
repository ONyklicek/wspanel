package ops

import (
	"os"
	"syscall"
)

func mountedDisks() []fsInfo { return filesystems() }

// dropCache: the file is read back from the disk, not from memory.
func dropCache(f *os.File) {
	const dontNeed = 4 // POSIX_FADV_DONTNEED
	_, _, _ = syscall.Syscall6(syscall.SYS_FADVISE64, f.Fd(), 0, 0, dontNeed, 0, 0)
}

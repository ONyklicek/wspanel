package ops

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"
)

func mountedDisks() []fsInfo { return filesystems() }

// dropCache: the file is read back from the disk, not from memory.
func dropCache(f *os.File) {
	const dontNeed = 4 // POSIX_FADV_DONTNEED
	_, _, _ = syscall.Syscall6(syscall.SYS_FADVISE64, f.Fd(), 0, 0, dontNeed, 0, 0)
}

// spinning: the filesystem at path is on a hard drive, as far as the kernel
// knows (virtual disks often say so; then all of them do).
func spinning(path string) bool {
	var st syscall.Stat_t
	if syscall.Stat(path, &st) != nil {
		return false
	}
	major, minor := (st.Dev>>8)&0xfff|(st.Dev>>32)&^0xfff, st.Dev&0xff|(st.Dev>>12)&^0xff
	dev, err := filepath.EvalSymlinks(fmt.Sprintf("/sys/dev/block/%d:%d", major, minor))
	if err != nil {
		return false
	}
	for _, d := range []string{dev, filepath.Dir(dev)} { // a partition's queue is its disk's
		if b, err := os.ReadFile(filepath.Join(d, "queue/rotational")); err == nil {
			return strings.TrimSpace(string(b)) == "1"
		}
	}
	return false
}

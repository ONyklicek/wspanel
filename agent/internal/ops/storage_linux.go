package ops

import (
	"encoding/binary"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"unsafe"
)

func mountedDisks() []fsInfo { return filesystems() }

// dropCache: the file is read back from the disk, not from memory.
func dropCache(f *os.File) {
	const dontNeed = 4 // POSIX_FADV_DONTNEED
	_, _, _ = syscall.Syscall6(syscall.SYS_FADVISE64, f.Fd(), 0, 0, dontNeed, 0, 0)
}

// sysDevice: the folder in /sys of what the filesystem at path is on.
func sysDevice(path string) string {
	var st syscall.Stat_t
	if syscall.Stat(path, &st) != nil {
		return ""
	}
	major, minor := (st.Dev>>8)&0xfff|(st.Dev>>32)&^0xfff, st.Dev&0xff|(st.Dev>>12)&^0xff
	dev, err := filepath.EvalSymlinks(fmt.Sprintf("/sys/dev/block/%d:%d", major, minor))
	if err != nil {
		return ""
	}
	return dev
}

// mountBlock: its name, such as sda1 or dm-0.
var mountBlock = func(path string) string {
	if dev := sysDevice(path); dev != "" {
		return filepath.Base(dev)
	}
	return ""
}

// xfsBytes asks XFS itself: what it writes to its superblock is not seen by
// reading the disk until much later.
func xfsBytes(path string) int64 {
	f, err := os.Open(path)
	if err != nil {
		return 0
	}
	defer f.Close()
	const geometry = 0x80705864 // XFS_IOC_FSGEOMETRY_V1
	var g [256]byte
	if _, _, e := syscall.Syscall(syscall.SYS_IOCTL, f.Fd(), geometry, uintptr(unsafe.Pointer(&g[0]))); e != 0 {
		return 0
	}
	return int64(binary.NativeEndian.Uint32(g[0:])) * int64(binary.NativeEndian.Uint64(g[32:]))
}

// spinning: the filesystem at path is on a hard drive, as far as the kernel
// knows (virtual disks often say so; then all of them do).
func spinning(path string) bool {
	dev := sysDevice(path)
	if dev == "" {
		return false
	}
	for _, d := range []string{dev, filepath.Dir(dev)} { // a partition's queue is its disk's
		if b, err := os.ReadFile(filepath.Join(d, "queue/rotational")); err == nil {
			return strings.TrimSpace(string(b)) == "1"
		}
	}
	return false
}

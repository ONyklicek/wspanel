package ops

import (
	"fmt"
	"runtime"
	"syscall"
)

const (
	msNoSymFollow = 0x100  // MS_NOSYMFOLLOW, Linux 5.10
	stNoSymFollow = 0x2000 // ST_NOSYMFOLLOW
)

// confine gives this process a mount namespace where nothing under root is
// reached through a symlink. To be called right before exec, on the same thread.
func confine(root string) error {
	runtime.LockOSThread()
	if err := syscall.Unshare(syscall.CLONE_NEWNS); err != nil {
		return fmt.Errorf("a mount namespace: %w", err)
	}
	// Changes here stay here; the server's own later mounts still arrive.
	if err := syscall.Mount("", "/", "", syscall.MS_REC|syscall.MS_SLAVE, ""); err != nil {
		return fmt.Errorf("the mount namespace: %w", err)
	}
	if err := syscall.Mount(root, root, "", syscall.MS_BIND|syscall.MS_REC, ""); err != nil {
		return fmt.Errorf("%s: %w", root, err)
	}
	if err := syscall.Mount("", root, "", syscall.MS_BIND|syscall.MS_REMOUNT|msNoSymFollow, ""); err != nil {
		return fmt.Errorf("%s without following symlinks: %w", root, err)
	}
	var st syscall.Statfs_t
	if err := syscall.Statfs(root, &st); err != nil {
		return err
	}
	if st.Flags&stNoSymFollow == 0 {
		return fmt.Errorf("%s: the kernel cannot forbid symlinks (Linux 5.10 or newer is needed)", root)
	}
	return nil
}

// RunRsyncConfined is "panel-agent -rsync-confined <root> -- <arguments>".
func RunRsyncConfined(root string, args []string) error {
	if err := confine(root); err != nil {
		return err
	}
	return syscall.Exec("/usr/bin/rsync", append([]string{"rsync"}, args...), syscall.Environ())
}

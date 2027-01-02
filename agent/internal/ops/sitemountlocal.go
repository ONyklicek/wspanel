package ops

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"

	"wspanel/agent/internal/protocol"
)

// A disk of this server (type "local"): a folder on a filesystem of its own,
// bound into the site like a network disk. It is under mounts/, so neither a
// site backup nor the mirror takes its content. On the other server of a
// mirror the unit's conditions fail (the disk is not there): it does not
// start, nothing fails, and the site cannot write beside the disk.

var localPathRe = regexp.MustCompile(`^(/[A-Za-z0-9_][A-Za-z0-9._-]*)+$`)

// localNever: folders of the system and of WSPanel, whatever disk they are on.
func localNever(env *Env) []string {
	return []string{"/etc", "/usr", "/bin", "/sbin", "/lib", "/lib64", "/boot", "/dev", "/proc", "/sys", "/run", "/tmp", "/root", "/home", "/var", "/opt",
		"/srv/panel", env.Cfg.SitesRoot, env.Cfg.StateDir, env.Cfg.SiteConfigDir}
}

func overlaps(a, b string) bool {
	return a == b || strings.HasPrefix(a, strings.TrimSuffix(b, "/")+"/") || strings.HasPrefix(b, strings.TrimSuffix(a, "/")+"/")
}

func (m *siteMount) validateLocal() error {
	m.Path = strings.TrimRight(strings.TrimSpace(m.Path), "/")
	if len(m.Path) > 500 || !localPathRe.MatchString(m.Path) {
		return protocol.Invalid("folder: a full path such as /mnt/data/web (letters, digits, . _ -)")
	}
	*m = siteMount{Name: m.Name, Type: m.Type, Path: m.Path, ReadOnly: m.ReadOnly}
	return nil
}

// localDiskRoot: where the disk holding dir is mounted, empty = it is the
// system disk. Every folder on the
// way must be a real one that only root can change: the unit mounts the path
// as root at every start, so nobody else may point it elsewhere in between.
func localDiskRoot(dir string) (string, error) {
	var root string
	var below syscall.Stat_t
	for p := dir; ; p = filepath.Dir(p) {
		var st syscall.Stat_t
		if err := syscall.Lstat(p, &st); err != nil {
			return "", protocol.Invalid("folder " + p + " does not exist: create it first")
		}
		if st.Mode&syscall.S_IFMT != syscall.S_IFDIR {
			return "", protocol.Invalid("folder " + p + " is not a folder (a symlink is refused)")
		}
		if p != dir && root == "" && st.Dev != below.Dev {
			root = filepath.Join(p, childOf(p, dir))
		}
		if st.Uid != 0 || st.Mode&0o022 != 0 {
			return "", protocol.Invalid("folder " + p + " must belong to root and be writable by root only")
		}
		if p == "/" {
			break
		}
		below = st
	}
	return root, nil
}

// childOf: the first folder below p on the way to dir.
func childOf(p, dir string) string {
	rel, _ := filepath.Rel(p, dir)
	return strings.Split(rel, "/")[0]
}

// prepareLocalFolder checks the folder and gives it to the site. One that
// holds files of somebody else is taken over only when asked to.
func prepareLocalFolder(ctx context.Context, env *Env, st siteState, l siteLayout, m *siteMount, takeOver bool) error {
	for _, p := range localNever(env) {
		if p != "" && overlaps(m.Path, filepath.Clean(p)) {
			return protocol.Invalid("folder " + m.Path + " is in use by the system or WSPanel")
		}
	}
	if slices.ContainsFunc(backupFolders(env), func(p string) bool { return overlaps(m.Path, p) }) {
		return protocol.Conflict("folder " + m.Path + " holds the backups of this server: choose another")
	}
	if err := notMovedBackups(env, m.Path); err != nil {
		return err
	}
	if err := notServerData(env, m.Path); err != nil {
		return err
	}
	for _, other := range knownSiteStates(env.Cfg) {
		for _, o := range other.Mounts {
			if o.Type == "local" && overlaps(m.Path, o.Path) {
				return protocol.Conflict("folder " + m.Path + " overlaps the disk " + o.Name + " of " + other.Domain + ": give each site a folder of its own")
			}
		}
	}
	if env.Cfg.DryRun {
		m.Root = filepath.Dir(m.Path)
		return nil
	}
	owner, err := mountOwner(env, st, l)
	if err != nil {
		return err
	}
	_, statErr := os.Lstat(m.Path)
	created := os.IsNotExist(statErr)
	// The folders above it: the folder itself may already be the site's.
	above := filepath.Dir(m.Path)
	root, err := localDiskRoot(above)
	if err != nil {
		return err
	}
	if isMountPoint(m.Path) {
		root = m.Path // the whole disk
	}
	if root == "" {
		return protocol.Invalid("folder " + m.Path + " is on the system disk: mount the disk first")
	}
	m.Root = root
	if created {
		if err := os.Mkdir(m.Path, 0o700); err != nil {
			return err
		}
		return giveFolder(m.Path, owner.UID, owner.GID)
	}
	fi, err := os.Lstat(m.Path)
	if err != nil {
		return err
	}
	if !fi.IsDir() {
		return protocol.Invalid("folder " + m.Path + " is not a folder (a symlink is refused)")
	}
	foreign, err := foreignContent(m.Path, owner.UID)
	if err != nil {
		return err
	}
	if !foreign {
		return giveFolder(m.Path, owner.UID, owner.GID)
	}
	if m.ReadOnly {
		return nil // only read: whose the files are stays as it is
	}
	if !takeOver {
		return protocol.Conflict("folder " + m.Path + " holds files that do not belong to the site: confirm giving them to it")
	}
	// Closed before the files change hands: until then others may read them.
	if err := os.Chmod(m.Path, 0o700); err != nil {
		return err
	}
	// -h, -P: links themselves, never what they point to.
	_, err = env.Exec.RunIO(ctx, nil, nil, "chown", "-R", "-h", "-P", "--", strconv.Itoa(owner.UID)+":"+strconv.Itoa(owner.GID), m.Path)
	return err
}

// giveFolder makes the folder the site's and nobody else's. Its group is the
// client's, shared by all the client's sites (see isolateHome), and the folder
// is outside the site's home, so the group gets nothing. That also holds when
// the site moves to another client while its files keep the old group.
func giveFolder(dir string, uid, gid int) error {
	if err := os.Chmod(dir, 0o700); err != nil {
		return err
	}
	return os.Chown(dir, uid, gid)
}

// foreignContent: whether the folder holds anything not the site's, however
// deep (lost+found is the filesystem's). Links are not followed.
func foreignContent(dir string, uid int) (bool, error) {
	foreign := false
	err := filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if errors.Is(err, fs.ErrNotExist) {
			return nil // deleted meanwhile
		}
		if err != nil {
			return err
		}
		if p == dir {
			return nil
		}
		if p == filepath.Join(dir, "lost+found") && d.IsDir() {
			return fs.SkipDir
		}
		var st syscall.Stat_t
		if syscall.Lstat(p, &st) == nil && int(st.Uid) != uid {
			foreign = true
			return fs.SkipAll
		}
		return nil
	})
	return foreign, err
}

func isMountPoint(dir string) bool {
	var a, b syscall.Stat_t
	return syscall.Lstat(dir, &a) == nil && syscall.Lstat(filepath.Dir(dir), &b) == nil && a.Dev != b.Dev
}

// localMountUnit: the [Unit] and [Service] lines of a disk of this server.
func localMountUnit(env *Env, m siteMount, stage, ref string) string {
	var b strings.Builder
	opts := "bind,nosuid,nodev,noexec"
	if m.ReadOnly {
		opts += ",ro"
	}
	fmt.Fprintf(&b, "RequiresMountsFor=%s\nConditionPathIsMountPoint=%s\nConditionPathIsDirectory=%s\nStartLimitIntervalSec=0\n\n[Service]\n", m.Root, m.Root, m.Path)
	b.WriteString("Type=oneshot\nRemainAfterExit=yes\nTimeoutStartSec=60\nRestart=on-failure\nRestartSec=20\n")
	fmt.Fprintf(&b, "ExecStart=/usr/bin/mount -o %s %s %s\n", opts, unitWord(m.Path), unitWord(stage))
	fmt.Fprintf(&b, "ExecStartPost=%s\n", agentCommand(env, "-mount-bind", ref))
	fmt.Fprintf(&b, "ExecStop=-%s\n", agentCommand(env, "-mount-unbind", ref))
	fmt.Fprintf(&b, "ExecStop=/usr/bin/umount -l %s\nExecStopPost=-/usr/bin/umount -l %s\n", unitWord(stage), unitWord(stage))
	return b.String()
}

// localDisks: this server's filesystems a site's folder can be on.
func localDisks(env *Env) []fsInfo {
	out := []fsInfo{}
	if env.Cfg.DryRun {
		return out
	}
	for _, f := range filesystems() {
		ok := f.Mount != "/" && localPathRe.MatchString(f.Mount)
		for _, p := range localNever(env) {
			ok = ok && (p == "" || !overlaps(f.Mount, filepath.Clean(p)))
		}
		if ok {
			out = append(out, f)
		}
	}
	return out
}

// localStarted: a unit whose conditions failed "starts" without an error.
func localStarted(ctx context.Context, env *Env, unit string, m siteMount) error {
	if env.Cfg.DryRun || m.Type != "local" {
		return nil
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "is-active", unit); err != nil {
		return fmt.Errorf("the disk %s is not mounted on this server", m.Root)
	}
	return nil
}

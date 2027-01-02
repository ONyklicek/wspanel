package ops

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Where the server keeps what: its disks, and the backups moved to another
// of them. Moved data keeps its path: the folder on the other disk is bound
// over it by a line in /etc/fstab, so nothing that uses the path has to know.
// systemd does the mounting: the agent lives in a mount namespace of its own.

type storagePlace struct {
	Kind string // backups, game_backups
	Path string // where everything looks for it
}

func storagePlaces(env *Env) []storagePlace {
	out := []storagePlace{}
	for _, p := range []storagePlace{{"backups", env.Cfg.BackupDir}, {"game_backups", env.Cfg.GameBackupDir}} {
		if p.Path != "" {
			out = append(out, p)
		}
	}
	return out
}

const (
	movedAside  = ".wspanel-old"  // the original, until it is deleted
	movedBack   = ".wspanel-new"  // the copy on the way to the default place
	movingMark  = ".wspanel-move" // in a copy that is not finished
	moveTimeout = 24 * time.Hour
	justWritten = 2 * time.Minute
)

// ---------------------------------------------------------------- fstab

// boundFrom: the folder fstab binds over path, "" = none.
func boundFrom(fstab []byte, path string) string {
	from := ""
	for _, l := range strings.Split(string(fstab), "\n") {
		if f := strings.Fields(l); len(f) >= 4 && f[1] == path && !strings.HasPrefix(f[0], "#") && slices.Contains(strings.Split(f[3], ","), "bind") {
			from = f[0]
		}
	}
	return from
}

// withBind: fstab with path bound from the folder, "" = not bound.
func withBind(fstab []byte, path, from string) []byte {
	lines := []string{}
	for _, l := range strings.Split(strings.TrimRight(string(fstab), "\n"), "\n") {
		if boundFrom([]byte(l), path) == "" {
			lines = append(lines, l)
		}
	}
	if from != "" {
		// nofail: a disk that is gone must not keep the server from starting.
		lines = append(lines, from+"\t"+path+"\tnone\tbind,nofail,x-systemd.requires-mounts-for="+from+"\t0\t0")
	}
	return []byte(strings.Join(lines, "\n") + "\n")
}

// moving: the folders of a running move. fstab does not have the new one yet,
// and no longer has the old one while it is being deleted.
var moving struct {
	sync.Mutex
	folders []string
}

func setMoving(folders ...string) {
	moving.Lock()
	defer moving.Unlock()
	moving.folders = folders
}

// movedFolders: the folders on other disks that hold this server's backups,
// or are being filled with them. Nobody else may be given one.
func movedFolders(env *Env) ([]string, error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	out := []string{}
	for _, p := range storagePlaces(env) {
		if from := boundFrom(tab, p.Path); from != "" {
			out = append(out, from)
		}
	}
	moving.Lock()
	defer moving.Unlock()
	for _, f := range moving.folders {
		if f != "" {
			out = append(out, f)
		}
	}
	return out, nil
}

// notMovedBackups refuses a folder that holds the server's backups, is inside
// them or above them.
func notMovedBackups(env *Env, path string) error {
	folders, err := movedFolders(env)
	if err != nil {
		return err
	}
	for _, f := range folders {
		if overlaps(path, filepath.Clean(f)) {
			return protocol.Conflict("folder " + path + " holds the backups of this server: choose another")
		}
	}
	return nil
}

func readFstab(env *Env) ([]byte, error) {
	b, err := os.ReadFile(env.Cfg.Fstab)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	return b, err
}

// fstabMu: a move, a new disk and the swap file run at the same time, and each
// changes only its own line of what the file holds at that moment.
var fstabMu sync.Mutex

// editFstab returns what the file was and what it is now.
func editFstab(env *Env, change func([]byte) []byte) (before, after []byte, err error) {
	fstabMu.Lock()
	defer fstabMu.Unlock()
	if before, err = readFstab(env); err != nil {
		return nil, nil, err
	}
	after = change(before)
	return before, after, env.FS.WriteFile(env.Cfg.Fstab, after, 0o644, fsx.Root)
}

// changeFstab also tells systemd. back undoes this change and no other; it is
// there after an error too.
func changeFstab(ctx context.Context, env *Env, change func([]byte) []byte) (back func(), err error) {
	before, after, err := editFstab(env, change)
	if before == nil && after == nil && err != nil {
		return func() {}, err // not even read
	}
	back = func() {
		_, _, _ = editFstab(env, func(now []byte) []byte { return undoneIn(now, before, after) })
		_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	}
	if err == nil {
		_, err = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	}
	return back, err
}

// undoneIn: now without the lines the change added, with those it removed.
func undoneIn(now, before, after []byte) []byte {
	if bytes.Equal(now, after) {
		return before
	}
	split := func(b []byte) []string { return strings.Split(strings.TrimRight(string(b), "\n"), "\n") }
	was, is := split(before), split(after)
	lines := slices.DeleteFunc(split(now), func(l string) bool { return slices.Contains(is, l) && !slices.Contains(was, l) })
	for _, l := range was {
		if !slices.Contains(is, l) && !slices.Contains(lines, l) {
			lines = append(lines, l)
		}
	}
	return []byte(strings.Join(lines, "\n") + "\n")
}

// mountUnitName is systemd-escape --path --suffix=mount.
func mountUnitName(path string) string {
	var b strings.Builder
	for i, c := range []byte(strings.Trim(path, "/")) {
		switch {
		case c == '/':
			b.WriteByte('-')
		case c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c >= '0' && c <= '9' || c == ':' || c == '_' || c == '.' && i > 0:
			b.WriteByte(c)
		default:
			fmt.Fprintf(&b, `\x%02x`, c)
		}
	}
	return b.String() + ".mount"
}

func sameFolder(a, b string) bool {
	x, err := os.Stat(a)
	if err != nil {
		return false
	}
	y, err := os.Stat(b)
	return err == nil && os.SameFile(x, y)
}

// placeReady: a place moved to another disk is really there. Without the
// disk the backups would quietly fill the system one again.
func placeReady(ctx context.Context, env *Env, p storagePlace) error {
	if env.Cfg.DryRun {
		return nil
	}
	tab, err := readFstab(env)
	if err != nil {
		return err
	}
	from := boundFrom(tab, p.Path)
	if from == "" || sameFolder(hostPath(from), p.Path) {
		return nil
	}
	if fsx.Exists(hostPath(from)) {
		_ = os.MkdirAll(p.Path, 0o750)
		_, _ = env.Exec.Run(ctx, "systemctl", "start", mountUnitName(p.Path))
	}
	if !sameFolder(hostPath(from), p.Path) {
		what := "backups"
		if isServicePlace(p.Kind) {
			what = "data"
		}
		return protocol.Conflict("the disk with the " + what + " is not connected (" + from + ")")
	}
	return nil
}

// ---------------------------------------------------------------- status

type storageDisk struct {
	Mount string `json:"mount"`
	Free  int64  `json:"free"`
	Total int64  `json:"total"`
	Type  string `json:"type"`
	// Usable: backups can be moved to it; Why not otherwise (system, type, temporary).
	Usable bool   `json:"usable"`
	Why    string `json:"why,omitempty"`
	// Spinning: a hard drive, as far as the kernel knows.
	Spinning bool `json:"spinning"`
	// Grow: unused room the filesystem can be grown into (storagegrow.go).
	Grow *diskGrowth `json:"grow,omitempty"`
	// Device: the kernel's name of what it is on, such as sda1.
	Device string `json:"device,omitempty"`
	// Stays: why it cannot be disconnected (storagedetach.go), and because of what.
	Stays   string `json:"stays,omitempty"`
	StaysBy string `json:"stays_by,omitempty"`
}

// linuxFS keep owners and modes, which the backups need.
var linuxFS = []string{"ext4", "ext3", "xfs", "btrfs", "zfs"}

// storageDisks: the filesystems of this server, and which can take backups.
func storageDisks(env *Env) []storageDisk {
	out := []storageDisk{}
	if env.Cfg.DryRun {
		return out
	}
	tab, _ := readFstab(env)
	info := hostMountInfo()
	for _, m := range mountedDisks() {
		total, free, err := diskRoom(hostPath(m.Mount))
		if err != nil {
			continue
		}
		d := storageDisk{Mount: m.Mount, Type: m.Type, Total: total, Free: free, Why: whyNotDisk(m.Mount, m.Type, permanentDisk(env, tab, m.Mount, m.Type)), Spinning: spinning(hostPath(m.Mount))}
		d.Usable = d.Why == ""
		d.Device = mountBlock(hostPath(m.Mount))
		d.Stays, d.StaysBy = whyStays(env, tab, info, m.Mount, m.Type)
		out = append(out, d)
	}
	return out
}

// permanentDisk: it is there after a restart too.
func permanentDisk(env *Env, tab []byte, mount, typ string) bool {
	return typ == "zfs" || inFstab(tab, mount) || fsx.Exists(filepath.Join(env.Cfg.SystemdDir, mountUnitName(mount)))
}

func inFstab(tab []byte, mount string) bool {
	for _, l := range strings.Split(string(tab), "\n") {
		if f := strings.Fields(l); len(f) >= 3 && !strings.HasPrefix(f[0], "#") && f[1] == mount {
			return true
		}
	}
	return false
}

func whyNotDisk(mount, typ string, permanent bool) string {
	if mount == "/" || !localPathRe.MatchString(mount) {
		return "system"
	}
	for _, p := range []string{"/etc", "/usr", "/bin", "/sbin", "/lib", "/lib64", "/boot", "/efi", "/dev", "/proc", "/sys", "/run", "/tmp", "/root", "/var", "/opt", "/srv/panel", "/srv/sites"} {
		if mount == p || strings.HasPrefix(mount, p+"/") {
			return "system"
		}
	}
	if strings.HasPrefix(mount, "/home/") { // somebody's home; /home itself has the room in Debian's usual layouts
		return "system"
	}
	if !slices.Contains(linuxFS, typ) {
		return "type"
	}
	if !permanent {
		return "temporary" // gone after a restart
	}
	return ""
}

// diskOf: the mount point of the filesystem holding path.
func diskOf(path string) string {
	path = filepath.Clean(path)
	for path != "/" {
		here, err := os.Stat(hostPath(path))
		up, uerr := os.Stat(hostPath(filepath.Dir(path)))
		if err == nil && uerr == nil && here.Sys().(*syscall.Stat_t).Dev != up.Sys().(*syscall.Stat_t).Dev {
			return path
		}
		path = filepath.Dir(path)
	}
	return "/"
}

func folderSize(dir string) (size, files int64) {
	size, files, _ = folderSizeIn(dir, 0)
	return size, files
}

// folderSizeIn: what was counted in that time (0 = no limit), and whether it
// is all: millions of mails would keep the page waiting.
func folderSizeIn(dir string, limit time.Duration) (size, files int64, all bool) {
	start := time.Now()
	all = true
	_ = filepath.WalkDir(dir, func(_ string, d fs.DirEntry, err error) error {
		if limit > 0 && time.Since(start) > limit {
			all = false
			return fs.SkipAll
		}
		if err != nil || !d.Type().IsRegular() {
			return nil
		}
		if fi, err := d.Info(); err == nil {
			size += fi.Size()
			files++
		}
		return nil
	})
	return size, files, all
}

type blankDisk struct {
	Name  string `json:"name"`
	Size  int64  `json:"size"`
	Model string `json:"model,omitempty"`
	// Serial tells it from another disk that got its name after a restart.
	Serial string `json:"serial,omitempty"`
	Bus    string `json:"bus,omitempty"` // usb, network
}

// blankDisks: whole disks nobody uses: no partition, no filesystem, no RAID
// or LVM on them. What storage.prepare may format.
func blankDisks(sys, udev string, mounts string) []blankDisk {
	out := []blankDisk{}
	read := func(parts ...string) string {
		b, _ := os.ReadFile(filepath.Join(append([]string{sys}, parts...)...))
		return strings.TrimSpace(string(b))
	}
	entries, _ := os.ReadDir(sys)
	for _, e := range entries {
		n := e.Name()
		if !wholeDiskRe.MatchString(n) || read(n, "removable") == "1" || read(n, "ro") == "1" {
			continue
		}
		sectors, _ := strconv.ParseInt(read(n, "size"), 10, 64)
		parts, _ := filepath.Glob(filepath.Join(sys, n, "*", "partition"))
		holders, _ := os.ReadDir(filepath.Join(sys, n, "holders"))
		known, err := os.ReadFile(filepath.Join(udev, "b"+read(n, "dev")))
		if sectors*512 < gib || len(parts) > 0 || len(holders) > 0 || strings.Contains(mounts, "/dev/"+n+" ") ||
			err != nil || bytes.Contains(known, []byte("ID_FS_TYPE=")) || bytes.Contains(known, []byte("ID_PART_TABLE_TYPE=")) {
			continue
		}
		d := blankDisk{Name: n, Size: sectors * 512, Model: read(n, "device", "model"), Serial: udevValue(known, "ID_SERIAL")}
		d.Bus = diskBus(sys, n)
		out = append(out, d)
	}
	return out
}

func storageStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	places := []map[string]any{}
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	for _, p := range movablePlaces(env) {
		from := boundFrom(tab, p.Path)
		row := map[string]any{"kind": p.Kind, "path": p.Path, "folder": p.Path, "moved": from != "", "connected": true, "movable": true, "disk": "/", "size": int64(0), "files": int64(0), "service": isServicePlace(p.Kind)}
		if !env.Cfg.DryRun {
			if from != "" {
				row["folder"], row["connected"] = from, sameFolder(hostPath(from), p.Path)
			} else if isMountPoint(p.Path) {
				row["movable"] = false // a disk of its own, set up by the administrator
			}
			row["disk"], row["default_disk"] = diskOf(row["folder"].(string)), diskOf(filepath.Dir(p.Path))
			row["size"], row["files"], row["counted"] = folderSizeIn(p.Path, 2*time.Second)
		}
		places = append(places, row)
	}
	// What else grows: where it is, so that it can be seen what shares a disk.
	others := []map[string]any{}
	if !env.Cfg.DryRun {
		for _, o := range []storagePlace{{"sites", env.Cfg.SitesRoot}, {"games", env.Cfg.GamesRoot}, {"logs", "/var/log"}} {
			// Empty: prepared on a disk with room for what is not installed.
			if o.Path != "" && !emptyFolder(o.Path) {
				folder := o.Path
				if from := boundFrom(tab, o.Path); from != "" {
					folder = from
				}
				others = append(others, map[string]any{"kind": o.Kind, "path": o.Path, "disk": diskOf(folder)})
			}
		}
	}
	blank := []blankDisk{}
	if !env.Cfg.DryRun {
		mounts, _ := os.ReadFile("/proc/self/mounts")
		blank = blankDisks("/sys/block", "/run/udev/data", string(mounts))
	}
	found, used, free := []foundDisk{}, []usedDisk{}, []freePart{}
	if !env.Cfg.DryRun {
		found = currentFound(tab)
		setUp, err := setUpDisks(env)
		if err != nil {
			return nil, err
		}
		used, free = currentUsed(setUp), currentFree(setUp)
	}
	disks := storageDisks(env)
	addGrowth(ctx, env, disks)
	return map[string]any{"disks": disks, "places": places, "others": others, "blank": blank, "found": found, "used": used, "parts": free}, nil
}

// ---------------------------------------------------------------- move

var moveMu sync.Mutex // one move at a time

// storageMove (async): a place to another disk, "" = back to its default.
// The long copy runs while everything works; only the last changes and the
// switch hold the backups, or stop the service the data is of. The original
// is deleted last.
func storageMove(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Kind string `json:"kind"`
		Disk string `json:"disk"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	places := movablePlaces(env)
	i := slices.IndexFunc(places, func(s storagePlace) bool { return s.Kind == p.Kind })
	if i < 0 {
		return nil, protocol.Invalid("kind: backups, game_backups, or a database or mail this server has")
	}
	place := places[i]
	if env.Cfg.DryRun {
		return map[string]any{"kind": p.Kind, "folder": place.Path}, nil
	}
	if !moveMu.TryLock() {
		return nil, protocol.Conflict("another move is running")
	}
	defer moveMu.Unlock()
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	target, current := "", boundFrom(tab, place.Path)
	if p.Disk != "" {
		target = filepath.Join(p.Disk, dataFolder, filepath.Base(place.Path))
	}
	// Before the checks: whoever asks for the folders from now on is refused.
	setMoving(target, current)
	defer setMoving()
	if target != "" {
		disks := storageDisks(env)
		d := slices.IndexFunc(disks, func(d storageDisk) bool { return d.Mount == p.Disk })
		if d < 0 || !disks[d].Usable {
			return nil, protocol.Invalid("disk: " + p.Disk + " cannot take the server's data")
		}
		if err := freeTarget(env, p.Disk, target); err != nil {
			return nil, err
		}
	}
	// Larger than a job's usual limit: hours of copying are fine, nothing waits for it.
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), moveTimeout)
	defer cancel()
	return movePlace(ctx, env, place, target)
}

// freeTarget: the way to the target is root's alone, and nobody else has it.
func freeTarget(env *Env, disk, target string) error {
	for p := filepath.Dir(target); ; p = filepath.Dir(p) {
		fi, err := os.Lstat(hostPath(p))
		if err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
		if err == nil {
			st, ok := fi.Sys().(*syscall.Stat_t)
			if !fi.IsDir() || !ok || st.Uid != 0 || fi.Mode().Perm()&0o022 != 0 {
				return protocol.Invalid("folder " + p + " must be a real folder that only root can change")
			}
		}
		if p == disk || p == "/" {
			break
		}
	}
	return targetNotTaken(env, target)
}

// targetNotTaken: neither the copies of the backups nor a site has the folder.
func targetNotTaken(env *Env, target string) error {
	if slices.ContainsFunc(backupFolders(env), func(p string) bool { return overlaps(p, target) }) {
		return protocol.Conflict("folder " + target + " holds the copies of the backups")
	}
	for _, s := range knownSiteStates(env.Cfg) {
		for _, m := range s.Mounts {
			if m.Type == "local" && overlaps(m.Path, target) {
				return protocol.Conflict("folder " + target + " belongs to the site " + s.Domain)
			}
		}
	}
	return nil
}

func movePlace(ctx context.Context, env *Env, place storagePlace, target string) (any, error) {
	if err := placeReady(ctx, env, place); err != nil {
		return nil, err
	}
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	source := boundFrom(tab, place.Path)
	if source == target {
		if isServicePlace(place.Kind) {
			return nil, protocol.Conflict("the data is there already")
		}
		return nil, protocol.Conflict("the backups are there already")
	}
	if source == "" {
		if isMountPoint(place.Path) {
			return nil, protocol.Conflict(place.Path + " is a disk of its own")
		}
		source = place.Path
	}
	if target != "" && overlaps(source, target) {
		return nil, protocol.Invalid("disk: the new folder and the current one are inside each other")
	}
	if m := mountedInside(hostMounts(), place.Path); m != "" {
		return nil, protocol.Conflict("folder " + m + " is a disk of its own inside " + place.Path)
	}
	if fsx.Exists(stoppedPath(env)) {
		return nil, protocol.Conflict("a move that did not finish left its service stopped: restart the agent first")
	}
	if err := os.MkdirAll(place.Path, 0o750); err != nil {
		return nil, err
	}

	copyTo := hostPath(target)
	if target == "" {
		copyTo = place.Path + movedBack
	}
	if err := prepareCopy(copyTo, place.Path); err != nil {
		return nil, err
	}
	switched := false
	defer func() {
		if !switched && !sameFolder(copyTo, place.Path) { // the original is untouched
			_ = os.RemoveAll(copyTo)
		}
	}()
	size, _ := folderSize(hostPath(source))
	have, _ := folderSize(copyTo) // of a move the agent did not finish
	service := isServicePlace(place.Kind)
	noRoom := protocol.Conflict(fmt.Sprintf("not enough room for the data on the disk with %s: it has %d MB", filepath.Dir(copyTo), size>>20))
	if err := checkRoom(copyTo, max(size-have, 0)); err != nil {
		if service {
			return nil, noRoom
		}
		return nil, err
	}
	wctx, stop := watchRoom(ctx, copyTo, roomCheckEach, diskRoom)
	defer stop(nil)
	copyAll := func(last bool) error {
		err := copyTree(wctx, hostPath(source), copyTo, last)
		if cause := context.Cause(wctx); err != nil && cause != nil {
			if service && ctx.Err() == nil {
				return noRoom
			}
			return cause
		}
		return err
	}
	started := time.Now()
	if err := copyAll(false); err != nil {
		return nil, err
	}

	// From here nobody works with the data; what changed meanwhile is little.
	var free func()
	var stopped *stoppedFor
	if service {
		if time.Since(started) > time.Minute { // much has changed since: less to do while it is stopped
			if err := copyAll(false); err != nil {
				return nil, err
			}
		}
		free, err = aloneWithData(ctx, env)
	} else {
		free, err = backupLock(ctx, env, syscall.LOCK_EX)
	}
	if err != nil {
		return nil, err
	}
	free = sync.OnceFunc(free)
	defer free()
	if target != "" { // hours may have passed since the first check
		if err := targetNotTaken(env, target); err != nil {
			return nil, err
		}
	}
	down := time.Now()
	if service {
		if stopped, err = stopForMove(ctx, env, place.Kind); err != nil {
			return nil, err
		}
	}
	old, err := func() (string, error) {
		if err := copyAll(true); err != nil {
			return "", err
		}
		if err := os.Remove(filepath.Join(copyTo, movingMark)); err != nil {
			return "", err
		}
		if fi, err := os.Stat(hostPath(source)); err == nil { // removing the mark changed it
			_ = os.Chtimes(copyTo, time.Time{}, fi.ModTime())
		}
		old, back, err := switchPlace(ctx, env, place, source, target, copyTo)
		if err != nil || !service {
			return old, err
		}
		done := context.WithoutCancel(ctx)
		if err = diskNeeded(done, env, place); err == nil {
			err = stopped.start(done, env)
		}
		if err != nil { // it does not run from there: back to the original
			stopped.stopAgain(done, env)
			back.run()
			_ = diskNeeded(done, env, place)
			return "", fmt.Errorf("the service did not start with the moved data, which is back in its place: %w", err)
		}
		return old, nil
	}()
	if err != nil {
		if service {
			if serr := stopped.start(context.WithoutCancel(ctx), env); serr != nil {
				err = errors.Join(err, serr)
			}
		}
		return nil, err
	}
	switched = true
	free()
	out := map[string]any{"kind": place.Kind, "folder": place.Path, "size": size}
	if service && !stopped.upAt.IsZero() {
		out["stopped_seconds"] = int(stopped.upAt.Sub(down).Round(time.Second).Seconds())
	}
	if target != "" {
		out["folder"] = target
	}
	if err := os.RemoveAll(hostPath(old)); err != nil {
		out["leftover"] = old
	}
	return out, nil
}

// prepareCopy: an empty folder, or the unfinished copy of the same place.
func prepareCopy(dir, place string) error {
	if err := os.MkdirAll(filepath.Dir(dir), 0o755); err != nil {
		return err
	}
	if err := os.Mkdir(dir, 0o700); err != nil && !errors.Is(err, os.ErrExist) {
		return err
	}
	mark := filepath.Join(dir, movingMark)
	if b, err := os.ReadFile(mark); err == nil && string(b) == place {
		return nil
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return err
	}
	if len(entries) > 0 {
		return protocol.Conflict("folder " + dir + " is not empty")
	}
	return os.WriteFile(mark, []byte(place), 0o600)
}

// switchPlace puts the finished copy in the place and returns the original's
// folder, and what puts everything back. When a step fails, it has been.
func switchPlace(ctx context.Context, env *Env, place storagePlace, source, target, copyTo string) (original string, back undo, err error) {
	ctx = context.WithoutCancel(ctx) // not left halfway
	unit := mountUnitName(place.Path)
	var steps undo
	defer func() {
		if err != nil {
			steps.run()
		}
	}()
	bound := source != place.Path
	if bound {
		if _, err := env.Exec.Run(ctx, "systemctl", "stop", unit); err != nil {
			if isServicePlace(place.Kind) {
				return "", nil, protocol.Conflict("folder " + place.Path + " is in use: something else than its service works in it")
			}
			return "", nil, protocol.Conflict("the backups are being read (a download?): try again later")
		}
		steps.add(func() { _, _ = env.Exec.Run(ctx, "systemctl", "start", unit) })
		if sameFolder(hostPath(source), place.Path) {
			return "", nil, errors.New("the folder could not be disconnected")
		}
	}
	if target == "" {
		// fstab last: until then a restart brings the original back.
		if err := os.Remove(place.Path); err != nil {
			return "", nil, err
		}
		if err := os.Rename(copyTo, place.Path); err != nil {
			_ = os.Mkdir(place.Path, 0o750)
			return "", nil, err
		}
		steps.add(func() { _ = os.Rename(place.Path, copyTo); _ = os.Mkdir(place.Path, 0o750) })
		back, err := changeFstab(ctx, env, func(tab []byte) []byte { return withBind(tab, place.Path, "") })
		steps.add(back)
		if err != nil {
			return "", nil, err
		}
		return source, steps, nil
	}
	unbind, err := changeFstab(ctx, env, func(tab []byte) []byte { return withBind(tab, place.Path, target) })
	steps.add(unbind)
	if err != nil {
		return "", nil, err
	}
	old := source
	if !bound {
		old = place.Path + movedAside
		if err := os.Rename(place.Path, old); err != nil {
			return "", nil, err
		}
		steps.add(func() { _ = os.Remove(place.Path); _ = os.Rename(old, place.Path) })
		if err := os.Mkdir(place.Path, 0o750); err != nil {
			return "", nil, err
		}
	}
	steps.add(func() { _, _ = env.Exec.Run(ctx, "systemctl", "stop", unit) })
	if _, err := env.Exec.Run(ctx, "systemctl", "start", unit); err != nil {
		return "", nil, err
	}
	if !sameFolder(hostPath(target), place.Path) {
		return "", nil, errors.New("the new folder could not be connected")
	}
	return old, steps, nil
}

// copyTree makes dst the same as src: owners, modes and times too. A file
// that is there already (same size and time) was verified when it was copied.
// last: nobody writes to src any more. Until then a file written to a moment
// ago is copied again by the next pass, see copyVerified.
func copyTree(ctx context.Context, src, dst string, last bool) error {
	type dirTime struct {
		path string
		info fs.FileInfo
	}
	var dirs []dirTime
	seen := map[string]bool{".": true, movingMark: true}
	err := filepath.WalkDir(src, func(path string, d fs.DirEntry, err error) error {
		if cerr := ctx.Err(); cerr != nil {
			return cerr
		}
		if err != nil {
			if errors.Is(err, os.ErrNotExist) && path != src {
				return nil // pruned meanwhile
			}
			return err
		}
		rel, err := filepath.Rel(src, path)
		if err != nil {
			return err
		}
		fi, err := os.Lstat(path)
		if errors.Is(err, os.ErrNotExist) {
			return nil
		}
		if err != nil {
			return err
		}
		to := filepath.Join(dst, rel)
		have, herr := os.Lstat(to)
		if herr == nil && have.Mode().Type() != fi.Mode().Type() {
			if err := os.RemoveAll(to); err != nil {
				return err
			}
			herr = os.ErrNotExist
		}
		switch {
		case fi.IsDir():
			if herr != nil {
				if err := os.Mkdir(to, 0o700); err != nil {
					return err
				}
			}
			dirs = append(dirs, dirTime{to, fi})
		case fi.Mode().IsRegular():
			if herr != nil || have.Size() != fi.Size() || !have.ModTime().Equal(fi.ModTime()) {
				if err := copyVerified(ctx, path, to, last); errors.Is(err, os.ErrNotExist) && !fsx.Exists(path) {
					return nil
				} else if err != nil {
					return err
				}
			}
			if err := sameOwner(to, fi); err != nil {
				return err
			}
		case fi.Mode()&fs.ModeSymlink != 0:
			link, err := os.Readlink(path)
			if err != nil {
				return err
			}
			_ = os.Remove(to)
			if err := os.Symlink(link, to); err != nil {
				return err
			}
			if err := sameOwner(to, fi); err != nil {
				return err
			}
		default:
			return nil // a socket or a pipe holds no data
		}
		seen[rel] = true
		return nil
	})
	if err != nil {
		return err
	}
	// Deleted at the source since the last pass.
	if err := filepath.WalkDir(dst, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if rel, _ := filepath.Rel(dst, path); !seen[rel] {
			if err := os.RemoveAll(path); err != nil {
				return err
			}
			if d.IsDir() {
				return fs.SkipDir
			}
		}
		return nil
	}); err != nil {
		return err
	}
	for _, d := range slices.Backward(dirs) { // after their content, which changes them
		if err := sameOwner(d.path, d.info); err != nil {
			return err
		}
		if err := os.Chtimes(d.path, time.Time{}, d.info.ModTime()); err != nil {
			return err
		}
	}
	return nil
}

func sameOwner(to string, fi fs.FileInfo) error {
	if st, ok := fi.Sys().(*syscall.Stat_t); ok {
		if err := os.Lchown(to, int(st.Uid), int(st.Gid)); err != nil {
			return err
		}
	}
	if fi.Mode()&fs.ModeSymlink != 0 {
		return nil
	}
	return os.Chmod(to, fi.Mode().Perm()|fi.Mode()&(fs.ModeSetuid|fs.ModeSetgid|fs.ModeSticky))
}

type ctxFile struct {
	ctx context.Context
	r   io.Reader
}

func (c ctxFile) Read(p []byte) (int, error) {
	if err := c.ctx.Err(); err != nil {
		return 0, err
	}
	return c.r.Read(p)
}

// copyVerified: the copy gets its name only once it was written out, read
// back and found the same. A write can leave the time of the file as it is:
// two within one tick of the clock, or into memory the kernel has not written
// out yet. The copy of a file changed that recently gets a time of its own,
// so that the next pass does not take it for finished.
func copyVerified(ctx context.Context, from, to string, last bool) error {
	in, err := os.Open(from)
	if err != nil {
		return err
	}
	defer in.Close()
	fi, err := in.Stat()
	if err != nil {
		return err
	}
	part := to + ".wspanel-part"
	out, err := os.OpenFile(part, os.O_CREATE|os.O_TRUNC|os.O_RDWR, 0o600)
	if err != nil {
		return err
	}
	defer os.Remove(part)
	defer out.Close()
	want, got := sha256.New(), sha256.New()
	if _, err := io.Copy(out, io.TeeReader(ctxFile{ctx, in}, want)); err != nil {
		return err
	}
	if err := out.Sync(); err != nil {
		return err
	}
	dropCache(out)
	if _, err := out.Seek(0, io.SeekStart); err != nil {
		return err
	}
	if _, err := io.Copy(got, ctxFile{ctx, out}); err != nil {
		return err
	}
	if !bytes.Equal(want.Sum(nil), got.Sum(nil)) {
		return fmt.Errorf("the copy of %s is damaged: the new disk may be failing", from)
	}
	when := fi.ModTime()
	if !last && time.Since(when) < justWritten {
		when = time.Unix(0, 0)
	}
	if err := os.Chtimes(part, time.Time{}, when); err != nil {
		return err
	}
	return os.Rename(part, to)
}

// ConnectStorageOnStart: a moved place is connected, and an original whose
// deletion the agent did not finish is deleted.
func ConnectStorageOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	tab, err := readFstab(env)
	if err != nil {
		return
	}
	unfinished := startAfterMove(ctx, env)
	if unfinished != nil {
		logf("storage: the service stopped for a move: %v", unfinished)
	}
	places := storagePlaces(env)
	if unfinished == nil { // otherwise the original may be needed yet
		for _, p := range autoPlaces(env) {
			if isServicePlace(p.Kind) {
				places = append(places, p.storagePlace)
			}
		}
	}
	for _, p := range places {
		if boundFrom(tab, p.Path) == "" {
			continue
		}
		if err := placeReady(ctx, env, p); err != nil {
			logf("storage: %v", err)
			continue
		}
		if old := p.Path + movedAside; fsx.Exists(old) {
			logf("storage: deleting the moved original %s", old)
			_ = os.RemoveAll(old)
		}
	}
}

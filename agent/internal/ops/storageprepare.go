package ops

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// An empty disk made ready for the server's data: a filesystem on the whole
// of it, a line in /etc/fstab and the mount. Formatting cannot be undone, so
// the disk must be found empty four times over: by the kernel and udev, by
// what is written on it now, by its content, and by nobody holding it. One
// that is to be divided, or erased, goes to storageerase.go.

var (
	// The disks offered and accepted: no memory cards (mmcblk), no loop, dm, md.
	wholeDiskRe  = regexp.MustCompile(`^(sd[a-z]{1,3}|vd[a-z]{1,3}|xvd[a-z]{1,3}|nvme[0-9]{1,3}n[0-9]{1,3})$`)
	devDir       = "/dev"
	currentBlank = func() []blankDisk {
		mounts, _ := os.ReadFile("/proc/1/mounts")
		return blankDisks("/sys/block", "/run/udev/data", string(mounts))
	}
)

// halfDone: what a failed preparation left on a disk, as its content's sum.
// Without the signature it would look like somebody's data; anything else than
// exactly this still does (under moveMu).
var halfDone = map[blankDisk][sha256.Size]byte{}

const formatTimeout = 30 * time.Minute

// udevValue: E:KEY=value of a device's record.
func udevValue(record []byte, key string) string {
	for _, l := range strings.Split(string(record), "\n") {
		if v, ok := strings.CutPrefix(l, "E:"+key+"="); ok {
			return strings.TrimSpace(v)
		}
	}
	return ""
}

// storagePrepare (async). Size and serial are what the administrator saw: a
// name alone may be another disk's after a restart.
func storagePrepare(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name    string `json:"name"`
		Size    int64  `json:"size"`
		Serial  string `json:"serial"`
		Mount   string `json:"mount"`
		FS      string `json:"fs"`       // ext4 (default), xfs, exfat
		OldData bool   `json:"old_data"` // what an unknown content is on it may be lost
		// Divided into parts; without them the filesystem is on the whole disk.
		Parts []diskPart `json:"parts"`
		// Erase: a disk with partitions or data, which was seen as Content.
		Erase   bool   `json:"erase"`
		Content string `json:"content"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !wholeDiskRe.MatchString(p.Name) {
		return nil, protocol.Invalid("name: a whole disk, such as sdb")
	}
	if p.FS == "" {
		p.FS = "ext4"
	}
	if !slices.Contains(newFS, p.FS) {
		return nil, protocol.Invalid("fs: ext4, xfs or exfat")
	}
	divide := p.Erase || len(p.Parts) > 0 || p.FS != "ext4"
	if len(p.Parts) == 0 {
		p.Parts = []diskPart{{Mount: p.Mount}}
	}
	if err := checkParts(p.Parts, p.Size); divide && err != nil {
		return nil, err
	}
	if !divide && (whyNotDisk(p.Mount, "ext4", true) != "" || len(p.Mount) > 64) {
		return nil, protocol.Invalid("mount: a folder of its own outside the system's, such as /data")
	}
	if env.Cfg.DryRun {
		return map[string]any{"name": p.Name, "mount": p.Mount}, nil
	}
	if !moveMu.TryLock() {
		return nil, protocol.Conflict("another move is running")
	}
	defer moveMu.Unlock()
	for _, part := range p.Parts {
		if err := freeTarget(env, "/", part.Mount); err != nil {
			return nil, err
		}
	}
	find := func() (blankDisk, error) {
		if err := notOpen(p.Name); err != nil {
			return blankDisk{}, err
		}
		if !p.Erase {
			return theBlankDisk(p.Name, p.Size, p.Serial)
		}
		tab, err := setUpDisks(env)
		if err != nil {
			return blankDisk{}, err
		}
		return theUsedDisk(tab, p.Name, p.Size, p.Serial, p.Content)
	}
	disk, err := find()
	if err != nil {
		return nil, err
	}
	if err := healthyDisk(ctx, env, p.Name); err != nil {
		return nil, err
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
	if divide {
		return divideDisk(ctx, env, disk, p.Parts, p.FS, p.Erase, p.OldData, func() error { _, err := find(); return err })
	}
	return prepareDisk(ctx, env, disk, p.Mount, p.OldData)
}

func theBlankDisk(name string, size int64, serial string) (blankDisk, error) {
	all := currentBlank()
	i := slices.IndexFunc(all, func(d blankDisk) bool { return d.Name == name })
	if i < 0 {
		return blankDisk{}, protocol.Conflict("disk " + name + " is not empty, or is not there")
	}
	d := all[i]
	if d.Size != size || d.Serial != serial {
		return blankDisk{}, protocol.Conflict("disk " + name + " is not the one that was chosen: load the page again")
	}
	for j, o := range all {
		if j != i && d.Serial != "" && o.Serial == d.Serial {
			return blankDisk{}, protocol.Conflict("disk " + name + " is seen twice (as " + o.Name + " too): it is reached by two ways, which the panel does not set up")
		}
	}
	return d, nil
}

// healthyDisk: as far as SMART says; without smartmontools, or on a virtual
// disk, nothing is known and nothing is held against it.
func healthyDisk(ctx context.Context, env *Env, name string) error {
	out, err := sysDisks(ctx, env, json.RawMessage("{}"))
	if err != nil {
		return nil
	}
	disks, _ := out.(map[string]any)["disks"].([]smartDisk)
	for _, d := range disks {
		// An NVMe disk is reported by its controller: /dev/nvme0 for nvme0n1.
		dev := strings.TrimPrefix(d.Name, "/dev/")
		if dev != name && !(strings.HasPrefix(dev, "nvme") && strings.HasPrefix(name, dev+"n")) {
			continue
		}
		if d.Passed != nil && !*d.Passed || d.Pending != nil && *d.Pending > 0 {
			return protocol.Conflict("disk " + name + " is failing (SMART): replace it")
		}
	}
	return nil
}

// folderForDisk: nothing is in the folder a disk is to be mounted at.
func folderForDisk(tab []byte, mount string) error {
	// A link would lead the disk past what whyNotDisk allows.
	if fi, err := os.Lstat(hostPath(mount)); err == nil && !fi.IsDir() {
		return protocol.Invalid("folder " + mount + " must be a real folder that only root can change")
	}
	if inFstab(tab, mount) || isMountPoint(hostPath(mount)) || !emptyFolder(hostPath(mount)) {
		return protocol.Conflict("folder " + mount + " is not empty")
	}
	return nil
}

// noSignature: no filesystem, partition table or the like is written on it.
func noSignature(ctx context.Context, env *Env, name string) error {
	res, err := env.Exec.Run(ctx, "wipefs", "--no-act", "--parsable", "--", filepath.Join(devDir, name))
	if err != nil {
		return err
	}
	for _, l := range strings.Split(res.Stdout, "\n") {
		if l = strings.TrimSpace(l); l != "" && !strings.HasPrefix(l, "#") {
			return protocol.Conflict("disk " + name + " is not empty, or is not there")
		}
	}
	return nil
}

func prepareDisk(ctx context.Context, env *Env, disk blankDisk, mount string, oldData bool) (_ any, err error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	if err := folderForDisk(tab, mount); err != nil {
		return nil, err
	}
	dev := filepath.Join(devDir, disk.Name)
	if err := noSignature(ctx, env, disk.Name); err != nil {
		return nil, err
	}
	// Open until it is formatted: the kernel does not give the name to another
	// disk meanwhile, so what is checked below is what gets formatted.
	hold, err := os.Open(dev)
	if err != nil {
		return nil, err
	}
	defer hold.Close()
	left, again := halfDone[disk]
	zero, sum, err := unusedDisk(ctx, dev, disk.Size, again)
	if err != nil {
		return nil, err
	}
	if !zero && !oldData && !(again && sum == left) {
		return nil, protocol.Conflict("disk " + disk.Name + " holds data the panel does not know")
	}

	if _, err := theBlankDisk(disk.Name, disk.Size, disk.Serial); err != nil {
		return nil, err // pulled out, or another one, since it was chosen
	}

	made := !fsx.Exists(hostPath(mount))
	uuid := newUUID()
	unit := mountUnitName(mount)
	formatted, back := false, func() {}
	defer func() {
		if err == nil {
			return
		}
		// Back to an empty disk, so that it can be tried again.
		ctx := context.WithoutCancel(ctx)
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", unit)
		back()
		if made {
			_ = os.Remove(hostPath(mount))
		}
		if formatted {
			_, _ = env.Exec.Run(ctx, "wipefs", "--all", "--types", "ext4", "--", dev)
			delete(halfDone, disk)
			if _, sum, err := unusedDisk(ctx, dev, disk.Size, true); err == nil {
				halfDone[disk] = sum
			}
		}
	}()
	// mkfs claims the disk for itself and refuses one that somebody has taken
	// since unusedDisk let it go; so does wipefs above.
	// Not Run: its limit of two minutes is short for a large disk that is trimmed first.
	formatted = true
	if _, err := env.Exec.RunIO(ctx, nil, nil, "mkfs.ext4", "-q", "-m", "1", "-U", uuid, "--", dev); err != nil {
		return nil, err
	}
	_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")

	if err := env.FS.WriteFile(env.Cfg.Fstab+".wspanel-"+time.Now().UTC().Format("20060102T150405Z"), tab, 0o644, fsx.Root); err != nil {
		return nil, err
	}
	if err := os.MkdirAll(hostPath(mount), 0o755); err != nil {
		return nil, err
	}
	_ = os.Chmod(hostPath(mount), 0o755)
	if back, err = changeFstab(ctx, env, func(tab []byte) []byte { return withDisk(tab, uuid, mount, "ext4", "", disk.Bus, "2") }); err != nil {
		return nil, err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "start", unit); err != nil {
		return nil, err
	}
	if !mountedThere(mount) {
		return nil, errors.New("the disk could not be mounted at " + mount)
	}
	delete(halfDone, disk)
	return map[string]any{"name": disk.Name, "mount": mount, "uuid": uuid}, nil
}

var mountedThere = func(mount string) bool { return isMountPoint(hostPath(mount)) }

// withDisk: fstab with the disk. nofail: the server starts without it too,
// and what is kept on it waits (needDisk).
func withDisk(tab []byte, uuid, mount, typ, more, bus, check string) []byte {
	opts := "defaults,nofail"
	if more != "" {
		opts += "," + more
	}
	if bus == "network" {
		opts += ",_netdev"
	}
	out := bytes.TrimRight(tab, "\n")
	if len(out) > 0 {
		out = append(slices.Clone(out), '\n')
	}
	return append(out, []byte("UUID="+uuid+"\t"+mount+"\t"+typ+"\t"+opts+"\t0\t"+check+"\n")...)
}

const (
	piece   = 64 << 10 // read at once
	samples = 4096     // a minute or so on a hard drive
	edge    = 16 << 20 // read whole at both ends, where data usually starts
)

// lookAt: where a disk is read: whole up to 256 MB, otherwise both ends and
// evenly spread samples (900 MB apart on a 4 TB disk).
func lookAt(size int64) []int64 {
	var at []int64
	last := max(0, size-piece) &^ 511
	if size <= samples*piece {
		for o := int64(0); o < last; o += piece {
			at = append(at, o)
		}
		return append(at, last)
	}
	for o := int64(0); o < edge; o += piece {
		at = append(at, o, last-o)
	}
	for i := range int64(samples) {
		at = append(at, last/(samples-1)*i&^511)
	}
	return at
}

// unusedDisk: nobody has it open for himself (a mount, RAID, LVM, a virtual
// machine), and what is read of it is zeros. A disk encrypted without a
// header, or a database's raw one, has no signature to be known by. Reading
// all of a large disk would take hours, so a little data in between can be
// missed: the page says so, and asks for the disk's name.
// whole: read on after the first data, for the sum of what is there.
func unusedDisk(ctx context.Context, dev string, size int64, whole bool) (zero bool, sum [sha256.Size]byte, err error) {
	f, err := os.OpenFile(dev, os.O_RDONLY|syscall.O_EXCL, 0)
	if errors.Is(err, syscall.EBUSY) {
		return false, sum, protocol.Conflict("disk " + filepath.Base(dev) + " is in use")
	}
	if err != nil {
		return false, sum, err
	}
	defer f.Close()
	zero = true
	h := sha256.New()
	buf, nothing := make([]byte, piece), make([]byte, piece)
	for _, at := range lookAt(size) {
		if err := ctx.Err(); err != nil {
			return false, sum, err
		}
		n, err := f.ReadAt(buf, at)
		if err != nil && !errors.Is(err, io.EOF) {
			return false, sum, protocol.Conflict("disk " + filepath.Base(dev) + " cannot be read: it may be failing")
		}
		if !bytes.Equal(buf[:n], nothing[:n]) {
			if zero = false; !whole {
				return false, sum, nil
			}
		}
		_, _ = h.Write(buf[:n])
	}
	return zero, [sha256.Size]byte(h.Sum(nil)), nil
}

func newUUID() string {
	b := make([]byte, 16)
	_, _ = rand.Read(b)
	b[6], b[8] = b[6]&0x0f|0x40, b[8]&0x3f|0x80
	return fmt.Sprintf("%x-%x-%x-%x-%x", b[:4], b[4:6], b[6:8], b[8:10], b[10:])
}

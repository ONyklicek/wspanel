package ops

import (
	"bytes"
	"context"
	"crypto/rand"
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
// what is written on it now, by its content, and by nobody holding it.

var (
	wholeDiskRe  = regexp.MustCompile(`^(sd[a-z]{1,3}|vd[a-z]{1,3}|xvd[a-z]{1,3}|nvme[0-9]{1,3}n[0-9]{1,3})$`)
	devDir       = "/dev"
	currentBlank = func() []blankDisk {
		mounts, _ := os.ReadFile("/proc/1/mounts")
		return blankDisks("/sys/block", "/run/udev/data", string(mounts))
	}
)

// halfDone: disks a failed preparation formatted. Without its signature what
// is left of that filesystem would look like somebody's data (under moveMu).
var halfDone = map[blankDisk]bool{}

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
		OldData bool   `json:"old_data"` // what an unknown content is on it may be lost
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !wholeDiskRe.MatchString(p.Name) {
		return nil, protocol.Invalid("name: a whole disk, such as sdb")
	}
	if whyNotDisk(p.Mount, "ext4", true) != "" || len(p.Mount) > 64 {
		return nil, protocol.Invalid("mount: a folder of its own outside the system's, such as /data")
	}
	if env.Cfg.DryRun {
		return map[string]any{"name": p.Name, "mount": p.Mount}, nil
	}
	if !moveMu.TryLock() {
		return nil, protocol.Conflict("another move is running")
	}
	defer moveMu.Unlock()
	if err := freeTarget(env, "/", p.Mount); err != nil {
		return nil, err
	}
	disk, err := theBlankDisk(p.Name, p.Size, p.Serial)
	if err != nil {
		return nil, err
	}
	if err := healthyDisk(ctx, env, p.Name); err != nil {
		return nil, err
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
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

func prepareDisk(ctx context.Context, env *Env, disk blankDisk, mount string, oldData bool) (_ any, err error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	if inFstab(tab, mount) || isMountPoint(hostPath(mount)) || !emptyFolder(hostPath(mount)) {
		return nil, protocol.Conflict("folder " + mount + " is not empty")
	}
	dev := filepath.Join(devDir, disk.Name)
	res, err := env.Exec.Run(ctx, "wipefs", "--no-act", "--parsable", "--", dev)
	if err != nil {
		return nil, err
	}
	for _, l := range strings.Split(res.Stdout, "\n") {
		if l = strings.TrimSpace(l); l != "" && !strings.HasPrefix(l, "#") {
			return nil, protocol.Conflict("disk " + disk.Name + " is not empty, or is not there")
		}
	}
	zero, err := unusedDisk(dev, disk.Size)
	if err != nil {
		return nil, err
	}
	if !zero && !oldData && !halfDone[disk] {
		return nil, protocol.Conflict("disk " + disk.Name + " holds data the panel does not know")
	}

	made := !fsx.Exists(hostPath(mount))
	uuid := newUUID()
	unit := mountUnitName(mount)
	formatted := false
	defer func() {
		if err == nil {
			return
		}
		// Back to an empty disk, so that it can be tried again.
		ctx := context.WithoutCancel(ctx)
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", unit)
		_ = writeFstab(ctx, env, tab)
		if made {
			_ = os.Remove(hostPath(mount))
		}
		if formatted {
			_, _ = env.Exec.Run(ctx, "wipefs", "--all", "--types", "ext4", "--", dev)
			halfDone[disk] = true
		}
	}()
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
	if err := writeFstab(ctx, env, withDisk(tab, uuid, mount, disk.Bus)); err != nil {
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
func withDisk(tab []byte, uuid, mount, bus string) []byte {
	opts := "defaults,nofail"
	if bus == "network" {
		opts += ",_netdev"
	}
	out := bytes.TrimRight(tab, "\n")
	if len(out) > 0 {
		out = append(slices.Clone(out), '\n')
	}
	return append(out, []byte("UUID="+uuid+"\t"+mount+"\text4\t"+opts+"\t0\t2\n")...)
}

// unusedDisk: nobody has it open for himself (a mount, RAID, LVM, a virtual
// machine), and samples from all over it are zeros. A disk encrypted without
// a header, or a database's raw one, has no signature to be known by.
func unusedDisk(dev string, size int64) (zero bool, err error) {
	f, err := os.OpenFile(dev, os.O_RDONLY|syscall.O_EXCL, 0)
	if errors.Is(err, syscall.EBUSY) {
		return false, protocol.Conflict("disk " + filepath.Base(dev) + " is in use")
	}
	if err != nil {
		return false, err
	}
	defer f.Close()
	const piece, samples = 256 << 10, 128
	buf, nothing := make([]byte, piece), make([]byte, piece)
	for i := range int64(samples) {
		n, err := f.ReadAt(buf, (size-piece)*i/(samples-1)&^511)
		if err != nil && !errors.Is(err, io.EOF) {
			return false, protocol.Conflict("disk " + filepath.Base(dev) + " cannot be read: it may be failing")
		}
		if !bytes.Equal(buf[:n], nothing[:n]) {
			return false, nil
		}
	}
	return true, nil
}

func newUUID() string {
	b := make([]byte, 16)
	_, _ = rand.Read(b)
	b[6], b[8] = b[6]&0x0f|0x40, b[8]&0x3f|0x80
	return fmt.Sprintf("%x-%x-%x-%x-%x", b[:4], b[4:6], b[6:8], b[8:10], b[10:])
}

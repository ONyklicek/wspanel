package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A disk that already holds data (a backup, one from another server) joined
// as it is: a line in /etc/fstab and the mount. Nothing on it is formatted or
// changed; only its journal is replayed when it was not unmounted cleanly.

type foundDisk struct {
	Name   string `json:"name"` // sdb1, or sdb with no partitions
	Type   string `json:"type,omitempty"`
	Label  string `json:"label,omitempty"`
	UUID   string `json:"uuid,omitempty"`
	Size   int64  `json:"size"`
	Model  string `json:"model,omitempty"`
	Serial string `json:"serial,omitempty"`
	Bus    string `json:"bus,omitempty"` // usb, network
	// Why it cannot be joined: raid, lvm, encrypted, type, twice (a clone).
	Why string `json:"why,omitempty"`
}

var (
	fsUUIDRe = regexp.MustCompile(`^[0-9A-Za-z-]{4,64}$`)
	// What the filesystem is mounted as.
	joinedAs = map[string]string{"ext4": "ext4", "ext3": "ext3", "ext2": "ext2", "xfs": "xfs", "btrfs": "btrfs", "ntfs": "ntfs3", "exfat": "exfat", "vfat": "vfat"}
	efiPart  = "c12a7328-f81f-11d2-ba4b-00a0c93ec93b"

	currentFound = func(tab []byte) []foundDisk {
		mounts, _ := os.ReadFile("/proc/1/mounts")
		return foundDisks("/sys/block", "/run/udev/data", string(mounts), tab)
	}
)

// foundDisks: disks and partitions with data on them that nothing uses and
// /etc/fstab does not name.
func foundDisks(sys, udev, mounts string, tab []byte) []foundDisk {
	out := []foundDisk{}
	uuids := map[string]int{}
	disks, _ := os.ReadDir(sys)
	for _, e := range disks {
		n := e.Name()
		if !wholeDiskRe.MatchString(n) || sysText(sys, n, "removable") == "1" {
			continue
		}
		units := []string{filepath.Join(sys, n)}
		parts, _ := filepath.Glob(filepath.Join(sys, n, "*", "partition"))
		for _, p := range parts {
			units = append(units, filepath.Dir(p))
		}
		for _, dir := range units {
			known, err := os.ReadFile(filepath.Join(udev, "b"+sysText(dir, "dev")))
			if err != nil {
				continue
			}
			name, usage := filepath.Base(dir), udevValue(known, "ID_FS_USAGE")
			uuid := udevValue(known, "ID_FS_UUID")
			if uuid != "" {
				uuids[uuid]++
			}
			sectors, _ := strconv.ParseInt(sysText(dir, "size"), 10, 64)
			holders, _ := os.ReadDir(filepath.Join(dir, "holders"))
			if !slices.Contains([]string{"filesystem", "raid", "crypto"}, usage) || sectors*512 < gib || len(holders) > 0 ||
				sysText(dir, "ro") == "1" || strings.Contains(mounts, "/dev/"+name+" ") || udevValue(known, "ID_PART_ENTRY_TYPE") == efiPart {
				continue
			}
			d := foundDisk{Name: name, Type: udevValue(known, "ID_FS_TYPE"), Label: udevValue(known, "ID_FS_LABEL"), UUID: uuid,
				Size: sectors * 512, Model: sysText(sys, n, "device", "model"), Serial: udevValue(known, "ID_SERIAL"), Bus: diskBus(sys, n)}
			if namedInFstab(tab, d, udevValue(known, "ID_PART_ENTRY_UUID"), udevValue(known, "ID_PART_ENTRY_NAME")) {
				continue // set up already, only not connected now
			}
			switch {
			case usage == "crypto":
				d.Why = "encrypted"
			case d.Type == "LVM2_member":
				d.Why = "lvm"
			case usage == "raid":
				d.Why = "raid"
			case joinedAs[d.Type] == "" || !fsUUIDRe.MatchString(uuid):
				d.Why = "type"
			}
			out = append(out, d)
		}
	}
	for i, d := range out {
		// By its UUID the other one could be mounted instead.
		if d.Why == "" && uuids[d.UUID] > 1 {
			out[i].Why = "twice"
		}
	}
	return out
}

func sysText(parts ...string) string {
	b, _ := os.ReadFile(filepath.Join(parts...))
	return strings.TrimSpace(string(b))
}

func diskBus(sys, name string) string {
	at, _ := filepath.EvalSymlinks(filepath.Join(sys, name))
	switch {
	case strings.Contains(at, "/usb"):
		return "usb"
	case strings.Contains(at, "/session"): // iSCSI
		return "network"
	}
	return ""
}

func namedInFstab(tab []byte, d foundDisk, partUUID, partLabel string) bool {
	for _, l := range strings.Split(string(tab), "\n") {
		f := strings.Fields(l)
		if len(f) < 3 || strings.HasPrefix(f[0], "#") {
			continue
		}
		what := strings.ReplaceAll(f[0], `"`, "")
		if real, err := filepath.EvalSymlinks(what); err == nil {
			what = real
		}
		key, value, _ := strings.Cut(what, "=")
		if what == "/dev/"+d.Name || value != "" && (key == "UUID" && strings.EqualFold(value, d.UUID) || key == "LABEL" && value == d.Label ||
			key == "PARTUUID" && strings.EqualFold(value, partUUID) || key == "PARTLABEL" && value == partLabel) {
			return true
		}
	}
	return false
}

// storageAttach (async). The UUID and the size are what the administrator saw.
func storageAttach(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name  string `json:"name"`
		UUID  string `json:"uuid"`
		Size  int64  `json:"size"`
		Mount string `json:"mount"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !fsUUIDRe.MatchString(p.UUID) || filepath.Base(p.Name) != p.Name {
		return nil, protocol.Invalid("name: a disk with a filesystem, such as sdb1")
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
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
	return attachDisk(ctx, env, p.Name, p.UUID, p.Size, p.Mount)
}

func attachDisk(ctx context.Context, env *Env, name, uuid string, size int64, mount string) (_ any, err error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	all := currentFound(tab)
	i := slices.IndexFunc(all, func(d foundDisk) bool { return d.Name == name })
	if i < 0 {
		return nil, protocol.Conflict("disk " + name + " is used or set up already, or is not there")
	}
	disk := all[i]
	if disk.UUID != uuid || disk.Size != size {
		return nil, protocol.Conflict("disk " + name + " is not the one that was chosen: load the page again")
	}
	if disk.Why != "" {
		return nil, protocol.Conflict("disk " + name + " cannot be connected as it is (" + disk.Why + ")")
	}
	if fi, err := os.Lstat(hostPath(mount)); err == nil && !fi.IsDir() {
		return nil, protocol.Invalid("folder " + mount + " must be a real folder that only root can change")
	}
	if inFstab(tab, mount) || isMountPoint(hostPath(mount)) || !emptyFolder(hostPath(mount)) {
		return nil, protocol.Conflict("folder " + mount + " is not empty")
	}
	// Mounted elsewhere, in RAID, given to a virtual machine: not ours.
	f, err := os.OpenFile(filepath.Join(devDir, name), os.O_RDONLY|syscall.O_EXCL, 0)
	if errors.Is(err, syscall.EBUSY) {
		return nil, protocol.Conflict("disk " + name + " is in use")
	}
	if err != nil {
		return nil, err
	}
	_ = f.Close()

	made, unit, back := !fsx.Exists(hostPath(mount)), mountUnitName(mount), func() {}
	defer func() {
		if err == nil {
			return
		}
		_, _ = env.Exec.Run(context.WithoutCancel(ctx), "systemctl", "stop", unit)
		back()
		if made {
			_ = os.Remove(hostPath(mount)) // only when empty
		}
	}()
	if err := env.FS.WriteFile(env.Cfg.Fstab+".wspanel-"+time.Now().UTC().Format("20060102T150405Z"), tab, 0o644, fsx.Root); err != nil {
		return nil, err
	}
	if err := os.MkdirAll(hostPath(mount), 0o755); err != nil {
		return nil, err
	}
	if back, err = changeFstab(ctx, env, func(tab []byte) []byte { return withFilesystem(tab, uuid, mount, disk.Type, disk.Bus) }); err != nil {
		return nil, err
	}
	// Not Run: its limit of two minutes is short for the check of a large disk.
	if _, err := env.Exec.RunIO(ctx, nil, nil, "systemctl", "start", unit); err != nil {
		return nil, protocol.Conflict("disk " + name + " could not be connected: its filesystem may be damaged, or was not unmounted cleanly")
	}
	if !mountedThere(mount) {
		return nil, errors.New("the disk could not be mounted at " + mount)
	}
	return map[string]any{"name": name, "mount": mount, "uuid": uuid}, nil
}

// withFilesystem: fstab with a disk that came with its data. Programs on it do
// not run with the rights of their owner here, and a filesystem that knows no
// owners belongs to root.
func withFilesystem(tab []byte, uuid, mount, typ, bus string) []byte {
	opts, check := "nosuid,nodev", "0"
	switch typ {
	case "ext4", "ext3", "ext2":
		check = "2"
	case "ntfs", "exfat", "vfat":
		opts += ",umask=0027"
	}
	return withDisk(tab, uuid, mount, joinedAs[typ], opts, bus, check)
}

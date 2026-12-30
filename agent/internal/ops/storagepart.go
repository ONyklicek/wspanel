package ops

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// One partition by itself, while the others on its disk are in use: formatted
// anew, or deleted so that the one before it can grow into its place.

// newFS: what the panel can format to.
var newFS = []string{"ext4", "xfs", "exfat"}

const (
	windowsPart = "EBD0A0A2-B9E5-4433-87C0-68B6B72699C7" // Windows shows no other
	linuxPart   = "0FC63DAF-8483-4772-8E79-3D69D8477DE4"
)

type freePart struct {
	Name    string `json:"name"`
	Disk    string `json:"disk"`
	Size    int64  `json:"size"`
	Type    string `json:"type,omitempty"`
	Label   string `json:"label,omitempty"`
	Model   string `json:"model,omitempty"`
	Serial  string `json:"serial,omitempty"`
	Bus     string `json:"bus,omitempty"`
	Content string `json:"content"`
	// Before: the partition that can grow once this one is deleted; "" = it
	// would help nobody, so it is not offered.
	Before string `json:"before,omitempty"`
	gpt    bool
}

var currentFree = func(tab []byte) []freePart {
	swaps, _ := os.ReadFile("/proc/swaps")
	return freeParts("/sys/block", "/run/udev/data", hostMountInfo(), string(swaps), tab, openDevices())
}

// freeParts: the partitions nothing uses, whatever is in them.
func freeParts(sys, udev, info, swaps string, tab []byte, open map[string]string) []freePart {
	out := []freePart{}
	if info == "" {
		return out
	}
	table, serials := mountTable(info), map[string]int{}
	disks, _ := os.ReadDir(sys)
	for _, e := range disks {
		n := e.Name()
		if !wholeDiskRe.MatchString(n) {
			continue
		}
		whole, err := os.ReadFile(filepath.Join(udev, "b"+sysText(sys, n, "dev")))
		if err != nil {
			continue
		}
		serial := udevValue(whole, "ID_SERIAL")
		serials[serial]++
		// A filesystem, LVM or the like on the whole disk: its table is not one to go by.
		if sysText(sys, n, "removable") == "1" || sysText(sys, n, "ro") == "1" || udevValue(whole, "ID_FS_USAGE") != "" || unitBusy(filepath.Join(sys, n), n, sysText(sys, n, "dev"), table, swaps) || open[sysText(sys, n, "dev")] != "" {
			continue
		}
		type at struct {
			name, typ  string
			start, end int64
		}
		all := []at{}
		mine := []freePart{}
		found, _ := filepath.Glob(filepath.Join(sys, n, "*", "partition"))
		for _, f := range found {
			dir := filepath.Dir(f)
			name, dev := filepath.Base(dir), sysText(dir, "dev")
			start, _ := strconv.ParseInt(sysText(dir, "start"), 10, 64)
			sectors, _ := strconv.ParseInt(sysText(dir, "size"), 10, 64)
			known, err := os.ReadFile(filepath.Join(udev, "b"+dev))
			c := diskContent{Name: name, Type: udevValue(known, "ID_FS_TYPE"), Label: udevValue(known, "ID_FS_LABEL"), Size: sectors * 512, uuid: udevValue(known, "ID_FS_UUID")}
			all = append(all, at{name, c.Type, start, start + sectors})
			if err != nil || sectors*512 < gib || unitBusy(dir, name, dev, table, swaps) || open[dev] != "" || inPool(known) ||
				slices.Contains([]string{efiPart, "0xef"}, strings.ToLower(udevValue(known, "ID_PART_ENTRY_TYPE"))) ||
				namedInFstab(tab, foundDisk{Name: name, UUID: c.uuid, Label: c.Label, label: plainUdev(udevValue(known, "ID_FS_LABEL_ENC"))}, udevValue(known, "ID_PART_ENTRY_UUID"), udevValue(known, "ID_PART_ENTRY_NAME")) {
				continue
			}
			mine = append(mine, freePart{Name: name, Disk: n, Size: c.Size, Type: c.Type, Label: c.Label, Model: sysText(sys, n, "device", "model"), Serial: serial, Bus: diskBus(sys, n),
				Content: fmt.Sprintf("%x", sha256.Sum256([]byte(c.sum(known))))[:24], gpt: udevValue(whole, "ID_PART_TABLE_TYPE") == "gpt"})
		}
		slices.SortFunc(all, func(a, b at) int { return int(min(1, max(-1, a.start-b.start))) })
		for _, p := range mine {
			// An MBR numbers its logical partitions anew when one is gone.
			if i := slices.IndexFunc(all, func(a at) bool { return a.name == p.Name }); i > 0 && p.gpt && slices.Contains([]string{"ext4", "ext3", "xfs"}, all[i-1].typ) {
				p.Before = all[i-1].name
			}
			out = append(out, p)
		}
	}
	return slices.DeleteFunc(out, func(p freePart) bool { return p.Serial != "" && serials[p.Serial] > 1 })
}

// ---------------------------------------------------------------- filesystems

var kernelRoot = "/proc/1/root/lib/modules" // the agent's own view hides it

// ensureFS: the kernel can mount it and the tool that makes it is here.
func ensureFS(ctx context.Context, env *Env, typ string) error {
	if typ == "ext4" {
		return nil
	}
	known, _ := os.ReadFile("/proc/filesystems")
	mods := filepath.Join(kernelRoot, sysText("/proc/sys/kernel/osrelease"))
	dep, err := os.ReadFile(filepath.Join(mods, "modules.dep"))
	builtin, _ := os.ReadFile(filepath.Join(mods, "modules.builtin"))
	if err == nil && !strings.Contains(string(known), "\t"+typ+"\n") && !strings.Contains(string(dep)+string(builtin), "/"+typ+".ko") {
		return protocol.Conflict("the kernel of this server does not know " + typ)
	}
	if fsx.Exists("/usr/sbin/mkfs." + typ) {
		return nil
	}
	pkg := map[string]string{"xfs": "xfsprogs", "exfat": "exfatprogs"}[typ]
	if _, err := env.Exec.RunIO(ctx, nil, nil, "apt-get", "install", "-y", "-q", "--no-install-recommends", pkg); err != nil {
		return fmt.Errorf("installing %s failed: %w", pkg, err)
	}
	return nil
}

// makeFS formats dev and returns the UUID it is mounted by. None of the tools
// is told to force it: they refuse a disk that somebody has taken since.
func makeFS(ctx context.Context, env *Env, dev, typ string) (uuid string, err error) {
	uuid = newUUID()
	// Not Run: its limit of two minutes is short for a large disk that is trimmed first.
	switch typ {
	case "xfs":
		_, err = env.Exec.RunIO(ctx, nil, nil, "mkfs.xfs", "-q", "-m", "uuid="+uuid, dev)
	case "exfat":
		if _, err = env.Exec.RunIO(ctx, nil, nil, "mkfs.exfat", dev); err != nil {
			return "", err
		}
		res, err := env.Exec.Run(ctx, "blkid", "-p", "-s", "UUID", "-o", "value", dev)
		if uuid = strings.TrimSpace(res.Stdout); err == nil && !fsUUIDRe.MatchString(uuid) {
			err = errors.New("the new filesystem has no UUID")
		}
		return uuid, err
	default:
		_, err = env.Exec.RunIO(ctx, nil, nil, "mkfs.ext4", "-q", "-m", "1", "-U", uuid, "--", dev)
	}
	return uuid, err
}

func newDiskLine(tab []byte, uuid, mount, typ, bus string) []byte {
	switch typ {
	case "exfat":
		return withFilesystem(tab, uuid, mount, typ, bus)
	case "xfs":
		return withDisk(tab, uuid, mount, typ, "", bus, "0")
	}
	return withDisk(tab, uuid, mount, typ, "", bus, "2")
}

// mountNew mounts what was just formatted, for good. After a failure nothing
// of it stays in /etc/fstab.
func mountNew(ctx context.Context, env *Env, tab []byte, parts []diskPart, nodes, uuids []string, typ, bus string) (err error) {
	// The mounts wait for udev to know the new filesystems. It may have looked
	// at the parts before they had any: it is asked to look again.
	_, _ = env.Exec.Run(ctx, "udevadm", append([]string{"trigger", "--action=change", "--"}, nodes...)...)
	_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")

	made, back, started := []string{}, func() {}, 0
	defer func() {
		if err == nil {
			return
		}
		ctx := context.WithoutCancel(ctx)
		for _, p := range parts[:started] {
			_, _ = env.Exec.Run(ctx, "systemctl", "stop", mountUnitName(p.Mount))
		}
		back()
		for _, m := range made {
			_ = os.Remove(hostPath(m))
		}
	}()
	if err := env.FS.WriteFile(env.Cfg.Fstab+".wspanel-"+time.Now().UTC().Format("20060102T150405Z"), tab, 0o644, fsx.Root); err != nil {
		return err
	}
	for _, p := range parts {
		if !fsx.Exists(hostPath(p.Mount)) {
			made = append(made, p.Mount)
		}
		if err := os.MkdirAll(hostPath(p.Mount), 0o755); err != nil {
			return err
		}
		_ = os.Chmod(hostPath(p.Mount), 0o755)
	}
	if back, err = changeFstab(ctx, env, func(tab []byte) []byte {
		for i, p := range parts {
			tab = newDiskLine(tab, uuids[i], p.Mount, typ, bus)
		}
		return tab
	}); err != nil {
		return err
	}
	for i, p := range parts {
		started = i + 1
		if _, err := env.Exec.Run(ctx, "systemctl", "start", mountUnitName(p.Mount)); err != nil {
			return err
		}
		if !mountedThere(p.Mount) {
			return errors.New("the disk could not be mounted at " + p.Mount)
		}
	}
	return nil
}

// ---------------------------------------------------------------- one partition

// partParams: what the administrator saw.
type partParams struct {
	Name    string `json:"name"`
	Size    int64  `json:"size"`
	Serial  string `json:"serial"`
	Content string `json:"content"`
}

func (p partParams) find(env *Env) (freePart, error) {
	tab, err := setUpDisks(env)
	if err != nil {
		return freePart{}, err
	}
	all := currentFree(tab)
	i := slices.IndexFunc(all, func(d freePart) bool { return d.Name == p.Name })
	if i < 0 {
		return freePart{}, protocol.Conflict("disk " + p.Name + " is in use")
	}
	if all[i].Size != p.Size || all[i].Serial != p.Serial || all[i].Content != p.Content {
		return freePart{}, protocol.Conflict("disk " + p.Name + " is not the one that was chosen: load the page again")
	}
	return all[i], nil
}

// heldByNobody: not mounted, in RAID or LVM, whoever has done so. A virtual
// machine claims nothing: that is openDevices.
func heldByNobody(name string) error {
	f, err := os.OpenFile(filepath.Join(devDir, name), os.O_RDONLY|syscall.O_EXCL, 0)
	if errors.Is(err, syscall.EBUSY) {
		return protocol.Conflict("disk " + name + " is in use")
	}
	if err != nil {
		return err
	}
	return f.Close()
}

func storageFormatPart(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		partParams
		FS    string `json:"fs"`
		Mount string `json:"mount"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if whyNotDisk(p.Mount, "ext4", true) != "" || len(p.Mount) > 64 {
		return nil, protocol.Invalid("mount: a folder of its own outside the system's, such as /data")
	}
	if !slices.Contains(newFS, p.FS) {
		return nil, protocol.Invalid("fs: ext4, xfs or exfat")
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
	part, err := p.find(env)
	if err != nil {
		return nil, err
	}
	if err := healthyDisk(ctx, env, part.Disk); err != nil {
		return nil, err
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
	return formatPart(ctx, env, part, p.FS, p.Mount, func() error { _, err := p.find(env); return err })
}

func formatPart(ctx context.Context, env *Env, part freePart, typ, mount string, again func() error) (any, error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	if err := folderForDisk(tab, mount); err != nil {
		return nil, err
	}
	if err := ensureFS(ctx, env, typ); err != nil {
		return nil, err
	}
	dev, disk := filepath.Join(devDir, part.Name), filepath.Join(devDir, part.Disk)
	hold, err := os.Open(dev) // see prepareDisk
	if err != nil {
		return nil, err
	}
	defer hold.Close()
	// One deleted from the table stays in the kernel while it could not let it go.
	t, err := readTable(ctx, env, part.Disk)
	if err != nil {
		return nil, err
	}
	if !kernelSees(part.Disk, t, part.Name) {
		return nil, protocol.Conflict("the system still sees the old partitions of " + part.Disk + ": restart the server and format the disk again")
	}
	if err := errors.Join(heldByNobody(part.Name), again()); err != nil {
		return nil, err
	}
	if _, err := env.Exec.Run(ctx, "wipefs", "--all", "--", dev); err != nil {
		return nil, err
	}
	uuid, err := makeFS(ctx, env, dev, typ)
	if err != nil {
		return nil, err
	}
	if part.gpt {
		// Only what Windows goes by; Linux mounts it either way.
		kind := linuxPart
		if typ == "exfat" {
			kind = windowsPart
		}
		_, _ = env.Exec.Run(ctx, "sfdisk", append(slices.Clone(inUseTable), "--part-type", "--", disk, strconv.Itoa(partNumber(part.Name, part.Disk)), kind)...)
	}
	if err := mountNew(ctx, env, tab, []diskPart{{Mount: mount}}, []string{dev}, []string{uuid}, typ, part.Bus); err != nil {
		return nil, err
	}
	return map[string]any{"name": part.Name, "mount": mount, "uuid": uuid}, nil
}

func storageDropPart(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p partParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if env.Cfg.DryRun {
		return map[string]any{"name": p.Name}, nil
	}
	if !moveMu.TryLock() {
		return nil, protocol.Conflict("another move is running")
	}
	defer moveMu.Unlock()
	part, err := p.find(env)
	if err != nil {
		return nil, err
	}
	if part.Before == "" {
		return nil, protocol.Conflict("partition " + p.Name + " cannot be deleted: nothing before it could grow")
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
	return dropPart(ctx, env, part)
}

func dropPart(ctx context.Context, env *Env, part freePart) (any, error) {
	disk, number := filepath.Join(devDir, part.Disk), partNumber(part.Name, part.Disk)
	was, err := readTable(ctx, env, part.Disk)
	if err != nil {
		return nil, err
	}
	dump, dir, err := keepTable(ctx, env, part.Disk)
	if err != nil {
		return nil, err
	}
	if err := heldByNobody(part.Name); err != nil {
		return nil, err
	}
	if _, err := env.Exec.Run(ctx, "wipefs", "--all", "--", filepath.Join(devDir, part.Name)); err != nil {
		return nil, err
	}
	_, err = env.Exec.Run(ctx, "sfdisk", append(slices.Clone(inUseTable), "--delete", "--", disk, strconv.Itoa(number))...)
	if err == nil {
		var now partTable
		if now, err = readTable(ctx, env, part.Disk); err == nil && !onlyWithout(was, now, part.Disk, number) {
			err = errors.New("the partition table did not change as it should have")
		}
	}
	if err != nil {
		if _, back := env.Exec.RunIO(ctx, strings.NewReader(dump), nil, "sfdisk", append(slices.Clone(inUseTable), "--", disk)...); back != nil {
			return nil, fmt.Errorf("%w; the partition table could not be put back (%v), it is kept in %s", err, back, dir)
		}
		return nil, fmt.Errorf("%w; the partition table is as it was", err)
	}
	// udev looks at what was just written, and the kernel keeps what is open.
	for try := range 5 {
		_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")
		if _, err = env.Exec.Run(ctx, "partx", "--delete", "--nr", strconv.Itoa(number), "--", disk); err == nil {
			break
		}
		if try < 4 {
			time.Sleep(500 * time.Millisecond)
		}
	}
	if err != nil {
		return nil, protocol.Conflict("partition " + part.Name + " is deleted, but the system sees it only after a restart")
	}
	_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")
	return map[string]any{"name": part.Name, "before": part.Before}, nil
}

// onlyWithout: the same table without the one partition.
func onlyWithout(was, now partTable, disk string, number int) bool {
	left := slices.DeleteFunc(slices.Clone(was.Parts), func(p tablePart) bool { return partNumber(p.Node, disk) == number })
	return was.Label == now.Label && len(left) == len(was.Parts)-1 && slices.Equal(left, now.Parts)
}

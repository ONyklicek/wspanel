package ops

import (
	"context"
	"crypto/sha256"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A whole disk partitioned anew: an empty one that is to be divided, or one
// with partitions and data on it that nothing uses and the administrator
// gives up. What is mounted, held or named in /etc/fstab is not offered; it is
// disconnected first (storagedetach.go).

type usedDisk struct {
	blankDisk
	Parts []diskContent `json:"parts"` // what is on it, for the administrator to see
	// Content: a sum of the above: what was seen is what is erased.
	Content string `json:"content"`
	// Why it cannot be erased: fstab, raid, twice.
	Why string `json:"why,omitempty"`
}

type diskContent struct {
	Name  string `json:"name"`
	Type  string `json:"type,omitempty"`
	Label string `json:"label,omitempty"`
	Size  int64  `json:"size"`
	uuid  string
}

type diskPart struct {
	Mount string `json:"mount"`
	Size  int64  `json:"size"` // bytes; 0 = the rest, only the last one
}

const mostParts = 8

var currentUsed = func(tab []byte) []usedDisk {
	swaps, _ := os.ReadFile("/proc/swaps")
	return usedDisks("/sys/block", "/run/udev/data", hostMountInfo(), string(swaps), tab)
}

// usedDisks: whole disks with something on them that nothing uses now.
func usedDisks(sys, udev, info, swaps string, tab []byte) []usedDisk {
	out := []usedDisk{}
	if info == "" {
		return out // not known what is mounted
	}
	table := mountTable(info)
	serials := map[string]int{}
	entries, _ := os.ReadDir(sys)
	for _, e := range entries {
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
		sectors, _ := strconv.ParseInt(sysText(sys, n, "size"), 10, 64)
		if sectors*512 < gib || sysText(sys, n, "removable") == "1" || sysText(sys, n, "ro") == "1" {
			continue
		}
		d := usedDisk{blankDisk: blankDisk{Name: n, Size: sectors * 512, Model: sysText(sys, n, "device", "model"), Serial: serial, Bus: diskBus(sys, n)}, Parts: []diskContent{}}
		units := []string{filepath.Join(sys, n)}
		parts, _ := filepath.Glob(filepath.Join(sys, n, "*", "partition"))
		for _, p := range parts {
			units = append(units, filepath.Dir(p))
		}
		busy, sum := false, sha256.New()
		for _, dir := range units {
			name, dev := filepath.Base(dir), sysText(dir, "dev")
			known, err := os.ReadFile(filepath.Join(udev, "b"+dev))
			holders, herr := os.ReadDir(filepath.Join(dir, "holders"))
			if err != nil || herr != nil || len(holders) > 0 || strings.Contains(swaps, "/dev/"+name+" ") || strings.Contains(swaps, "/dev/"+name+"\t") ||
				slices.ContainsFunc(table, func(m mountedAt) bool { return m.dev == dev || m.source == "/dev/"+name }) {
				busy = true
				break
			}
			size, _ := strconv.ParseInt(sysText(dir, "size"), 10, 64)
			c := diskContent{Name: name, Type: udevValue(known, "ID_FS_TYPE"), Label: udevValue(known, "ID_FS_LABEL"), Size: size * 512, uuid: udevValue(known, "ID_FS_UUID")}
			fmt.Fprintf(sum, "%s\n%d\n%s\n%s\n%s\n%s\n", c.Name, c.Size, c.Type, c.Label, c.uuid, udevValue(known, "ID_PART_ENTRY_UUID"))
			if dir != units[0] || c.Type != "" {
				d.Parts = append(d.Parts, c)
			}
			switch {
			// A member of a pool may be needed by one that runs without showing it here.
			case udevValue(known, "ID_FS_USAGE") == "raid" || slices.Contains([]string{"zfs_member", "bcache", "ceph_bluestore"}, c.Type):
				d.Why = "raid"
			case d.Why == "" && namedInFstab(tab, foundDisk{Name: name, UUID: c.uuid, Label: c.Label}, udevValue(known, "ID_PART_ENTRY_UUID"), udevValue(known, "ID_PART_ENTRY_NAME")):
				d.Why = "fstab"
			}
		}
		if busy || len(d.Parts) == 0 && udevValue(whole, "ID_PART_TABLE_TYPE") == "" {
			continue // in use, or empty (blankDisks)
		}
		d.Content = fmt.Sprintf("%x", sum.Sum(nil)[:12])
		out = append(out, d)
	}
	for i, d := range out {
		if d.Serial != "" && serials[d.Serial] > 1 {
			out[i].Why = "twice"
		}
	}
	return out
}

func theUsedDisk(tab []byte, name string, size int64, serial, content string) (blankDisk, error) {
	all := currentUsed(tab)
	i := slices.IndexFunc(all, func(d usedDisk) bool { return d.Name == name })
	if i < 0 {
		return blankDisk{}, protocol.Conflict("disk " + name + " is in use")
	}
	d := all[i]
	if d.Size != size || d.Serial != serial || d.Content != content {
		return blankDisk{}, protocol.Conflict("disk " + name + " is not the one that was chosen: load the page again")
	}
	if d.Why != "" {
		return blankDisk{}, protocol.Conflict("disk " + name + " cannot be formatted (" + d.Why + ")")
	}
	return d.blankDisk, nil
}

// checkParts: the sizes fit the disk and every part has a folder of its own.
func checkParts(parts []diskPart, size int64) error {
	if len(parts) == 0 || len(parts) > mostParts {
		return protocol.Invalid("parts: 1 to " + strconv.Itoa(mostParts))
	}
	left := size - 4<<20 // both copies of the table, alignment
	for i, p := range parts {
		if whyNotDisk(p.Mount, "ext4", true) != "" || len(p.Mount) > 64 {
			return protocol.Invalid("mount: a folder of its own outside the system's, such as /data")
		}
		for _, o := range parts[:i] {
			if overlaps(p.Mount, o.Mount) {
				return protocol.Invalid("parts: each needs a folder of its own")
			}
		}
		last := i == len(parts)-1
		if last != (p.Size == 0) || !last && p.Size < gib {
			return protocol.Invalid("parts: at least 1 GB each, the last one takes the rest")
		}
		left -= p.Size
		if p.Size < 0 || left < gib {
			return protocol.Conflict("the parts do not fit the disk")
		}
	}
	return nil
}

// divideDisk writes a new partition table, a filesystem on each part and
// mounts them. again finds the disk once more, right before it is written to.
func divideDisk(ctx context.Context, env *Env, disk blankDisk, parts []diskPart, erase, oldData bool, again func() error) (_ any, err error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	for _, p := range parts {
		if err := folderForDisk(tab, p.Mount); err != nil {
			return nil, err
		}
	}
	dev := filepath.Join(devDir, disk.Name)
	if !erase {
		if err := noSignature(ctx, env, disk.Name); err != nil {
			return nil, err
		}
	}
	hold, err := os.Open(dev) // see prepareDisk
	if err != nil {
		return nil, err
	}
	defer hold.Close()
	zero, _, err := unusedDisk(ctx, dev, disk.Size, false)
	if err != nil {
		return nil, err
	}
	if !zero && !erase && !oldData {
		return nil, protocol.Conflict("disk " + disk.Name + " holds data the panel does not know")
	}
	if err := again(); err != nil {
		return nil, err
	}

	var script strings.Builder
	script.WriteString("label: gpt\n")
	for _, p := range parts {
		if p.Size == 0 {
			script.WriteString("size=+\n")
		} else {
			fmt.Fprintf(&script, "size=%dMiB\n", p.Size>>20)
		}
	}
	made := []string{}
	back, started := func() {}, 0
	defer func() {
		if err == nil {
			return
		}
		// The disk is offered again as one with partitions on it.
		ctx := context.WithoutCancel(ctx)
		for _, p := range parts[:started] {
			_, _ = env.Exec.Run(ctx, "systemctl", "stop", mountUnitName(p.Mount))
		}
		back()
		for _, m := range made {
			_ = os.Remove(hostPath(m))
		}
	}()
	// Without --force and --no-reread it refuses a disk that somebody has
	// taken since; the old signatures go, the ones inside the parts too.
	if _, err := env.Exec.RunIO(ctx, strings.NewReader(script.String()), nil, "sfdisk", "--quiet", "--wipe", "always", "--wipe-partitions", "always", "--", dev); err != nil {
		return nil, err
	}
	_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")
	now, err := readTable(ctx, env, disk.Name)
	if err != nil {
		return nil, err
	}
	if now.Label != "gpt" || len(now.Parts) != len(parts) {
		return nil, errors.New("the partition table did not change as it should have")
	}
	uuids, nodes := []string{}, []string{}
	for i, p := range now.Parts {
		if partNumber(p.Node, disk.Name) != i+1 {
			return nil, errors.New("the partition table did not change as it should have")
		}
		uuids = append(uuids, newUUID())
		nodes = append(nodes, filepath.Join(devDir, filepath.Base(p.Node)))
		if _, err := env.Exec.RunIO(ctx, nil, nil, "mkfs.ext4", "-q", "-m", "1", "-U", uuids[i], "--", nodes[i]); err != nil {
			return nil, err
		}
	}
	// The mounts wait for udev to know the new filesystems. It may have looked
	// at the parts before they had any: it is asked to look again.
	_, _ = env.Exec.Run(ctx, "udevadm", append([]string{"trigger", "--action=change", "--"}, nodes...)...)
	_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")

	if err := env.FS.WriteFile(env.Cfg.Fstab+".wspanel-"+time.Now().UTC().Format("20060102T150405Z"), tab, 0o644, fsx.Root); err != nil {
		return nil, err
	}
	for _, p := range parts {
		if !fsx.Exists(hostPath(p.Mount)) {
			made = append(made, p.Mount)
		}
		if err := os.MkdirAll(hostPath(p.Mount), 0o755); err != nil {
			return nil, err
		}
		_ = os.Chmod(hostPath(p.Mount), 0o755)
	}
	if back, err = changeFstab(ctx, env, func(tab []byte) []byte {
		for i, p := range parts {
			tab = withDisk(tab, uuids[i], p.Mount, "ext4", "", disk.Bus, "2")
		}
		return tab
	}); err != nil {
		return nil, err
	}
	for i, p := range parts {
		started = i + 1
		if _, err := env.Exec.Run(ctx, "systemctl", "start", mountUnitName(p.Mount)); err != nil {
			return nil, err
		}
		if !mountedThere(p.Mount) {
			return nil, errors.New("the disk could not be mounted at " + p.Mount)
		}
	}
	return map[string]any{"name": disk.Name, "parts": parts}, nil
}

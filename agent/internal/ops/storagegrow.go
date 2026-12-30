package ops

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A disk made larger (by the provider of a VPS, in the hypervisor) or a volume
// group with room left: the filesystem is grown into it while it is in use.
// Only what is free right behind it is taken. Nothing is moved, shrunk or
// deleted, so what is in the way (a swap partition) is only named.

var (
	sysDir     = "/sys"
	fsTotal    = func(mount string) int64 { total, _, _ := diskRoom(hostPath(mount)); return total }
	partNameRe = regexp.MustCompile(`^(?:p)?([0-9]{1,3})$`)
)

// leastGrowth: less is left over by every installer (alignment, rounding).
const leastGrowth = gib

// diskGrowth: what a filesystem can be grown by.
type diskGrowth struct {
	Kind   string `json:"kind"`   // disk, partition, lvm
	Device string `json:"device"` // sdb, sda1, vg/lv
	By     int64  `json:"by"`
	// Blocked: By is free on the disk, but not right behind the filesystem.
	Blocked string `json:"blocked,omitempty"` // swap, partition
	Behind  string `json:"behind,omitempty"`  // which partition is in the way

	block string        // the kernel's name of what the filesystem is on
	parts []partGrowth  // the partitions to grow, for LVM those of its disks
	group *volumeGrowth // LVM
}

type partGrowth struct {
	disk    string
	numbers []int  // an extended partition goes before the logical one in it
	name    string // the partition itself: sda1
	by      int64
}

type volumeGrowth struct {
	group, volume, path string
	extent, free        int64
	grown               []string // physical volumes smaller than their device, or on a partition that grows
}

func sysRead(parts ...string) string {
	b, _ := os.ReadFile(filepath.Join(append([]string{sysDir}, parts...)...))
	return strings.TrimSpace(string(b))
}

// bytesOf: the size of a disk or partition in bytes.
func bytesOf(name string) int64 {
	n, _ := strconv.ParseInt(sysRead("class/block", name, "size"), 10, 64)
	return n * 512
}

// parentDisk of a partition, "" = a whole disk.
func parentDisk(name string) string {
	if sysRead("class/block", name, "partition") == "" {
		return ""
	}
	at, err := filepath.EvalSymlinks(filepath.Join(sysDir, "class/block", name))
	if err != nil {
		return ""
	}
	return filepath.Base(filepath.Dir(at))
}

// ---------------------------------------------------------------- what is free

type tablePart struct {
	Node  string `json:"node"`
	Start int64  `json:"start"`
	Size  int64  `json:"size"`
	Type  string `json:"type"`
	UUID  string `json:"uuid"`
}

type partTable struct {
	Label  string      `json:"label"`
	Sector int64       `json:"sectorsize"`
	Parts  []tablePart `json:"partitions"`
}

func readTable(ctx context.Context, env *Env, disk string) (partTable, error) {
	res, err := env.Exec.Run(ctx, "sfdisk", "--json", "--", filepath.Join(devDir, disk))
	if err != nil {
		return partTable{}, err
	}
	var out struct {
		Table partTable `json:"partitiontable"`
	}
	if err := json.Unmarshal([]byte(res.Stdout), &out); err != nil {
		return partTable{}, fmt.Errorf("partition table of %s: %w", disk, err)
	}
	if out.Table.Sector == 0 {
		out.Table.Sector = 512
	}
	return out.Table, nil
}

func partNumber(node, disk string) int {
	m := partNameRe.FindStringSubmatch(strings.TrimPrefix(filepath.Base(node), disk))
	if m == nil {
		return 0
	}
	n, _ := strconv.Atoi(m[1])
	return n
}

func isExtended(t partTable, typ string) bool {
	return t.Label == "dos" && slices.Contains([]string{"5", "f", "85"}, strings.ToLower(typ))
}

func isSwapPart(typ string) bool {
	return typ == "82" || strings.EqualFold(typ, "0657FD6D-A4AB-43C4-84E5-0933C84B4F4F")
}

// tableEnd: the first sector no partition can have.
func tableEnd(t partTable, diskSize int64) int64 {
	end := diskSize / t.Sector
	if t.Label == "gpt" {
		return end - 1 - (16<<10)/t.Sector // the second copy of the table
	}
	return min(end, 1<<32-1) // 2 TB is all an MBR can say
}

// roomBehind: what a partition can grow by, or what is in the way of the free
// end of its disk.
func roomBehind(t partTable, disk, name string, diskSize int64) (g partGrowth, blocked, behind string, tail int64) {
	i := slices.IndexFunc(t.Parts, func(p tablePart) bool { return filepath.Base(p.Node) == name })
	if i < 0 || t.Label != "gpt" && t.Label != "dos" {
		return
	}
	mine, end := t.Parts[i], tableEnd(t, diskSize)
	g = partGrowth{disk: disk, name: name, numbers: []int{partNumber(mine.Node, disk)}}
	next, wall, last := end, end, int64(0) // wall: where an extended partition starts
	for j, p := range t.Parts {
		if isExtended(t, p.Type) {
			if j != i && p.Start < mine.Start && mine.Start < p.Start+p.Size {
				g.numbers = append([]int{partNumber(p.Node, disk)}, g.numbers...)
			}
			if p.Start > mine.Start {
				wall = min(wall, p.Start)
			}
			continue
		}
		last = max(last, p.Start+p.Size)
		if j != i && p.Start > mine.Start && p.Start < next {
			next, behind, blocked = p.Start, filepath.Base(p.Node), "partition"
			if isSwapPart(p.Type) {
				blocked = "swap"
			}
		}
	}
	g.by = max(0, min(next, wall)-mine.Start-mine.Size) * t.Sector
	tail = max(0, end-last) * t.Sector
	return g, blocked, behind, tail
}

// partRoom: the same, read from the disk; the table only when the disk's end
// or the place right behind it is free.
func partRoom(ctx context.Context, env *Env, name string) (g partGrowth, blocked, behind string, tail int64, err error) {
	disk := parentDisk(name)
	if disk == "" || !wholeDiskRe.MatchString(disk) {
		return
	}
	size, end := bytesOf(disk), int64(0)
	from, _ := strconv.ParseInt(sysRead("class/block", name, "start"), 10, 64)
	next := size // where the one behind it starts
	entries, _ := os.ReadDir(filepath.Join(sysDir, "class/block", disk) + "/")
	for _, e := range entries {
		if start, err := strconv.ParseInt(sysRead("class/block", disk, e.Name(), "start"), 10, 64); err == nil {
			end = max(end, start*512+bytesOf(e.Name()))
			if start > from {
				next = min(next, start*512)
			}
		}
	}
	if size-end < leastGrowth && next-from*512-bytesOf(name) < leastGrowth {
		return
	}
	t, err := readTable(ctx, env, disk)
	if err != nil {
		return
	}
	g, blocked, behind, tail = roomBehind(t, disk, name, size)
	return
}

// fsBytes: how large the filesystem itself is; statfs leaves its metadata out.
func fsBytes(mount, typ, block string) int64 {
	if typ == "xfs" {
		return xfsBytes(hostPath(mount))
	}
	f, err := os.Open(filepath.Join(devDir, block))
	if err != nil {
		return 0
	}
	defer f.Close()
	sb := make([]byte, 1024)
	if _, err := f.ReadAt(sb, 1024); err != nil {
		return 0
	}
	return extBytes(sb)
}

func extBytes(sb []byte) int64 {
	le := binary.LittleEndian
	shift := le.Uint32(sb[0x18:])
	if le.Uint16(sb[0x38:]) != 0xEF53 || shift > 6 {
		return 0
	}
	blocks := uint64(le.Uint32(sb[4:]))
	if le.Uint32(sb[0x60:])&0x80 != 0 { // 64bit
		blocks |= uint64(le.Uint32(sb[0x150:])) << 32
	}
	return int64(blocks << (10 + shift))
}

// growthOf: nil when there is nothing to grow into, or nothing is known.
func growthOf(ctx context.Context, env *Env, mount, typ string) (*diskGrowth, error) {
	if !slices.Contains([]string{"ext4", "ext3", "xfs"}, typ) {
		return nil, nil
	}
	block := mountBlock(hostPath(mount))
	if block == "" {
		return nil, nil
	}
	size := fsBytes(mount, typ, block)
	if size == 0 {
		return nil, nil
	}
	slack := max(0, bytesOf(block)-size)
	if strings.HasPrefix(sysRead("class/block", block, "dm/uuid"), "LVM-") {
		return volumeRoom(ctx, env, block, slack)
	}
	g := &diskGrowth{Kind: "disk", Device: block, By: slack, block: block}
	if parentDisk(block) != "" {
		p, blocked, behind, tail, err := partRoom(ctx, env, block)
		if err != nil {
			return nil, err
		}
		g.Kind = "partition"
		if p.by >= leastGrowth {
			g.By += p.by
			g.parts = []partGrowth{p}
		} else if g.By < leastGrowth && blocked != "" && tail >= leastGrowth {
			g.By, g.Blocked, g.Behind = tail, blocked, behind
		}
	} else if !wholeDiskRe.MatchString(block) {
		return nil, nil // RAID, an encrypted disk: grown by its own tools first
	}
	if g.By < leastGrowth {
		return nil, nil
	}
	return g, nil
}

// lvmReport: rows of pvs, vgs or lvs.
func lvmReport(ctx context.Context, env *Env, cmd, key, fields string, args ...string) ([]map[string]string, error) {
	res, err := env.Exec.Run(ctx, cmd, append([]string{"--reportformat", "json", "--units", "b", "--nosuffix", "-o", fields}, args...)...)
	if err != nil {
		return nil, err
	}
	var out struct {
		Report []map[string][]map[string]string `json:"report"`
	}
	if err := json.Unmarshal([]byte(res.Stdout), &out); err != nil || len(out.Report) == 0 {
		return nil, fmt.Errorf("%s: unexpected answer", cmd)
	}
	return out.Report[0][key], nil
}

func num(s string) int64 { n, _ := strconv.ParseInt(s, 10, 64); return n }

func volumeRoom(ctx context.Context, env *Env, block string, slack int64) (*diskGrowth, error) {
	path := "/dev/mapper/" + sysRead("class/block", block, "dm/name")
	lvs, err := lvmReport(ctx, env, "lvs", "lv", "vg_name,lv_name,lv_dm_path,segtype")
	if err != nil {
		return nil, err
	}
	v := &volumeGrowth{path: path}
	for _, l := range lvs { // a row for every segment
		if l["lv_dm_path"] != path {
			continue
		}
		if l["segtype"] != "linear" {
			return nil, nil // mirrors, thin and striped volumes have rules of their own
		}
		v.group, v.volume = l["vg_name"], l["lv_name"]
	}
	if v.group == "" {
		return nil, nil
	}
	vgs, err := lvmReport(ctx, env, "vgs", "vg", "vg_free,vg_extent_size,vg_attr", "--", v.group)
	if err != nil || len(vgs) != 1 {
		return nil, err
	}
	// Writable, not exported, no disk missing.
	if a := vgs[0]["vg_attr"]; len(a) < 4 || a[0] != 'w' || a[2] == 'x' || a[3] == 'p' {
		return nil, nil
	}
	v.free, v.extent = num(vgs[0]["vg_free"]), num(vgs[0]["vg_extent_size"])
	if v.extent <= 0 {
		return nil, nil
	}
	g := &diskGrowth{Kind: "lvm", Device: v.group + "/" + v.volume, block: block, group: v}
	pvs, err := lvmReport(ctx, env, "pvs", "pv", "pv_name,vg_name,pv_size,dev_size")
	if err != nil {
		return nil, err
	}
	whole := v.free
	for _, p := range pvs {
		if p["vg_name"] != v.group {
			continue
		}
		more := num(p["dev_size"]) - num(p["pv_size"]) // up to an extent and the header is always over
		real, err := filepath.EvalSymlinks(p["pv_name"])
		if err != nil {
			real = p["pv_name"]
		}
		if room, _, _, _, err := partRoom(ctx, env, filepath.Base(real)); err != nil {
			return nil, err
		} else if room.by >= leastGrowth {
			more += room.by
			g.parts = append(g.parts, room)
		}
		if more >= leastGrowth {
			v.grown = append(v.grown, p["pv_name"])
			whole += more - v.extent - 1<<20
		}
	}
	g.By = whole/v.extent*v.extent + slack
	if g.By < leastGrowth {
		return nil, nil
	}
	return g, nil
}

// addGrowth to the disks of storage.status. A blocked end of a disk is said
// once, at its largest filesystem, and only when none on it can have it.
func addGrowth(ctx context.Context, env *Env, disks []storageDisk) {
	taken, largest := map[string]bool{}, map[string]int{}
	for i, d := range disks {
		g, err := growthOf(ctx, env, d.Mount, d.Type)
		if err != nil || g == nil { // the page is there without it too
			continue
		}
		disks[i].Grow = g
		if g.Blocked == "" {
			for _, p := range g.parts {
				taken[p.disk] = true
			}
			continue
		}
		on := parentDisk(g.block)
		if j, seen := largest[on]; !seen || disks[j].Total < d.Total {
			largest[on] = i
		}
	}
	for i := range disks {
		if g := disks[i].Grow; g != nil && g.Blocked != "" {
			if on := parentDisk(g.block); taken[on] || largest[on] != i {
				disks[i].Grow = nil
			}
		}
	}
}

// ---------------------------------------------------------------- growing

// storageGrow (async). Device and by are what the administrator saw.
func storageGrow(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Mount  string `json:"mount"`
		Device string `json:"device"`
		By     int64  `json:"by"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !filepath.IsAbs(p.Mount) || p.By < leastGrowth {
		return nil, protocol.Invalid("mount, and by at least 1 GB")
	}
	if env.Cfg.DryRun {
		return map[string]any{"mount": p.Mount, "by": p.By}, nil
	}
	if !moveMu.TryLock() {
		return nil, protocol.Conflict("another move is running")
	}
	defer moveMu.Unlock()
	disks := storageDisks(env)
	i := slices.IndexFunc(disks, func(d storageDisk) bool { return d.Mount == p.Mount })
	if i < 0 {
		return nil, protocol.Invalid("mount: a disk of this server")
	}
	g, err := growthOf(ctx, env, p.Mount, disks[i].Type)
	if err != nil {
		return nil, err
	}
	if g == nil || g.Blocked != "" || g.Device != p.Device || g.By < p.By {
		return nil, protocol.Conflict("the room for " + p.Mount + " is not what was shown: load the page again")
	}
	before := fsTotal(p.Mount)
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
	if err := grow(ctx, env, p.Mount, disks[i].Type, g, p.By); err != nil {
		return nil, err
	}
	after := fsTotal(p.Mount)
	if after <= before {
		return nil, errors.New("the filesystem of " + p.Mount + " did not grow")
	}
	return map[string]any{"mount": p.Mount, "by": after - before, "total": after}, nil
}

func grow(ctx context.Context, env *Env, mount, typ string, g *diskGrowth, by int64) error {
	v := g.group
	// What is free in the group is enough: the disks are left alone.
	slack := int64(0)
	if v != nil {
		slack = max(0, bytesOf(g.block)-fsBytes(mount, typ, g.block))
	}
	if v == nil || by-slack > v.free {
		for _, p := range g.parts {
			if err := growPartition(ctx, env, p); err != nil {
				return err
			}
		}
		if v != nil {
			for _, pv := range v.grown {
				if _, err := env.Exec.Run(ctx, "pvresize", "--", pv); err != nil {
					return err
				}
			}
		}
	}
	dev := filepath.Join(devDir, g.block)
	if v != nil {
		dev = v.path
		if n := (by - slack) / v.extent; n > 0 {
			if _, err := env.Exec.Run(ctx, "lvextend", "-l", "+"+strconv.FormatInt(n, 10), "--", v.group+"/"+v.volume); err != nil {
				return err
			}
		}
	}
	// Outside the agent's own view of the server: that has no /home, and the
	// tools find the filesystem by where it is mounted.
	tool := []string{"/usr/sbin/resize2fs", dev}
	if typ == "xfs" {
		tool = []string{"/usr/sbin/xfs_growfs", mount}
	}
	_, err := env.Exec.RunIO(ctx, nil, nil, "systemd-run", append([]string{"--wait", "--quiet", "--collect", "--pipe", "--"}, tool...)...)
	return err
}

// inUseTable: sfdisk on a disk whose other partitions are in use: it neither
// asks the kernel to read the table again nor touches what is in them.
var inUseTable = []string{"--quiet", "--no-reread", "--no-tell-kernel", "--wipe", "never", "--wipe-partitions", "never"}

// keepTable: the partition table as it is, kept in the folder too.
func keepTable(ctx context.Context, env *Env, disk string) (dump, dir string, err error) {
	res, err := env.Exec.Run(ctx, "sfdisk", "--dump", "--", filepath.Join(devDir, disk))
	if err != nil {
		return "", "", err
	}
	dir = filepath.Join(env.Cfg.StateDir, "partitions")
	if err := env.FS.MkdirAll(dir, 0o700, fsx.Root); err != nil {
		return "", "", err
	}
	return res.Stdout, dir, env.FS.WriteFile(filepath.Join(dir, disk+"-"+time.Now().UTC().Format("20060102T150405Z")+".sfdisk"), []byte(res.Stdout), 0o600, fsx.Root)
}

// growPartition moves the end of a partition in use to the end of what is
// free behind it. The table is kept in a file, and put back when anything
// else in it changed.
func growPartition(ctx context.Context, env *Env, p partGrowth) error {
	dev := filepath.Join(devDir, p.disk)
	was, err := readTable(ctx, env, p.disk)
	if err != nil {
		return err
	}
	dump, dir, err := keepTable(ctx, env, p.disk)
	if err != nil {
		return err
	}
	size := bytesOf(p.name)
	quiet := inUseTable
	for _, n := range p.numbers {
		if _, err = env.Exec.RunIO(ctx, strings.NewReader(",+\n"), nil, "sfdisk", append(slices.Clone(quiet), "-N", strconv.Itoa(n), "--", dev)...); err != nil {
			break
		}
	}
	if err == nil {
		var now partTable
		if now, err = readTable(ctx, env, p.disk); err == nil && !onlyGrown(was, now, p) {
			err = errors.New("the partition table did not change as it should have")
		}
	}
	if err != nil {
		if _, back := env.Exec.RunIO(ctx, strings.NewReader(dump), nil, "sfdisk", append(slices.Clone(quiet), "--", dev)...); back != nil {
			return fmt.Errorf("%w; the partition table could not be put back (%v), it is kept in %s", err, back, dir)
		}
		return fmt.Errorf("%w; the partition table is as it was", err)
	}
	if _, err := env.Exec.Run(ctx, "partx", "--update", "--", dev); err != nil || bytesOf(p.name) <= size {
		return protocol.Conflict("partition " + p.name + " is larger now, but the system sees it only after a restart: restart the server and enlarge the disk again")
	}
	return nil
}

// onlyGrown: the same partitions at the same places, and only those asked for
// are larger.
func onlyGrown(was, now partTable, p partGrowth) bool {
	if len(was.Parts) != len(now.Parts) || was.Label != now.Label {
		return false
	}
	for i, a := range was.Parts {
		b := now.Parts[i]
		if a.Node != b.Node || a.Start != b.Start || a.Type != b.Type || b.Size < a.Size {
			return false
		}
		if b.Size > a.Size != slices.Contains(p.numbers, partNumber(a.Node, p.disk)) {
			return false
		}
	}
	return true
}

// storageRescan asks the disks for their size again: a virtual SCSI or NVMe
// disk made larger while the server runs is not noticed by itself.
func storageRescan(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if env.Cfg.DryRun {
		return map[string]any{"grown": []string{}}, nil
	}
	entries, err := os.ReadDir(filepath.Join(sysDir, "block"))
	if err != nil {
		return nil, err
	}
	grown := []string{}
	done := make(chan string, len(entries))
	asked := 0
	for _, e := range entries {
		n := e.Name()
		if !wholeDiskRe.MatchString(n) {
			continue
		}
		asked++
		go func() { // a disk that does not answer must not hold the others
			before := bytesOf(n)
			for _, f := range []string{"rescan", "rescan_controller"} {
				if at := filepath.Join(sysDir, "block", n, "device", f); fsx.Exists(at) {
					_ = os.WriteFile(at, []byte("1"), 0o200)
				}
			}
			if bytesOf(n) > before {
				done <- n
			} else {
				done <- ""
			}
		}()
	}
	late := time.After(10 * time.Second)
	for range asked {
		select {
		case n := <-done:
			if n != "" {
				grown = append(grown, n)
			}
		case <-late:
			return map[string]any{"grown": grown}, nil
		case <-ctx.Done():
			return nil, ctx.Err()
		}
	}
	slices.Sort(grown)
	return map[string]any{"grown": grown}, nil
}

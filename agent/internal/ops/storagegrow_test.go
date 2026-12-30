package ops

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

const sectors = gib / 512

func table(label string, parts ...tablePart) partTable {
	return partTable{Label: label, Sector: 512, Parts: parts}
}

func TestWhatAPartitionCanGrowInto(t *testing.T) {
	for name, c := range map[string]struct {
		t                       partTable
		part                    string
		by, tail                int64 // GB
		numbers, blocked, after string
	}{
		"the last one":      {table("gpt", tablePart{"/dev/vda1", 2048, 10 * sectors, "x", ""}, tablePart{"/dev/vda14", 34, 100, "x", ""}), "vda1", 29, 29, "[1]", "", ""},
		"numbered first":    {table("gpt", tablePart{"/dev/vda1", 5 * sectors, 10 * sectors, "x", ""}, tablePart{"/dev/vda2", 2048, 4 * sectors, "x", ""}), "vda1", 24, 24, "[1]", "", ""},
		"swap behind":       {table("dos", tablePart{"/dev/sda1", 2048, 10 * sectors, "83", ""}, tablePart{"/dev/sda2", 11*sectors - 2, sectors + 2, "5", ""}, tablePart{"/dev/sda5", 11 * sectors, sectors, "82", ""}), "sda1", 0, 28, "[1]", "swap", "sda5"},
		"another behind":    {table("gpt", tablePart{"/dev/sda1", 2048, 10 * sectors, "x", ""}, tablePart{"/dev/sda2", 10*sectors + 2048, 10 * sectors, "x", ""}), "sda1", 0, 19, "[1]", "partition", "sda2"},
		"in an extended":    {table("dos", tablePart{"/dev/sda1", 2048, sectors, "83", ""}, tablePart{"/dev/sda2", 2*sectors - 2, 8*sectors + 2, "5", ""}, tablePart{"/dev/sda5", 2 * sectors, 8 * sectors, "8e", ""}), "sda5", 30, 30, "[2 5]", "", ""},
		"nvme":              {table("gpt", tablePart{"/dev/nvme0n1p2", 2048, 10 * sectors, "x", ""}), "nvme0n1p2", 29, 29, "[2]", "", ""},
		"not in the table":  {table("gpt"), "vda1", 0, 0, "[]", "", ""},
		"an unknown table":  {table("sun", tablePart{"/dev/vda1", 2048, 10 * sectors, "x", ""}), "vda1", 0, 0, "[]", "", ""},
		"an empty extended": {table("dos", tablePart{"/dev/sda1", 2048, 10 * sectors, "83", ""}, tablePart{"/dev/sda2", 11 * sectors, 29 * sectors, "f", ""}), "sda1", 0, 29, "[1]", "", ""},
	} {
		disk := strings.TrimRight(strings.TrimSuffix(c.part, "p2"), "0123456789")
		if strings.HasPrefix(c.part, "nvme") {
			disk = "nvme0n1"
		}
		g, blocked, behind, tail := roomBehind(c.t, disk, c.part, 40*gib)
		if g.by/gib != c.by || tail/gib != c.tail || fmt.Sprint(g.numbers) != c.numbers || blocked != c.blocked || behind != c.after {
			t.Errorf("%s: %d %v %q %q %d", name, g.by/gib, g.numbers, blocked, behind, tail/gib)
		}
	}
	// An MBR ends at 2 TB.
	if g, _, _, _ := roomBehind(table("dos", tablePart{"/dev/sda1", 2048, 2040 * sectors, "83", ""}), "sda", "sda1", 4000*gib); g.by/gib != 7 {
		t.Errorf("%d", g.by/gib)
	}
}

func TestTheSizeOfAnExtFilesystem(t *testing.T) {
	sb := make([]byte, 1024)
	le := binary.LittleEndian
	le.PutUint16(sb[0x38:], 0xEF53)
	le.PutUint32(sb[0x18:], 2)
	le.PutUint32(sb[4:], 1000)
	le.PutUint32(sb[0x150:], 1)
	if got := extBytes(sb); got != 1000*4096 {
		t.Errorf("%d", got)
	}
	le.PutUint32(sb[0x60:], 0x80)
	if got := extBytes(sb); got != (1<<32+1000)*4096 {
		t.Errorf("64bit: %d", got)
	}
	if extBytes(make([]byte, 1024)) != 0 {
		t.Error("not one")
	}
}

// growEnv: /sys with a disk of 40 GB, its partitions and volumes, and a
// filesystem of fsGB. sfdisk, partx and lvextend change it.
type growEnv struct {
	*Env
	dr    *executor.DryRun
	table partTable
	fail  map[string]bool
	free  int64 // extents of 4 MB free in the group
}

func (g *growEnv) put(t *testing.T, path, content string) {
	t.Helper()
	path = filepath.Join(sysDir, path)
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

func (g *growEnv) parts(t *testing.T) {
	for _, p := range g.table.Parts {
		n := filepath.Base(p.Node)
		g.put(t, "devices/sda/"+n+"/partition", "1")
		g.put(t, "devices/sda/"+n+"/start", fmt.Sprint(p.Start))
		g.put(t, "devices/sda/"+n+"/size", fmt.Sprint(p.Size))
		_ = os.Symlink(filepath.Join(sysDir, "devices/sda", n), filepath.Join(sysDir, "class/block", n))
	}
}

func newGrowEnv(t *testing.T, block string, fsGB int64, tab partTable) *growEnv {
	t.Helper()
	env, dr := testEnv(t)
	env.Cfg.DryRun = false
	g := &growEnv{Env: env, dr: dr, table: tab, fail: map[string]bool{}}
	oldSys, oldDev, oldBlock, oldTotal := sysDir, devDir, mountBlock, fsTotal
	t.Cleanup(func() { sysDir, devDir, mountBlock, fsTotal = oldSys, oldDev, oldBlock, oldTotal })
	sysDir, devDir = t.TempDir(), t.TempDir()
	mountBlock = func(string) string { return block }
	g.put(t, "devices/sda/size", fmt.Sprint(40*sectors))
	_ = os.MkdirAll(filepath.Join(sysDir, "class/block"), 0o755)
	_ = os.Symlink(filepath.Join(sysDir, "devices/sda"), filepath.Join(sysDir, "class/block/sda"))
	g.parts(t)
	sb := make([]byte, 2048)
	binary.LittleEndian.PutUint16(sb[1024+0x38:], 0xEF53)
	binary.LittleEndian.PutUint32(sb[1024+0x18:], 2)
	binary.LittleEndian.PutUint32(sb[1024+4:], uint32(fsGB*gib/4096))
	if err := os.WriteFile(filepath.Join(devDir, block), sb, 0o600); err != nil {
		t.Fatal(err)
	}
	grown := int64(0)
	fsTotal = func(string) int64 { return fsGB*gib + grown }
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		line := c.String()
		if g.fail[c.Name] && !strings.Contains(line, "--json") && !strings.Contains(line, "--dump") && !strings.HasPrefix(c.Stdin, "label:") {
			return executor.Result{ExitCode: 1}, errors.New(c.Name + " failed")
		}
		switch c.Name {
		case "sfdisk":
			if strings.Contains(line, "--json") {
				b, _ := json.Marshal(map[string]any{"partitiontable": g.table})
				return executor.Result{Stdout: string(b)}, nil
			}
			if strings.Contains(line, "--dump") {
				return executor.Result{Stdout: "label: kept\n"}, nil
			}
			for i, p := range g.table.Parts {
				if strings.Contains(line, fmt.Sprintf("-N %d ", partNumber(p.Node, "sda"))) {
					g.table.Parts = append([]tablePart{}, g.table.Parts...)
					g.table.Parts[i].Size = 40*sectors - p.Start
					if g.fail["start"] {
						g.table.Parts[i].Start += 8
					}
				}
			}
		case "partx":
			if !g.fail["kernel"] {
				g.parts(t)
			}
		case "systemd-run":
			grown = gib
		case "lvs":
			return executor.Result{Stdout: `{"report":[{"lv":[{"vg_name":"deb","lv_name":"root","lv_dm_path":"/dev/mapper/deb-root","segtype":"linear"},{"vg_name":"deb","lv_name":"thin","lv_dm_path":"/dev/mapper/deb-thin","segtype":"thin"}]}],"log":[]}`}, nil
		case "vgs":
			return executor.Result{Stdout: fmt.Sprintf(`{"report":[{"vg":[{"vg_free":"%d","vg_extent_size":"4194304","vg_attr":"wz--n-"}]}]}`, g.free<<22)}, nil
		case "pvs":
			return executor.Result{Stdout: fmt.Sprintf(`{"report":[{"pv":[{"pv_name":"/dev/sda5","vg_name":"deb","pv_size":"%d","dev_size":"%d"},{"pv_name":"/dev/sdz","vg_name":"other","pv_size":"0","dev_size":"99999999999"}]}]}`, 8*gib-4<<20, 8*gib)}, nil
		}
		return executor.Result{}, nil
	}
	return g
}

func (g *growEnv) changed() string {
	out := []string{}
	for _, c := range g.dr.Calls() {
		if l := c.String(); !strings.Contains(l, "--json") && !strings.Contains(l, "--dump") && !strings.Contains(l, "--reportformat") {
			out = append(out, strings.NewReplacer("--quiet --no-reread --no-tell-kernel --wipe never --wipe-partitions never", "Q", devDir, "D", "--wait --quiet --collect --pipe -- ", "").Replace(l))
		}
	}
	return strings.Join(out, "\n")
}

func plainRoot() partTable {
	return table("gpt", tablePart{"/dev/sda1", 2048, 10 * sectors, "x", ""}, tablePart{"/dev/sda15", 34, 100, "x", ""})
}

func debianLVM() partTable {
	return table("dos", tablePart{"/dev/sda1", 2048, sectors, "83", ""}, tablePart{"/dev/sda2", 2*sectors - 2, 8*sectors + 2, "5", ""}, tablePart{"/dev/sda5", 2 * sectors, 8 * sectors, "8e", ""})
}

func TestAPartitionAndItsFilesystemGrow(t *testing.T) {
	g := newGrowEnv(t, "sda1", 10, plainRoot())
	r, err := growthOf(context.Background(), g.Env, "/", "ext4")
	if err != nil || r == nil || r.Kind != "partition" || r.Device != "sda1" || r.By/gib != 29 {
		t.Fatalf("%+v %v", r, err)
	}
	if g.changed() != "" {
		t.Fatalf("only looking: %s", g.changed())
	}
	if err := grow(context.Background(), g.Env, "/", "ext4", r, r.By); err != nil {
		t.Fatal(err)
	}
	if want := "sfdisk Q -N 1 -- D/sda\npartx --update -- D/sda\nsystemd-run /usr/sbin/resize2fs D/sda1"; g.changed() != want {
		t.Errorf("%s", g.changed())
	}
	if kept, _ := filepath.Glob(filepath.Join(g.Cfg.StateDir, "partitions/sda-*.sfdisk")); len(kept) != 1 {
		t.Error("the table was not kept")
	}
	if r, _ := growthOf(context.Background(), g.Env, "/", "btrfs"); r != nil {
		t.Error("btrfs is not grown")
	}
}

func TestOnlyTheFilesystemIsBehind(t *testing.T) {
	g := newGrowEnv(t, "sda", 30, table("")) // a whole disk made larger
	r, err := growthOf(context.Background(), g.Env, "/data", "ext4")
	if err != nil || r == nil || r.Kind != "disk" || r.By != 10*gib {
		t.Fatalf("%+v %v", r, err)
	}
	if err := grow(context.Background(), g.Env, "/data", "xfs", r, r.By); err != nil || g.changed() != "systemd-run /usr/sbin/xfs_growfs /data" {
		t.Errorf("%v %s", err, g.changed())
	}
	g = newGrowEnv(t, "sda", 40, table(""))
	if r, _ := growthOf(context.Background(), g.Env, "/data", "ext4"); r != nil {
		t.Errorf("nothing to grow into: %+v", r)
	}
}

func TestAPartitionTableThatWentWrongIsPutBack(t *testing.T) {
	for _, what := range []string{"sfdisk", "start"} {
		g := newGrowEnv(t, "sda1", 10, plainRoot())
		r, _ := growthOf(context.Background(), g.Env, "/", "ext4")
		g.fail[what] = true
		if err := grow(context.Background(), g.Env, "/", "ext4", r, r.By); err == nil || !strings.Contains(err.Error(), "is as it was") {
			t.Errorf("%s: %v", what, err)
		}
		calls := g.dr.Calls()
		if last := calls[len(calls)-1]; last.Name != "sfdisk" || last.Stdin != "label: kept\n" || strings.Contains(g.changed(), "partx") {
			t.Errorf("%s: %s", what, g.changed())
		}
	}
	// The kernel did not take it: the filesystem waits for a restart.
	g := newGrowEnv(t, "sda1", 10, plainRoot())
	r, _ := growthOf(context.Background(), g.Env, "/", "ext4")
	g.fail["kernel"] = true
	if err := grow(context.Background(), g.Env, "/", "ext4", r, r.By); code(err) != protocol.CodeConflict || strings.Contains(g.changed(), "resize2fs") {
		t.Errorf("%v %s", err, g.changed())
	}
}

func volumeEnv(t *testing.T, name string) *growEnv {
	g := newGrowEnv(t, "dm-0", 5, debianLVM())
	g.put(t, "class/block/dm-0/dm/uuid", "LVM-abc")
	g.put(t, "class/block/dm-0/dm/name", name)
	g.put(t, "class/block/dm-0/size", fmt.Sprint(5*sectors))
	return g
}

func TestAVolumeGrows(t *testing.T) {
	g := volumeEnv(t, "deb-root")
	g.free = 512 // 2 GB
	r, err := growthOf(context.Background(), g.Env, "/", "ext4")
	if err != nil || r == nil || r.Kind != "lvm" || r.Device != "deb/root" || r.By/gib != 31 {
		t.Fatalf("%+v %v", r, err)
	}
	// What the group has is enough: the disk is left alone.
	if err := grow(context.Background(), g.Env, "/", "ext4", r, gib); err != nil {
		t.Fatal(err)
	}
	if want := "lvextend -l +256 -- deb/root\nsystemd-run /usr/sbin/resize2fs /dev/mapper/deb-root"; g.changed() != want {
		t.Errorf("%s", g.changed())
	}

	g = volumeEnv(t, "deb-root")
	r, _ = growthOf(context.Background(), g.Env, "/", "ext4")
	if err := grow(context.Background(), g.Env, "/", "ext4", r, 20*gib); err != nil {
		t.Fatal(err)
	}
	if want := "sfdisk Q -N 2 -- D/sda\nsfdisk Q -N 5 -- D/sda\npartx --update -- D/sda\npvresize -- /dev/sda5\nlvextend -l +5120 -- deb/root\nsystemd-run /usr/sbin/resize2fs /dev/mapper/deb-root"; g.changed() != want {
		t.Errorf("%s", g.changed())
	}

	if r, _ := growthOf(context.Background(), volumeEnv(t, "deb-thin").Env, "/", "ext4"); r != nil {
		t.Errorf("a thin volume: %+v", r)
	}
}

func TestRoomThatIsInTheWayIsSaidOnce(t *testing.T) {
	g := newGrowEnv(t, "sda2", 10, table("dos", tablePart{"/dev/sda1", 2048, sectors, "83", ""}, tablePart{"/dev/sda2", sectors + 2048, 10 * sectors, "83", ""}, tablePart{"/dev/sda3", 12 * sectors, sectors, "82", ""}))
	mountBlock = func(p string) string { return map[string]string{"/": "sda2", "/boot": "sda1"}[p] }
	for n, gb := range map[string]int64{"sda1": 1, "sda2": 10} {
		b := make([]byte, 2048)
		binary.LittleEndian.PutUint16(b[1024+0x38:], 0xEF53)
		binary.LittleEndian.PutUint32(b[1024+0x18:], 2)
		binary.LittleEndian.PutUint32(b[1024+4:], uint32(gb*gib/4096))
		_ = os.WriteFile(filepath.Join(devDir, n), b, 0o600)
	}
	disks := []storageDisk{{Mount: "/", Type: "ext4", Total: 10 * gib}, {Mount: "/boot", Type: "ext4", Total: gib}}
	addGrowth(context.Background(), g.Env, disks)
	if r := disks[0].Grow; r == nil || r.Blocked != "swap" || r.Behind != "sda3" || r.By/gib != 27 {
		t.Errorf("%+v", r)
	}
	if disks[1].Grow != nil {
		t.Errorf("said twice: %+v", disks[1].Grow)
	}
}

func TestAskingDisksForTheirSize(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.DryRun = false
	old := sysDir
	t.Cleanup(func() { sysDir = old })
	sysDir = t.TempDir()
	for _, d := range []string{"sda", "vda", "loop0"} {
		_ = os.MkdirAll(filepath.Join(sysDir, "block", d, "device"), 0o755)
		if d != "vda" {
			_ = os.WriteFile(filepath.Join(sysDir, "block", d, "device/rescan"), nil, 0o644)
		}
	}
	if _, err := storageRescan(context.Background(), env, json.RawMessage(`{}`)); err != nil {
		t.Fatal(err)
	}
	if read2(t, filepath.Join(sysDir, "block/sda/device/rescan")) != "1" || read2(t, filepath.Join(sysDir, "block/loop0/device/rescan")) != "" {
		t.Error("only the server's disks are asked")
	}
}

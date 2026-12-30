package ops

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

func TestOnlyDisksNothingUsesCanBeErased(t *testing.T) {
	root := t.TempDir()
	write := func(p, b string) {
		_ = os.MkdirAll(filepath.Dir(p), 0o755)
		if err := os.WriteFile(p, []byte(b), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	unit := func(dir, dev, udev string) {
		write(filepath.Join(root, "block", dir, "size"), "8388608\n")
		write(filepath.Join(root, "block", dir, "dev"), dev+"\n")
		_ = os.MkdirAll(filepath.Join(root, "block", dir, "holders"), 0o755)
		if udev != "none" {
			write(filepath.Join(root, "udev", "b"+dev), udev)
		}
		if strings.Contains(dir, "/") {
			write(filepath.Join(root, "block", dir, "partition"), "1\n")
		}
	}
	fs := func(typ, uuid string) string {
		return "E:ID_FS_USAGE=filesystem\nE:ID_FS_TYPE=" + typ + "\nE:ID_FS_UUID=" + uuid + "\n"
	}
	gpt := func(serial string) string { return "E:ID_PART_TABLE_TYPE=gpt\nE:ID_SERIAL=" + serial + "\n" }
	unit("sda", "8:0", gpt("a"))
	unit("sda/sda1", "8:1", fs("ext4", "root")) // mounted as /dev/root: known by its number
	unit("sdb", "8:16", gpt("b"))
	unit("sdb/sdb1", "8:17", fs("ext4", "old-1"))
	unit("sdb/sdb2", "8:18", "E:ID_FS_USAGE=other\nE:ID_FS_TYPE=swap\nE:ID_FS_UUID=sw\n")
	unit("sdc", "8:32", gpt("c"))
	unit("sdc/sdc1", "8:33", fs("ext4", "in-fstab"))
	unit("sdd", "8:48", gpt("d"))
	unit("sdd/sdd1", "8:49", "E:ID_FS_USAGE=raid\nE:ID_FS_TYPE=LVM2_member\nE:ID_FS_UUID=pv\n")
	unit("sde", "8:64", gpt("e"))
	unit("sde/sde1", "8:65", "E:ID_FS_USAGE=raid\nE:ID_FS_TYPE=LVM2_member\n")
	_ = os.MkdirAll(filepath.Join(root, "block/sde/sde1/holders/dm-0"), 0o755)
	unit("sdf", "8:80", "E:ID_SERIAL=f\n") // empty
	unit("sdg", "8:96", fs("xfs", "whole")+"E:ID_SERIAL=g\n")
	unit("sdh", "8:112", gpt("two"))
	unit("sdi", "8:128", gpt("two"))
	unit("sdj", "8:144", gpt("j"))
	unit("sdj/sdj1", "8:145", "none") // udev does not know it yet
	unit("sdk", "8:160", gpt("k"))
	unit("sdk/sdk1", "8:161", "E:ID_FS_TYPE=swap\n") // in use
	unit("sdl", "8:176", fs("zfs_member", "z")+"E:ID_SERIAL=l\n")

	unit("sdm", "8:192", gpt("m"))
	unit("sdm/sdm1", "8:193", fs("ntfs", "vm")) // a virtual machine has it open
	unit("sdn", "8:208", gpt("n"))
	unit("sdn/sdn1", "8:209", fs("ext4", "sp")+"E:ID_FS_LABEL=my_disk\nE:ID_FS_LABEL_ENC=my\\x20disk\n")

	info := "25 1 8:1 / / rw - ext4 /dev/root rw\n"
	list := func() map[string]usedDisk {
		out := map[string]usedDisk{}
		for _, d := range usedDisks(filepath.Join(root, "block"), filepath.Join(root, "udev"), info, "Filename Type\n/dev/sdk1 partition 1 0 -2\n", []byte("UUID=in-fstab /x ext4 defaults 0 2\nLABEL=my\\040disk /y ext4 noauto 0 2\n"), map[string]string{"8:193": "qemu-system-x86"}) {
			out[d.Name] = d
		}
		return out
	}
	was, got := list(), map[string]string{}
	for n, d := range was {
		got[n] = d.Why
	}
	want := map[string]string{"sdb": "", "sdc": "fstab", "sdd": "raid", "sdg": "", "sdh": "twice", "sdi": "twice", "sdl": "raid", "sdm": "open", "sdn": "fstab"}
	if a, b := string(mustJSON(got)), string(mustJSON(want)); a != b {
		t.Errorf("\ngot  %s\nwant %s", a, b)
	}
	if p := was["sdb"].Parts; len(p) != 2 || p[0].Name != "sdb1" || p[0].Type != "ext4" || p[1].Type != "swap" {
		t.Errorf("%+v", p)
	}
	unit("sdb/sdb1", "8:17", fs("ext4", "new-1"))
	if now := list(); now["sdb"].Content == was["sdb"].Content || now["sdg"].Content != was["sdg"].Content {
		t.Error("what is on the disk is known by its content")
	}
	info = ""
	if len(list()) != 0 {
		t.Error("without the mounts nothing is offered")
	}
}

func TestThePartsOfADisk(t *testing.T) {
	const size = 100 * gib
	for name, c := range map[string]struct {
		parts []diskPart
		ok    bool
	}{
		"one":             {[]diskPart{{"/data", 0}}, true},
		"two":             {[]diskPart{{"/data", 40 * gib}, {"/data2", 0}}, true},
		"none":            {nil, false},
		"too large":       {[]diskPart{{"/data", 100 * gib}, {"/data2", 0}}, false},
		"no room left":    {[]diskPart{{"/data", 99 * gib}, {"/data2", 0}}, false},
		"negative":        {[]diskPart{{"/data", -gib}, {"/data2", 0}}, false},
		"small":           {[]diskPart{{"/data", 5}, {"/data2", 0}}, false},
		"two rests":       {[]diskPart{{"/data", 0}, {"/data2", 0}}, false},
		"no rest":         {[]diskPart{{"/data", 40 * gib}, {"/data2", 40 * gib}}, false},
		"the same folder": {[]diskPart{{"/data", 40 * gib}, {"/data", 0}}, false},
		"one in another":  {[]diskPart{{"/data", 40 * gib}, {"/data/x", 0}}, false},
		"the system's":    {[]diskPart{{"/data", 40 * gib}, {"/var/x", 0}}, false},
	} {
		if err := checkParts(c.parts, size); (err == nil) != c.ok {
			t.Errorf("%s: %v", name, err)
		}
	}
}

// divideEnv: sfdisk makes the partitions it is told to.
func divideEnv(t *testing.T) (env *Env, disk blankDisk, parts []diskPart, dr *executor.DryRun, fail map[string]bool, script *string) {
	env, disk, mount, dr, fail := prepareEnv(t)
	old := kernelSees
	t.Cleanup(func() { kernelSees = old })
	kernelSees = func(string, partTable, string) bool { return !fail["kernel"] }
	respond, wrote := dr.Responder, ""
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "sfdisk" && !fail["sfdisk"] {
			if c.Args[0] != "--json" {
				wrote = c.Stdin
				return executor.Result{}, nil
			}
			nodes := []string{}
			for i := range strings.Count(wrote, "size=") {
				nodes = append(nodes, fmt.Sprintf(`{"node":"/dev/sdb%d","start":%d,"size":1}`, i+1, i+1))
			}
			return executor.Result{Stdout: `{"partitiontable":{"label":"gpt","sectorsize":512,"partitions":[` + strings.Join(nodes, ",") + `]}}`}, nil
		}
		return respond(c)
	}
	return env, disk, []diskPart{{mount, 40 * gib}, {mount + "2", 0}}, dr, fail, &wrote
}

func TestADiskIsDivided(t *testing.T) {
	ok := func() error { return nil }
	env, disk, parts, dr, _, script := divideEnv(t)
	if _, err := divideDisk(context.Background(), env, disk, parts, "ext4", true, false, ok); err != nil {
		t.Fatal(err)
	}
	if *script != "label: gpt\nsize=40960MiB\nsize=+\n" {
		t.Errorf("%q", *script)
	}
	tab := strings.Split(strings.TrimSpace(read2(t, env.Cfg.Fstab)), "\n")
	if len(tab) != 3 {
		t.Fatalf("%q", tab)
	}
	for i, p := range parts {
		uuid := strings.TrimPrefix(strings.Fields(tab[i+1])[0], "UUID=")
		if !inFstab([]byte(tab[i+1]), p.Mount) || !calledWith(dr, fmt.Sprintf("mkfs.ext4 -q -m 1 -U %s -- %s/sdb%d", uuid, devDir, i+1)) || !calledWith(dr, "systemctl start "+mountUnitName(p.Mount)) {
			t.Errorf("%d: %q %v", i, tab, dr.Calls())
		}
	}
	for _, c := range dr.Calls() {
		if strings.Contains(c.String(), "--force") || strings.Contains(c.String(), "--no-reread") {
			t.Errorf("the check that nobody uses the disk is off: %s", c)
		}
	}
}

func TestADiskIsNotDividedOverSomebodysData(t *testing.T) {
	ok := func() error { return nil }
	for name, set := range map[string]func(parts []diskPart, fail map[string]bool) (erase bool, again func() error){
		"a signature": func(_ []diskPart, fail map[string]bool) (bool, func() error) {
			fail["signature"] = true
			return false, ok
		},
		"unknown data": func([]diskPart, map[string]bool) (bool, func() error) {
			_ = os.WriteFile(filepath.Join(devDir, "sdb"), append([]byte{1}, make([]byte, 64<<20-1)...), 0o600)
			return false, ok
		},
		"a used folder": func(parts []diskPart, _ map[string]bool) (bool, func() error) {
			_ = os.MkdirAll(filepath.Join(parts[1].Mount, "mine"), 0o755)
			return true, ok
		},
		"another disk by now": func([]diskPart, map[string]bool) (bool, func() error) {
			return true, func() error { return protocol.Conflict("another") }
		},
	} {
		t.Run(name, func(t *testing.T) {
			env, disk, parts, dr, fail, _ := divideEnv(t)
			erase, again := set(parts, fail)
			if _, err := divideDisk(context.Background(), env, disk, parts, "ext4", erase, false, again); err == nil {
				t.Error("no error")
			}
			if calledWith(dr, "sfdisk") || calledWith(dr, "mkfs") {
				t.Errorf("%v", dr.Calls())
			}
		})
	}
}

func TestAFailedDivisionLeavesNothingBehind(t *testing.T) {
	for _, what := range []string{"sfdisk", "kernel", "mkfs.ext4", "start"} {
		env, disk, parts, dr, fail, _ := divideEnv(t)
		fail[what] = true
		if _, err := divideDisk(context.Background(), env, disk, parts, "ext4", true, false, func() error { return nil }); err == nil {
			t.Fatal("no error")
		}
		if what == "kernel" && calledWith(dr, "mkfs") {
			t.Error("a filesystem on the old layout")
		}
		if read2(t, env.Cfg.Fstab) != "UUID=abc / ext4 defaults 0 1\n" || fsx.Exists(parts[0].Mount) || fsx.Exists(parts[1].Mount) {
			t.Errorf("%s: %q", what, read2(t, env.Cfg.Fstab))
		}
	}
}

func TestOnlyWhatWasSeenIsErased(t *testing.T) {
	old := currentUsed
	t.Cleanup(func() { currentUsed = old })
	d := usedDisk{blankDisk: blankDisk{Name: "sdb", Size: 5, Serial: "a"}, Content: "abc"}
	currentUsed = func([]byte) []usedDisk { return []usedDisk{d} }
	try := func(name, serial, content string, size int64) error {
		_, err := theUsedDisk(nil, name, size, serial, content)
		return err
	}
	if err := try("sdb", "a", "abc", 5); err != nil {
		t.Error(err)
	}
	for _, err := range []error{try("sdc", "a", "abc", 5), try("sdb", "b", "abc", 5), try("sdb", "a", "abd", 5), try("sdb", "a", "abc", 6)} {
		if code(err) != protocol.CodeConflict {
			t.Error(err)
		}
	}
	d.Why = "raid"
	if err := try("sdb", "a", "abc", 5); err == nil || errors.Is(err, context.Canceled) {
		t.Error("a member of a pool")
	}
}

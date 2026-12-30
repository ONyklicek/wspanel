package ops

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestPartitionsNothingUsesAreFound(t *testing.T) {
	root := t.TempDir()
	write := func(p, b string) {
		_ = os.MkdirAll(filepath.Dir(p), 0o755)
		if err := os.WriteFile(p, []byte(b), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	unit := func(dir, dev, start, size, udev string) {
		write(filepath.Join(root, "block", dir, "size"), size+"\n")
		write(filepath.Join(root, "block", dir, "dev"), dev+"\n")
		_ = os.MkdirAll(filepath.Join(root, "block", dir, "holders"), 0o755)
		write(filepath.Join(root, "udev", "b"+dev), udev)
		if start != "" {
			write(filepath.Join(root, "block", dir, "partition"), "1\n")
			write(filepath.Join(root, "block", dir, "start"), start+"\n")
		}
	}
	const g4 = "8388608"
	fs := func(typ string) string {
		return "E:ID_FS_USAGE=filesystem\nE:ID_FS_TYPE=" + typ + "\nE:ID_FS_UUID=u-" + typ + "\n"
	}
	unit("sda", "8:0", "", g4, "E:ID_PART_TABLE_TYPE=gpt\nE:ID_SERIAL=a\n")
	unit("sda/sda1", "8:1", "2048", g4, fs("ext4")) // mounted
	unit("sda/sda2", "8:2", "9000000", g4, fs("xfs"))
	unit("sda/sda3", "8:3", "18000000", g4, "") // unknown content behind XFS
	unit("sda/sda4", "8:4", "27000000", g4, fs("ntfs"))
	unit("sda/sda5", "8:5", "36000000", g4, fs("vfat")+"E:ID_PART_ENTRY_TYPE="+efiPart+"\n")
	unit("sda/sda6", "8:6", "45000000", "2048", "") // BIOS boot
	unit("sda/sda7", "8:7", "54000000", g4, "E:ID_FS_USAGE=raid\nE:ID_FS_TYPE=LVM2_member\n")
	unit("sda/sda8", "8:8", "63000000", g4, "E:ID_FS_TYPE=ext4\nE:ID_FS_UUID=in-fstab\n")
	unit("sda/sda9", "8:9", "72000000", g4, fs("ntfs")) // open
	unit("sdb", "8:16", "", g4, "E:ID_PART_TABLE_TYPE=dos\nE:ID_SERIAL=b\n")
	unit("sdb/sdb1", "8:17", "2048", g4, fs("ext4"))
	unit("sdb/sdb5", "8:21", "9000000", g4, fs("ext3"))
	list := func() map[string]freePart {
		out := map[string]freePart{}
		for _, p := range freeParts(filepath.Join(root, "block"), filepath.Join(root, "udev"), "25 1 8:1 / / rw - ext4 /dev/root rw\n", "", []byte("UUID=in-fstab /x ext4 defaults 0 2\n"), map[string]string{"8:9": "qemu"}) {
			out[p.Name] = p
		}
		return out
	}
	was, got := list(), map[string]string{}
	for n, p := range was {
		got[n] = p.Before
	}
	// Only GPT, and only behind one that can grow.
	want := map[string]string{"sda2": "sda1", "sda3": "sda2", "sda4": "", "sdb1": "", "sdb5": ""}
	if a, b := string(mustJSON(got)), string(mustJSON(want)); a != b {
		t.Errorf("\ngot  %s\nwant %s", a, b)
	}
	unit("sda/sda2", "8:2", "9000000", g4, fs("btrfs"))
	if list()["sda2"].Content == was["sda2"].Content {
		t.Error("the content is not told apart")
	}
}

func partEnv(t *testing.T) (*Env, *executor.DryRun, freePart, string, map[string]bool, *string) {
	env, _, mount, dr, fail := prepareEnv(t)
	if err := os.WriteFile(filepath.Join(devDir, "sdb2"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	old := kernelSees
	t.Cleanup(func() { kernelSees = old })
	kernelSees = func(string, partTable, string) bool { return !fail["kernel"] }
	respond := dr.Responder
	const one, two, three = `{"node":"/dev/sdb1","start":1,"size":5,"uuid":"a"}`, `{"node":"/dev/sdb2","start":6,"size":5,"uuid":"b"}`, `{"node":"/dev/sdb3","start":11,"size":5,"uuid":"c"}`
	parts := one + "," + two + "," + three
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		all := c.String()
		switch {
		case fail["delete"] && strings.Contains(all, "--delete"):
			parts = one
			return executor.Result{}, nil
		case strings.Contains(all, "sfdisk --json"):
			return executor.Result{Stdout: `{"partitiontable":{"label":"gpt","partitions":[` + parts + `]}}`}, nil
		case strings.Contains(all, "sfdisk --dump"):
			return executor.Result{Stdout: "label: gpt\n"}, nil
		case c.Name == "sfdisk" && strings.Contains(all, "--delete"):
			parts = one + "," + three
		case c.Name == "blkid":
			return executor.Result{Stdout: "ABCD-1234\n"}, nil
		}
		return respond(c)
	}
	return env, dr, freePart{Name: "sdb2", Disk: "sdb", gpt: true, Before: "sdb1"}, mount, fail, &parts
}

func TestOnePartitionIsFormatted(t *testing.T) {
	oldRoot := kernelRoot
	t.Cleanup(func() { kernelRoot = oldRoot })
	kernelRoot = t.TempDir()
	ok := func() error { return nil }
	for typ, want := range map[string][2]string{"ext4": {"mkfs.ext4", "ext4\tdefaults,nofail\t0\t2"}, "xfs": {"mkfs.xfs", "xfs\tdefaults,nofail\t0\t0"}, "exfat": {"mkfs.exfat", "exfat\tdefaults,nofail,nosuid,nodev,umask=0027\t0\t0"}} {
		env, dr, part, mount, _, _ := partEnv(t)
		if _, err := formatPart(context.Background(), env, part, typ, mount, ok); err != nil {
			t.Fatal(typ, err)
		}
		tab := read2(t, env.Cfg.Fstab)
		if !calledWith(dr, want[0]) || !strings.Contains(tab, "\t"+mount+"\t"+want[1]) || typ == "exfat" && !strings.Contains(tab, "UUID=ABCD-1234") {
			t.Errorf("%s: %q %v", typ, tab, dr.Calls())
		}
		for _, c := range dr.Calls() {
			if strings.Contains(c.String(), "--force") || strings.Contains(c.String(), " -f ") || c.Name == "sfdisk" && c.Args[0] != "--json" && !strings.Contains(c.String(), "--no-reread") {
				t.Errorf("%s", c)
			}
		}
	}
	env, dr, part, mount, fail, _ := partEnv(t)
	fail["kernel"] = true // deleted from the table, still in the kernel
	if _, err := formatPart(context.Background(), env, part, "ext4", mount, ok); err == nil || calledWith(dr, "wipefs") {
		t.Errorf("not in the table: %v", err)
	}
	fail["kernel"] = false
	if _, err := formatPart(context.Background(), env, part, "ext4", mount, func() error { return protocol.Conflict("another") }); err == nil || calledWith(dr, "wipefs") || calledWith(dr, "mkfs") {
		t.Errorf("another by now: %v %v", err, dr.Calls())
	}
}

func TestOnePartitionIsDeleted(t *testing.T) {
	env, dr, part, _, _, _ := partEnv(t)
	if _, err := dropPart(context.Background(), env, part); err != nil {
		t.Fatal(err)
	}
	if !calledWith(dr, "sfdisk "+strings.Join(inUseTable, " ")+" --delete -- "+filepath.Join(devDir, "sdb")+" 2") || !calledWith(dr, "partx --delete --nr 2") {
		t.Errorf("%v", dr.Calls())
	}
	if kept, _ := filepath.Glob(filepath.Join(env.Cfg.StateDir, "partitions", "sdb-*")); len(kept) != 1 {
		t.Error("the table was not kept")
	}

	env, dr, part, _, fail, _ := partEnv(t)
	fail["delete"] = true // more is gone than should be
	_, err := dropPart(context.Background(), env, part)
	if err == nil || !strings.Contains(err.Error(), "is as it was") || calledWith(dr, "partx") {
		t.Errorf("%v %v", err, dr.Calls())
	}

	was := partTable{Label: "gpt", Parts: []tablePart{{"/dev/sdb1", 1, 5, "x", "a"}, {"/dev/sdb2", 6, 5, "x", "b"}}}
	moved := partTable{Label: "gpt", Parts: []tablePart{{"/dev/sdb1", 1, 6, "x", "a"}}}
	if onlyWithout(was, moved, "sdb", 2) || onlyWithout(was, was, "sdb", 2) || onlyWithout(was, partTable{Label: "gpt", Parts: was.Parts[:1]}, "sdb", 3) {
		t.Error("another change passes")
	}
	if errors.Is(err, context.Canceled) {
		t.Error(err)
	}
}

func TestAKernelWithoutTheFilesystemIsSaid(t *testing.T) {
	env, dr := testEnv(t)
	old := kernelRoot
	t.Cleanup(func() { kernelRoot = old })
	kernelRoot = t.TempDir()
	dir := filepath.Join(kernelRoot, sysText("/proc/sys/kernel/osrelease"))
	_ = os.MkdirAll(dir, 0o755)
	_ = os.WriteFile(filepath.Join(dir, "modules.dep"), []byte("kernel/fs/xyz/xyz.ko.xz:\n"), 0o644)
	if err := ensureFS(context.Background(), env, "nofs"); code(err) != protocol.CodeConflict || calledWith(dr, "apt-get") {
		t.Errorf("%v %v", err, dr.Calls())
	}
	if err := ensureFS(context.Background(), env, "xyz"); err != nil || !calledWith(dr, "apt-get install") {
		t.Errorf("%v %v", err, dr.Calls())
	}
}

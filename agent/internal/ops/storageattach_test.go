package ops

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

func TestDisksWithDataAreFound(t *testing.T) {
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
		write(filepath.Join(root, "udev", "b"+dev), udev)
		if strings.Contains(dir, "/") {
			write(filepath.Join(root, "block", dir, "partition"), "1\n")
		}
	}
	fs := func(typ, uuid string) string {
		return "E:ID_SERIAL=S\nE:ID_FS_USAGE=filesystem\nE:ID_FS_TYPE=" + typ + "\nE:ID_FS_UUID=" + uuid + "\nE:ID_FS_LABEL=L_" + uuid + "\n"
	}
	unit("sda", "8:0", "E:ID_PART_TABLE_TYPE=gpt\n")
	unit("sda/sda1", "8:1", fs("ext4", "root-1"))                                          // mounted
	unit("sda/sda2", "8:2", "E:ID_FS_USAGE=other\nE:ID_FS_TYPE=swap\nE:ID_FS_UUID=sw-1\n") // swap
	unit("sda/sda3", "8:3", fs("vfat", "AAAA-BBBB")+"E:ID_PART_ENTRY_TYPE="+efiPart+"\n")
	unit("sdb", "8:16", "E:ID_PART_TABLE_TYPE=gpt\n")
	unit("sdb/sdb1", "8:17", fs("ext4", "backup-1"))
	unit("sdb/sdb2", "8:18", fs("ext4", "in-fstab"))
	unit("sdb/sdb3", "8:19", fs("ext4", "by-label"))
	unit("sdc", "8:32", fs("ntfs", "0123ABCD"))
	unit("sdd", "8:48", "E:ID_FS_USAGE=crypto\nE:ID_FS_TYPE=crypto_LUKS\nE:ID_FS_UUID=lu-ks\n")
	unit("sde", "8:64", "E:ID_FS_USAGE=raid\nE:ID_FS_TYPE=LVM2_member\nE:ID_FS_UUID=pv-1\n")
	unit("sdf", "8:80", "E:ID_FS_USAGE=raid\nE:ID_FS_TYPE=linux_raid_member\nE:ID_FS_UUID=md-1\n")
	unit("sdg", "8:96", fs("xfs", "clone"))
	unit("sdh", "8:112", fs("xfs", "clone"))
	unit("sdi", "8:128", fs("zfs_member", "zz-zz"))
	unit("sdj", "8:144", fs("xfs", "held"))
	_ = os.MkdirAll(filepath.Join(root, "block/sdj/holders/dm-0"), 0o755)
	unit("sdk", "8:160", "E:ID_MODEL=blank\n")
	unit("sdl", "8:176", fs("ext4", "root-1")) // a clone of the system disk

	tab := []byte("UUID=in-fstab /x ext4 defaults 0 2\nLABEL=L_by-label /y ext4 defaults 0 2\n# UUID=backup-1 /old ext4 defaults 0 2\n")
	got := map[string]string{}
	for _, d := range foundDisks(filepath.Join(root, "block"), filepath.Join(root, "udev"), "/dev/sda1 / ext4 rw 0 0\n", tab) {
		got[d.Name] = d.Why
		if d.Name == "sdb1" && (d.Size != 4*gib || d.UUID != "backup-1" || d.Label != "L_backup-1" || d.Serial != "S") {
			t.Errorf("%+v", d)
		}
	}
	want := map[string]string{"sdb1": "", "sdc": "", "sdd": "encrypted", "sde": "lvm", "sdf": "raid", "sdg": "twice", "sdh": "twice", "sdi": "type", "sdl": "twice"}
	if a, b := string(mustJSON(got)), string(mustJSON(want)); a != b {
		t.Errorf("\ngot  %s\nwant %s", a, b)
	}
}

func TestADiskWithDataIsMountedAsItIs(t *testing.T) {
	env, _, mount, dr, fail := prepareEnv(t)
	old := currentFound
	t.Cleanup(func() { currentFound = old })
	found := foundDisk{Name: "sdb", Type: "ext4", UUID: "backup-1", Size: 5}
	currentFound = func([]byte) []foundDisk { return []foundDisk{found} }
	before := read2(t, env.Cfg.Fstab)

	refused := func(name string, uuid string, size int64) {
		t.Helper()
		if _, err := attachDisk(context.Background(), env, "sdb", uuid, size, mount); err == nil {
			t.Errorf("%s: no error", name)
		}
		if read2(t, env.Cfg.Fstab) != before || fsx.Exists(filepath.Join(mount, ".")) && name != "used folder" {
			t.Errorf("%s: something stayed: %q", name, read2(t, env.Cfg.Fstab))
		}
	}
	refused("another disk by now", "backup-2", 5)
	refused("another size", "backup-1", 6)
	found.Why = "twice"
	refused("a clone", "backup-1", 5)
	found.Why = ""
	fail["start"] = true
	refused("damaged", "backup-1", 5)
	fail["start"] = false
	_ = os.MkdirAll(filepath.Join(mount, "mine"), 0o755)
	refused("used folder", "backup-1", 5)
	_ = os.RemoveAll(mount)

	if _, err := attachDisk(context.Background(), env, "sdb", "backup-1", 5, mount); err != nil {
		t.Fatal(err)
	}
	if want := before + "UUID=backup-1\t" + mount + "\text4\tdefaults,nofail,nosuid,nodev\t0\t2\n"; read2(t, env.Cfg.Fstab) != want {
		t.Errorf("fstab: %q", read2(t, env.Cfg.Fstab))
	}
	if calledWith(dr, "mkfs") || calledWith(dr, "wipefs") {
		t.Errorf("the disk was written to: %v", dr.Calls())
	}
	if l := string(withFilesystem(nil, "u", "/data", "ntfs", "network")); l != "UUID=u\t/data\tntfs3\tdefaults,nofail,nosuid,nodev,umask=0027,_netdev\t0\t0\n" {
		t.Errorf("%q", l)
	}
	for _, raw := range []string{`{"name":"../sdb","uuid":"backup-1","mount":"/data"}`, `{"name":"sdb","uuid":"a b","mount":"/data"}`, `{"name":"sdb","uuid":"backup-1","mount":"/etc/x"}`} {
		if _, err := storageAttach(context.Background(), env, json.RawMessage(raw)); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%s: %v", raw, err)
		}
	}
}

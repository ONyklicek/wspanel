package ops

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

func TestTheBindLineInFstab(t *testing.T) {
	old := "UUID=abc / ext4 defaults 0 1\n# /srv/x /var/backups/wspanel none bind 0 0\n/srv/backups/wspanel-games /var/backups/wspanel-games none bind 0 0\n"
	on := withBind([]byte(old), "/var/backups/wspanel", "/data/backups/wspanel")
	if string(on) != old+"/data/backups/wspanel\t/var/backups/wspanel\tnone\tbind,nofail,x-systemd.requires-mounts-for=/data/backups/wspanel\t0\t0\n" {
		t.Errorf("%s", on)
	}
	if f := boundFrom(on, "/var/backups/wspanel"); f != "/data/backups/wspanel" {
		t.Error(f)
	}
	if f := boundFrom([]byte(old), "/var/backups/wspanel"); f != "" {
		t.Errorf("a comment was read: %s", f)
	}
	if off := withBind(on, "/var/backups/wspanel", ""); string(off) != old {
		t.Errorf("%s", off)
	}
	if u := mountUnitName("/var/backups/wspanel-games"); u != `var-backups-wspanel\x2dgames.mount` {
		t.Error(u)
	}
}

func TestDisksThatCanTakeBackups(t *testing.T) {
	for _, c := range []struct {
		mount, typ string
		permanent  bool
		want       string
	}{{"/srv", "ext4", true, ""}, {"/mnt/data", "xfs", true, ""}, {"/", "ext4", true, "system"}, {"/var", "ext4", true, "system"}, {"/var/lib/mysql", "ext4", true, "system"},
		{"/srv/sites", "ext4", true, "system"}, {"/mnt/usb", "vfat", true, "type"}, {"/mnt/usb", "ext4", false, "temporary"}, {"/mnt/my disk", "ext4", true, "system"}} {
		if got := whyNotDisk(c.mount, c.typ, c.permanent); got != c.want {
			t.Errorf("%s %s: %q, want %q", c.mount, c.typ, got, c.want)
		}
	}
}

func TestBlankDisksAreToldFromUsedOnes(t *testing.T) {
	root := t.TempDir()
	disk := func(name, dev, udev string, more ...string) {
		dir := filepath.Join(root, "block", name)
		for _, d := range append([]string{"holders", "device"}, more...) {
			if err := os.MkdirAll(filepath.Join(dir, d), 0o755); err != nil {
				t.Fatal(err)
			}
		}
		_ = os.MkdirAll(filepath.Join(root, "udev"), 0o755)
		for f, b := range map[string]string{"size": "8388608\n", "dev": dev + "\n", "removable": "0\n", "ro": "0\n", "device/model": "WD Red \n"} {
			if err := os.WriteFile(filepath.Join(dir, f), []byte(b), 0o644); err != nil {
				t.Fatal(err)
			}
		}
		if udev != "" {
			if err := os.WriteFile(filepath.Join(root, "udev", "b"+dev), []byte(udev), 0o644); err != nil {
				t.Fatal(err)
			}
		}
	}
	disk("sda", "8:0", "E:ID_PART_TABLE_TYPE=gpt\n")
	disk("sdb", "8:16", "E:ID_MODEL=WD\nE:ID_SERIAL=WD_1\n")
	disk("sdc", "8:32", "E:ID_FS_TYPE=ext4\n")
	disk("sdd", "8:48", "E:ID_MODEL=WD\n", "holders/md0")
	disk("sde", "8:64", "") // udev knows nothing: not called blank
	disk("sdf", "8:80", "E:ID_MODEL=WD\n")
	disk("mmcblk0", "179:0", "E:ID_NAME=SD\n") // storage.prepare would refuse it
	disk("dm-0", "253:0", "E:DM_NAME=x\n")
	got := blankDisks(filepath.Join(root, "block"), filepath.Join(root, "udev"), "/dev/sdf /mnt/x ext4 rw 0 0\n")
	if len(got) != 1 || got[0] != (blankDisk{Name: "sdb", Size: 4 * gib, Model: "WD Red", Serial: "WD_1"}) {
		t.Errorf("%+v", got)
	}
}

// moveEnv: systemd's bind mount is played by a symlink (the same folder under
// both paths, as with a real one).
func moveEnv(t *testing.T) (*Env, storagePlace, *bool) {
	t.Helper()
	env, dr := testEnv(t)
	root := t.TempDir()
	env.Cfg.DryRun = false
	env.Cfg.BackupDir, env.Cfg.GameBackupDir = filepath.Join(root, "var/backups/wspanel"), ""
	place := storagePlaces(env)[0]
	for _, d := range []string{env.Cfg.StateDir, filepath.Join(place.Path, "mariadb/shop"), filepath.Dir(env.Cfg.Fstab)} {
		if err := os.MkdirAll(d, 0o750); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(env.Cfg.Fstab, []byte("UUID=abc / ext4 defaults 0 1\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(place.Path, "mariadb/shop/shop-1.sql.gz")
	if err := os.WriteFile(file, []byte("dump"), 0o640); err != nil {
		t.Fatal(err)
	}
	when := time.Date(2026, 12, 1, 3, 0, 0, 0, time.UTC)
	if err := os.Chtimes(file, when, when); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("shop-1.sql.gz", filepath.Join(place.Path, "mariadb/shop/last")); err != nil {
		t.Fatal(err)
	}
	broken := false
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name != "systemctl" || len(c.Args) != 2 {
			return executor.Result{}, nil
		}
		if c.Args[1] != mountUnitName(place.Path) {
			t.Errorf("unit %s", c.Args[1])
		}
		tab, _ := os.ReadFile(env.Cfg.Fstab)
		from := boundFrom(tab, place.Path)
		switch c.Args[0] {
		case "start":
			if broken {
				return executor.Result{ExitCode: 1}, errors.New("mount failed")
			}
			if from != "" && !sameFolder(from, place.Path) {
				if err := os.Remove(place.Path); err != nil {
					t.Error(err)
				}
				if err := os.Symlink(from, place.Path); err != nil {
					t.Error(err)
				}
			}
		case "stop":
			if fi, err := os.Lstat(place.Path); err == nil && fi.Mode()&os.ModeSymlink != 0 {
				_ = os.Remove(place.Path)
				_ = os.Mkdir(place.Path, 0o750)
			}
		}
		return executor.Result{}, nil
	}
	return env, place, &broken
}

func checkMoved(t *testing.T, place storagePlace) {
	t.Helper()
	file := filepath.Join(place.Path, "mariadb/shop/shop-1.sql.gz")
	fi, err := os.Stat(file)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(file)
	if string(b) != "dump" || fi.Mode().Perm() != 0o640 || !fi.ModTime().Equal(time.Date(2026, 12, 1, 3, 0, 0, 0, time.UTC)) {
		t.Errorf("%q %v %v", b, fi.Mode(), fi.ModTime())
	}
	if l, _ := os.Readlink(filepath.Join(place.Path, "mariadb/shop/last")); l != "shop-1.sql.gz" {
		t.Errorf("the link: %q", l)
	}
	for _, p := range []string{place.Path + movedAside, place.Path + movedBack, filepath.Join(place.Path, movingMark)} {
		if fsx.Exists(p) {
			t.Errorf("%s was left", p)
		}
	}
}

func TestBackupsMoveToAnotherDiskAndBack(t *testing.T) {
	env, place, _ := moveEnv(t)
	ctx := context.Background()
	one, two := filepath.Join(t.TempDir(), "backups/wspanel"), filepath.Join(t.TempDir(), "backups/wspanel")
	for _, target := range []string{one, two, ""} {
		if _, err := movePlace(ctx, env, place, target); err != nil {
			t.Fatalf("to %q: %v", target, err)
		}
		checkMoved(t, place)
		if f := boundFrom([]byte(read2(t, env.Cfg.Fstab)), place.Path); f != target {
			t.Errorf("fstab: %q, want %q", f, target)
		}
		if target != "" && !sameFolder(target, place.Path) {
			t.Errorf("%s is not connected", target)
		}
	}
	if fsx.Exists(one) || fsx.Exists(two) {
		t.Error("the originals were left")
	}
	if f := read2(t, env.Cfg.Fstab); f != "UUID=abc / ext4 defaults 0 1\n" {
		t.Errorf("fstab: %s", f)
	}
}

func TestAMoveThatFailsLeavesTheBackupsWhereTheyWere(t *testing.T) {
	env, place, broken := moveEnv(t)
	*broken = true
	target := filepath.Join(t.TempDir(), "backups/wspanel")
	if _, err := movePlace(context.Background(), env, place, target); err == nil {
		t.Fatal("no error")
	}
	checkMoved(t, place)
	if fsx.Exists(target) || read2(t, env.Cfg.Fstab) != "UUID=abc / ext4 defaults 0 1\n" {
		t.Error("the copy or the fstab line was left")
	}
	// A folder with someone's files is not taken over, nor deleted.
	*broken = false
	if err := os.MkdirAll(target, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(target, "mine"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := movePlace(context.Background(), env, place, target); code(err) != protocol.CodeConflict {
		t.Errorf("%v", err)
	}
	if !fsx.Exists(filepath.Join(target, "mine")) {
		t.Error("someone's file was deleted")
	}
	checkMoved(t, place)
}

func TestTheSecondPassTakesWhatChanged(t *testing.T) {
	src, dst := t.TempDir(), t.TempDir()
	put := func(name, data string) {
		if err := os.WriteFile(filepath.Join(src, name), []byte(data), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	put("old", "1")
	put("grows", "1")
	if err := copyTree(context.Background(), src, dst, false); err != nil {
		t.Fatal(err)
	}
	put("grows", "12")
	put("new", "3")
	if err := os.Remove(filepath.Join(src, "old")); err != nil {
		t.Fatal(err)
	}
	if err := copyTree(context.Background(), src, dst, false); err != nil {
		t.Fatal(err)
	}
	if fsx.Exists(filepath.Join(dst, "old")) || read2(t, filepath.Join(dst, "grows")) != "12" || read2(t, filepath.Join(dst, "new")) != "3" {
		t.Error("the copy differs")
	}
}

func TestBackupsAreRefusedWithoutTheirDisk(t *testing.T) {
	env, place, _ := moveEnv(t)
	tab := withBind(nil, place.Path, filepath.Join(t.TempDir(), "gone"))
	if err := os.WriteFile(env.Cfg.Fstab, tab, 0o644); err != nil {
		t.Fatal(err)
	}
	if done, err := useBackups(context.Background(), env, "game_backups"); err != nil {
		t.Errorf("the games' backups are elsewhere: %v", err)
	} else {
		done()
	}
	if _, err := useBackups(context.Background(), env, "backups"); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "not connected") {
		t.Errorf("%v", err)
	}
}

func TestAMoveWaitsForABackup(t *testing.T) {
	env, _, _ := moveEnv(t)
	done, err := useBackups(context.Background(), env, "backups")
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 50*time.Millisecond)
	defer cancel()
	if _, err := backupLock(ctx, env, syscall.LOCK_EX); code(err) != protocol.CodeConflict {
		t.Errorf("the lock was given: %v", err)
	}
	done()
	free, err := backupLock(context.Background(), env, syscall.LOCK_EX)
	if err != nil {
		t.Fatal(err)
	}
	free()
}

func TestABackupLeavesRoomOnTheDisk(t *testing.T) {
	for total, want := range map[int64]int64{2 * gib: gib / 2, 12 * gib: 12 * gib / 10, 79 * gib: 79 * gib / 10, 500 * gib: 10 * gib} {
		if got := diskReserve(total); got != want {
			t.Errorf("%d: %d, want %d", total>>30, got, want)
		}
	}
	env, place, _ := moveEnv(t)
	ran := false
	_, err := inBackupRoom(context.Background(), env, place.Path, 1<<60, func(context.Context) (int, error) { ran = true; return 0, nil })
	if code(err) != protocol.CodeConflict || ran {
		t.Errorf("a backup larger than the disk: %v, ran %v", err, ran)
	}
	free := 5 * gib
	ctx, cancel := watchRoom(context.Background(), "/x", time.Millisecond, func(string) (int64, int64, error) { free -= gib; return 40 * gib, free, nil })
	defer cancel(nil)
	select {
	case <-ctx.Done():
	case <-time.After(5 * time.Second):
		t.Fatal("the backup was not stopped")
	}
	if code(context.Cause(ctx)) != protocol.CodeConflict {
		t.Errorf("%v", context.Cause(ctx))
	}
}

func TestWhoseBackupsAnOperationWorksWith(t *testing.T) {
	for _, c := range [][3]string{{"offsite.fetch", `{"game":3,"file":"x"}`, "game_backups"}, {"offsite.upload", `{"domain":"shop.cz","file":"x"}`, "backups"},
		{"game.backup", `{"id":3}`, "game_backups"}, {"db.backup", `{"game":3}`, "backups"}, {"offsite.fetch", `{`, "backups"}} {
		if got := backupKind(c[0], []byte(c[1])); got != c[2] {
			t.Errorf("%s %s: %s", c[0], c[1], got)
		}
	}
}

func TestAPromotionDoesNotNeedTheDiskWithTheBackups(t *testing.T) {
	env, place, _ := moveEnv(t)
	for _, gone := range []bool{false, true} {
		if gone {
			if err := os.WriteFile(env.Cfg.Fstab, withBind(nil, place.Path, filepath.Join(t.TempDir(), "gone")), 0o644); err != nil {
				t.Fatal(err)
			}
		}
		st := siteState{Domain: "old.cz"}
		if err := saveSiteState(env, st); err != nil {
			t.Fatal(err)
		}
		pruneStaleSites(context.Background(), env, nil, &RestoreReport{})
		where, other := filepath.Join(place.Path, "mirror"), mirrorDir(env)
		if gone {
			where, other = other, where
		}
		found, _ := filepath.Glob(filepath.Join(where, "stale-sites-*", "old.cz", "0-*"))
		if len(found) != 1 || fsx.Exists(siteStatePath(env.Cfg, "old.cz")) {
			t.Errorf("gone %v: %v (the other place %s)", gone, found, other)
		}
	}
}

func TestNobodyElseGetsAFolderWithMovedBackups(t *testing.T) {
	env, _, _ := backupEnv(t)
	place := storagePlaces(env)[0]
	refused := func(when, path string, want bool) {
		t.Helper()
		_, err := call(t, env, siteMountChange, map[string]any{"domain": "app.example.com", "action": "add", "take_over": true, "mount": map[string]any{"name": "data", "type": "local", "path": path}})
		if (code(err) == protocol.CodeConflict) != want || !want && err != nil {
			t.Errorf("%s, a site and %s: %v", when, path, err)
		}
		if err == nil {
			if _, err := call(t, env, siteMountChange, map[string]any{"domain": "app.example.com", "action": "remove", "mount": map[string]any{"name": "data"}}); err != nil {
				t.Fatal(err)
			}
		}
		if err := (offsiteConfig{Type: "local", Path: path}).validateLocal(env); (code(err) == protocol.CodeConflict) != want || !want && err != nil {
			t.Errorf("%s, the storage and %s: %v", when, path, err)
		}
	}
	folder := "/mnt/data/backups/wspanel"
	refused("before", folder, false)

	setMoving(folder)
	defer setMoving()
	refused("during the move", folder, true)
	setMoving()
	refused("after a move that failed", folder, false)

	if err := os.MkdirAll(filepath.Dir(env.Cfg.Fstab), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(env.Cfg.Fstab, withBind(nil, place.Path, folder), 0o644); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{folder, folder + "/sites", "/mnt/data/backups", "/mnt/data"} {
		refused("moved", p, true)
	}
	refused("moved", "/mnt/data/web", false)
	refused("moved", folder+"-2", false)
}

func TestAFolderTakenDuringTheCopyIsNotSwitchedTo(t *testing.T) {
	env, place, _ := moveEnv(t)
	target := filepath.Join(t.TempDir(), "backups/wspanel")
	if err := saveSiteState(env, siteState{Domain: "shop.cz", Mode: "classic", Mounts: []siteMount{{Name: "data", Type: "local", Path: filepath.Dir(target)}}}); err != nil {
		t.Fatal(err)
	}
	if _, err := movePlace(context.Background(), env, place, target); code(err) != protocol.CodeConflict {
		t.Fatalf("%v", err)
	}
	checkMoved(t, place)
	if read2(t, env.Cfg.Fstab) != "UUID=abc / ext4 defaults 0 1\n" {
		t.Error("the fstab line was written")
	}
}

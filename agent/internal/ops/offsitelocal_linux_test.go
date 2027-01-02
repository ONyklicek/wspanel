package ops

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

// With a real disk: root on Linux and WSPANEL_TEST_DISK=<device or image with
// ext4> (a privileged container will do). Skipped otherwise.
func TestTheBackupDiskMustBeMounted(t *testing.T) {
	dev := os.Getenv("WSPANEL_TEST_DISK")
	if dev == "" || os.Getuid() != 0 {
		t.Skip("needs root and WSPANEL_TEST_DISK")
	}
	env, _, _ := backupEnv(t)
	env.Cfg.DryRun = false
	const mnt = "/mnt/wspanel-test"
	if err := os.MkdirAll(mnt, 0o755); err != nil {
		t.Fatal(err)
	}
	run := func(name string, args ...string) {
		t.Helper()
		if out, err := exec.Command(name, args...).CombinedOutput(); err != nil {
			t.Fatalf("%s %v: %v %s", name, args, err, out)
		}
	}
	set := func(p string) error {
		_, err := call(t, env, offsiteSet, map[string]any{"enabled": true, "type": "local", "path": p, "keep_days": 7})
		return err
	}
	if err := set(mnt + "/backups"); err == nil || !strings.Contains(err.Error(), "system disk") {
		t.Fatalf("the system disk was accepted: %v", err)
	}
	if _, err := os.Stat(mnt + "/backups"); !os.IsNotExist(err) {
		t.Fatal("a folder was made on the system disk")
	}
	run("mount", dev, mnt)
	mounted := true
	defer func() {
		if mounted {
			_ = exec.Command("umount", mnt).Run()
		}
	}()
	if err := set(mnt + "/backups"); err != nil {
		t.Fatal(err)
	}
	if c := loadOffsite(env, storeMain); c.Root != mnt {
		t.Fatalf("%+v", c)
	}
	if fi, _ := os.Stat(mnt + "/backups"); fi.Mode().Perm() != 0o700 {
		t.Fatal(fi.Mode())
	}
	out, err := browseDisks(env, localDisks(env), mnt)
	if err != nil {
		t.Fatal(err)
	}
	if taken := out.(map[string]any)["taken"].([]takenFolder); len(taken) != 1 || taken[0].Name != "backups" {
		t.Fatalf("%+v", out)
	}
	tgt := siteTarget(env, "app.example.com")
	file := "app.example.com-20261227T100000Z.tar.gz"
	if !tgt.match(file) {
		t.Fatal("the test's file name")
	}
	if err := os.MkdirAll(tgt.local, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(tgt.local, file), []byte("backup"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := copyOffsite(context.Background(), env, tgt, file); err != nil {
		t.Fatal(err)
	}

	// Unmounted, with a folder of the same name left on the system disk.
	run("umount", mnt)
	mounted = false
	if err := os.MkdirAll(mnt+"/backups", 0o700); err != nil {
		t.Fatal(err)
	}
	defer os.RemoveAll(mnt)
	if _, err := copyOffsite(context.Background(), env, tgt, file); err == nil || !strings.Contains(err.Error(), "is not mounted") {
		t.Fatalf("copied without the disk: %v", err)
	}
	if left, _ := os.ReadDir(mnt + "/backups"); len(left) != 0 {
		t.Fatal("written to the system disk")
	}

	run("mount", dev, mnt)
	mounted = true
	if _, err := copyOffsite(context.Background(), env, tgt, file); err != nil {
		t.Fatal("after mounting again:", err)
	}
	_ = exec.Command("umount", mnt).Run()
	mounted = false
}

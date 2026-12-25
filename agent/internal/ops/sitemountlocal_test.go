package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestALocalDiskIsBoundAndOnlyWhereItsDiskIs(t *testing.T) {
	env, _ := testEnv(t)
	for _, d := range []string{"a.example.com", "b.example.com"} {
		if _, err := call(t, env, siteCreate, map[string]string{"domain": d, "framework": "laravel", "php_version": "8.4"}); err != nil {
			t.Fatal(err)
		}
	}
	add := func(domain, name, path string) error {
		_, err := call(t, env, siteMountChange, map[string]any{"domain": domain, "action": "add", "mount": map[string]any{"name": name, "type": "local", "path": path}})
		return err
	}
	if err := add("a.example.com", "data", "/mnt/data/a/"); err != nil {
		t.Fatal(err)
	}
	unit := read2(t, filepath.Join(env.Cfg.SystemdDir, "wspanel-mount-web_a_example_com.data.service"))
	for _, want := range []string{
		`ExecStart=/usr/bin/mount -o bind,nosuid,nodev,noexec "/mnt/data/a" `,
		"ConditionPathIsMountPoint=/mnt/data\n", "ConditionPathIsDirectory=/mnt/data/a\n", // the other server of a mirror
		`-mount-bind "a.example.com/data"`, "WantedBy=multi-user.target",
	} {
		if !strings.Contains(unit, want) {
			t.Errorf("missing %q in\n%s", want, unit)
		}
	}
	if _, err := os.Stat(mountSecretFile(env, "web_a_example_com", "data")); !os.IsNotExist(err) {
		t.Error("a local disk has no login")
	}
	// Each site a folder of its own; never the system's or the sites'.
	for _, p := range []string{"/mnt/data/a", "/mnt/data/a/sub", "/mnt/data", "/etc/x", "/srv", "/", env.Cfg.SitesRoot + "/b", "/mnt/../etc", "relative", "/mnt/a b"} {
		if err := add("b.example.com", "data", p); err == nil {
			t.Errorf("%s was accepted", p)
		}
	}
	if err := add("b.example.com", "data", "/mnt/data/b"); err != nil {
		t.Error(err)
	}
}

func TestForeignFilesInALocalFolderAreNoticed(t *testing.T) {
	dir := t.TempDir()
	if foreign, err := foreignContent(dir, 12345); err != nil || foreign {
		t.Errorf("empty: %v %v", foreign, err)
	}
	if err := os.Mkdir(filepath.Join(dir, "lost+found"), 0o700); err != nil {
		t.Fatal(err)
	}
	if foreign, _ := foreignContent(dir, 12345); foreign {
		t.Error("lost+found is the filesystem's")
	}
	if err := os.WriteFile(filepath.Join(dir, "photo.jpg"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if foreign, _ := foreignContent(dir, 12345); !foreign {
		t.Error("another user's file was not noticed")
	}
	if foreign, _ := foreignContent(dir, os.Getuid()); foreign {
		t.Error("the site's own file is not foreign")
	}
}

// The client's group is shared by its sites: none may read another's disk.
func TestALocalFolderIsClosedToTheClientsOtherSites(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "web")
	if err := os.Mkdir(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(dir, 0o775); err != nil {
		t.Fatal(err)
	}
	if err := giveFolder(dir, os.Getuid(), os.Getgid()); err != nil {
		t.Fatal(err)
	}
	fi, err := os.Stat(dir)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode().Perm() != 0o700 {
		t.Fatalf("mode %o, want 700", fi.Mode().Perm())
	}
}

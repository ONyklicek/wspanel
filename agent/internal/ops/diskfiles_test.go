package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/fileop"
	"wspanel/agent/internal/protocol"
)

func diskFixture(t *testing.T) (*Env, []fsInfo, string, func(diskFilesParams) (map[string]any, error)) {
	t.Helper()
	env, _ := testEnv(t)
	disk, err := filepath.EvalSymlinks(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	for p, body := range map[string]string{
		"films/a.txt": "aaaa", "films/old/b.txt": "bb", "web/index.html": "x",
		dataFolder + "/mysql/secret": "s", "copies/sites/x.tar.gz": "s",
	} {
		_ = os.MkdirAll(filepath.Join(disk, filepath.Dir(p)), 0o755)
		if err := os.WriteFile(filepath.Join(disk, p), []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.MkdirAll(env.Cfg.StateDir, 0o700)
	if err := os.WriteFile(offsitePath(env, storeMain), []byte(`{"enabled":true,"type":"local","path":"`+disk+`/copies"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	disks := []fsInfo{{Mount: disk}}
	return env, disks, disk, func(p diskFilesParams) (map[string]any, error) {
		p.Disk = disk
		out, err := diskFilesOn(t.Context(), env, disks, p)
		m, _ := out.(map[string]any)
		return m, err
	}
}

func TestADiskIsBrowsedWithoutThePanelsFolders(t *testing.T) {
	_, _, disk, do := diskFixture(t)
	out, err := do(diskFilesParams{Action: "list"})
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, e := range out["entries"].([]fileop.Entry) {
		names = append(names, e.Name)
	}
	if strings.Join(names, ",") != "copies,films,web,"+dataFolder || strings.Join(out["locked"].([]string), ",") != "copies,"+dataFolder || out["writable"] != false {
		t.Errorf("%v %v", names, out)
	}
	// Links lead neither into the panel's folders nor off the disk.
	_ = os.Symlink(dataFolder, filepath.Join(disk, "way"))
	_ = os.Symlink("/etc", filepath.Join(disk, "films/etc"))
	_ = os.Symlink("../"+dataFolder+"/mysql/secret", filepath.Join(disk, "films/s.txt"))
	for _, p := range []string{dataFolder, dataFolder + "/mysql", "films/../" + dataFolder, "copies/sites", "way/mysql", "films/etc"} {
		if _, err := do(diskFilesParams{Action: "list", Path: p}); err == nil {
			t.Errorf("%s was opened", p)
		}
		if _, err := do(diskFilesParams{Action: "size", Path: p}); err == nil {
			t.Errorf("%s was measured", p)
		}
	}
	for _, p := range []string{dataFolder + "/mysql/secret", "copies/sites/x.tar.gz", "films/s.txt", "films/etc/hosts", "films"} {
		if _, err := do(diskFilesParams{Action: "download", Path: p}); err == nil {
			t.Errorf("%s was downloaded", p)
		}
	}
	if out, err := do(diskFilesParams{Action: "size", Path: "films"}); err != nil || out["size"] != int64(6) || out["files"] != 2 || out["partial"] != false {
		t.Errorf("%v %v", out, err)
	}
}

func TestOnlyDataDisksAreOpened(t *testing.T) {
	env, disks, disk, _ := diskFixture(t)
	for _, d := range []string{"/", "/etc", disk + "/films", ""} {
		if _, err := diskFilesOn(t.Context(), env, disks, diskFilesParams{Disk: d, Action: "list"}); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%q: %v", d, err)
		}
	}
}

func TestADiskIsWrittenToOnlyWhenSwitchedOn(t *testing.T) {
	env, disks, disk, do := diskFixture(t)
	if err := os.MkdirAll(env.Cfg.ArtifactDir, 0o700); err != nil {
		t.Fatal(err)
	}
	upload := func(path string, replace bool) error {
		name := "up-" + randomHex(16)
		if err := os.WriteFile(filepath.Join(env.Cfg.ArtifactDir, name), []byte("new"), 0o600); err != nil {
			t.Fatal(err)
		}
		_, err := do(diskFilesParams{Action: "upload", Path: path, Upload: name, Replace: replace})
		return err
	}
	_, mk := do(diskFilesParams{Action: "mkdir", Path: "new"})
	_, mv := do(diskFilesParams{Action: "rename", Path: "films", To: "movies"})
	_, rm := deleteDiskFile(env, disks, disk, "films")
	for _, err := range []error{mk, mv, rm, upload("films/c.txt", false)} {
		if code(err) != protocol.CodeForbidden {
			t.Errorf("%v", err)
		}
	}
	if _, err := setDiskWrite(env, disks, "/etc", true); err == nil {
		t.Error("the system disk was opened for writing")
	}
	if _, err := setDiskWrite(env, disks, disk, true); err != nil {
		t.Fatal(err)
	}

	if _, err := do(diskFilesParams{Action: "mkdir", Path: "films/new"}); err != nil {
		t.Error(err)
	}
	if err := upload("films/new/c.txt", false); err != nil {
		t.Error(err)
	}
	if err := upload("films/new/c.txt", false); code(err) != protocol.CodeConflict {
		t.Errorf("replaced without asking: %v", err)
	}
	if err := upload("films/new/c.txt", true); err != nil {
		t.Error(err)
	}
	if _, err := do(diskFilesParams{Action: "rename", Path: "films/new/c.txt", To: "web/c.txt"}); err != nil {
		t.Error(err)
	}
	if b, _ := os.ReadFile(filepath.Join(disk, "web/c.txt")); string(b) != "new" {
		t.Errorf("moved: %q", b)
	}
	// What is there is not written over, and a folder does not go into itself.
	for from, to := range map[string]string{"web/c.txt": "films/a.txt", "films": "films/old/films", "films/a.txt": dataFolder + "/a.txt", "web": "."} {
		if _, err := do(diskFilesParams{Action: "rename", Path: from, To: to}); err == nil {
			t.Errorf("%s moved to %s", from, to)
		}
	}
	// A link is removed, not what it points to.
	_ = os.Symlink("web", filepath.Join(disk, "link"))
	for _, p := range []string{"link", "films/old"} {
		if _, err := deleteDiskFile(env, disks, disk, p); err != nil {
			t.Error(err)
		}
	}
	if _, err := os.Stat(filepath.Join(disk, "web/c.txt")); err != nil {
		t.Error("the link's target went with it")
	}
	// The panel's own, a folder a site has, and whatever holds them.
	sites := diskFolders{own: []string{filepath.Join(disk, "films/deep/own")}, sites: map[string]string{filepath.Join(disk, "web/site"): "a.example.com"}}
	_ = os.MkdirAll(filepath.Join(disk, "films/deep/own"), 0o755)
	a := &diskAccess{env: env, mount: disk, used: sites}
	for _, p := range []string{"films", "films/deep/own", "FILMS/deep", "web", "web/site", "."} {
		if a.movable(p) == nil {
			t.Errorf("%s could be deleted", p)
		}
	}
	for _, p := range []string{dataFolder, "copies", dataFolder + "/mysql", "", "..", "missing"} {
		if _, err := deleteDiskFile(env, disks, disk, p); err == nil {
			t.Errorf("%q was deleted", p)
		}
	}
	if _, err := do(diskFilesParams{Action: "upload", Path: dataFolder, Replace: true}); err == nil {
		t.Error("the panel's folder was replaced")
	}
}

package ops

import (
	"bytes"
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/protocol"
)

func TestTheBackupFolderIsNeitherTheSystemsNorASites(t *testing.T) {
	env, _, _ := backupEnv(t)
	set := func(p string) error {
		_, err := call(t, env, offsiteSet, map[string]any{"enabled": false, "type": "local", "path": p, "keep_days": 7})
		return err
	}
	if _, err := call(t, env, siteMountChange, map[string]any{"domain": "app.example.com", "action": "add", "mount": map[string]any{"name": "data", "type": "local", "path": "/mnt/data/app"}}); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"", "relative", "/", "/mnt/../etc", "/etc/x", "/var/backups/x", "/home/x", env.Cfg.StateDir, "/mnt/data/app", "/mnt/data/app/sub", "/mnt/data"} {
		if set(p) == nil {
			t.Errorf("%q was accepted", p)
		}
	}
	if err := set("/mnt/data/backups/"); err != nil {
		t.Fatal(err)
	}
	if c := loadOffsite(env, storeMain); c.Type != "local" || c.Path != "/mnt/data/backups" {
		t.Fatalf("%+v", c)
	}
	// And no site gets the folder afterwards.
	_, err := call(t, env, siteMountChange, map[string]any{"domain": "app.example.com", "action": "add", "mount": map[string]any{"name": "b", "type": "local", "path": "/mnt/data/backups/sites"}})
	if code(err) != protocol.CodeConflict {
		t.Fatalf("a site was given the backups: %v", err)
	}
}

func TestBackupsAreCopiedToALocalDiskAndBack(t *testing.T) {
	env, _, _ := backupEnv(t)
	disk := t.TempDir()
	b, _ := json.Marshal(offsiteConfig{Enabled: true, Type: "local", Path: disk, KeepDays: 7})
	if err := os.WriteFile(offsitePath(env, storeMain), b, 0o600); err != nil {
		t.Fatal(err)
	}
	out, err := call(t, env, siteBackup, map[string]any{"domain": "app.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	info := out.(backupInfo)
	if info.OffsiteError != "" || info.Offsite != "sites/app.example.com/"+info.File {
		t.Fatalf("%+v", info)
	}
	copied := filepath.Join(disk, info.Offsite)
	for p, want := range map[string]os.FileMode{copied: 0o600, copied + ".sig": 0o600, filepath.Dir(copied): 0o700} {
		if fi, err := os.Stat(p); err != nil || fi.Mode().Perm() != want {
			t.Errorf("%s: %v %v", p, fi, err)
		}
	}
	local := filepath.Join(siteBackupsDir(env, "app.example.com"), info.File)
	want, _ := os.ReadFile(local)
	if err := os.Remove(local); err != nil {
		t.Fatal(err)
	}
	fetch := map[string]any{"domain": "app.example.com", "file": info.File}
	if _, err := call(t, env, offsiteFetch, fetch); err != nil {
		t.Fatal(err)
	}
	if got, _ := os.ReadFile(local); !bytes.Equal(got, want) {
		t.Fatal("the copy differs")
	}
	// A changed copy is refused here too.
	_ = os.Remove(local)
	if err := os.WriteFile(copied, []byte("changed"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, offsiteFetch, fetch); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("a changed copy was accepted: %v", err)
	}
}

func TestBackupsGoToBothStorages(t *testing.T) {
	env, _, _ := backupEnv(t)
	near, far := t.TempDir(), t.TempDir()
	// Two folders stand for the two storages; the setting itself refuses that.
	for store, path := range map[string]string{storeMain: far, storeSecond: near} {
		b, _ := json.Marshal(offsiteConfig{Enabled: true, Type: "local", Path: path, KeepDays: 7})
		if err := os.WriteFile(offsitePath(env, store), b, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := call(t, env, offsiteSet, map[string]any{"store": "second", "enabled": true, "type": "local", "path": "/mnt/data/b", "keep_days": 7}); code(err) != protocol.CodeConflict {
		t.Fatalf("two of a kind: %v", err)
	}
	if _, err := call(t, env, offsiteSet, map[string]any{"store": "third", "type": "local", "path": "/mnt/data/b", "keep_days": 7}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("a third one: %v", err)
	}
	out, err := call(t, env, siteBackup, map[string]any{"domain": "app.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	info := out.(backupInfo)
	key := "sites/app.example.com/" + info.File
	for _, d := range []string{near, far} {
		if _, err := os.Stat(filepath.Join(d, key+".sig")); err != nil || info.OffsiteError != "" {
			t.Errorf("%v %+v", err, info)
		}
	}
	list := func() map[string]any {
		t.Helper()
		out, err := call(t, env, offsiteList, map[string]any{"domain": "app.example.com"})
		if err != nil {
			t.Fatal(err)
		}
		return out.(map[string]any)
	}
	if l := list(); len(l["objects"].([]offsiteCopy)) != 1 || len(l["objects"].([]offsiteCopy)[0].Stores) != 2 || l["storages"] != 2 {
		t.Errorf("%+v", l)
	}

	// One has removed it, so it comes from the other.
	if err := os.Remove(filepath.Join(far, key)); err != nil {
		t.Fatal(err)
	}
	local := filepath.Join(siteBackupsDir(env, "app.example.com"), info.File)
	_ = os.Remove(local)
	if _, err := call(t, env, offsiteFetch, map[string]any{"domain": "app.example.com", "file": info.File}); err != nil {
		t.Fatal(err)
	}

	// One is away: the other gets the copy, and the failure is told.
	if err := os.RemoveAll(far); err != nil {
		t.Fatal(err)
	}
	if made, err := copyOffsite(t.Context(), env, siteTarget(env, "app.example.com"), info.File); made != key || err == nil {
		t.Errorf("%q %v", made, err)
	}
	if l := list(); l["error"] == nil || len(l["objects"].([]offsiteCopy)) != 1 {
		t.Errorf("%+v", l)
	}
}

func TestTheLocalStoreKeepsWithinItsFolderAndLeavesNoHalves(t *testing.T) {
	dir := t.TempDir()
	r, err := os.OpenRoot(filepath.Join(dir))
	if err != nil {
		t.Fatal(err)
	}
	s := localStore{r}
	defer s.Close()
	ctx := context.Background()
	if s.PutBytes(ctx, "../out", []byte("x")) == nil {
		t.Error("written outside the folder")
	}
	if err := s.PutBytes(ctx, "sites/a/one", []byte("0123456789")); err != nil {
		t.Fatal(err)
	}
	if _, err := s.Fetch(ctx, "sites/a/one", &bytes.Buffer{}, 5); err != errTooLarge {
		t.Error("larger than allowed:", err)
	}
	stopped, cancel := context.WithCancel(ctx)
	cancel()
	if s.PutBytes(stopped, "sites/a/two", []byte("x")) == nil {
		t.Error("a stopped copy succeeded")
	}
	old := filepath.Join(dir, "sites/a/.three.abcd.part")
	_ = os.WriteFile(old, nil, 0o600)
	_ = os.Chtimes(old, time.Now().Add(-48*time.Hour), time.Now().Add(-48*time.Hour))
	if err := s.PutBytes(ctx, "sites/a/four", nil); err != nil {
		t.Fatal(err)
	}
	objs, err := s.List(ctx, "sites/a")
	names := []string{}
	for _, o := range objs {
		names = append(names, o.Name)
	}
	if err != nil || len(names) != 2 {
		t.Errorf("%v %v", names, err)
	}
	if objs, err := s.List(ctx, "sites/none"); err != nil || len(objs) != 0 {
		t.Error("a missing folder is empty:", objs, err)
	}
}

// A subfolder that was there before the storage was set up is closed before
// anything is written to it; another user's, or a symlink, is refused.
func TestSubfoldersOfTheBackupFolderAreMadePrivate(t *testing.T) {
	dir := t.TempDir()
	r, err := os.OpenRoot(dir)
	if err != nil {
		t.Fatal(err)
	}
	s := localStore{r}
	defer s.Close()
	ctx := context.Background()
	for _, p := range []string{"sites", "sites/a"} {
		if err := os.Mkdir(filepath.Join(dir, p), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.Chmod(filepath.Join(dir, p), 0o777); err != nil { // defeat umask
			t.Fatal(err)
		}
	}
	if err := s.keepPrivate("sites/a", os.Geteuid()+1); err == nil || !strings.Contains(err.Error(), "another user") {
		t.Errorf("another user's folder was accepted: %v", err)
	}
	if err := s.PutBytes(ctx, "sites/a/b/one", []byte("x")); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"sites", "sites/a", "sites/a/b"} {
		if fi, err := os.Stat(filepath.Join(dir, p)); err != nil || fi.Mode().Perm() != 0o700 {
			t.Errorf("%s stays open to others: %v %v", p, fi, err)
		}
	}
	if err := os.Symlink("a", filepath.Join(dir, "sites/link")); err != nil {
		t.Fatal(err)
	}
	if err := s.PutBytes(ctx, "sites/link/two", []byte("x")); err == nil || !strings.Contains(err.Error(), "symlink") {
		t.Errorf("written through a symlink: %v", err)
	}
}

func TestDisksAreBrowsedByFolderOnly(t *testing.T) {
	env, _, _ := backupEnv(t)
	disk, err := filepath.EvalSymlinks(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	for _, d := range []string{"web/uploads", "Foto", "backups", "s mezerou", ".skryta", "lost+found"} {
		if err := os.MkdirAll(filepath.Join(disk, d), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.WriteFile(filepath.Join(disk, "tajne.txt"), nil, 0o600)
	_ = os.Symlink("/etc", filepath.Join(disk, "odkaz"))
	b, _ := json.Marshal(offsiteConfig{Type: "local", Path: filepath.Join(disk, "backups")})
	_ = os.WriteFile(offsitePath(env, storeMain), b, 0o600)
	disks := []fsInfo{{Mount: disk, Free: 5}}

	out, err := browseDisks(env, disks, disk+"/")
	if err != nil {
		t.Fatal(err)
	}
	got := out.(map[string]any)
	if strings.Join(got["dirs"].([]string), ",") != "Foto,web" || got["skipped"] != 1 || got["free"] != int64(5) {
		t.Errorf("%+v", got)
	}
	if taken := got["taken"].([]takenFolder); len(taken) != 1 || taken[0].Name != "backups" {
		t.Errorf("%+v", taken)
	}
	// The server's backups moved to this disk are shown as taken too.
	setMoving(filepath.Join(disk, "web"))
	out, err = browseDisks(env, disks, disk)
	setMoving()
	if err != nil {
		t.Fatal(err)
	}
	if taken := out.(map[string]any)["taken"].([]takenFolder); len(taken) != 2 {
		t.Errorf("%+v", taken)
	}
	for _, p := range []string{"/etc", filepath.Dir(disk), disk + "x", disk + "/odkaz", disk + "/none", disk + "/../x", "web"} {
		if _, err := browseDisks(env, disks, p); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%s: %v", p, err)
		}
	}
}

package ops

import (
	"bytes"
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// The layouts Debian's installer makes of a 500 GB disk, and others.
func TestTheDiskChosenForNewData(t *testing.T) {
	d := func(m string, total, free int64) roomyDisk { return roomyDisk{m, total * gib, free * gib, false} }
	root, vars, srv, home := d("/", 30, 27), d("/var", 13, 12), d("/srv", 430, 425), d("/home", 430, 425)
	hdd := roomyDisk{"/srv", 3600 * gib, 3500 * gib, true}
	for _, c := range []struct {
		name  string
		from  roomyDisk
		disks []roomyDisk
		db    bool
		want  string
	}{
		{"one partition", d("/", 460, 450), nil, true, ""},
		{"server: databases", vars, []roomyDisk{vars, srv}, true, "/srv"},
		{"server: sites are there", srv, []roomyDisk{vars, srv}, false, ""},
		{"home: everything", root, []roomyDisk{home}, true, "/home"},
		{"multi: /var", vars, []roomyDisk{vars, home}, true, "/home"},
		{"multi: sites", root, []roomyDisk{vars, home}, false, "/home"},
		{"a small VPS gains too little", d("/", 10, 7), []roomyDisk{d("/home", 15, 14)}, true, ""},
		{"room enough already", d("/var", 200, 190), []roomyDisk{srv}, false, ""},
		{"databases not onto a hard drive", vars, []roomyDisk{hdd}, true, ""},
		{"backups onto a hard drive", vars, []roomyDisk{hdd}, false, "/srv"},
		{"a slower but larger one is passed over", vars, []roomyDisk{hdd, home}, true, "/home"},
	} {
		if got := chooseDisk(c.from, c.disks, c.db); got != c.want {
			t.Errorf("%s: %q, want %q", c.name, got, c.want)
		}
	}
	for m, ok := range map[string]bool{"/srv": true, "/home": true, "/data": true, "/var": true, "/mnt/usb": false, "/media/x": false, "/home/petr": false, "/boot": false, "/": false} {
		if got := whyNotAuto(m, "ext4", true) == ""; got != ok {
			t.Errorf("%s: %v", m, got)
		}
	}
}

func TestBindingAnEmptyFolder(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("the folders must be root's")
	}
	env, place, broken := moveEnv(t)
	place.Path += "-new"
	started := env.Exec.(*executor.DryRun).Responder
	env.Exec.(*executor.DryRun).Responder = func(c executor.Call) (executor.Result, error) {
		if len(c.Args) == 2 && c.Args[1] == mountUnitName(place.Path) {
			if c.Args[0] == "start" {
				if *broken {
					return executor.Result{ExitCode: 1}, os.ErrInvalid
				}
				tab, _ := os.ReadFile(env.Cfg.Fstab)
				_ = os.Remove(place.Path)
				return executor.Result{}, os.Symlink(boundFrom(tab, place.Path), place.Path)
			}
			return executor.Result{}, nil
		}
		return started(c)
	}
	p := autoPlace{place, true, []string{"mariadb.service"}}
	disk := t.TempDir()
	folder := filepath.Join(disk, dataFolder, "mysql")
	before, _ := os.ReadFile(env.Cfg.Fstab)
	*broken = true
	if err := bindEmpty(context.Background(), env, p, disk, folder); err == nil {
		t.Fatal("a failed mount passed")
	}
	if tab, _ := os.ReadFile(env.Cfg.Fstab); !bytes.Equal(tab, before) {
		t.Errorf("fstab after a failure: %s", tab)
	}
	*broken = false
	if err := bindEmpty(context.Background(), env, p, disk, folder); err != nil {
		t.Fatal(err)
	}
	if !sameFolder(folder, place.Path) {
		t.Error("not connected")
	}
	if b, _ := os.ReadFile(filepath.Join(env.Cfg.SystemdDir, "mariadb.service.d/wspanel-storage.conf")); !strings.Contains(string(b), "RequiresMountsFor="+place.Path+"\n") {
		t.Errorf("%s", b)
	}
	if err := os.WriteFile(filepath.Join(folder, "x"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := bindEmpty(context.Background(), env, p, disk, folder); err == nil {
		t.Error("somebody's data was taken")
	}
}

func TestAnInstalledServerIsLeftAlone(t *testing.T) {
	env, dr := testEnv(t)
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		t.Errorf("ran %s %v", c.Name, c.Args)
		return executor.Result{}, nil
	}
	env.ConfigPath = filepath.Join(t.TempDir(), "agent.json")
	if err := os.WriteFile(env.ConfigPath, []byte("{}"), 0o600); err != nil {
		t.Fatal(err)
	}
	var out bytes.Buffer
	if err := SetUpStorage(context.Background(), env, "auto", &out); err != nil || out.Len() > 0 {
		t.Errorf("%v %s", err, out.String())
	}
}

func TestTheDataFolderIsNobodyElses(t *testing.T) {
	env, _ := testEnv(t)
	disk := t.TempDir()
	if err := notServerData(env, disk); err != nil {
		t.Error(err)
	}
	if err := os.Mkdir(filepath.Join(disk, dataFolder), 0o700); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{disk, filepath.Join(disk, dataFolder), filepath.Join(disk, dataFolder, "mysql")} {
		if notServerData(env, p) == nil {
			t.Errorf("%s was given away", p)
		}
	}
	// Bound by hand, under a name of its own.
	if err := os.MkdirAll(filepath.Dir(env.Cfg.Fstab), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(env.Cfg.Fstab, withBind(nil, env.Cfg.BackupDir, "/data/backups/own"), 0o644); err != nil {
		t.Fatal(err)
	}
	for p, ok := range map[string]bool{"/data": false, "/data/backups": false, "/data/backups/own": false, "/data/backups/own/x": false, "/data/backups/other": true, "/data/web": true} {
		if got := notServerData(env, p) == nil; got != ok {
			t.Errorf("%s: %v", p, got)
		}
	}
}

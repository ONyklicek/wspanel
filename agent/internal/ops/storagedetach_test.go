package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestADiskThatIsNeededStays(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.BackupDir, env.Cfg.GamesRoot = "/var/backups/wspanel", "/srv/games"
	const line = "36 25 8:17 / /data rw,relatime shared:1 - ext4 /dev/sdb1 rw\n"
	for name, c := range map[string]struct{ mount, typ, tab, info, want string }{
		"nothing on it":        {"/data", "ext4", "UUID=x /data ext4 defaults 0 2\n", line, " "},
		"not in fstab":         {"/data", "ntfs3", "", line, " "},
		"another's name":       {"/data", "ext4", "/data2/b /b none bind 0 0\n", line + "37 25 8:18 / /data2 rw - ext4 /dev/sdb2 rw\n", " "},
		"the system":           {"/", "ext4", "", line, "system "},
		"homes":                {"/home", "ext4", "", line, "system "},
		"what holds the sites": {"/srv", "ext4", "", line, "place games"},
		"zfs":                  {"/data", "zfs", "", line, "zfs "},
		"moved backups":        {"/data", "ext4", "/data/wspanel-data/backups /var/backups/wspanel none bind,nofail 0 0\n", line, "place backups"},
		"another bind":         {"/data", "ext4", "/data/films /films none bind 0 0\n", line, "bound /films"},
		"a disk inside":        {"/data", "ext4", "UUID=y /data/more ext4 defaults 0 2\n", line, "nested /data/more"},
		"mounted inside":       {"/data", "ext4", "", line + "37 36 0:50 / /data/nfs rw - nfs srv:/x rw\n", "nested /data/nfs"},
		"mounted elsewhere":    {"/data", "ext4", "", line + "37 25 8:17 /films /films rw - ext4 /dev/sdb1 rw\n", "bound /films"},
		"automount":            {"/data", "ext4", "UUID=x /data ext4 noauto,x-systemd.automount 0 2\n", line, "unit "},
	} {
		why, by := whyStays(env, []byte(c.tab), c.info, c.mount, c.typ)
		if why+" "+by != c.want {
			t.Errorf("%s: %q, want %q", name, why+" "+by, c.want)
		}
	}
}

func TestADiskStaysOnlyWhileBackupsAreCopiedToIt(t *testing.T) {
	env, _ := testEnv(t)
	save := func(c offsiteConfig) {
		b, _ := json.Marshal(c)
		if err := os.MkdirAll(env.Cfg.StateDir, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(offsitePath(env, storeMain), b, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	const line = "36 25 8:17 / /mnt/copies rw - ext4 /dev/sdb1 rw\n"
	for enabled, want := range map[bool]string{true: "offsite /mnt/copies/web", false: " "} {
		save(offsiteConfig{Enabled: enabled, Type: "local", Path: "/mnt/copies/web"})
		if why, by := whyStays(env, nil, line, "/mnt/copies", "ext4"); why+" "+by != want {
			t.Errorf("enabled %v: %q", enabled, why+" "+by)
		}
	}
	// The disk is gone: copying to it can still be switched off, not on.
	env.Cfg.DryRun = false
	gone := filepath.Join(t.TempDir(), "gone", "web")
	save(offsiteConfig{Enabled: true, Type: "local", Path: gone, Root: filepath.Dir(gone), KeepDays: 7})
	for _, enabled := range []bool{true, false} {
		raw, _ := json.Marshal(map[string]any{"enabled": enabled, "type": "local", "path": gone, "keep_days": 7})
		if _, err := offsiteSet(context.Background(), env, raw); (err != nil) != enabled {
			t.Errorf("enabled %v: %v", enabled, err)
		}
	}
	if c := loadOffsite(env, storeMain); c.Enabled || c.Path != gone || c.Root != filepath.Dir(gone) {
		t.Errorf("%+v", c)
	}
}

func TestADiskIsDisconnectedForGood(t *testing.T) {
	setup := func(t *testing.T) (*Env, string, *executor.DryRun, map[string]string, *bool) {
		env, _, _, dr, _ := prepareEnv(t)
		mount := "/data"
		if err := os.WriteFile(env.Cfg.Fstab, []byte("UUID=abc / ext4 defaults 0 1\nLABEL=B\t/data ext4 defaults,nofail 0 2\n# LABEL=B /data\n"), 0o644); err != nil {
			t.Fatal(err)
		}
		oldInfo, oldProc := hostMountInfo, procDir
		t.Cleanup(func() { hostMountInfo, procDir = oldInfo, oldProc })
		hostMountInfo = func() string { return "36 25 8:17 / /data rw - ext4 /dev/sdb1 rw\n" }
		procDir = t.TempDir()
		mounted, say := true, map[string]string{}
		mountedThere = func(string) bool { return mounted }
		dr.Responder = func(c executor.Call) (executor.Result, error) {
			switch {
			case c.Name != "systemctl":
			case c.Args[0] == "show":
				return executor.Result{Stdout: say["requiredBy"]}, nil
			case c.Args[0] == "is-active" && say["active"] == "":
				return executor.Result{ExitCode: 3}, errors.New("inactive")
			case c.Args[0] == "stop":
				if inFstab([]byte(read2(t, env.Cfg.Fstab)), mount) {
					t.Error("stopped while still in fstab: local-fs.target would go with it")
				}
				if say["busy"] != "" {
					return executor.Result{ExitCode: 1}, errors.New("target is busy")
				}
				mounted = false
			case c.Args[0] == "start":
				mounted = true
			}
			return executor.Result{}, nil
		}
		return env, mount, dr, say, &mounted
	}

	t.Run("free", func(t *testing.T) {
		env, mount, dr, say, mounted := setup(t)
		say["requiredBy"] = "local-fs.target idle.service"
		if _, err := detachDisk(context.Background(), env, mount, "ext4"); err != nil {
			t.Fatal(err)
		}
		if *mounted || read2(t, env.Cfg.Fstab) != "UUID=abc / ext4 defaults 0 1\n# LABEL=B /data\n" || !calledWith(dr, "systemctl stop data.mount") || calledWith(dr, "umount") {
			t.Errorf("%q %v", read2(t, env.Cfg.Fstab), dr.Calls())
		}
		if saved, _ := filepath.Glob(env.Cfg.Fstab + ".wspanel-*"); len(saved) != 1 {
			t.Error("fstab was not kept")
		}
	})
	for name, set := range map[string]func(say map[string]string){
		"an open file":       func(map[string]string) { program(t, "smbd", "/data/films/a.mkv") },
		"a service needs it": func(say map[string]string) { say["requiredBy"], say["active"] = "local-fs.target films.service", "1" },
		"a container's mount": func(map[string]string) {
			program(t, "redis-server", "/app/a")
			dir := filepath.Join(procDir, "123")
			_ = os.Mkdir(filepath.Join(dir, "ns"), 0o755)
			_ = os.Symlink("mnt:[9]", filepath.Join(dir, "ns", "mnt"))
			_ = os.WriteFile(filepath.Join(dir, "mountinfo"), []byte("90 80 8:17 /app /app rw - ext4 /dev/sdb1 rw\n"), 0o644)
		},
		"the kernel holds it": func(say map[string]string) { say["busy"] = "1" },
	} {
		t.Run(name, func(t *testing.T) {
			env, mount, _, say, mounted := setup(t)
			set(say)
			before := read2(t, env.Cfg.Fstab)
			_, err := detachDisk(context.Background(), env, mount, "ext4")
			if err == nil || !*mounted || read2(t, env.Cfg.Fstab) != before {
				t.Errorf("%v, mounted %v, %q", err, *mounted, read2(t, env.Cfg.Fstab))
			}
			if name == "an open file" && !strings.Contains(err.Error(), "used by smbd") {
				t.Error(err)
			}
		})
	}
	env, _ := testEnv(t)
	for _, raw := range []string{`{"mount":"/"}`, `{"mount":"/var"}`, `{"mount":"data"}`} {
		if _, err := storageDetach(context.Background(), env, json.RawMessage(raw)); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%s: %v", raw, err)
		}
	}
}

func program(t *testing.T, name, open string) {
	t.Helper()
	dir := filepath.Join(procDir, "123")
	if err := os.MkdirAll(filepath.Join(dir, "fd"), 0o755); err != nil {
		t.Fatal(err)
	}
	_ = os.WriteFile(filepath.Join(dir, "comm"), []byte(name+"\n"), 0o644)
	_ = os.Symlink(open, filepath.Join(dir, "fd", "7"))
}

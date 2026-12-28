package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// fakeServices plays systemd for the mail's folder: dovecot runs, stops,
// starts, and refuses to start while it is blocked.
type fakeServices struct {
	active   map[string]bool
	log      []string
	badStart int                     // so many starts end with an error
	hook     func(verb, unit string) // before the verb
}

func dataEnv(t *testing.T) (*Env, storagePlace, *fakeServices) {
	t.Helper()
	env, _, _ := moveEnv(t)
	env.Mutate = &sync.Mutex{}
	oldDir, oldSettle := runtimeUnits, serviceSettle
	runtimeUnits, serviceSettle = t.TempDir(), 0
	t.Cleanup(func() { runtimeUnits, serviceSettle = oldDir, oldSettle })
	env.Cfg.VmailRoot = filepath.Join(t.TempDir(), "mail/vmail")
	place := storagePlace{"mail", env.Cfg.VmailRoot}
	if err := os.MkdirAll(filepath.Join(place.Path, "shop.cz/info/new"), 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(place.Path, "shop.cz/info/new/1"), []byte("first"), 0o600); err != nil {
		t.Fatal(err)
	}
	f := &fakeServices{active: map[string]bool{"dovecot.service": true}}
	env.Exec.(*executor.DryRun).Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name != "systemctl" {
			return executor.Result{}, nil
		}
		verb, unit := c.Args[0], c.Args[len(c.Args)-1]
		if verb == "show" {
			out := ""
			for _, u := range c.Args[3:] {
				state := "inactive"
				if f.active[u] {
					state = "active"
				}
				out += "Id=" + u + "\nActiveState=" + state + "\n\n"
			}
			return executor.Result{Stdout: out}, nil
		}
		if verb == "daemon-reload" || verb == "reset-failed" {
			return executor.Result{}, nil
		}
		f.log = append(f.log, verb+" "+unit)
		if f.hook != nil {
			f.hook(verb, unit)
		}
		tab, _ := os.ReadFile(env.Cfg.Fstab)
		switch {
		case unit == mountUnitName(place.Path) && verb == "start":
			if from := boundFrom(tab, place.Path); from != "" && !sameFolder(from, place.Path) {
				if err := os.Remove(place.Path); err != nil {
					t.Error(err)
				}
				return executor.Result{}, os.Symlink(from, place.Path)
			}
		case unit == mountUnitName(place.Path) && verb == "stop":
			if fi, err := os.Lstat(place.Path); err == nil && fi.Mode()&os.ModeSymlink != 0 {
				_ = os.Remove(place.Path)
				_ = os.Mkdir(place.Path, 0o750)
			}
		case verb == "stop":
			f.active[unit] = false
		case verb == "start":
			if fsx.Exists(blockPath(unit)) {
				return executor.Result{ExitCode: 1}, errors.New("assertion failed")
			}
			if f.badStart > 0 {
				f.badStart--
				return executor.Result{ExitCode: 1}, errors.New("job failed")
			}
			f.active[unit] = true
		}
		return executor.Result{}, nil
	}
	return env, place, f
}

func settled(t *testing.T, env *Env, place storagePlace, f *fakeServices) {
	t.Helper()
	if !f.active["dovecot.service"] {
		t.Error("the service does not run")
	}
	for _, p := range []string{stoppedPath(env), blockPath("dovecot.service"), place.Path + movedAside, place.Path + movedBack} {
		if fsx.Exists(p) {
			t.Errorf("%s was left", p)
		}
	}
	if !env.Mutate.TryLock() {
		t.Error("the changes are still kept out")
	} else {
		env.Mutate.Unlock()
	}
	free, err := backupLock(context.Background(), env, syscall.LOCK_EX)
	if err != nil {
		t.Fatal(err)
	}
	free()
	select {
	case syncRunning <- struct{}{}:
		<-syncRunning
	default:
		t.Error("the mirror's copying is still kept out")
	}
}

func TestMailMovesWithItsServiceStoppedForTheLastChanges(t *testing.T) {
	env, place, f := dataEnv(t)
	need := filepath.Join(env.Cfg.SystemdDir, "dovecot.service.d/wspanel-storage.conf")
	stops := 0
	f.hook = func(verb, unit string) {
		if verb == "stop" && unit == "dovecot.service" {
			stops++
			// The last mail, written while the service is stopping.
			if err := os.WriteFile(filepath.Join(place.Path, "shop.cz/info/new/last"), []byte("last"), 0o600); err != nil {
				t.Error(err)
			}
			if !fsx.Exists(blockPath(unit)) || !fsx.Exists(stoppedPath(env)) {
				t.Error("stopped without the block or the note about it")
			}
		}
	}
	target := filepath.Join(t.TempDir(), dataFolder, "vmail")
	for _, to := range []string{target, ""} {
		if _, err := movePlace(context.Background(), env, place, to); err != nil {
			t.Fatalf("to %q: %v", to, err)
		}
		settled(t, env, place, f)
		for n, want := range map[string]string{"1": "first", "last": "last"} {
			if got := read2(t, filepath.Join(place.Path, "shop.cz/info/new", n)); got != want {
				t.Errorf("mail %s: %q", n, got)
			}
			fi, err := os.Stat(filepath.Join(place.Path, "shop.cz/info/new", n))
			if err != nil || time.Since(fi.ModTime()) > time.Hour {
				t.Errorf("the time of mail %s: %v %v", n, fi.ModTime(), err)
			}
		}
		if fsx.Exists(need) != (to != "") {
			t.Errorf("to %q: the service's need of the disk", to)
		}
	}
	if stops != 2 || fsx.Exists(target) {
		t.Errorf("%d stops, the original left: %v", stops, fsx.Exists(target))
	}
}

func TestDataTheServiceDoesNotStartWithGoesBack(t *testing.T) {
	env, place, f := dataEnv(t)
	f.badStart = 1
	target := filepath.Join(t.TempDir(), dataFolder, "vmail")
	before := read2(t, env.Cfg.Fstab)
	if _, err := movePlace(context.Background(), env, place, target); err == nil || !strings.Contains(err.Error(), "back in its place") {
		t.Fatalf("%v", err)
	}
	settled(t, env, place, f)
	if fi, err := os.Lstat(place.Path); err != nil || !fi.IsDir() || read2(t, env.Cfg.Fstab) != before || fsx.Exists(target) {
		t.Errorf("not as before: %v", f.log)
	}
	if read2(t, filepath.Join(place.Path, "shop.cz/info/new/1")) != "first" {
		t.Error("the mail is gone")
	}
}

func TestAServiceThatWasStoppedStaysStopped(t *testing.T) {
	env, place, f := dataEnv(t)
	f.active["dovecot.service"] = false
	if _, err := movePlace(context.Background(), env, place, filepath.Join(t.TempDir(), dataFolder, "vmail")); err != nil {
		t.Fatal(err)
	}
	if f.active["dovecot.service"] || slices.Contains(f.log, "start dovecot.service") {
		t.Error("it was started")
	}
}

func TestAnAgentThatDiedDuringAMoveStartsTheServiceAgain(t *testing.T) {
	env, place, f := dataEnv(t)
	if _, err := stopForMove(context.Background(), env, "mail"); err != nil {
		t.Fatal(err)
	}
	if f.active["dovecot.service"] {
		t.Fatal("it runs")
	}
	if _, err := movePlace(context.Background(), env, place, filepath.Join(t.TempDir(), "x")); code(err) != protocol.CodeConflict {
		t.Errorf("another move began: %v", err)
	}
	// Switched already, the original not deleted, and the service will not start: it stays.
	target := filepath.Join(t.TempDir(), dataFolder, "vmail")
	if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := copyTree(context.Background(), place.Path, mkdir(t, target), true); err != nil {
		t.Fatal(err)
	}
	if err := os.Rename(place.Path, place.Path+movedAside); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(env.Cfg.Fstab, withBind(nil, place.Path, target), 0o644); err != nil {
		t.Fatal(err)
	}
	f.badStart = 1
	ConnectStorageOnStart(context.Background(), env, t.Logf)
	if !fsx.Exists(place.Path+movedAside) || !fsx.Exists(stoppedPath(env)) {
		t.Error("the original was deleted though the service does not run")
	}
	ConnectStorageOnStart(context.Background(), env, t.Logf)
	settled(t, env, place, f)
	if !sameFolder(target, place.Path) {
		t.Error("not connected")
	}
}

func mkdir(t *testing.T, dir string) string {
	t.Helper()
	if err := os.MkdirAll(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	return dir
}

func TestAMoveOfDataWaitsForTheOthers(t *testing.T) {
	env, _, _ := dataEnv(t)
	try := func(want bool, who string) {
		t.Helper()
		ctx, cancel := context.WithTimeout(context.Background(), 20*time.Millisecond)
		defer cancel()
		free, err := aloneWithData(ctx, env)
		if (err == nil) != want {
			t.Errorf("%s: %v", who, err)
		}
		if free != nil {
			free()
		}
	}
	env.Mutate.Lock()
	try(false, "a change from the panel")
	env.Mutate.Unlock()
	done, err := useBackups(context.Background(), env, "backups")
	if err != nil {
		t.Fatal(err)
	}
	try(false, "a backup")
	done()
	syncRunning <- struct{}{}
	try(false, "the mirror's copying")
	<-syncRunning
	try(true, "nobody")
	try(true, "nobody, again")
}

func TestAFileJustWrittenIsCopiedAgain(t *testing.T) {
	src, dst := t.TempDir(), t.TempDir()
	file := filepath.Join(src, "ibdata1")
	when := time.Now()
	for i, data := range []string{"one", "two"} { // the same size and, as within one tick, time
		if err := os.WriteFile(file, []byte(data), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := os.Chtimes(file, when, when); err != nil {
			t.Fatal(err)
		}
		if err := copyTree(context.Background(), src, dst, i == 1); err != nil {
			t.Fatal(err)
		}
	}
	fi, err := os.Stat(filepath.Join(dst, "ibdata1"))
	if err != nil || read2(t, filepath.Join(dst, "ibdata1")) != "two" || !fi.ModTime().Equal(when) {
		t.Errorf("%v %v", fi, err)
	}
}

func TestTheServicesOfAFolder(t *testing.T) {
	env, _, _ := dataEnv(t)
	for _, i := range []dbInstance{{ID: 3, Domain: "a.cz", Engine: "postgresql", PGVersion: "17"}, {ID: 4, Domain: "b.cz", Engine: "mariadb"}} {
		b, _ := json.Marshal(i)
		if err := os.MkdirAll(dbInstanceDir(env), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(dbInstancePath(env, i.ID), b, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	env.Exec.(*executor.DryRun).Responder = func(executor.Call) (executor.Result, error) {
		return executor.Result{Stdout: "postgresql@17-main.service loaded active running PostgreSQL\npostgresql@17-wsd3.service loaded active running PostgreSQL\n"}, nil
	}
	for kind, want := range map[string]string{"postgresql": "postgresql@17-main.service", "db_instances": "postgresql@17-wsd3.service wspanel-db-4.service"} {
		if got, err := placeUnits(context.Background(), env, kind); err != nil || strings.Join(got, " ") != want {
			t.Errorf("%s: %v %v", kind, got, err)
		}
	}
	if m := mountedInside("/dev/sda1 / ext4\n/dev/sdb1 /var/lib/mysql/big ext4\n", "/var/lib/mysql"); m != "/var/lib/mysql/big" {
		t.Error(m)
	}
	if m := mountedInside("/dev/sdb1 /var/lib/mysql ext4\n/dev/sdc /var/lib/mysql2 ext4\n", "/var/lib/mysql"); m != "" {
		t.Error(m)
	}
}

func TestDataWhoseDiskIsGoneIsStillShown(t *testing.T) {
	env, place, _ := dataEnv(t)
	disk := filepath.Join(t.TempDir(), dataFolder, "vmail")
	shown := func() (row map[string]any) {
		t.Helper()
		out, err := storageStatus(context.Background(), env, []byte("{}"))
		if err != nil {
			t.Fatal(err)
		}
		for _, p := range out.(map[string]any)["places"].([]map[string]any) {
			if p["kind"] == "mail" {
				row = p
			}
		}
		return row
	}
	if r := shown(); r == nil || r["connected"] != true {
		t.Errorf("in its place: %v", r)
	}
	if err := os.RemoveAll(place.Path); err != nil {
		t.Fatal(err)
	}
	mkdir(t, place.Path)
	if r := shown(); r != nil {
		t.Errorf("nothing there: %v", r)
	}
	if err := os.WriteFile(env.Cfg.Fstab, withBind(nil, place.Path, disk), 0o644); err != nil {
		t.Fatal(err)
	}
	if r := shown(); r == nil || r["connected"] != false {
		t.Errorf("the disk is gone: %v", r)
	}
	// Prepared by the installer for what is not installed.
	if err := os.Remove(place.Path); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(mkdir(t, disk), place.Path); err != nil {
		t.Fatal(err)
	}
	if r := shown(); r != nil {
		t.Errorf("connected and empty: %v", r)
	}
}

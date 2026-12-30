package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// prepareEnv: the disk is a file of zeros, mounting it is remembered.
func prepareEnv(t *testing.T) (env *Env, disk blankDisk, mount string, dr *executor.DryRun, fail map[string]bool) {
	t.Helper()
	env, dr = testEnv(t)
	env.Cfg.DryRun = false
	oldDev, oldThere, oldBlank := devDir, mountedThere, currentBlank
	t.Cleanup(func() { devDir, mountedThere, currentBlank = oldDev, oldThere, oldBlank })
	currentBlank = func() []blankDisk { return []blankDisk{{Name: "sdb", Size: 64 << 20, Serial: "WD_1"}} }
	devDir = t.TempDir()
	if err := os.WriteFile(filepath.Join(devDir, "sdb"), make([]byte, 64<<20), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Dir(env.Cfg.Fstab), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(env.Cfg.Fstab, []byte("UUID=abc / ext4 defaults 0 1\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	fail = map[string]bool{}
	mounted := false
	mountedThere = func(string) bool { return mounted }
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if fail[c.Name] || c.Name == "systemctl" && c.Args[0] == "start" && fail["start"] {
			return executor.Result{ExitCode: 1}, errors.New(c.Name + " failed")
		}
		if c.Name == "wipefs" && c.Args[0] == "--no-act" && fail["signature"] {
			return executor.Result{Stdout: "# offset,uuid,label,type\n0x438,x,,ext4\n"}, nil
		}
		if c.Name == "systemctl" && c.Args[0] == "start" {
			mounted = true
		}
		return executor.Result{}, nil
	}
	return env, blankDisk{Name: "sdb", Size: 64 << 20, Serial: "WD_1"}, filepath.Join(t.TempDir(), "data"), dr, fail
}

func calledWith(dr *executor.DryRun, prefix string) bool {
	for _, c := range dr.Calls() {
		if strings.HasPrefix(c.String(), prefix) {
			return true
		}
	}
	return false
}

func TestAnEmptyDiskIsFormattedAndMounted(t *testing.T) {
	env, disk, mount, dr, _ := prepareEnv(t)
	out, err := prepareDisk(context.Background(), env, disk, mount, false)
	if err != nil {
		t.Fatal(err)
	}
	uuid := out.(map[string]any)["uuid"].(string)
	if !regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`).MatchString(uuid) {
		t.Errorf("uuid %q", uuid)
	}
	if want := "UUID=abc / ext4 defaults 0 1\nUUID=" + uuid + "\t" + mount + "\text4\tdefaults,nofail\t0\t2\n"; read2(t, env.Cfg.Fstab) != want {
		t.Errorf("fstab: %q", read2(t, env.Cfg.Fstab))
	}
	if saved, _ := filepath.Glob(env.Cfg.Fstab + ".wspanel-*"); len(saved) != 1 {
		t.Errorf("fstab was not kept: %v", saved)
	}
	if !ran(dr, "mkfs.ext4 -q -m 1 -U "+uuid+" -- "+filepath.Join(devDir, "sdb")) || calledWith(dr, "wipefs --all") {
		t.Errorf("%v", dr.Calls())
	}
	if !strings.Contains(string(withDisk(nil, "u", "/data", "ext4", "", "network", "2")), "nofail,_netdev") {
		t.Error("a network disk waits for the network")
	}
}

func TestADiskWithAnythingOnItIsNotFormatted(t *testing.T) {
	for name, set := range map[string]func(env *Env, mount string, fail map[string]bool){
		"a signature":        func(_ *Env, _ string, fail map[string]bool) { fail["signature"] = true },
		"unreadable":         func(_ *Env, _ string, fail map[string]bool) { fail["wipefs"] = true },
		"the folder is used": func(_ *Env, mount string, _ map[string]bool) { _ = os.MkdirAll(filepath.Join(mount, "mine"), 0o755) },
		"the folder is a link": func(_ *Env, mount string, _ map[string]bool) {
			elsewhere := filepath.Join(filepath.Dir(mount), "elsewhere")
			_ = os.Mkdir(elsewhere, 0o755)
			_ = os.Symlink(elsewhere, mount)
		},
		"in fstab": func(env *Env, mount string, _ map[string]bool) {
			_ = os.WriteFile(env.Cfg.Fstab, []byte("UUID=x "+mount+" ext4 defaults 0 2\n"), 0o644)
		},
		"another disk by now": func(*Env, string, map[string]bool) {
			currentBlank = func() []blankDisk { return []blankDisk{{Name: "sdb", Size: 64 << 20, Serial: "WD_2"}} }
		},
		"pulled out": func(*Env, string, map[string]bool) { currentBlank = func() []blankDisk { return nil } },
		"unknown data": func(_ *Env, _ string, _ map[string]bool) {
			f, _ := os.OpenFile(filepath.Join(devDir, "sdb"), os.O_WRONLY, 0)
			_, _ = f.WriteAt([]byte{1}, 64<<20-10)
			_ = f.Close()
		},
	} {
		t.Run(name, func(t *testing.T) {
			env, disk, mount, dr, fail := prepareEnv(t)
			set(env, mount, fail)
			before := read2(t, env.Cfg.Fstab)
			if _, err := prepareDisk(context.Background(), env, disk, mount, false); err == nil {
				t.Error("no error")
			}
			if calledWith(dr, "mkfs") || calledWith(dr, "wipefs --all") || read2(t, env.Cfg.Fstab) != before {
				t.Errorf("%v", dr.Calls())
			}
			if name == "unknown data" {
				if _, err := prepareDisk(context.Background(), env, disk, mount, true); err != nil {
					t.Errorf("allowed to go: %v", err)
				}
			}
		})
	}
}

func TestAFailedPreparationLeavesTheDiskEmptyAgain(t *testing.T) {
	for _, what := range []string{"mkfs.ext4", "start"} {
		env, disk, mount, dr, fail := prepareEnv(t)
		write := func(b byte, at int64) {
			f, _ := os.OpenFile(filepath.Join(devDir, "sdb"), os.O_WRONLY, 0)
			_, _ = f.WriteAt([]byte{b}, at)
			_ = f.Close()
		}
		respond := dr.Responder
		dr.Responder = func(c executor.Call) (executor.Result, error) {
			if c.Name == "mkfs.ext4" {
				write(1, 5<<20)
			}
			return respond(c)
		}
		fail[what] = true
		if _, err := prepareDisk(context.Background(), env, disk, mount, false); err == nil {
			t.Fatal("no error")
		}
		if !ran(dr, "wipefs --all --types ext4 -- "+filepath.Join(devDir, "sdb")) || fsx.Exists(mount) || read2(t, env.Cfg.Fstab) != "UUID=abc / ext4 defaults 0 1\n" {
			t.Errorf("%s: %v", what, dr.Calls())
		}
		fail[what] = false
		// Somebody's data written since, or another disk just like it.
		write(7, 9<<20)
		if _, err := prepareDisk(context.Background(), env, disk, mount, false); code(err) != protocol.CodeConflict {
			t.Errorf("%s, other data: %v", what, err)
		}
		write(0, 9<<20)
		// What is left of that filesystem does not stop the next try.
		if _, err := prepareDisk(context.Background(), env, disk, mount, false); err != nil {
			t.Errorf("%s, again: %v", what, err)
		}
		if _, left := halfDone[disk]; left {
			t.Error("the disk is done now")
		}
	}
}

func TestOnlyTheChosenDisk(t *testing.T) {
	old := currentBlank
	t.Cleanup(func() { currentBlank = old })
	currentBlank = func() []blankDisk {
		return []blankDisk{{Name: "sdb", Size: 5, Serial: "a"}, {Name: "sdc", Size: 5, Serial: "two"}, {Name: "sdd", Size: 5, Serial: "two"}, {Name: "vdb", Size: 5}, {Name: "vdc", Size: 5}}
	}
	for _, c := range []struct {
		name, serial string
		size         int64
		ok           bool
	}{{"sdb", "a", 5, true}, {"vdb", "", 5, true}, {"sdb", "b", 5, false}, {"sdb", "a", 6, false}, {"sde", "a", 5, false}, {"sdc", "two", 5, false}} {
		if _, err := theBlankDisk(c.name, c.size, c.serial); (err == nil) != c.ok {
			t.Errorf("%+v: %v", c, err)
		}
	}
	env, _ := testEnv(t)
	for _, raw := range []string{`{"name":"sdb1","mount":"/data"}`, `{"name":"../sda","mount":"/data"}`, `{"name":"dm-0","mount":"/data"}`, `{"name":"sdb","mount":"/var/x"}`, `{"name":"sdb","mount":"/"}`, `{"name":"sdb","mount":"/data x"}`, `{"name":"sdb","mount":"data"}`} {
		if _, err := storagePrepare(context.Background(), env, json.RawMessage(raw)); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%s: %v", raw, err)
		}
	}
}

func TestAFailingDiskIsRefused(t *testing.T) {
	env, dr := testEnv(t)
	smart := ""
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if strings.Contains(c.String(), "--scan-open") {
			return executor.Result{Stdout: `{"devices":[{"name":"/dev/sda","type":"sat"},{"name":"/dev/nvme0","type":"nvme"}]}`}, nil
		}
		return executor.Result{Stdout: smart}, nil
	}
	for _, c := range []struct {
		smart, name string
		ok          bool
	}{
		{`{"smart_status":{"passed":true}}`, "sda", true}, {`{"smart_status":{"passed":false}}`, "sda", false}, {`{"smart_status":{"passed":false}}`, "sdb", true},
		{`{"smart_status":{"passed":false}}`, "nvme0n1", false}, {`{"smart_status":{"passed":true},"ata_smart_attributes":{"table":[{"id":197,"raw":{"value":3}}]}}`, "sda", false}, {``, "sda", true},
	} {
		smart = c.smart
		if err := healthyDisk(context.Background(), env, c.name); (err == nil) != c.ok {
			t.Errorf("%+v: %v", c, err)
		}
	}
}

func TestDataIsLookedForAllOverTheDisk(t *testing.T) {
	for _, size := range []int64{1000 * 512, 64 << 20, samples * piece, samples*piece + 512, 500_107_862_016, 4_000_787_030_016} {
		at := lookAt(size)
		slices.Sort(at)
		if at[0] != 0 || at[len(at)-1]+piece < size {
			t.Fatalf("%d: both ends are read: %d-%d", size, at[0], at[len(at)-1])
		}
		most := int64(0)
		if size > samples*piece {
			most = size / (samples - 1)
		}
		for i, o := range at {
			if o%512 != 0 || i > 0 && o-at[i-1]-piece > most {
				t.Fatalf("%d: a hole before %d", size, o)
			}
			if i > 0 && (o < edge || at[i-1] > size-edge) && o-at[i-1] > piece {
				t.Fatalf("%d: a hole at an end, before %d", size, o)
			}
		}
	}

	// A piece of old data as long as the samples are apart is found wherever it is.
	const size = 4 << 30
	dev := filepath.Join(t.TempDir(), "sdb")
	for _, from := range []int64{5 << 20, 1<<30 + 12345, 3<<30 + 777} {
		f, err := os.Create(dev)
		if err != nil {
			t.Fatal(err)
		}
		_ = f.Truncate(size)
		if zero, _, err := unusedDisk(context.Background(), dev, size, false); !zero || err != nil {
			t.Fatalf("an empty one: %v %v", zero, err)
		}
		_, _ = f.WriteAt([]byte(strings.Repeat("x", size/(samples-1)+piece)), from)
		_ = f.Close()
		if zero, _, err := unusedDisk(context.Background(), dev, size, false); zero || err != nil {
			t.Errorf("data at %d: %v %v", from, zero, err)
		}
	}
}

// The swap file is set while the disk is being formatted: its line stays,
// whether the preparation succeeds or not.
func TestAnotherChangeOfFstabIsKept(t *testing.T) {
	for _, fails := range []bool{false, true} {
		env, disk, mount, dr, fail := prepareEnv(t)
		fail["start"] = fails
		respond := dr.Responder
		dr.Responder = func(c executor.Call) (executor.Result, error) {
			if c.Name == "mkfs.ext4" {
				if err := setFstabSwap(env, true); err != nil {
					t.Error(err)
				}
			}
			if c.Name == "systemctl" && c.Args[0] == "start" { // and one after the disk's line
				_, _, _ = editFstab(env, func(b []byte) []byte { return append(b, "UUID=mine /mine ext4 defaults 0 2\n"...) })
			}
			return respond(c)
		}
		if _, err := prepareDisk(context.Background(), env, disk, mount, false); (err != nil) != fails {
			t.Fatal(err)
		}
		tab := read2(t, env.Cfg.Fstab)
		if !strings.HasPrefix(tab, "UUID=abc / ext4 defaults 0 1\n") || !strings.Contains(tab, env.Cfg.SwapFile+"\tnone\tswap") || !strings.Contains(tab, "/mine ext4") || inFstab([]byte(tab), mount) == fails {
			t.Errorf("fails %v: %q", fails, tab)
		}
	}
}

func TestOnlyTheOwnChangeOfFstabIsUndone(t *testing.T) {
	before := "UUID=abc / ext4 defaults 0 1\n/old /place none bind 0 0\n/swap none swap sw 0 0\n"
	after := string(withBind([]byte(before), "/place", "/new"))
	if got := string(undoneIn([]byte(after), []byte(before), []byte(after))); got != before {
		t.Errorf("nothing else changed: %q", got)
	}
	now := strings.Replace(after, "/swap none swap sw 0 0\n", "", 1) + "UUID=x /data ext4 defaults 0 2\n"
	if got, want := string(undoneIn([]byte(now), []byte(before), []byte(after))), "UUID=abc / ext4 defaults 0 1\nUUID=x /data ext4 defaults 0 2\n/old /place none bind 0 0\n"; got != want {
		t.Errorf("%q", got)
	}
}

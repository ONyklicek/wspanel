package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestDisksSetUpElsewhereAreKnown(t *testing.T) {
	env, _ := testEnv(t)
	oldCrypt, oldResume, oldUnits := crypttab, resumeConf, unitDirs
	t.Cleanup(func() { crypttab, resumeConf, unitDirs = oldCrypt, oldResume, oldUnits })
	dir := t.TempDir()
	crypttab, resumeConf, unitDirs = filepath.Join(dir, "crypttab"), filepath.Join(dir, "resume"), []string{dir}
	for name, content := range map[string]string{
		"crypttab": "# data UUID=commented none\ndata UUID=lu-ks none luks,noauto\n", "resume": "RESUME=UUID=sw-ap\n",
		"films.mount": "[Mount]\nWhat=/dev/disk/by-label/x\nWhat=LABEL=my films\nWhere=/films\n",
	} {
		if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.MkdirAll(filepath.Dir(env.Cfg.Fstab), 0o755)
	_ = os.WriteFile(env.Cfg.Fstab, []byte("UUID=root / ext4 defaults 0 1"), 0o644)
	tab, err := setUpDisks(env)
	if err != nil {
		t.Fatal(err)
	}
	for d, want := range map[foundDisk]bool{{UUID: "root"}: true, {UUID: "lu-ks"}: true, {UUID: "sw-ap"}: true, {UUID: "u", Label: "my_films", label: "my films"}: true, {UUID: "commented"}: false, {UUID: "other"}: false} {
		d.Name = "sdz9"
		if namedInFstab(tab, d, "", "") != want {
			t.Errorf("%+v: want %v", d, want)
		}
	}
	if !namedInFstab([]byte(`PARTLABEL=a\040b /x ext4 defaults 0 2`), foundDisk{Name: "sdz9"}, "", `a\x20b`) {
		t.Error("a partition's name with a space")
	}
}

func TestTheKernelsPartitionsAreComparedWithTheTable(t *testing.T) {
	old := sysDir
	t.Cleanup(func() { sysDir = old })
	sysDir = t.TempDir()
	put := func(name, start, size string) {
		dir := filepath.Join(sysDir, "class/block", name)
		_ = os.MkdirAll(dir, 0o755)
		_ = os.WriteFile(filepath.Join(dir, "start"), []byte(start+"\n"), 0o644)
		_ = os.WriteFile(filepath.Join(dir, "size"), []byte(size+"\n"), 0o644)
	}
	put("sdb1", "2048", "8000")
	put("sdb2", "10048", "800")
	at := func(sector int64, parts ...tablePart) partTable { return partTable{Sector: sector, Parts: parts} }
	one, two := tablePart{Node: "/dev/sdb1", Start: 2048, Size: 8000}, tablePart{Node: "/dev/sdb2", Start: 10048, Size: 800}
	if !kernelSees("sdb", at(512, one, two), "") || !kernelSees("sdb", at(4096, tablePart{Node: "/dev/sdb1", Start: 256, Size: 1000}), "") {
		t.Error("the same")
	}
	two.Size = 900
	if kernelSees("sdb", at(512, one, two), "") || !kernelSees("sdb", at(512, one, two), "sdb1") || kernelSees("sdb", at(512, one), "sdb2") || kernelSees("sdb", at(512), "") {
		t.Error("a difference passes")
	}
	if devNumber(8<<8|17) != "8:17" || devNumber(259<<8|3) != "259:3" || !strings.Contains(plainUdev(`a\x20b`), " ") {
		t.Error("numbers")
	}
}

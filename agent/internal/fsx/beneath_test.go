package fsx

import (
	"os"
	"path/filepath"
	"testing"
)

func TestNothingIsMadeOrRemovedThroughALinkOutOfTheRoot(t *testing.T) {
	f := &FS{DryRun: true}
	home, outside := t.TempDir(), t.TempDir()
	if err := os.WriteFile(filepath.Join(outside, "nas"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outside, filepath.Join(home, "mounts")); err != nil {
		t.Fatal(err)
	}
	if err := f.MkdirBeneath(home, "mounts/new", 0o555, Root); err == nil {
		t.Error("made through a link")
	}
	if err := RemoveBeneath(home, "mounts/nas"); err == nil {
		t.Error("removed through a link")
	}
	if left, _ := os.ReadDir(outside); len(left) != 1 || left[0].Name() != "nas" {
		t.Errorf("outside: %v", left)
	}

	if err := f.MkdirBeneath(home, "a/b", 0o711, Root); err != nil {
		t.Fatal(err)
	}
	if fi, err := os.Lstat(filepath.Join(home, "a", "b")); err != nil || fi.Mode().Perm() != 0o711 {
		t.Errorf("a/b: %v %v", fi, err)
	}
	if err := f.MkdirBeneath(home, "a/b", 0o700, Root); err != nil {
		t.Errorf("what is there stays: %v", err)
	}
	if err := RemoveBeneath(home, "a/b"); err != nil {
		t.Error(err)
	}
}

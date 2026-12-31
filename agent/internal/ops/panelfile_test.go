package ops

import (
	"os"
	"path/filepath"
	"testing"
)

func TestThePanelsSettingsAreNeverReadOrWrittenThroughALink(t *testing.T) {
	env, _ := testEnv(t)
	outside := filepath.Join(t.TempDir(), "roots-own")
	if err := os.WriteFile(outside, []byte("SECRET=1\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	unchanged := func(what string) {
		t.Helper()
		if b, _ := os.ReadFile(outside); string(b) != "SECRET=1\n" {
			t.Errorf("%s: the file outside was written: %q", what, b)
		}
	}

	// The file itself is a link.
	shared := filepath.Join(t.TempDir(), "panel", "shared")
	if err := os.MkdirAll(shared, 0o755); err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(shared, ".env")
	if err := os.Symlink(outside, file); err != nil {
		t.Fatal(err)
	}
	if err := writeEnvKeys(env, file, map[string]string{"A": "b"}); err == nil {
		t.Error("a link in place of .env must be refused")
	}
	if got := readEnvKeys(file, []string{"SECRET"}); len(got) != 0 {
		t.Errorf("read through a link: %v", got)
	}
	unchanged("file link")

	// Its directory is one.
	other := t.TempDir()
	if err := os.WriteFile(filepath.Join(other, ".env"), []byte("SECRET=1\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	panel := t.TempDir()
	if err := os.Symlink(other, filepath.Join(panel, "shared")); err != nil {
		t.Fatal(err)
	}
	file = filepath.Join(panel, "shared", ".env")
	if err := writeEnvKeys(env, file, map[string]string{"A": "b"}); err == nil {
		t.Error("a link in place of shared/ must be refused")
	}
	if got := readEnvKeys(file, []string{"SECRET"}); len(got) != 0 {
		t.Errorf("read through a linked directory: %v", got)
	}
}

package ops

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestTheLastShutdownNamesTheRunItEnded(t *testing.T) {
	env, _ := testEnv(t)
	if err := os.MkdirAll(env.Cfg.StateDir, 0o700); err != nil {
		t.Fatal(err)
	}
	old := bootIDFile
	t.Cleanup(func() { bootIDFile = old })
	bootIDFile = filepath.Join(t.TempDir(), "boot_id")
	boot := func(id string) map[string]any {
		if err := os.WriteFile(bootIDFile, []byte(id+"\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		out, err := call(t, env, sysBoot, map[string]any{})
		if err != nil {
			t.Fatal(err)
		}
		return out.(map[string]any)
	}
	if out := boot("one"); out["boot_id"] != "one" || len(out["shutdowns"].([]shutdownNote)) != 0 {
		t.Errorf("no shutdown yet: %v", out)
	}
	at := time.Date(2026, 12, 30, 20, 8, 9, 0, time.UTC)
	noteShutdown(env, at)
	if n := boot("two")["shutdowns"].([]shutdownNote); len(n) != 1 || n[0].BootID != "one" || !n[0].At.Equal(at) {
		t.Errorf("the shutdown of the first run: %v", n)
	}
	for range 12 {
		noteShutdown(env, at)
	}
	if n := boot("three")["shutdowns"].([]shutdownNote); len(n) != shutdownNotes || n[0].BootID != "two" {
		t.Errorf("only the last ones are kept: %v", n)
	}
	if err := os.WriteFile(shutdownNoteFile(env), []byte(`[{"boot_id":"tw`), 0o600); err != nil {
		t.Fatal(err)
	}
	if n := boot("three")["shutdowns"].([]shutdownNote); len(n) != 0 {
		t.Errorf("a torn file: %v", n)
	}
}

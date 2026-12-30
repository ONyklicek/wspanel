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
	if out := boot("one"); out["boot_id"] != "one" || out["shutdown"] != nil {
		t.Errorf("no shutdown yet: %v", out)
	}
	at := time.Date(2026, 12, 30, 20, 8, 9, 0, time.UTC)
	noteShutdown(env, at)
	if n, ok := boot("two")["shutdown"].(shutdownNote); !ok || n.BootID != "one" || !n.At.Equal(at) {
		t.Errorf("the shutdown of the first run: %v", n)
	}
}

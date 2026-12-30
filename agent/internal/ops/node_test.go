package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestNodeInstallAndRemove(t *testing.T) {
	env, dr := testEnv(t) // fake installs: 22 (two builds) and 24
	env.Cfg.DryRun = false
	env.Cfg.InstallFlags = filepath.Join(t.TempDir(), "install.flags")
	_ = os.WriteFile(env.Cfg.InstallFlags, []byte("--yes\n--node=22,24\n"), 0o600)
	old, apt := libDir, ""
	t.Cleanup(func() { libDir = old })
	libDir = t.TempDir() // a server without a compiler
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "apt-get" {
			apt = c.String()
		}
		if c.Name == "fnm" { // what fnm leaves behind
			bin := filepath.Join(env.Cfg.NodeDir, "v26.1.0", "installation", "bin")
			_ = os.MkdirAll(bin, 0o755)
			_ = os.WriteFile(filepath.Join(bin, "node"), nil, 0o755)
		}
		return executor.Result{}, nil
	}
	for _, bad := range []string{"7", "1x", "13", "22; rm -rf /"} {
		if _, err := call(t, env, nodeInstall, map[string]string{"version": bad}); code(err) != protocol.CodeInvalidParams {
			t.Errorf("node %q: %v", bad, err)
		}
	}
	if _, err := call(t, env, nodeInstall, map[string]string{"version": "26"}); err != nil {
		t.Fatal(err)
	}
	var fnm string
	for _, c := range dr.Calls() {
		if c.Name == "fnm" {
			fnm = c.String()
		}
	}
	if !strings.Contains(apt, "install libatomic1") {
		t.Errorf("libatomic1, which Node 26 needs: %q", apt)
	}
	if !strings.Contains(fnm, "--fnm-dir "+filepath.Dir(env.Cfg.NodeDir)+" install 26") {
		t.Fatalf("fnm: %q", fnm)
	}
	if b, _ := os.ReadFile(env.Cfg.InstallFlags); string(b) != "--yes\n--node=22,24,26\n" {
		t.Fatalf("flags after install: %q", b)
	}

	if _, err := call(t, env, nodeRemove, map[string]string{"version": "26"}); code(err) != protocol.CodeConflict {
		t.Fatal("the newest Node removed")
	}
	_ = saveSiteState(env, siteState{Domain: "ssr.example.com", Mode: "node", NodeVersion: "22"})
	if _, err := call(t, env, nodeRemove, map[string]string{"version": "22"}); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "ssr.example.com") {
		t.Fatalf("a major a site runs on: %v", err)
	}
	if _, err := call(t, env, nodeRemove, map[string]string{"version": "24"}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(nodeMajors(env.Cfg), ","); got != "22,26" {
		t.Fatalf("majors after removing 24: %s", got)
	}
	if b, _ := os.ReadFile(env.Cfg.InstallFlags); string(b) != "--yes\n--node=22,26\n" {
		t.Fatalf("flags after remove: %q", b)
	}
}

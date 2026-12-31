package ops

import (
	"os"
	"os/exec"
	"path/filepath"
	"testing"
)

// Needs root and the right to mount: run where both are (a privileged
// container), skipped elsewhere.
func TestNoSymlinkIsFollowedInAConfinedCopy(t *testing.T) {
	if root := os.Getenv("WSP_TEST_CONFINED"); root != "" {
		if err := confine(root); err != nil {
			os.Stderr.WriteString("SKIP " + err.Error())
			os.Exit(3)
		}
		if b, err := os.ReadFile(filepath.Join(root, "site", "file")); err != nil || string(b) != "own" {
			os.Stderr.WriteString("a plain file is not readable")
			os.Exit(1)
		}
		if l, err := os.Readlink(filepath.Join(root, "site", "dir")); err != nil || l == "" {
			os.Stderr.WriteString("a symlink cannot be read as one")
			os.Exit(1)
		}
		for _, p := range []string{"site/dir/f", "site/link"} {
			if _, err := os.ReadFile(filepath.Join(root, p)); err == nil {
				os.Stderr.WriteString(p + " was followed")
				os.Exit(1)
			}
		}
		if err := os.WriteFile(filepath.Join(root, "site", "dir", "new"), nil, 0o600); err == nil {
			os.Stderr.WriteString("written through a symlink")
			os.Exit(1)
		}
		if err := os.WriteFile(filepath.Join(root, "site", "new"), nil, 0o600); err != nil {
			os.Stderr.WriteString("the folder itself is not writable: " + err.Error())
			os.Exit(1)
		}
		os.Exit(0)
	}
	if os.Getuid() != 0 {
		t.Skip("root only")
	}
	root, outside := t.TempDir(), t.TempDir()
	for p, c := range map[string]string{filepath.Join(outside, "f"): "secret", filepath.Join(root, "site", "file"): "own"} {
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(c), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.Symlink(outside, filepath.Join(root, "site", "dir"))
	_ = os.Symlink(filepath.Join(outside, "f"), filepath.Join(root, "site", "link"))
	cmd := exec.Command(os.Args[0], "-test.run", "^TestNoSymlinkIsFollowedInAConfinedCopy$")
	cmd.Env = append(os.Environ(), "WSP_TEST_CONFINED="+root)
	out, err := cmd.CombinedOutput()
	if e, ok := err.(*exec.ExitError); ok && e.ExitCode() == 3 {
		t.Skipf("no mounts here: %s", out)
	}
	if err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	// Only in there: here the symlink still leads out.
	if b, err := os.ReadFile(filepath.Join(root, "site", "dir", "f")); err != nil || string(b) != "secret" {
		t.Errorf("the server's own view changed: %q %v", b, err)
	}
}

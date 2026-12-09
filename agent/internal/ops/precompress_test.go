package ops

import (
	"bytes"
	"compress/gzip"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/protocol"
)

func TestEdgeCompressionLevels(t *testing.T) {
	env, _ := edgeEnv(t)
	l, _ := layoutFor(t, env, "shop.example.com")
	edge, _ := os.ReadFile(l.EdgeFile)
	if !strings.Contains(string(edge), "\tencode zstd gzip\n") {
		t.Fatalf("a site compresses by default:\n%s", edge)
	}

	for level, want := range map[string][]string{
		"fast":   {"zstd fastest", "gzip 1"},
		"strong": {"zstd better", "gzip 7"},
	} {
		if _, err := call(t, env, siteEdge, map[string]any{"domain": "shop.example.com", "compression": level}); err != nil {
			t.Fatal(err)
		}
		edge, _ = os.ReadFile(l.EdgeFile)
		for _, w := range want {
			if !strings.Contains(string(edge), w) {
				t.Errorf("%s: missing %q:\n%s", level, w, edge)
			}
		}
	}

	if _, err := call(t, env, siteEdge, map[string]any{"domain": "shop.example.com", "compression": "off"}); err != nil {
		t.Fatal(err)
	}
	edge, _ = os.ReadFile(l.EdgeFile)
	if strings.Contains(string(edge), "encode") {
		t.Fatalf("compression off still encodes:\n%s", edge)
	}
	if _, st := layoutFor(t, env, "shop.example.com"); st.Edge == nil || st.Edge.Compression != "off" {
		t.Fatal("the setting alone is kept (the edge settings are not empty)")
	}

	if _, err := call(t, env, siteEdge, map[string]any{"domain": "shop.example.com", "compression": "br 11"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("unknown level: %v", err)
	}
}

func TestSitePrecompressRunsAsSiteUser(t *testing.T) {
	env, dr := edgeEnv(t)
	out, err := call(t, env, sitePrecompress, map[string]any{"domain": "shop.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(asJSON(out), `"release":"initial"`) {
		t.Fatalf("answer: %s", asJSON(out))
	}
	l, _ := layoutFor(t, env, "shop.example.com")
	found := false
	for _, c := range dr.Calls() {
		args := strings.Join(c.Args, " ")
		if c.Name == "systemd-run" && strings.Contains(args, "wsp-precompress") {
			found = true
			if !strings.Contains(args, "--uid="+l.User) || !strings.Contains(args, filepath.Join(l.Home, "releases/initial/public")+" make") {
				t.Errorf("not as the site user on the release's public/: %s", args)
			}
		}
	}
	if !found {
		t.Fatal("no precompression ran")
	}

	if _, err := call(t, env, sitePrecompress, map[string]any{"domain": "shop.example.com", "remove": true}); err != nil {
		t.Fatal(err)
	}

	// Not beside a deploy of the same site.
	if !beginDeploy("shop.example.com") {
		t.Fatal("claim")
	}
	defer endDeploy("shop.example.com")
	if _, err := call(t, env, sitePrecompress, map[string]any{"domain": "shop.example.com"}); code(err) != protocol.CodeConflict {
		t.Fatalf("beside a deploy: %v", err)
	}
}

func TestSitePrecompressClassicOnly(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "w.example.com", "framework": "laravel", "mode": "worker"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, sitePrecompress, map[string]any{"domain": "w.example.com"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("worker site: %v", err)
	}
}

// The script itself, on Linux (GNU stat, bash 4+).
func TestPrecompressScript(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("GNU coreutils and bash 4 needed")
	}
	dir := t.TempDir()
	pub := filepath.Join(dir, "public")
	manifest := filepath.Join(dir, precompressManifest)
	css := strings.Repeat("body { color: #333; margin: 0 auto; }\n", 200)
	write := func(rel, body string) {
		p := filepath.Join(pub, rel)
		_ = os.MkdirAll(filepath.Dir(p), 0o755)
		if err := os.WriteFile(p, []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	write("build/app.css", css)
	write("build/app.js", strings.Repeat("console.log('hello world');\n", 200))
	write("small.css", "a{}")                                     // under 1 kB: not worth it
	write("logo.png", strings.Repeat("x", 4096))                  // not text
	write("build/vendor.js", strings.Repeat("var a = 1;\n", 300)) // the build made its own .gz
	write("build/vendor.js.gz", "the build's own")                // never touched
	write(".hidden/secret.json", strings.Repeat(`{"a":1}`, 300))  // hidden: skipped
	br := "0"
	if _, err := exec.LookPath("brotli"); err == nil {
		br = "1"
	}
	run := func(mode string) string {
		var out bytes.Buffer
		cmd := exec.Command("bash", "-c", precompressScript, "wsp-precompress", pub, mode, manifest, br)
		cmd.Stdout, cmd.Stderr = &out, &out
		if err := cmd.Run(); err != nil {
			t.Fatalf("%s: %v\n%s", mode, err, out.String())
		}
		return out.String()
	}

	out := run("make")
	m := precompressStatsRe.FindStringSubmatch(out)
	if m == nil {
		t.Fatalf("no stats: %s", out)
	}
	gz, err := os.Open(filepath.Join(pub, "build/app.css.gz"))
	if err != nil {
		t.Fatal(err)
	}
	zr, err := gzip.NewReader(gz)
	if err != nil {
		t.Fatal(err)
	}
	got, _ := io.ReadAll(zr)
	gz.Close()
	if string(got) != css {
		t.Fatal("the .gz is not the file")
	}
	for _, missing := range []string{"small.css.gz", "logo.png.gz", ".hidden/secret.json.gz"} {
		if _, err := os.Stat(filepath.Join(pub, missing)); err == nil {
			t.Errorf("%s should not exist", missing)
		}
	}
	if b, _ := os.ReadFile(filepath.Join(pub, "build/vendor.js.gz")); string(b) != "the build's own" {
		t.Fatal("the build's own copy was replaced")
	}
	list, _ := os.ReadFile(manifest)
	if !strings.Contains(string(list), "build/app.css.gz") || strings.Contains(string(list), "vendor.js.gz") {
		t.Fatalf("manifest: %s", list)
	}

	// Edited since (over SFTP): made again; the rest is kept.
	css2 := css + "p { color: red; }\n"
	write("build/app.css", css2)
	future := time.Now().Add(time.Minute)
	_ = os.Chtimes(filepath.Join(pub, "build/app.css"), future, future)
	_ = os.Remove(filepath.Join(pub, "build/app.js")) // a source gone: its copy too
	out = run("make")
	if !strings.Contains(out, "made=1 ") && !strings.Contains(out, "made=2 ") {
		t.Fatalf("stale copy not made again: %s", out)
	}
	if _, err := os.Stat(filepath.Join(pub, "build/app.js.gz")); err == nil {
		t.Fatal("copy of a removed file kept")
	}

	// Remove: ours go, the build's stays.
	run("remove")
	if _, err := os.Stat(filepath.Join(pub, "build/app.css.gz")); err == nil {
		t.Fatal("our copy survived remove")
	}
	if _, err := os.Stat(filepath.Join(pub, "build/vendor.js.gz")); err != nil {
		t.Fatal("remove took the build's own copy")
	}
	if _, err := os.Stat(manifest); err == nil {
		t.Fatal("manifest left after remove")
	}
}

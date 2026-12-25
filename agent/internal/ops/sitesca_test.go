package ops

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/fsx"
)

func TestSitesShareOneCAInAMirror(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.ProxyConfig = filepath.Join(filepath.Dir(env.Cfg.ProxySitesDir), "Caddyfile")
	if err := saveSiteState(env, siteState{Domain: "a.firma.lan", Mode: "classic", PHPVersion: "8.4", TLS: "internal"}); err != nil {
		t.Fatal(err)
	}
	st, l, err := loadSite(env, "a.firma.lan")
	if err != nil {
		t.Fatal(err)
	}
	if l.TLSDirective != "tls internal" {
		t.Fatalf("without a mirror: %q", l.TLSDirective)
	}
	put := func(path, text string) {
		t.Helper()
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(text), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	put(l.EdgeFile, "old")
	for _, f := range []string{"root.crt", "root.key", "intermediate.crt", "intermediate.key"} {
		put(filepath.Join(authorityDir(env.Cfg, "local"), f), "own "+f)
	}
	if err := makeSitesCA(context.Background(), env); err != nil {
		t.Fatal(err)
	}
	if b, _ := sitesRootCA(env.Cfg); string(b) != "own root.crt" {
		t.Errorf("the shared CA is not this server's: %q", b)
	}
	b, _ := os.ReadFile(l.EdgeFile)
	if !strings.Contains(string(b), "ca sites") || strings.Contains(string(b), "tls internal") {
		t.Errorf("the site's block:\n%s", b)
	}
	// It goes to the standby with the state, and is accepted there.
	found := false
	for _, p := range serverPaths(env) {
		found = found || p == sitesCAFile(env.Cfg)
	}
	if !found || !restoreAllowed(env, sitesCAFile(env.Cfg)) {
		t.Error("the CA's definition does not go along with the state")
	}
	_ = st
}

func TestOnlyTheServerThatSetTheMirrorUpMakesTheCA(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.ProxyConfig = filepath.Join(filepath.Dir(env.Cfg.ProxySitesDir), "Caddyfile")
	ensureSitesCA(context.Background(), env, &mirrorState{Role: rolePrimary}, t.Logf)
	if fsx.Exists(sitesCAFile(env.Cfg)) {
		t.Error("made without the mirror's CA key")
	}
}

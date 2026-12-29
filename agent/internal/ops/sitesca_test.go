package ops

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"math/big"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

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

// A server that took the sites over has the other server's CA for them, and
// its own for its panel: the phones paired with it need the latter.
func TestThePanelsRootIsNotTheSites(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.ProxyConfig = filepath.Join(filepath.Dir(env.Cfg.ProxySitesDir), "Caddyfile")
	roots := map[string]string{}
	for _, name := range []string{"local", sitesCAName} {
		key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
		if err != nil {
			t.Fatal(err)
		}
		tpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: name}, NotAfter: time.Now().Add(time.Hour)}
		der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &key.PublicKey, key)
		if err != nil {
			t.Fatal(err)
		}
		b := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})
		roots[name] = string(b)
		if err := os.MkdirAll(authorityDir(env.Cfg, name), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(authorityDir(env.Cfg, name), "root.crt"), b, 0o644); err != nil {
			t.Fatal(err)
		}
	}
	check := func(sites string) {
		t.Helper()
		out, err := sslRootCA(context.Background(), env, nil)
		if err != nil {
			t.Fatal(err)
		}
		m := out.(map[string]any)
		if m["pem"] != roots[sites] || m["subject"] != sites || m["panel_pem"] != roots["local"] {
			t.Errorf("sites %v (want %s), the panel's is its own: %v", m["subject"], sites, m["panel_pem"] == roots["local"])
		}
	}
	check("local")
	if err := os.WriteFile(sitesCAFile(env.Cfg), []byte(sitesCAConfig), 0o644); err != nil {
		t.Fatal(err)
	}
	check(sitesCAName)
}

func TestOnlyTheServerThatSetTheMirrorUpMakesTheCA(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.ProxyConfig = filepath.Join(filepath.Dir(env.Cfg.ProxySitesDir), "Caddyfile")
	ensureSitesCA(context.Background(), env, &mirrorState{Role: rolePrimary}, t.Logf)
	if fsx.Exists(sitesCAFile(env.Cfg)) {
		t.Error("made without the mirror's CA key")
	}
}

package ops

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/fsx"
)

func TestKeepLocalCertsPutsAutomaticSitesOnTheInternalCA(t *testing.T) {
	env, _ := testEnv(t)
	for _, d := range []string{"a.example.com", "aside.example.com", "own.firma.cz", "intra.lan"} {
		if _, err := call(t, env, siteCreate, map[string]string{"domain": d, "framework": "php", "php_version": "8.4"}); err != nil {
			t.Fatal(err)
		}
	}
	crt, key := selfSigned(t, "own.firma.cz")
	if _, err := call(t, env, siteTLS, map[string]string{"domain": "own.firma.cz", "mode": "custom", "cert": crt, "key": key}); err != nil {
		t.Fatal(err)
	}
	// A mirror's node that does not serve has the block put aside.
	onEdge := filepath.Join(env.Cfg.ProxySitesDir, "aside.example.com.caddy")
	aside := filepath.Join(fencedEdgeDir(env), "aside.example.com.caddy")
	if err := env.FS.MkdirAll(fencedEdgeDir(env), 0o700, fsx.Root); err != nil {
		t.Fatal(err)
	}
	if err := os.Rename(onEdge, aside); err != nil {
		t.Fatal(err)
	}

	changed, err := KeepLocalCerts(env)
	if err != nil {
		t.Fatal(err)
	}
	slices.Sort(changed)
	if !slices.Equal(changed, []string{"a.example.com", "aside.example.com"}) {
		t.Errorf("only the automatic ones change: %v", changed)
	}
	for _, f := range []string{filepath.Join(env.Cfg.ProxySitesDir, "a.example.com.caddy"), aside} {
		if !strings.Contains(read2(t, f), "\ttls internal\n") {
			t.Errorf("%s:\n%s", f, read2(t, f))
		}
	}
	if fsx.Exists(onEdge) {
		t.Error("a block put aside must not come back to the edge")
	}
	if st, _, _ := loadSite(env, "a.example.com"); st.TLS != "internal" {
		t.Errorf("the panel shows what the site has: %q", st.TLS)
	}
	if st, _, _ := loadSite(env, "own.firma.cz"); st.TLS != "custom" {
		t.Errorf("an uploaded certificate stays: %q", st.TLS)
	}
	if again, err := KeepLocalCerts(env); err != nil || len(again) != 0 {
		t.Errorf("a second run changes nothing: %v %v", again, err)
	}

	// The way out: the site's own setting.
	if _, err := call(t, env, siteTLS, map[string]string{"domain": "a.example.com", "mode": "auto"}); err != nil {
		t.Fatal(err)
	}
	if edge := read2(t, filepath.Join(env.Cfg.ProxySitesDir, "a.example.com.caddy")); strings.Contains(edge, "tls internal") {
		t.Errorf("switched to Let's Encrypt:\n%s", edge)
	}
}

func TestKeepLocalCertsLetsMailHostsFallBack(t *testing.T) {
	env, _ := mailTestEnv(t)
	for _, d := range []string{"firma.cz", "firma.lan"} {
		if _, err := call(t, env, mailDomainSet, map[string]any{"domain": d, "enabled": true}); err != nil {
			t.Fatal(err)
		}
	}
	before := read2(t, env.Cfg.MailEdgeFile)
	if strings.Contains(before, "issuer") || strings.Count(before, "tls internal") != 2 {
		t.Errorf("a public domain is automatic, an internal one is on the internal CA:\n%s", before)
	}
	if _, err := KeepLocalCerts(env); err != nil {
		t.Fatal(err)
	}
	kept := read2(t, env.Cfg.MailEdgeFile)
	if strings.Count(kept, "\t\tissuer acme\n\t\tissuer internal\n") != 2 || strings.Count(kept, "tls internal") != 2 {
		t.Errorf("firma.cz falls back to the internal CA:\n%s", kept)
	}
	// It lasts over the domain's next change.
	if _, err := call(t, env, mailDomainSet, map[string]any{"domain": "firma.cz", "enabled": true, "autoconfig": false}); err != nil {
		t.Fatal(err)
	}
	if edge := read2(t, env.Cfg.MailEdgeFile); strings.Count(edge, "issuer internal") != 1 {
		t.Errorf("after a change:\n%s", edge)
	}
}

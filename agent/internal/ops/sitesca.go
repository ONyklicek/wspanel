package ops

import (
	"context"
	"crypto/x509"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
)

// The internal CA of a mirror's sites.
//
// Each server's edge has a CA of its own ("local"): its panel's certificate
// comes from it, and so did those of the sites on the internal CA. After a
// takeover the other server renewed them (they live for hours) from its own
// CA, which the computers in the network do not trust, and a switchover back
// brought those certificates along. In a mirror the sites therefore have a
// CA of their own ("sites"), the same on both servers. It starts as a copy of
// the CA of the server the mirror was set up on: what already trusts that
// server's root certificate goes on trusting the sites, wherever they run.
//
// The copy lies in the edge's storage and the definition beside the edge's
// Caddyfile; both are part of the state the standby applies when promoted.

const sitesCAName = "sites"

func authorityDir(cfg config.Config, name string) string {
	return filepath.Join(cfg.ProxyStorage, "pki", "authorities", name)
}

// sitesCAFile defines the CA for the edge (imported in the global options).
func sitesCAFile(cfg config.Config) string {
	return filepath.Join(filepath.Dir(cfg.ProxyConfig), "pki-sites.caddy")
}

const sitesCAConfig = `# Managed by WSPanel agent. The internal CA of the mirror's sites, the same on both servers.
pki {
	ca sites {
		name "WSPanel sites"
	}
}
`

// sitesCA: the sites have the mirror's shared CA.
func sitesCA(cfg config.Config) bool { return fsx.Exists(sitesCAFile(cfg)) }

// internalTLS: the edge's tls directive of a site on the internal CA.
func internalTLS(cfg config.Config) string {
	if !sitesCA(cfg) {
		return "tls internal"
	}
	return "tls {\n\t\tissuer internal {\n\t\t\tca " + sitesCAName + "\n\t\t}\n\t}"
}

// sitesRootCA: the root certificate the sites on the internal CA lead to.
func sitesRootCA(cfg config.Config) ([]byte, error) {
	name := "local"
	if sitesCA(cfg) {
		name = sitesCAName
	}
	return os.ReadFile(filepath.Join(authorityDir(cfg, name), "root.crt"))
}

// ensureSitesCA gives the mirror's sites their shared CA, once. Only the
// server that set the mirror up does it (it holds the mirror's CA key: one
// choice both servers agree on), while it serves and the standby runs the
// same version (an older one would not know the CA).
func ensureSitesCA(ctx context.Context, env *Env, st *mirrorState, logf func(string, ...any)) {
	if env.Cfg.DryRun || sitesCA(env.Cfg) || st.Role != rolePrimary || !fsx.Exists(mirrorFile(env, "ca.key")) {
		return
	}
	if peer := mirrorRuntime.peerInfo(); peer == nil || peer.Role != roleStandby || peer.Version != Version || peer.Action != "" {
		return
	}
	// An edge configuration from before this CA does not import it.
	if b, err := os.ReadFile(env.Cfg.ProxyConfig); err != nil || !strings.Contains(string(b), "/pki-*.caddy") {
		return
	}
	if !fsx.Exists(filepath.Join(authorityDir(env.Cfg, "local"), "root.key")) {
		return // no internal certificate yet
	}
	if time.Since(sitesCATried) < 10*time.Minute {
		return
	}
	sitesCATried = time.Now()
	if err := withMutate(env, func() error { return makeSitesCA(ctx, env) }); err != nil {
		logf("mirror: the sites' shared CA: %v", err)
		mirrorRuntime.event("warning", "společná certifikační autorita webů se nepodařila nastavit, weby zůstávají u dosavadní: %v", err)
		return
	}
	mirrorRuntime.event("info", "weby s interním certifikátem mají na obou serverech společnou certifikační autoritu (kořenový certifikát tohoto serveru)")
	mirrorNudged()
}

// sitesCATried: a refusal is not repeated every tick (the loop only).
var sitesCATried time.Time

func makeSitesCA(ctx context.Context, env *Env) error {
	owner, err := lookupOwner(env, env.Cfg.ProxyGroup)
	if err != nil {
		return err
	}
	from, to := authorityDir(env.Cfg, "local"), authorityDir(env.Cfg, sitesCAName)
	if err := env.FS.MkdirAll(to, 0o700, owner); err != nil {
		return err
	}
	for _, f := range []string{"root.crt", "root.key", "intermediate.crt", "intermediate.key"} {
		b, err := os.ReadFile(filepath.Join(from, f))
		if err != nil {
			return err
		}
		if err := env.FS.WriteFile(filepath.Join(to, f), b, 0o600, owner); err != nil {
			return err
		}
	}
	if err := env.FS.WriteFile(sitesCAFile(env.Cfg), []byte(sitesCAConfig), 0o644, fsx.Root); err != nil {
		return err
	}
	// Validated and reloaded once; refused, the sites keep what they had.
	if _, err := renderEdges(ctx, env); err != nil {
		_ = os.Remove(sitesCAFile(env.Cfg))
		return err
	}
	return renderMailEdge(ctx, env)
}

// newestCert: of the edge's certificates for a host (one per CA it ever had
// one from) the one that is valid the longest, "" none.
func newestCert(cfg config.Config, host string) string {
	files, _ := filepath.Glob(filepath.Join(cfg.ProxyStorage, "certificates", "*", host, host+".crt"))
	best := ""
	var until int64
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		block, _ := pem.Decode(b)
		if block == nil {
			continue
		}
		c, err := x509.ParseCertificate(block.Bytes)
		if err == nil && (best == "" || c.NotAfter.Unix() > until) {
			best, until = f, c.NotAfter.Unix()
		}
	}
	return best
}

package ops

import (
	"os"
	"path/filepath"

	"wspanel/agent/internal/fsx"
)

// Servers installed with --local-certs up to 1.29.2 had Caddy's local_certs in
// the edge's global options: every certificate came from the server's own CA,
// whatever a site said. The option is gone (it is the panel's alone now), so
// what relied on it says so itself.

// KeepLocalCerts puts every site with automatic certificates on the internal
// CA, which is what it has had, and lets the mail hosts fall back to it. The
// computers in the network trust that CA and Let's Encrypt may not reach the
// server; a public site is switched in its HTTPS settings. The installer
// runs it before it writes the edge's configuration without local_certs, and
// reloads the edge itself. Returns the sites changed.
func KeepLocalCerts(env *Env) ([]string, error) {
	var changed []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.TLS != "" && st.TLS != "auto" {
			continue
		}
		st.TLS = "internal"
		l, err := layout(env.Cfg, st)
		if err != nil {
			return changed, err
		}
		block, err := render("edge-site.caddy.tmpl", l)
		if err != nil {
			return changed, err
		}
		// The block where it is: on the edge, or put aside on a node of a
		// mirror that does not serve.
		for _, f := range []string{l.EdgeFile, filepath.Join(fencedEdgeDir(env), filepath.Base(l.EdgeFile))} {
			if !fsx.Exists(f) {
				continue
			}
			if err := env.FS.WriteFile(f, block, 0o644, fsx.Root); err != nil {
				return changed, err
			}
		}
		// The state last: a run cut off before it does the site again.
		if err := saveSiteState(env, st); err != nil {
			return changed, err
		}
		changed = append(changed, st.Domain)
	}
	return changed, keepLocalMailCerts(env)
}

func keepLocalMailCerts(env *Env) error {
	if !fsx.Exists(mailStatePath(env)) {
		return nil
	}
	st, err := loadMail(env)
	if err != nil {
		return err
	}
	for _, md := range st.Domains {
		md.LocalCA = true
	}
	if err := writeMailState(env, st); err != nil {
		return err
	}
	if _, err := os.Stat(env.Cfg.MailEdgeFile); err != nil {
		return nil // no mail hosts on the edge
	}
	block, err := mailEdgeBlock(env, st, sortedKeys(st.Domains))
	if err != nil {
		return err
	}
	return env.FS.WriteFile(env.Cfg.MailEdgeFile, block, 0o644, fsx.Root)
}

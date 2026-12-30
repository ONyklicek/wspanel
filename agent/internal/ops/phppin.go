package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Which PHP versions apt may bring, and which the panel offers.
//
// sury moves its unversioned metapackages (php-cli, php-intl, ...: composer
// and Roundcube depend on them) to each new PHP the day it comes out. Left
// alone, an ordinary server update installed PHP 8.6, which the panel had not
// set up (no pool, no php.ini additions, Debian's composer does not survive
// it), and with it Apache, which took port 80 from the edge. So apt is pinned:
// no PHP above the "ceiling" (the newest the agent knows, or a newer one the
// administrator installed), and the metapackages are Debian's, which name
// Debian's PHP (sury builds that one as well; its php-common stays, its
// php8.x packages need it).
//
// A newer PHP is still offered: phpOffered finds what sury publishes, and
// php.install raises the ceiling to the version asked for before apt runs.

var (
	phpVersionRe = regexp.MustCompile(`^(7\.4|[89]\.[0-9]{1,2})$`)
	phpFPMPkgRe  = regexp.MustCompile(`^php([89]\.[0-9]{1,2})-fpm$`)
)

// phpMetapackages: sury's unversioned packages, kept at Debian's.
var phpMetapackages = []string{"php", "php-cli", "php-fpm", "php-cgi", "php-intl", "php-mbstring", "php-xml", "php-curl", "php-zip", "php-gd", "php-sqlite3", "php-mysql", "php-pgsql", "php-readline", "php-bcmath"}

// phpCompare orders PHP minors numerically (8.10 after 8.9).
func phpCompare(a, b string) int {
	pa, pb := strings.SplitN(a, ".", 2), strings.SplitN(b, ".", 2)
	for i := 0; i < 2; i++ {
		var x, y int
		if i < len(pa) {
			x, _ = strconv.Atoi(pa[i])
		}
		if i < len(pb) {
			y, _ = strconv.Atoi(pb[i])
		}
		if x != y {
			return x - y
		}
	}
	return 0
}

// phpCeiling: the newest PHP apt may install, the newest of what the agent
// knows and what is installed.
func phpCeiling(installed ...string) string {
	ceiling := InstallablePHP[len(InstallablePHP)-1]
	for _, v := range installed {
		if phpVersionRe.MatchString(v) && phpCompare(v, ceiling) > 0 {
			ceiling = v
		}
	}
	return ceiling
}

// phpPinContent: the apt preferences for ceiling.
func phpPinContent(ceiling string) []byte {
	major, _ := strconv.Atoi(strings.SplitN(ceiling, ".", 2)[0])
	minor, _ := strconv.Atoi(strings.SplitN(ceiling, ".", 2)[1])
	var newer []string
	for n := minor + 1; n <= 9; n++ {
		newer = append(newer, fmt.Sprintf("php%d.%d*", major, n))
	}
	for m := major + 1; m <= 9; m++ {
		newer = append(newer, fmt.Sprintf("php%d*", m))
	}
	var b strings.Builder
	fmt.Fprintf(&b, "# Managed by WSPanel: no PHP newer than %s (a newer one is installed from the panel, Server → PHP).\n", ceiling)
	if len(newer) > 0 {
		fmt.Fprintf(&b, "Package: %s\nPin: release *\nPin-Priority: -1\n\n", strings.Join(newer, " "))
	}
	fmt.Fprintf(&b, "Package: %s\nPin: origin packages.sury.org\nPin-Priority: 100\n", strings.Join(phpMetapackages, " "))
	return []byte(b.String())
}

// WritePHPPin writes the pin for the newest of the agent's versions and
// installed (install.sh: panel-agent -php-pin <versions>), and returns that
// ceiling.
func WritePHPPin(path string, installed ...string) (string, error) {
	ceiling := phpCeiling(installed...)
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return "", err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, phpPinContent(ceiling), 0o644); err != nil {
		return "", err
	}
	return ceiling, os.Rename(tmp, path)
}

// writePHPPin: the same from an operation, for what is installed plus extra.
func writePHPPin(env *Env, extra ...string) error {
	if env.Cfg.PHPPin == "" {
		return nil
	}
	_, err := WritePHPPin(env.Cfg.PHPPin, append(slices.Clone(env.Cfg.PHPVersions), extra...)...)
	return err
}

// phpOffered: the versions php.install accepts: the ones the agent knows,
// and any newer one sury publishes (apt lists it although the pin keeps it
// from being installed by itself).
func phpOffered(ctx context.Context, env *Env) []string {
	out := slices.Clone(InstallablePHP)
	if res, err := env.Exec.Run(ctx, "apt-cache", "pkgnames", "php"); err == nil {
		for _, pkg := range strings.Fields(res.Stdout) {
			m := phpFPMPkgRe.FindStringSubmatch(pkg)
			if m != nil && phpCompare(m[1], InstallablePHP[len(InstallablePHP)-1]) > 0 && !slices.Contains(out, m[1]) {
				out = append(out, m[1])
			}
		}
	}
	slices.SortFunc(out, phpCompare)
	return out
}

// phpIsNew: a version newer than the agent was built knowing (set up the same
// way, but offered as new: the panel has not been tested with it).
func phpIsNew(v string) bool {
	return phpCompare(v, InstallablePHP[len(InstallablePHP)-1]) > 0
}

// phpRemove removes a PHP version from the server (async: apt). Refused for
// the panel's own PHP, for a version sites run on (they move to another one
// first: the panel's "Převést weby"), and when apt would take anything else
// with it (sury's php-cli at that version: composer would go too).
func phpRemove(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Version string `json:"version"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validate.OneOf("version", p.Version, env.Cfg.PHPVersions); err != nil {
		return nil, err
	}
	if p.Version == env.Cfg.DefaultPHPVer {
		return nil, protocol.Conflict("PHP " + p.Version + " is the panel's own PHP and the default for new sites: it stays")
	}
	var on []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.Mode != "worker" && st.PHPVersion == p.Version {
			on = append(on, st.Domain)
		}
	}
	// Sites from before the state file: their pools.
	pools, _ := filepath.Glob(filepath.Join(config.ForVersion(env.Cfg.FPMPoolDir, p.Version), "*.conf"))
	for _, f := range pools {
		if b := filepath.Base(f); b != "00-wspanel-idle.conf" && b != "www.conf" && len(on) == 0 {
			on = append(on, strings.TrimSuffix(b, ".conf"))
		}
	}
	if len(on) > 0 {
		slices.Sort(on)
		return nil, protocol.Conflict("PHP " + p.Version + " runs " + strings.Join(slices.Compact(on), ", ") + ": move them to another version first")
	}
	installed, _ := phpPackages(ctx, env, p.Version)
	pkgs := []string{}
	if res, err := env.Exec.Run(ctx, "dpkg-query", "-W", "-f", "${Package}\t${db:Status-Status}\n", "php"+p.Version+"-*"); err == nil {
		for _, line := range strings.Split(res.Stdout, "\n") {
			if pkg, status, ok := strings.Cut(strings.TrimSpace(line), "\t"); ok && status == "installed" && strings.HasPrefix(pkg, "php"+p.Version+"-") {
				pkgs = append(pkgs, pkg)
			}
		}
	}
	if len(pkgs) > 0 {
		// remove, not purge: the simulation lists "Remv" lines (aptRemovals); what
		// goes with them is the same.
		sim, err := env.Exec.Run(ctx, "apt-get", append([]string{"remove", "--simulate", "-q"}, pkgs...)...)
		if err != nil {
			return nil, err
		}
		var others []string
		for _, r := range aptRemovals(sim.Stdout, "") {
			if !slices.Contains(pkgs, r) {
				others = append(others, r)
			}
		}
		if len(others) > 0 {
			return nil, protocol.Conflict("removing PHP " + p.Version + " would also remove " + strings.Join(others, ", ") + "; nothing was removed")
		}
	}
	out := map[string]any{"version": p.Version, "changed": true, "packages": pkgs, "extensions": nonNil(installed)}
	if env.Cfg.DryRun {
		out["dry_run"] = true
		return out, nil
	}
	unit := config.ForVersion(env.Cfg.FPMUnit, p.Version)
	_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", unit)
	if len(pkgs) > 0 {
		if _, err := env.Exec.RunIO(ctx, nil, nil, "apt-get", append([]string{"purge", "-y", "-q"}, pkgs...)...); err != nil {
			return nil, err
		}
	}
	// What the panel added (php.ini additions, the idle pool, the unit's
	// drop-in): not the packages' conffiles, so purge leaves them.
	if dir := filepath.Dir(filepath.Dir(config.ForVersion(env.Cfg.FPMPoolDir, p.Version))); filepath.Base(dir) == p.Version {
		_ = os.RemoveAll(dir)
	}
	_ = os.RemoveAll(filepath.Join(env.Cfg.SystemdDir, unit+".d"))
	_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	env.Cfg.PHPVersions = slices.DeleteFunc(env.Cfg.PHPVersions, func(v string) bool { return v == p.Version })
	if err := persistConfigKey(env, "php_versions", env.Cfg.PHPVersions); err != nil {
		return nil, fmt.Errorf("PHP %s removed, but saving agent.json failed: %w", p.Version, err)
	}
	if err := dropInstallFlag(env, "--php=", p.Version); err != nil {
		return nil, err
	}
	if err := writePHPPin(env); err != nil {
		return nil, err
	}
	out["installed"] = env.Cfg.PHPVersions
	return out, nil
}

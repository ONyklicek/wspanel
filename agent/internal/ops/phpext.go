package ops

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"path/filepath"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/protocol"
)

// PHP extensions by what a site needs: a PHP module name (as composer's
// ext-* or `php -m` spell it) maps to the sury package that brings it, and
// a deploy installs what composer.json / composer.lock require and the site's
// PHP version lacks, before composer itself refuses the platform.

// phpExtAliases: module names whose package is named otherwise.
var phpExtAliases = map[string]string{
	"pdo_mysql": "mysql", "mysqli": "mysql", "mysqlnd": "mysql",
	"pdo_pgsql":    "pgsql",
	"pdo_sqlite":   "sqlite3",
	"pdo_sqlsrv":   "pdo-sqlsrv",
	"pdo_odbc":     "odbc",
	"pdo_dblib":    "sybase",
	"pdo_firebird": "interbase",
	"dom":          "xml", "simplexml": "xml", "xmlreader": "xml", "xmlwriter": "xml", "libxml": "xml",
	"zend-opcache": "opcache", "zend opcache": "opcache",
}

// phpExtNoAuto: never installed by a deploy on its own, only by an
// administrator: debuggers and profilers slow every site of that version,
// swoole replaces the request model, and the MSSQL drivers need Microsoft's
// licence accepted.
var phpExtNoAuto = []string{"xdebug", "pcov", "uopz", "xhprof", "excimer", "phpdbg", "swoole", "openswoole", "sqlsrv", "pdo-sqlsrv", "dev"}

// phpExtNeedsODBC: these load only with Microsoft's ODBC driver installed.
var phpExtNeedsODBC = []string{"sqlsrv", "pdo-sqlsrv"}

// phpExtPackage: the sury package suffix (php<v>-<suffix>) for a module name.
func phpExtPackage(module string) string {
	m := strings.ToLower(strings.TrimSpace(module))
	if p, ok := phpExtAliases[m]; ok {
		return p
	}
	return strings.ReplaceAll(m, "_", "-")
}

// composerExtensions: the ext-* a project requires (composer.json require
// and, when present, every locked package's require), as module names.
func composerExtensions(composerJSON, composerLock []byte) []string {
	seen := map[string]bool{}
	add := func(req map[string]any) {
		for k := range req {
			if name, ok := strings.CutPrefix(strings.ToLower(k), "ext-"); ok && name != "" && phpExtRe.MatchString(strings.ReplaceAll(name, " ", "-")) {
				seen[name] = true
			}
		}
	}
	var root struct {
		Require map[string]any `json:"require"`
	}
	if json.Unmarshal(composerJSON, &root) == nil {
		add(root.Require)
	}
	var lock struct {
		Packages []struct {
			Require map[string]any `json:"require"`
		} `json:"packages"`
		Platform any `json:"platform"`
	}
	if len(composerLock) > 0 && json.Unmarshal(composerLock, &lock) == nil {
		for _, p := range lock.Packages {
			add(p.Require)
		}
		if m, ok := lock.Platform.(map[string]any); ok { // [] when empty
			add(m)
		}
	}
	out := make([]string, 0, len(seen))
	for k := range seen {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// phpLoadedModules: the modules a PHP-FPM version loads, lower case.
func phpLoadedModules(ctx context.Context, env *Env, version string) (map[string]bool, error) {
	res, err := env.Exec.Run(ctx, "php-fpm"+version, "-m")
	if err != nil {
		return nil, err
	}
	mods := map[string]bool{}
	for _, l := range strings.Split(res.Stdout, "\n") {
		if l = strings.ToLower(strings.TrimSpace(l)); l != "" && !strings.HasPrefix(l, "[") {
			mods[l] = true
			mods[strings.ReplaceAll(l, " ", "-")] = true
		}
	}
	return mods, nil
}

// extPlan: what of the required modules one PHP version lacks, split into
// packages a deploy may install and those it may not.
type extPlan struct {
	Missing     []string `json:"missing"`     // module names not loaded
	Installable []string `json:"installable"` // packages a deploy installs
	Manual      []string `json:"manual"`      // packages only an administrator adds
	Unavailable []string `json:"unavailable"` // modules no package of the repository brings
}

func planExtensions(required []string, loaded map[string]bool, available []string) extPlan {
	p := extPlan{Missing: []string{}, Installable: []string{}, Manual: []string{}, Unavailable: []string{}}
	for _, m := range required {
		if loaded[m] || loaded[strings.ReplaceAll(m, "_", "-")] {
			continue
		}
		p.Missing = append(p.Missing, m)
		pkg := phpExtPackage(m)
		switch {
		case !slices.Contains(available, pkg):
			p.Unavailable = append(p.Unavailable, m)
		case slices.Contains(phpExtNoAuto, pkg):
			if !slices.Contains(p.Manual, pkg) {
				p.Manual = append(p.Manual, pkg)
			}
		case !slices.Contains(p.Installable, pkg):
			p.Installable = append(p.Installable, pkg)
		}
	}
	return p
}

// installPHPPackages installs extension packages for several versions in one
// apt run (Microsoft's ODBC driver first when an MSSQL driver is among them),
// then checks and reloads each version's PHP-FPM.
func installPHPPackages(ctx context.Context, env *Env, byVersion map[string][]string, acceptEULA bool) error {
	var pkgs []string
	odbc := false
	versions := make([]string, 0, len(byVersion))
	for v, exts := range byVersion {
		if len(exts) == 0 {
			continue
		}
		versions = append(versions, v)
		for _, e := range exts {
			pkgs = append(pkgs, "php"+v+"-"+e)
			odbc = odbc || slices.Contains(phpExtNeedsODBC, e)
		}
	}
	if len(pkgs) == 0 {
		return nil
	}
	sort.Strings(versions)
	if odbc {
		if !acceptEULA {
			return protocol.Conflict("the MSSQL drivers need Microsoft's ODBC driver: accept its licence (EULA) first")
		}
		if _, err := runModuleScript(ctx, env, "mssql-odbc", "install"); err != nil {
			return fmt.Errorf("installing Microsoft's ODBC driver failed: %w", err)
		}
	}
	defer forgetPHPExtensions()
	if _, err := aptRun(ctx, env, append([]string{"--no-install-recommends", "install"}, pkgs...)...); err != nil {
		return err
	}
	for _, v := range versions {
		if containsStr(byVersion[v], "xdebug") {
			if err := xdebugOffByDefault(env, v); err != nil {
				return err
			}
		}
		if err := validateFPM(ctx, env, v); err != nil {
			return err
		}
		if _, err := env.Exec.Run(ctx, "systemctl", "reload", config.ForVersion(env.Cfg.FPMUnit, v)); err != nil {
			return err
		}
	}
	return nil
}

// phpExtensions (async) installs and removes extensions of several PHP
// versions at once: what a version already has, or its repository does not
// carry, is reported and skipped rather than failing the rest.
func phpExtensions(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Versions   []string `json:"versions"`
		Install    []string `json:"install"`
		Remove     []string `json:"remove"`
		AcceptEULA bool     `json:"accept_eula"`
		// SitesOnly: what is new to a version stays off for its sites until
		// a site turns it on for itself (the default: on for every site).
		SitesOnly bool `json:"sites_only"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if len(p.Versions) == 0 || len(p.Versions) > 20 || len(p.Install)+len(p.Remove) == 0 || len(p.Install)+len(p.Remove) > 100 {
		return nil, protocol.Invalid("versions and install/remove: at least one of each")
	}
	for _, v := range p.Versions {
		if !slices.Contains(env.Cfg.PHPVersions, v) {
			return nil, protocol.NotFound("PHP " + v + " is not installed on this server")
		}
	}
	for _, e := range append(slices.Clone(p.Install), p.Remove...) {
		if !phpExtRe.MatchString(e) || slices.Contains(phpCorePackages, e) {
			return nil, protocol.Invalid("extension " + e + ": not an extension package")
		}
	}
	if all := append(slices.Clone(p.Install), p.Remove...); len(slices.Compact(slices.Sorted(slices.Values(all)))) != len(all) {
		return nil, protocol.Invalid("extension: each one once, to install or to remove")
	}
	install := map[string][]string{}
	skipped := map[string][]string{}
	var removePkgs []string
	removeVersions := map[string]bool{}
	for _, v := range p.Versions {
		installed, available := phpPackages(ctx, env, v)
		for _, e := range p.Install {
			switch {
			case slices.Contains(installed, e):
			case !slices.Contains(available, e) && !env.Cfg.DryRun:
				skipped[v] = append(skipped[v], e)
			default:
				install[v] = append(install[v], e)
			}
		}
		for _, e := range p.Remove {
			if slices.Contains(installed, e) {
				removePkgs = append(removePkgs, "php"+v+"-"+e)
				removeVersions[v] = true
			}
		}
	}
	if len(removePkgs) > 0 {
		// apt also removes what depends on a package (php-redis needs
		// igbinary): ask first, and refuse rather than take more than asked.
		sim, err := env.Exec.Run(ctx, "apt-get", append([]string{"remove", "--simulate", "-q"}, removePkgs...)...)
		if err != nil {
			return nil, err
		}
		if others := aptRemovals(sim.Stdout, removePkgs...); len(others) > 0 {
			return nil, protocol.Conflict("removing would also take " + strings.Join(others, ", ") + "; remove those first")
		}
	}
	if err := installPHPPackages(ctx, env, install, p.AcceptEULA); err != nil {
		return nil, err
	}
	if p.SitesOnly {
		for v, exts := range install {
			for _, e := range exts {
				if slices.Contains(phpBaseGlobal, e) {
					continue
				}
				mods, err := phpModulesOf(ctx, env, v, e)
				if err != nil || slices.ContainsFunc(mods, func(m phpModule) bool { return m.Zend }) {
					continue // a Zend extension is the version's (Xdebug: off by its own ini)
				}
				if err := setPHPExtGlobal(ctx, env, v, e, false); err != nil {
					return nil, err
				}
			}
		}
	}
	if len(removePkgs) > 0 {
		defer forgetPHPExtensions()
		if _, err := aptRun(ctx, env, append([]string{"remove"}, removePkgs...)...); err != nil {
			return nil, err
		}
		for v := range removeVersions {
			if err := validateFPM(ctx, env, v); err != nil {
				return nil, err
			}
			if _, err := env.Exec.Run(ctx, "systemctl", "reload", config.ForVersion(env.Cfg.FPMUnit, v)); err != nil {
				return nil, err
			}
		}
	}
	return map[string]any{"installed": install, "removed": nonNil(removePkgs), "skipped": skipped, "changed": len(install) > 0 || len(removePkgs) > 0}, nil
}

// siteComposerFile reads a file of the site's tree as the site user (its
// tree, its links: root never follows them), at most 4 MiB.
func siteComposerFile(ctx context.Context, env *Env, user, path string) []byte {
	var out bytes.Buffer
	if _, err := env.Exec.RunIO(ctx, nil, &out, "setpriv", append(userCreds(user), "/usr/bin/head", "-c", "4194304", "--", path)...); err != nil {
		return nil
	}
	return out.Bytes()
}

// phpSiteExtensions: which extensions a site's current code requires and its
// PHP version lacks (Server → PHP and the site's overview offer them).
func phpSiteExtensions(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string `json:"domain"`
		Version string `json:"version,omitempty"` // another version (before a switch)
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	_, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	version := l.PHPVersion
	if p.Version != "" {
		if !slices.Contains(env.Cfg.PHPVersions, p.Version) {
			return nil, protocol.NotFound("PHP " + p.Version + " is not installed on this server")
		}
		version = p.Version
	}
	if l.Mode != "classic" || version == "" {
		return map[string]any{"version": version, "required": []string{}, "plan": extPlan{Missing: []string{}, Installable: []string{}, Manual: []string{}, Unavailable: []string{}}}, nil
	}
	code := filepath.Join(l.Home, "current")
	required := composerExtensions(siteComposerFile(ctx, env, l.User, filepath.Join(code, "composer.json")), siteComposerFile(ctx, env, l.User, filepath.Join(code, "composer.lock")))
	loaded, err := phpLoadedModules(ctx, env, version)
	if err != nil {
		return nil, err
	}
	_, available := phpPackages(ctx, env, version)
	return map[string]any{"version": version, "required": nonNil(required), "plan": planExtensions(required, loaded, available)}, nil
}

// ensureExtensions: the deploy's step before composer. A classic site's
// missing extensions are installed (unless the site turned that off); a
// worker site's FrankenPHP has a fixed set, so it is only told.
func (d *deployment) ensureExtensions(ctx context.Context) error {
	l, dir := d.l, d.dir()
	required := composerExtensions(siteComposerFile(ctx, d.env, l.User, filepath.Join(dir, "composer.json")), siteComposerFile(ctx, d.env, l.User, filepath.Join(dir, "composer.lock")))
	if len(required) == 0 || l.Mode != "classic" || l.PHPVersion == "" {
		return nil
	}
	loaded, err := phpLoadedModules(ctx, d.env, l.PHPVersion)
	if err != nil {
		d.logf("\n==> PHP extensions\nreading the loaded extensions failed: %v\n", err)
		return nil
	}
	for _, m := range l.PHPExtModules { // what the site has on for itself
		loaded[m] = true
	}
	_, available := phpPackages(ctx, d.env, l.PHPVersion)
	plan := planExtensions(required, loaded, available)
	if len(plan.Missing) == 0 {
		return nil
	}
	d.logf("\n==> PHP extensions\ncomposer requires, PHP %s lacks: %s\n", l.PHPVersion, strings.Join(plan.Missing, ", "))
	if len(plan.Manual) > 0 {
		d.logf("an administrator adds in Server → PHP: %s\n", strings.Join(plan.Manual, ", "))
	}
	if len(plan.Unavailable) > 0 {
		d.logf("no package in the repository: %s\n", strings.Join(plan.Unavailable, ", "))
	}
	if len(plan.Installable) == 0 {
		return nil
	}
	if d.cfg.ManualExtensions {
		d.logf("installing them automatically is off for this site: turn them on in the site's settings (PHP extensions)\n")
		return nil
	}
	d.logf("turning on for this site: %s\n", strings.Join(plan.Installable, ", "))
	var l2 siteLayout
	if err := withMutate(d.env, func() error {
		var err error
		l2, err = addSiteExtensions(ctx, d.env, l.Domain, plan.Installable)
		return err
	}); err != nil {
		return fmt.Errorf("installing PHP extensions failed: %w", err)
	}
	d.l = l2
	d.logf("done: the site's PHP-FPM pool and its command-line PHP load them (the other sites do not)\n")
	return nil
}

// addSiteExtensions turns extensions on for one site (installing what the
// server lacks, off for its other sites) and returns its new layout.
func addSiteExtensions(ctx context.Context, env *Env, domain string, pkgs []string) (siteLayout, error) {
	st, _, err := loadSite(env, domain)
	if err != nil {
		return siteLayout{}, err
	}
	want := slices.Clone(st.PHPExtensions)
	for _, e := range pkgs {
		if !slices.Contains(want, e) && !slices.Contains(phpBaseGlobal, e) {
			want = append(want, e)
		}
	}
	sort.Strings(want)
	if err := ensureSitePackages(ctx, env, st.PHPVersion, want, false); err != nil {
		return siteLayout{}, err
	}
	mods, err := resolveSiteModules(ctx, env, st.PHPVersion, want)
	if err != nil {
		return siteLayout{}, err
	}
	st.PHPExtensions, st.PHPExtModules = want, mods
	if err := saveSiteState(env, st); err != nil {
		return siteLayout{}, err
	}
	l, err := layout(env.Cfg, st)
	if err != nil {
		return siteLayout{}, err
	}
	return l, applySiteExtensions(ctx, env, l)
}

// versionExtensions: before a classic site moves to another PHP version,
// that version gets what the site needs: its own extensions (on for it
// only) and those its composer files require. It returns the site's
// extensions' modules on the new version.
func versionExtensions(ctx context.Context, env *Env, l siteLayout, st *siteState, version string, composer bool) error {
	want := slices.Clone(st.PHPExtensions)
	code := filepath.Join(l.Home, "current")
	if !composer {
		code = "" // only what the site chose
	}
	if composerJSON := siteComposerFile(ctx, env, l.User, filepath.Join(code, "composer.json")); code != "" && composerJSON != nil {
		if loaded, err := phpLoadedModules(ctx, env, version); err == nil {
			_, available := phpPackages(ctx, env, version)
			for _, e := range planExtensions(composerExtensions(composerJSON, siteComposerFile(ctx, env, l.User, filepath.Join(code, "composer.lock"))), loaded, available).Installable {
				if !slices.Contains(want, e) && !slices.Contains(phpBaseGlobal, e) {
					want = append(want, e)
				}
			}
		}
	}
	sort.Strings(want)
	if len(want) == 0 {
		st.PHPExtensions, st.PHPExtModules = nil, nil
		return nil
	}
	if err := ensureSitePackages(ctx, env, version, want, false); err != nil {
		return fmt.Errorf("installing PHP %s extensions the site needs (%s) failed: %w", version, strings.Join(want, ", "), err)
	}
	mods, err := resolveSiteModules(ctx, env, version, want)
	if err != nil {
		return err
	}
	st.PHPExtensions, st.PHPExtModules = want, mods
	return nil
}

var phpExtCache struct {
	sync.Mutex
	at  time.Time
	val map[string][]string
}

// installedPHPExtensions: each PHP version's extension packages, read at
// most every few minutes (the mirror's hello carries it on every beat).
func installedPHPExtensions(env *Env) map[string][]string {
	if env.Cfg.DryRun {
		return nil
	}
	phpExtCache.Lock()
	defer phpExtCache.Unlock()
	if phpExtCache.val != nil && time.Since(phpExtCache.at) < 5*time.Minute {
		return phpExtCache.val
	}
	out := map[string][]string{}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	for _, v := range env.Cfg.PHPVersions {
		installed, _ := phpPackages(ctx, env, v)
		out[v] = nonNil(installed)
	}
	phpExtCache.val, phpExtCache.at = out, time.Now()
	return out
}

// forgetPHPExtensions: after a change, the next hello reads them again.
func forgetPHPExtensions() {
	phpExtCache.Lock()
	phpExtCache.val = nil
	phpExtCache.Unlock()
}

func prefixed(prefix string, s []string) []string {
	out := make([]string, len(s))
	for i, v := range s {
		out[i] = prefix + v
	}
	return out
}

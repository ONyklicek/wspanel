package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// PHP extensions per site, the way PHP selectors of hosting panels do it:
// a version's base set is on for every site; any other extension can be
// installed on the server but left off there (phpdismod: Debian remembers it,
// so an upgrade of the package does not switch it back on), and a site turns
// it on for itself only: in its PHP-FPM pool (php_admin_value[extension])
// and in its command-line PHP (the site's php wrapper: deploys, SSH, workers,
// scheduled tasks). Zend extensions (Xdebug, OPcache) load only when PHP
// starts: they stay version-wide (Xdebug runs in the site's own instance).

// phpBaseGlobal: on for every site of a version (what a version is installed
// with, and the database drivers).
var phpBaseGlobal = []string{"opcache", "intl", "bcmath", "mbstring", "xml", "curl", "zip", "gd", "sqlite3", "redis", "apcu", "igbinary", "msgpack", "mysql", "pgsql", "readline"}

var iniPriorityRe = regexp.MustCompile(`(?m)^;\s*priority\s*=\s*(\d+)`)
var iniExtRe = regexp.MustCompile(`(?m)^\s*(zend_extension|extension)\s*=\s*"?([A-Za-z0-9_./-]+?)(?:\.so)?"?\s*$`)

type phpModule struct {
	Ini      string // the ini's name in mods-available, without .ini (phpenmod's module name)
	Name     string // the .so to load
	Priority int
	Zend     bool
}

// phpModulesOf: the modules a php<v>-<pkg> package brings, from its ini
// files in mods-available.
func phpModulesOf(ctx context.Context, env *Env, version, pkg string) ([]phpModule, error) {
	res, err := env.Exec.Run(ctx, "dpkg-query", "-L", "php"+version+"-"+pkg)
	if err != nil {
		return nil, fmt.Errorf("php%s-%s is not installed", version, pkg)
	}
	var mods []phpModule
	for _, line := range strings.Split(res.Stdout, "\n") {
		line = strings.TrimSpace(line)
		// Most extension packages ship their ini under /usr/share/php<v>-<pkg>/
		// and copy it into mods-available on install (some ship it there).
		if !strings.HasSuffix(line, ".ini") || !(strings.Contains(line, "/mods-available/") || strings.HasPrefix(line, "/usr/share/php")) {
			continue
		}
		etc := filepath.Dir(filepath.Dir(config.ForVersion(env.Cfg.FPMPoolDir, version)))
		if avail := filepath.Join(etc, "mods-available", filepath.Base(line)); fsx.Exists(avail) {
			line = avail
		}
		b, err := os.ReadFile(line) // a root-owned file of the package
		if err != nil {
			continue
		}
		prio := 20
		if m := iniPriorityRe.FindSubmatch(b); m != nil {
			prio, _ = strconv.Atoi(string(m[1]))
		}
		for _, m := range iniExtRe.FindAllSubmatch(b, -1) {
			mods = append(mods, phpModule{Ini: strings.TrimSuffix(filepath.Base(line), ".ini"), Name: filepath.Base(string(m[2])), Priority: prio, Zend: string(m[1]) == "zend_extension"})
		}
	}
	if env.Cfg.DryRun && len(mods) == 0 {
		mods = []phpModule{{Ini: pkg, Name: strings.ReplaceAll(pkg, "-", "_"), Priority: 20}}
	}
	return mods, nil
}

// phpModuleGlobal: whether a module is on for the version's PHP-FPM.
func phpModuleGlobal(env *Env, version, ini string) bool {
	etc := filepath.Dir(filepath.Dir(config.ForVersion(env.Cfg.FPMPoolDir, version)))
	m, _ := filepath.Glob(filepath.Join(etc, "fpm", "conf.d", "*-"+ini+".ini"))
	return len(m) > 0
}

// setPHPExtGlobal turns a package's modules on or off for every site of a
// version (PHP-FPM and CLI), and reloads PHP-FPM.
func setPHPExtGlobal(ctx context.Context, env *Env, version, pkg string, on bool) error {
	mods, err := phpModulesOf(ctx, env, version, pkg)
	if err != nil {
		return err
	}
	var inis []string
	for _, m := range mods {
		inis = append(inis, m.Ini)
	}
	if len(inis) == 0 {
		return nil
	}
	tool := "phpdismod"
	if on {
		tool = "phpenmod"
	}
	if _, err := env.Exec.Run(ctx, tool, append([]string{"-v", version, "-s", "ALL"}, slices.Compact(inis)...)...); err != nil {
		return err
	}
	if err := validateFPM(ctx, env, version); err != nil {
		return err
	}
	_, err = env.Exec.Run(ctx, "systemctl", "reload", config.ForVersion(env.Cfg.FPMUnit, version))
	return err
}

// resolveSiteModules: the .so files a site loads for its extensions, in
// load order (an extension others build on, like igbinary, first), leaving
// out what the version has on for everyone anyway.
func resolveSiteModules(ctx context.Context, env *Env, version string, pkgs []string) ([]string, error) {
	var all []phpModule
	for _, pkg := range pkgs {
		mods, err := phpModulesOf(ctx, env, version, pkg)
		if err != nil {
			return nil, err
		}
		for _, m := range mods {
			if m.Zend {
				return nil, protocol.Invalid("extension " + pkg + ": a Zend extension loads only for the whole PHP version")
			}
			if !phpModuleGlobal(env, version, m.Ini) {
				all = append(all, m)
			}
		}
	}
	sort.SliceStable(all, func(i, j int) bool {
		return all[i].Priority < all[j].Priority || (all[i].Priority == all[j].Priority && all[i].Name < all[j].Name)
	})
	out := []string{}
	for _, m := range all {
		if !slices.Contains(out, m.Name) {
			out = append(out, m.Name)
		}
	}
	return out, nil
}

// phpExtFlags: the command line's -d flags of a site's extensions.
func phpExtFlags(l siteLayout) string {
	var b strings.Builder
	for _, m := range l.PHPExtModules {
		b.WriteString(" -d extension=" + m)
	}
	return b.String()
}

// applySiteExtensions: the site's pool, its command-line PHP, workers and
// tasks (and its Xdebug instance) with its extensions.
func applySiteExtensions(ctx context.Context, env *Env, l siteLayout) error {
	if err := rewritePool(ctx, env, l); err != nil {
		return err
	}
	if err := writeToolLinks(env, l); err != nil {
		return err
	}
	if err := refreshWorkers(ctx, env, l); err != nil {
		return err
	}
	if err := refreshCrons(ctx, env, l); err != nil {
		return err
	}
	return nil // rewritePool brought its own PHP-FPM along
}

// sitePHPExtensions (site.php_extensions, async: apt): the extensions a site
// has on for itself. What the server lacks is installed (left off for the
// other sites); MSSQL's drivers need Microsoft's licence accepted.
func sitePHPExtensions(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain     string   `json:"domain"`
		Extensions []string `json:"extensions"`
		AcceptEULA bool     `json:"accept_eula"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if st.Mode != "classic" || st.PHPVersion == "" {
		return nil, protocol.Invalid("extensions: only classic (PHP-FPM) sites choose their own")
	}
	if len(p.Extensions) > 60 {
		return nil, protocol.Invalid("extensions: at most 60")
	}
	want := []string{}
	for _, e := range p.Extensions {
		if !phpExtRe.MatchString(e) || slices.Contains(phpCorePackages, e) {
			return nil, protocol.Invalid("extension " + e + ": not an extension package")
		}
		if !slices.Contains(want, e) && !slices.Contains(phpBaseGlobal, e) {
			want = append(want, e)
		}
	}
	sort.Strings(want)
	if err := ensureSitePackages(ctx, env, st.PHPVersion, want, p.AcceptEULA); err != nil {
		return nil, err
	}
	mods, err := resolveSiteModules(ctx, env, st.PHPVersion, want)
	if err != nil {
		return nil, err
	}
	st.PHPExtensions, st.PHPExtModules = want, mods
	// What the observation turned on stays its own while the site keeps it.
	st.ObserveExt = slices.DeleteFunc(st.ObserveExt, func(e string) bool { return !slices.Contains(want, e) })
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	l2, err := layout(env.Cfg, st)
	if err != nil {
		return nil, err
	}
	_ = l
	if err := applySiteExtensions(ctx, env, l2); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "extensions": want, "modules": mods}, nil
}

// ensureSitePackages installs what a site chose and the server lacks; a
// package new to the server stays off for its other sites.
func ensureSitePackages(ctx context.Context, env *Env, version string, pkgs []string, acceptEULA bool) error {
	installed, available := phpPackages(ctx, env, version)
	var missing []string
	for _, e := range pkgs {
		if slices.Contains(installed, e) {
			continue
		}
		if !slices.Contains(available, e) && !env.Cfg.DryRun {
			return protocol.NotFound("extension " + e + " is not available for PHP " + version)
		}
		if slices.Contains(phpExtNoAuto, e) && e != "sqlsrv" && e != "pdo-sqlsrv" && e != "excimer" && e != "opentelemetry" {
			return protocol.Invalid("extension " + e + ": an administrator installs it for the whole version (Server → PHP)")
		}
		missing = append(missing, e)
	}
	if len(missing) == 0 {
		return nil
	}
	if err := installPHPPackages(ctx, env, map[string][]string{version: missing}, acceptEULA); err != nil {
		return err
	}
	for _, e := range missing {
		if err := setPHPExtGlobal(ctx, env, version, e, false); err != nil {
			return err
		}
	}
	return nil
}

// phpExtensionScope (php.extension_scope): an installed extension on for
// every site of a version, or only for the sites that choose it.
func phpExtensionScope(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Version   string `json:"version"`
		Extension string `json:"extension"`
		Global    bool   `json:"global"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !slices.Contains(env.Cfg.PHPVersions, p.Version) {
		return nil, protocol.NotFound("PHP " + p.Version + " is not installed on this server")
	}
	if !phpExtRe.MatchString(p.Extension) || slices.Contains(phpCorePackages, p.Extension) {
		return nil, protocol.Invalid("extension: not an extension package")
	}
	if !p.Global {
		mods, err := phpModulesOf(ctx, env, p.Version, p.Extension)
		if err != nil {
			return nil, err
		}
		for _, m := range mods {
			if m.Zend {
				return nil, protocol.Invalid("extension " + p.Extension + ": a Zend extension loads only for the whole PHP version")
			}
		}
	}
	if err := setPHPExtGlobal(ctx, env, p.Version, p.Extension, p.Global); err != nil {
		return nil, err
	}
	// The sites that chose it load it themselves only while it is off for everyone.
	for _, st := range allSiteStates(env.Cfg) {
		if st.Mode != "classic" || st.PHPVersion != p.Version || !slices.Contains(st.PHPExtensions, p.Extension) {
			continue
		}
		mods, err := resolveSiteModules(ctx, env, st.PHPVersion, st.PHPExtensions)
		if err != nil {
			return nil, err
		}
		st.PHPExtModules = mods
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
		l, err := layout(env.Cfg, st)
		if err != nil {
			return nil, err
		}
		if err := applySiteExtensions(ctx, env, l); err != nil {
			return nil, err
		}
	}
	return map[string]any{"version": p.Version, "extension": p.Extension, "global": p.Global}, nil
}

// globalExtensions: a version's installed extensions that are on for every site.
func globalExtensions(ctx context.Context, env *Env, version string, installed []string) []string {
	out := []string{}
	for _, e := range installed {
		mods, err := phpModulesOf(ctx, env, version, e)
		if err != nil || len(mods) == 0 {
			continue
		}
		on := true
		for _, m := range mods {
			on = on && (m.Zend || phpModuleGlobal(env, version, m.Ini))
		}
		if on {
			out = append(out, e)
		}
	}
	return out
}

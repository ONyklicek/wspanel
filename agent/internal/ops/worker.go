package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// workerSpec is a whitelisted long-running command for a framework.
type workerSpec struct {
	Entry       string   // file relative to the release that must exist to start
	Args        []string // arguments after the PHP binary (Python: after the release's .venv python)
	StopTimeout int      // seconds to finish the current job on stop
	Shell       string   // a custom worker's command line, instead of Args
}

// workerSpecs: framework -> worker type -> command. What else may run for
// good is the operator's own command (workerconfig.go).
var workerSpecs = map[string]map[string]workerSpec{
	"laravel": {
		"horizon":   {Entry: "artisan", Args: []string{"artisan", "horizon"}, StopTimeout: 60},
		"queue":     {Entry: "artisan", Args: []string{"artisan", "queue:work", "--sleep=3", "--tries=3", "--max-time=3600", "--memory=256"}, StopTimeout: 60},
		"scheduler": {Entry: "artisan", Args: []string{"artisan", "schedule:work"}, StopTimeout: 30},
		// Reverb listens on an agent-allocated privileged port; the edge routes /app and /apps to it.
		"reverb":    {Entry: "artisan", Args: []string{"artisan", "reverb:start", "--host=127.0.0.1", "--port={port}"}, StopTimeout: 30},
		"pulse":     {Entry: "artisan", Args: []string{"artisan", "pulse:check"}, StopTimeout: 30},
		"pulsework": {Entry: "artisan", Args: []string{"artisan", "pulse:work"}, StopTimeout: 30}, // only with Redis ingest
		// Inertia SSR: the release's server bundle on Node, on an agent-allocated
		// privileged port (no other site can take it and answer with its own HTML).
		"ssr": {Entry: ssrBundle, Args: []string{ssrBundle}, StopTimeout: 10},
	},
	"symfony": {
		"messenger": {Entry: "bin/console", Args: []string{"bin/console", "messenger:consume", "async", "--time-limit=3600", "--memory-limit=256M"}, StopTimeout: 60},
		"scheduler": {Entry: "bin/console", Args: []string{"bin/console", "messenger:consume", "scheduler_default", "--time-limit=3600"}, StopTimeout: 30},
	},
	"django":  celerySpecs,
	"flask":   celerySpecs,
	"fastapi": celerySpecs,
	"python":  celerySpecs,
}

// celerySpecs: Celery's worker and its beat scheduler, run by the release's
// own virtualenv ({celery} = the site's Celery app, see celeryApp). A worker
// stopped with SIGTERM finishes the tasks it holds (warm shutdown). Beat keeps
// its schedule state outside the release, so a deploy does not reset it.
var celerySpecs = map[string]workerSpec{
	"celery":     {Entry: ".venv/bin/celery", Args: []string{"-m", "celery", "-A", "{celery}", "worker", "--loglevel=INFO", "--concurrency={concurrency}"}, StopTimeout: 60},
	"celerybeat": {Entry: ".venv/bin/celery", Args: []string{"-m", "celery", "-A", "{celery}", "beat", "--loglevel=INFO", "--schedule={home}/tmp/celerybeat-schedule"}, StopTimeout: 30},
}

// celeryWorkers need the site's Celery app.
var celeryWorkers = []string{"celery", "celerybeat"}

// WorkerTypes lists all known worker types (for validation messages / UI).
var WorkerTypes = []string{"horizon", "queue", "scheduler", "reverb", "pulse", "pulsework", "ssr", "messenger", "celery", "celerybeat"}

// ssrBundle: what `vite build --ssr` writes with laravel-vite-plugin.
const ssrBundle = "bootstrap/ssr/ssr.js"

// ssrHints: what the app still needs for the SSR worker (English, the panel
// translates): its SSR server and Laravel's config read the port the panel
// gave it. Empty when both do (or the release is not there yet).
func ssrHints(ctx context.Context, env *Env, l siteLayout) []string {
	hints := []string{}
	rel := filepath.Join(l.Home, "current")
	if !fsx.Exists(rel) {
		return hints
	}
	cfg, _ := readSiteFile(ctx, env, l, filepath.Join(rel, "config", "inertia.php"))
	if !strings.Contains(cfg, "INERTIA_SSR_URL") {
		hints = append(hints, "config/inertia.php: ssr.url should be env('INERTIA_SSR_URL', 'http://127.0.0.1:13714')")
	}
	found := false
	for _, f := range []string{"ssr.ts", "ssr.tsx", "ssr.js", "ssr.jsx"} {
		if src, _ := readSiteFile(ctx, env, l, filepath.Join(rel, "resources", "js", f)); src != "" {
			found = true
			if !strings.Contains(src, "INERTIA_SSR_PORT") {
				hints = append(hints, "resources/js/"+f+": createServer(..., Number(process.env.INERTIA_SSR_PORT) || 13714)")
			}
		}
	}
	if !found {
		hints = append(hints, "resources/js/ssr.ts: no SSR entry (php artisan inertia:start-ssr needs one)")
	}
	return hints
}

type workerParams struct {
	Domain string `json:"domain"`
	Worker string `json:"worker"`
	// HTTPS port browsers use for the site (Reverb's client settings); 0 = 443.
	PublicPort int `json:"public_port,omitempty"`
	// Celery workers: the Celery app (-A), stored for the site; empty = the
	// one it has (Django: its project package).
	App string `json:"app,omitempty"`
	workerOptions
}

// workerUnitData builds the unit for a worker, run by workerPHP.
func workerUnitData(env *Env, l siteLayout, typ string, spec workerSpec) unitData {
	if spec.Shell != "" {
		return customUnitData(env, l, typ, spec)
	}
	if l.Mode == "python" {
		return pythonWorkerUnitData(env, l, typ, spec)
	}
	php := workerPHP(env, l)
	args := strings.Join(spec.Args, " ")
	extra := noBindExtra
	if typ == "reverb" {
		args = strings.ReplaceAll(args, "{port}", strconv.Itoa(l.ReverbPort))
		extra = portUnitExtra(l.ReverbPort)
	}
	if typ == "ssr" {
		node := filepath.Join(env.Cfg.ToolsDir, l.User, "node")
		return unitData{
			Description: "WSPanel Inertia SSR for " + l.Domain,
			User:        l.User, Home: l.Home,
			ExecStart: node + " " + args,
			// The bundle reads its port from INERTIA_SSR_PORT (see docs-site/sites/frameworks.md, Inertia SSR).
			Environment: []string{"NODE_ENV=production", "INERTIA_SSR_PORT=" + strconv.Itoa(l.SSRPort), "PATH=" + filepath.Dir(node) + ":/usr/bin:/bin"},
			Extra:       portUnitExtra(l.SSRPort),
			StopTimeout: spec.StopTimeout,
		}
	}
	return unitData{
		Description: fmt.Sprintf("WSPanel %s worker for %s", typ, l.Domain),
		User:        l.User,
		Home:        l.Home,
		ExecStart:   php + " " + args,
		Extra:       extra,
		StopTimeout: spec.StopTimeout,
	}
}

// resolveWorker loads the site and checks that it may have the worker.
func resolveWorker(env *Env, p workerParams) (siteState, siteLayout, error) {
	if !validWorker(p.Worker) {
		return siteState{}, siteLayout{}, protocol.Invalid(fmt.Sprintf("worker: one of %v, or custom_<name> (small letters and digits, at most 24)", WorkerTypes))
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return st, l, err
	}
	if isCustomWorker(p.Worker) {
		return st, l, nil
	}
	if _, ok := workerSpecs[st.Framework][p.Worker]; !ok {
		allowed := make([]string, 0)
		for t := range workerSpecs[st.Framework] {
			allowed = append(allowed, t)
		}
		slices.Sort(allowed)
		return st, l, protocol.Invalid(fmt.Sprintf("worker: %q is not available for framework %s (allowed: %v)", p.Worker, st.Framework, allowed))
	}
	return st, l, nil
}

func workerCreate(ctx context.Context, env *Env, raw json.RawMessage) (_ any, err error) {
	var p workerParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st0, l, err := resolveWorker(env, p)
	if err != nil {
		return nil, err
	}
	if err := p.check(p.Worker); err != nil {
		return nil, err
	}
	if hasWorker(env, l.User, p.Worker) {
		return nil, protocol.Conflict("worker " + p.Worker + " already exists for " + p.Domain)
	}
	if p.PublicPort == 0 {
		p.PublicPort = 443
	}
	if p.PublicPort < 1 || p.PublicPort > 65535 {
		return nil, protocol.Invalid("public_port: 1-65535")
	}
	if isCustomWorker(p.Worker) {
		n := 0
		for w := range st0.Workers {
			if isCustomWorker(w) {
				n++
			}
		}
		if n >= maxCustomWorkers {
			return nil, protocol.Invalid(fmt.Sprintf("worker: at most %d custom workers per site", maxCustomWorkers))
		}
	}
	if err := checkValkeyWorker(st0, p.Worker); err != nil {
		return nil, err
	}
	var rollback undo
	defer func() {
		if err != nil {
			rollback.run()
		}
	}()
	out := map[string]any{"worker": p.Worker, "domain": p.Domain}
	if slices.Contains(celeryWorkers, p.Worker) {
		if l, err = setCeleryApp(ctx, env, st0, p.App, &rollback); err != nil {
			return nil, err
		}
		out["app"] = celeryApp(l)
	} else if p.App != "" {
		return nil, protocol.Invalid("app: only Celery workers take an app")
	}
	if p.Worker == "reverb" || p.Worker == "ssr" {
		// Port (+ Reverb's edge route) first; the state change is rolled back with it.
		st, _, lerr := loadSite(env, p.Domain)
		if lerr != nil {
			return nil, lerr
		}
		prev := st
		port, perr := allocatePort(env)
		if perr != nil {
			return nil, perr
		}
		if p.Worker == "reverb" {
			st.ReverbPort = port
		} else {
			st.SSRPort = port
		}
		if l, err = layout(env.Cfg, st); err != nil {
			return nil, err
		}
		if p.Worker == "reverb" {
			if err = writeEdge(ctx, env, l, &rollback); err != nil {
				return nil, err
			}
		}
		if err = saveSiteState(env, st); err != nil {
			return nil, err
		}
		rollback.add(func() { _ = saveSiteState(env, prev) })
		out["port"] = port
	}
	st1, _, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	// The app's settings before the process starts, so it starts configured.
	if err = workerAppEnv(ctx, env, l, st1, p.Worker, p.PublicPort); err != nil {
		return nil, err
	}
	// What it is set to (also nothing: a worker of this name may have been here before).
	prev := st1
	st1.Workers = withWorker(st1.Workers, p.Worker, &p.workerOptions)
	if err = saveSiteState(env, st1); err != nil {
		return nil, err
	}
	rollback.add(func() { _ = saveSiteState(env, prev) })
	if l, err = layout(env.Cfg, st1); err != nil {
		return nil, err
	}
	rollback.add(func() {
		for _, typ := range workerProcesses(p.Worker, p.workerOptions) {
			_ = removeWorker(context.WithoutCancel(ctx), env, l, typ)
		}
	})
	started, err := applyWorker(ctx, env, l, p.Worker, &rollback)
	if err != nil {
		return nil, err
	}
	out["unit"], out["started"] = currentWorkerUnit(env, l, p.Worker), started
	if p.Worker == "ssr" {
		out["hints"] = ssrHints(ctx, env, l)
	}
	return out, nil
}

func workerDelete(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p workerParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validate.Domain(p.Domain); err != nil {
		return nil, err
	}
	if !validWorker(p.Worker) {
		return nil, protocol.Invalid("worker: a worker of the site")
	}
	wst, wl, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if !hasWorker(env, wl.User, p.Worker) {
		return nil, protocol.NotFound("worker " + p.Worker + " does not exist for " + p.Domain)
	}
	unitName := currentWorkerUnit(env, wl, p.Worker)
	for _, typ := range installedWorkers(env.Cfg, wl.User) {
		if w, _, _ := workerOf(typ); w == p.Worker {
			if err := removeWorker(ctx, env, wl, typ); err != nil {
				return nil, err
			}
		}
	}
	if _, ok := wst.Workers[p.Worker]; ok {
		wst.Workers = withWorker(wst.Workers, p.Worker, nil)
		if err := saveSiteState(env, wst); err != nil {
			return nil, err
		}
	}
	if p.Worker == "ssr" { // release the port
		st, _, err := loadSite(env, p.Domain)
		if err != nil {
			return nil, err
		}
		st.SSRPort = 0
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
	}
	if p.Worker == "reverb" { // drop the edge route and release the port
		st, _, err := loadSite(env, p.Domain)
		if err != nil {
			return nil, err
		}
		st.ReverbPort = 0
		l, err := layout(env.Cfg, st)
		if err != nil {
			return nil, err
		}
		var rb undo
		if err := writeEdge(ctx, env, l, &rb); err != nil {
			rb.run()
			return nil, err
		}
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
	}
	return map[string]string{"unit": unitName, "removed": "true"}, nil
}

// refreshWorkers re-renders a site's worker units after a mode or version
// change (they embed the PHP binary). Workers the new framework does not
// support are removed.
func refreshWorkers(ctx context.Context, env *Env, l siteLayout) error {
	for _, typ := range installedWorkers(env.Cfg, l.User) {
		spec, ok := workerSpecOf(l, typ)
		if !ok {
			if err := removeWorker(ctx, env, l, typ); err != nil {
				return err
			}
			continue
		}
		var rb undo
		if err := writeWorkerTemplate(ctx, env, l, typ, spec, &rb); err != nil {
			rb.run()
			return err
		}
		unit := currentWorkerUnit(env, l, typ)
		if _, err := env.Exec.Run(ctx, "systemctl", "try-restart", unit); err != nil {
			return err
		}
	}
	return nil
}

func removeUnit(ctx context.Context, env *Env, unitPath string) error {
	name := filepath.Base(unitPath)
	if _, err := env.Exec.Run(ctx, "systemctl", "disable", "--now", name); err != nil {
		return err
	}
	if err := os.Remove(unitPath); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "daemon-reload"); err != nil {
		return err
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", name)
	return nil
}

// siteWorkerUnits lists installed worker unit files of a site. Exact names
// only: a prefix glob would also match another site whose user starts with
// this one (web_a_com vs web_a_com-x_com).
func siteWorkerUnits(cfg config.Config, user string) []string {
	var out []string
	for _, typ := range installedWorkers(cfg, user) {
		for _, name := range []string{workerTemplate(user, typ), legacyWorkerUnit(user, typ)} {
			if path := filepath.Join(cfg.SystemdDir, name); fsx.Exists(path) {
				out = append(out, path)
			}
		}
	}
	return out
}

// allWorkerUnits lists every unit managed by WSPanel (workers and app units).
func allWorkerUnits(cfg config.Config) []string {
	matches, _ := filepath.Glob(filepath.Join(cfg.SystemdDir, "wspanel-*.service"))
	homes := map[string]string{}
	for _, st := range allSiteStates(cfg) {
		homes[validate.SiteUser(st.Domain)] = filepath.Join(cfg.SitesRoot, st.Domain)
	}
	out := make([]string, 0, len(matches))
	for _, m := range matches {
		name := filepath.Base(m)
		base, ok := strings.CutSuffix(name, "@.service")
		if !ok {
			out = append(out, name)
			continue
		}
		// A worker template: the instance of the site's current release.
		rest := strings.TrimPrefix(base, "wspanel-")
		i := strings.LastIndex(rest, "-")
		if i <= 0 || homes[rest[:i]] == "" {
			continue
		}
		rel, err := currentRelease(siteLayout{Home: homes[rest[:i]]})
		if err != nil {
			rel = "initial"
		}
		out = append(out, workerInstance(rest[:i], rest[i+1:], rel))
	}
	slices.Sort(out)
	return out
}

// frankenCLI is the PHP CLI of a FrankenPHP (worker-mode) site: FrankenPHP's
// own PHP from its packages (php-zts: the same version, extensions and
// php.ini as the site), or "" where there is none (a server from before
// FrankenPHP came from its packages).
func frankenCLI(env *Env) string {
	if env.Cfg.FrankenPHPCLI != "" && fsx.Exists(env.Cfg.FrankenPHPCLI) {
		return env.Cfg.FrankenPHPCLI
	}
	return ""
}

// workerPHP is the PHP that runs a site's long-running workers: the CLI of
// the site's version. In worker mode FrankenPHP's own CLI (php-zts). Never
// `frankenphp php-cli`, which crashes (SIGSEGV) as soon as a PHP signal
// handler runs: Horizon, queue:work, Reverb and the scheduler would never
// stop gracefully (a job cut off mid-way, the unit left failed after every
// deploy). Without php-zts: a system CLI, the site's version when
// installed, else the newest; php-cli only on a server with no PHP at all.
func workerPHP(env *Env, l siteLayout) string {
	if l.Mode != "worker" {
		return config.ForVersion(env.Cfg.PHPCLIBinary, l.PHPVersion) + phpExtFlags(l)
	}
	if cli := frankenCLI(env); cli != "" {
		return cli
	}
	version := ""
	for _, v := range env.Cfg.PHPVersions {
		if v == l.PHPVersion {
			version = v
			break
		}
		if version == "" || newerVersion(v, version) {
			version = v
		}
	}
	if version == "" {
		return env.Cfg.FrankenPHPBin + " php-cli"
	}
	return config.ForVersion(env.Cfg.PHPCLIBinary, version)
}

// newerVersion compares "major.minor" versions numerically (8.10 > 8.9).
func newerVersion(a, b string) bool {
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
			return x > y
		}
	}
	return false
}

package ops

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
)

// Worker units are systemd templates, one instance per release:
//
//	wspanel-<user>-<type>@.service           the template (the worker is configured)
//	wspanel-<user>-<type>@<release>.service  runs from releases/<release>, never via current
//
// After a deploy the new release's instance starts at once and the old one
// is told to stop: a queue worker or Horizon finishes the job it holds with
// the code it started with and takes no new job, while the new instance
// already takes them with the new code. Nothing waits for a long job, and no
// job runs half on old and half on new code. The scheduler and Reverb must
// not run twice, so they are swapped: old stops, then new starts.

// Workers whose old instance may finish its work beside the new one.
var drainingWorkers = []string{"queue", "horizon", "messenger", "pulsework", "celery"}

// workerDrainTimeout is how long an old consumer may finish its job. Only
// the old instance gets it, by a runtime drop-in when it is told to stop:
// the unit itself stops within workerStopTimeout, so a reboot, a stop of
// the site or a stop that systemd orders before a database's start never
// waits an hour (a Horizon whose Valkey stopped first held a reboot for
// twelve minutes before the server was powered off).
const (
	workerDrainTimeout = 3600
	workerStopTimeout  = 120
)

// drainDropIn lets an old instance finish its job: the long stop timeout
// for that instance alone, until the next boot.
func drainDropIn(env *Env, unit string) error {
	dir := filepath.Join(env.Cfg.RuntimeUnitDir, unit+".d")
	if err := env.FS.MkdirAll(dir, 0o755, fsx.Root); err != nil {
		return err
	}
	return env.FS.WriteFile(filepath.Join(dir, "50-wspanel-drain.conf"),
		[]byte(fmt.Sprintf("# Managed by WSPanel agent: the old release's worker finishes its job.\n[Service]\nTimeoutStopSec=%d\n", workerDrainTimeout)), 0o644, fsx.Root)
}

func workerTemplate(user, typ string) string { return "wspanel-" + user + "-" + typ + "@.service" }

func workerInstance(user, typ, rel string) string {
	return "wspanel-" + user + "-" + typ + "@" + rel + ".service"
}

// legacyWorkerUnit is the single unit of a worker from before releases had
// their own instances; converted on the next deploy or worker change.
func legacyWorkerUnit(user, typ string) string { return "wspanel-" + user + "-" + typ + ".service" }

// hasWorker: the site has this worker configured (either form).
func hasWorker(env *Env, user, typ string) bool {
	return fileIn(env.Cfg.SystemdDir, workerTemplate(user, typ)) || fileIn(env.Cfg.SystemdDir, legacyWorkerUnit(user, typ))
}

func fileIn(dir, name string) bool {
	_, err := os.Lstat(filepath.Join(dir, name))
	return err == nil
}

// siteWorkerTypes lists the worker processes a site has (queue, queue_2…).
func siteWorkerTypes(env *Env, user string) []string {
	return installedWorkers(env.Cfg, user)
}

// currentWorkerUnit is the unit that is the worker now: the instance of the
// current release, or a legacy unit.
func currentWorkerUnit(env *Env, l siteLayout, typ string) string {
	if fileIn(env.Cfg.SystemdDir, legacyWorkerUnit(l.User, typ)) {
		return legacyWorkerUnit(l.User, typ)
	}
	rel, err := currentRelease(l)
	if err != nil {
		rel = "initial"
	}
	return workerInstance(l.User, typ, rel)
}

// siteWorkerInstances: the current unit of every worker of the site.
func siteWorkerInstances(env *Env, l siteLayout) []string {
	var out []string
	for _, typ := range siteWorkerTypes(env, l.User) {
		out = append(out, currentWorkerUnit(env, l, typ))
	}
	return out
}

// loadedInstances lists the worker's instances systemd knows (running,
// stopping or failed), e.g. an old one still finishing its job.
func loadedInstances(ctx context.Context, env *Env, user, typ string) []string {
	res, err := env.Exec.Run(ctx, "systemctl", "list-units", "--all", "--plain", "--no-legend", "--no-pager", "wspanel-"+user+"-"+typ+"@*.service")
	if err != nil {
		return nil
	}
	var out []string
	for _, line := range strings.Split(res.Stdout, "\n") {
		f := strings.Fields(line)
		if len(f) >= 4 && strings.HasPrefix(f[0], "wspanel-"+user+"-"+typ+"@") && f[3] != "dead" && f[2] != "inactive" {
			out = append(out, f[0])
		}
	}
	return out
}

func workerUnitDataFor(env *Env, l siteLayout, typ string, spec workerSpec) unitData {
	d := workerUnitData(env, l, typ, spec)
	d.WorkDir = filepath.Join(l.Home, "releases", "%i")
	if isDraining(typ) {
		d.StopTimeout = workerStopTimeout
	}
	return d
}

// writeWorkerTemplate writes (or rewrites) the worker's template, checked
// before systemd reads it. A legacy unit of the worker is removed first.
func writeWorkerTemplate(ctx context.Context, env *Env, l siteLayout, typ string, spec workerSpec, rb *undo) error {
	if fileIn(env.Cfg.SystemdDir, legacyWorkerUnit(l.User, typ)) {
		if err := removeUnit(ctx, env, filepath.Join(env.Cfg.SystemdDir, legacyWorkerUnit(l.User, typ))); err != nil {
			return err
		}
	}
	if spec.Shell != "" {
		if err := writeWorkerCommand(env, l.User, typ, spec.Shell, rb); err != nil {
			return err
		}
	}
	unit, err := render("unit.service.tmpl", workerUnitDataFor(env, l, typ, spec))
	if err != nil {
		return err
	}
	path := filepath.Join(env.Cfg.SystemdDir, workerTemplate(l.User, typ))
	old, readErr := os.ReadFile(path)
	if err := env.FS.WriteFile(path, unit, 0o644, fsx.Root); err != nil {
		return err
	}
	rb.add(func() {
		if readErr == nil {
			_ = env.FS.WriteFile(path, old, 0o644, fsx.Root)
		} else {
			_ = os.Remove(path)
		}
		_, _ = env.Exec.Run(context.WithoutCancel(ctx), "systemctl", "daemon-reload")
	})
	if _, err := env.Exec.Run(ctx, "systemd-analyze", "verify", verifyTarget(l, path, typ)); err != nil {
		return fmt.Errorf("unit %s invalid, not installing: %w", filepath.Base(path), err)
	}
	_, err = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

// verifyTarget is what systemd-analyze checks for a worker template. A
// template is checked as instance "test_instance"; a Python worker's program
// is the release's own .venv (releases/%i/...), which that instance lacks, so
// its current release's instance is checked (it has one, see ensurePythonVenv).
func verifyTarget(l siteLayout, template, typ string) string {
	if l.Mode != "python" {
		return template
	}
	rel, err := currentRelease(l)
	if err != nil {
		return template
	}
	return filepath.Join(filepath.Dir(template), workerInstance(l.User, typ, rel))
}

// startWorkerRelease rotates one worker to the current release (see the top
// of this file). Not started while the release lacks the worker's entry.
func startWorkerRelease(ctx context.Context, env *Env, l siteLayout, typ string, spec workerSpec, logf func(string, ...any)) (bool, error) {
	rel, err := currentRelease(l)
	if err != nil {
		return false, err
	}
	newUnit := workerInstance(l.User, typ, rel)
	var olds []string
	for _, u := range loadedInstances(ctx, env, l.User, typ) {
		if u != newUnit {
			olds = append(olds, u)
		}
	}
	dropGoneReleases(ctx, env, l, typ, newUnit)
	stopOld := func(block bool) {
		if !block && len(olds) > 0 {
			// The long timeout for these instances only, before they are told to stop.
			drained := false
			for _, u := range olds {
				if err := drainDropIn(env, u); err != nil {
					logf("drain timeout for %s: %v\n", u, err)
				} else {
					drained = true
				}
			}
			if drained {
				_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
			}
		}
		for _, u := range olds {
			_, _ = env.Exec.Run(ctx, "systemctl", "disable", u)
			// An old release's instance that failed would stay listed among
			// the server's failed units for ever: it is gone, not broken.
			_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", u)
			args := []string{"stop", u}
			if !block {
				args = []string{"stop", "--no-block", u}
			}
			if _, err := env.Exec.Run(ctx, "systemctl", args...); err != nil {
				logf("stop %s: %v\n", u, err)
			} else if block {
				logf("stopped %s\n", u)
			} else {
				logf("%s finishes its current job with the old code, takes no new one\n", u)
			}
		}
	}
	if l.Disabled || !fileIn(filepath.Join(l.Home, "releases", rel), spec.Entry) {
		stopNow(ctx, env, olds)
		return false, nil
	}
	draining := isDraining(typ)
	if !draining {
		stopOld(true) // never two schedulers / two Reverbs
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", newUnit)
	if _, err := env.Exec.Run(ctx, "systemctl", "enable", "--now", newUnit); err != nil {
		return false, err
	}
	logf("started %s\n", newUnit)
	if draining {
		stopOld(false)
	}
	return true, nil
}

// dropGoneReleases disables instances enabled for boot whose release no
// longer exists: a server restored from a backup brings the old server's
// links (and a new release name), and at boot they would only fail.
func dropGoneReleases(ctx context.Context, env *Env, l siteLayout, typ, keep string) {
	prefix := "wspanel-" + l.User + "-" + typ + "@"
	links, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, "*.wants", prefix+"*.service"))
	for _, link := range links {
		name := filepath.Base(link)
		rel := strings.TrimSuffix(strings.TrimPrefix(name, prefix), ".service")
		if name == keep || fileIn(filepath.Join(l.Home, "releases"), rel) {
			continue
		}
		if _, err := env.Exec.Run(ctx, "systemctl", "disable", name); err != nil {
			_ = os.Remove(link) // systemd could not: the link is ours either way
		}
	}
}

// rotateWorkers brings every worker of the site to the current release.
func rotateWorkers(ctx context.Context, env *Env, l siteLayout, logf func(string, ...any)) {
	for _, typ := range siteWorkerTypes(env, l.User) {
		spec, ok := workerSpecOf(l, typ)
		if !ok {
			continue
		}
		// Rewritten on every deploy, not only from the legacy form: the new
		// instance then starts on what the agent writes today (a fixed binary,
		// new limits) and the template never drifts from the code.
		var rb undo
		if err := writeWorkerTemplate(ctx, env, l, typ, spec, &rb); err != nil {
			rb.run()
			logf("worker %s: %v\n", typ, err)
			continue
		}
		if _, err := startWorkerRelease(ctx, env, l, typ, spec, logf); err != nil {
			logf("worker %s: %v\n", typ, err)
		}
	}
}

// removeWorker stops every instance of the worker and removes it.
func removeWorker(ctx context.Context, env *Env, l siteLayout, typ string) error {
	if fileIn(env.Cfg.SystemdDir, legacyWorkerUnit(l.User, typ)) {
		if err := removeUnit(ctx, env, filepath.Join(env.Cfg.SystemdDir, legacyWorkerUnit(l.User, typ))); err != nil {
			return err
		}
	}
	instances := loadedInstances(ctx, env, l.User, typ)
	stopNow(ctx, env, instances)
	for _, u := range instances {
		_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", u)
	}
	removeWorkerCommand(env, l.User, typ)
	path := filepath.Join(env.Cfg.SystemdDir, workerTemplate(l.User, typ))
	if !fileIn(env.Cfg.SystemdDir, workerTemplate(l.User, typ)) {
		return nil
	}
	// Instances enabled for boot point at the template: their links go too.
	links, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, "*.wants", "wspanel-"+l.User+"-"+typ+"@*.service"))
	for _, link := range links {
		_ = os.Remove(link)
	}
	if err := os.Remove(path); err != nil {
		return err
	}
	_, err := env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

// releaseInUse: an instance of some worker still runs from the release (an
// old consumer finishing its job); pruning must keep it.
func releaseInUse(ctx context.Context, env *Env, l siteLayout, rel string) bool {
	for _, typ := range siteWorkerTypes(env, l.User) {
		for _, u := range loadedInstances(ctx, env, l.User, typ) {
			if u == workerInstance(l.User, typ, rel) {
				return true
			}
		}
	}
	return false
}

// MigrateLegacyWorkers converts workers from before per-release instances
// (one unit per worker) when the agent starts: each becomes a template and
// the current release's instance takes over. Under the agent's lock, like an op.
func MigrateLegacyWorkers(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	for _, st := range allSiteStates(env.Cfg) {
		_, l, err := loadSite(env, st.Domain)
		if err != nil {
			continue
		}
		for _, typ := range WorkerTypes {
			if !fileIn(env.Cfg.SystemdDir, legacyWorkerUnit(l.User, typ)) {
				continue
			}
			spec, ok := workerSpecOf(l, typ)
			if !ok {
				continue
			}
			_ = withMutate(env, func() error {
				var rb undo
				if err := writeWorkerTemplate(ctx, env, l, typ, spec, &rb); err != nil {
					rb.run()
					logf("migrating worker %s of %s: %v", typ, l.Domain, err)
					return err
				}
				if _, err := startWorkerRelease(ctx, env, l, typ, spec, func(string, ...any) {}); err != nil {
					logf("starting worker %s of %s: %v", typ, l.Domain, err)
				}
				logf("worker %s of %s now runs per release", typ, l.Domain)
				return nil
			})
		}
	}
}

// stopNow stops units at once (site switched off, suspended or deleted, a
// worker removed): SIGTERM and at most hardStopGrace to finish, then SIGKILL.
// The long drain timeout is for the old worker beside the new one after a
// deploy only; here nothing may wait an hour, least of all under the lock.
func stopNow(ctx context.Context, env *Env, units []string) {
	if len(units) == 0 {
		return
	}
	for _, u := range units {
		_, _ = env.Exec.Run(ctx, "systemctl", "disable", u)
		_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", u)
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", "--no-block", u)
	}
	if env.Cfg.DryRun {
		return
	}
	deadline := time.Now().Add(hardStopGrace)
	for time.Now().Before(deadline) {
		res, _ := env.Exec.Run(ctx, "systemctl", append([]string{"is-active"}, units...)...)
		running := false
		for _, state := range strings.Fields(res.Stdout) {
			if state == "active" || state == "activating" || state == "deactivating" || state == "reloading" {
				running = true
			}
		}
		if !running {
			return
		}
		time.Sleep(time.Second)
	}
	_, _ = env.Exec.Run(ctx, "systemctl", append([]string{"kill", "--signal=SIGKILL"}, units...)...)
}

const hardStopGrace = 30 * time.Second

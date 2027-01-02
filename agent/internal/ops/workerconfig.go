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
	"unicode/utf8"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/protocol"
)

// What a site's worker is set to: the queues, processes and limits of the
// panel's own workers, and the workers of the operator's own (custom_<name>),
// which run a command line like the site's console does, for good.
//
// One process is one unit. The first is the worker itself (queue), the
// further ones are numbered (queue_2, queue_3…): systemd then watches,
// restarts and limits each of them alone. An operation takes the worker's
// name, a unit operation (start, stop, log) the process's too.

type workerOptions struct {
	// Queues: Laravel and Celery queues, Symfony transports; empty = the default.
	Queues    []string `json:"queues,omitempty"`
	Processes int      `json:"processes,omitempty"` // 0 = one (Celery: by the CPUs)
	// MemoryMB: the process ends after the job that took it over this much.
	MemoryMB int `json:"memory_mb,omitempty"`
	// Timeout: seconds one job may take (Messenger: the consumer's life).
	Timeout int `json:"timeout,omitempty"`
	// A custom worker: its command line and the seconds it has to finish.
	Command     string `json:"command,omitempty"`
	StopTimeout int    `json:"stop_timeout,omitempty"`
}

const (
	maxWorkerProcesses = 20
	maxCustomWorkers   = 20
	customWorkerPrefix = "custom_"
	// A custom worker is swapped at a deploy (old stops, new starts), which
	// waits for it: less than the time one systemctl may take.
	maxCustomStop     = 110
	defaultCustomStop = 30
)

var (
	customWorkerRe  = regexp.MustCompile(`^custom_[a-z][a-z0-9]{0,23}$`)
	workerProcessRe = regexp.MustCompile(`^(.+)_([1-9][0-9]?)$`)
	queueNameRe     = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_.:-]{0,63}$`)
)

// Workers that take queues, memory and a time limit, and those that may run
// in several processes (Celery counts its own).
var (
	tunableWorkers = []string{"queue", "messenger", "celery"}
	multiWorkers   = []string{"queue", "messenger"}
)

func isCustomWorker(worker string) bool { return customWorkerRe.MatchString(worker) }

// validWorker: a worker's name, not one of its processes.
func validWorker(worker string) bool {
	return slices.Contains(WorkerTypes, worker) || isCustomWorker(worker)
}

// workerOf splits a process into its worker and number (queue_2 = queue, 2).
// ok is false for anything that is neither.
func workerOf(typ string) (worker string, n int, ok bool) {
	if validWorker(typ) {
		return typ, 1, true
	}
	m := workerProcessRe.FindStringSubmatch(typ)
	if m == nil || !validWorker(m[1]) {
		return "", 0, false
	}
	n, _ = strconv.Atoi(m[2])
	if n < 2 || n > maxWorkerProcesses {
		return "", 0, false
	}
	return m[1], n, true
}

// checkWorkerProcess validates what a unit operation names.
func checkWorkerProcess(field, typ string) error {
	if _, _, ok := workerOf(typ); !ok {
		return protocol.Invalid(fmt.Sprintf("%s: a worker type (%s) or custom_<name>", field, strings.Join(WorkerTypes, ", ")))
	}
	return nil
}

func workerProcess(worker string, n int) string {
	if n < 2 {
		return worker
	}
	return worker + "_" + strconv.Itoa(n)
}

func isDraining(typ string) bool {
	worker, _, _ := workerOf(typ)
	return slices.Contains(drainingWorkers, worker)
}

// workerProcesses: the unit names a worker should have with these options.
func workerProcesses(worker string, o workerOptions) []string {
	n := 1
	if slices.Contains(multiWorkers, worker) || isCustomWorker(worker) {
		n = max(1, o.Processes)
	}
	out := make([]string, 0, n)
	for i := 1; i <= n; i++ {
		out = append(out, workerProcess(worker, i))
	}
	return out
}

// installedWorkers lists the worker processes a site user has units of:
// the panel's types first, in their order, then the custom ones. The names
// are matched exactly, as another site's user may start with this one's.
func installedWorkers(cfg config.Config, user string) []string {
	entries, _ := os.ReadDir(cfg.SystemdDir)
	prefix := "wspanel-" + user + "-"
	type found struct {
		typ, worker string
		n, order    int
	}
	var list []found
	seen := map[string]bool{}
	for _, e := range entries {
		rest, ok := strings.CutPrefix(e.Name(), prefix)
		if !ok {
			continue
		}
		typ, template := strings.CutSuffix(rest, "@.service")
		if !template {
			if typ, ok = strings.CutSuffix(rest, ".service"); !ok || !slices.Contains(WorkerTypes, typ) {
				continue // a legacy unit is one of the panel's types
			}
		}
		worker, n, ok := workerOf(typ)
		if !ok || seen[typ] {
			continue
		}
		seen[typ] = true
		order := slices.Index(WorkerTypes, worker)
		if order < 0 {
			order = len(WorkerTypes)
		}
		list = append(list, found{typ, worker, n, order})
	}
	slices.SortFunc(list, func(a, b found) int {
		if a.order != b.order {
			return a.order - b.order
		}
		if a.worker != b.worker {
			return strings.Compare(a.worker, b.worker)
		}
		return a.n - b.n
	})
	var out []string
	for _, f := range list {
		out = append(out, f.typ)
	}
	return out
}

// workerSpecOf: the command of a worker's process on this site; false when
// the site has no such worker (its framework cannot run it, it is set to
// fewer processes).
func workerSpecOf(l siteLayout, typ string) (workerSpec, bool) {
	worker, n, ok := workerOf(typ)
	if !ok {
		return workerSpec{}, false
	}
	o := l.Workers[worker]
	if n > len(workerProcesses(worker, o)) {
		return workerSpec{}, false
	}
	if isCustomWorker(worker) {
		if o.Command == "" {
			return workerSpec{}, false
		}
		stop := o.StopTimeout
		if stop == 0 {
			stop = defaultCustomStop
		}
		return workerSpec{Entry: customEntry(l), Shell: o.Command, StopTimeout: stop}, true
	}
	spec, ok := workerSpecs[l.Framework][worker]
	if !ok {
		return spec, false
	}
	spec.Args = tunedArgs(worker, spec.Args, o)
	return spec, true
}

// customEntry: what must be in the release for a custom worker to start.
// Any deployed release does; the empty one a site begins with only on a
// plain PHP site, which may be filled over SFTP and never deployed.
func customEntry(l siteLayout) string {
	if rel, err := currentRelease(l); l.Framework != "php" && (err != nil || rel == "initial") {
		return ".wspanel-deployed"
	}
	return "."
}

// tunedArgs puts the options into the command of one of the panel's workers.
func tunedArgs(worker string, args []string, o workerOptions) []string {
	out := slices.Clone(args)
	set := func(flag, value string) {
		for i, a := range out {
			if strings.HasPrefix(a, flag+"=") {
				out[i] = flag + "=" + value
				return
			}
		}
		out = append(out, flag+"="+value)
	}
	switch worker {
	case "queue":
		if len(o.Queues) > 0 {
			set("--queue", strings.Join(o.Queues, ","))
		}
		if o.MemoryMB > 0 {
			set("--memory", strconv.Itoa(o.MemoryMB))
		}
		if o.Timeout > 0 {
			set("--timeout", strconv.Itoa(o.Timeout))
		}
	case "messenger":
		if len(o.Queues) > 0 {
			i := slices.Index(out, "async")
			out = slices.Replace(out, i, i+1, o.Queues...)
		}
		if o.MemoryMB > 0 {
			set("--memory-limit", strconv.Itoa(o.MemoryMB)+"M")
		}
		if o.Timeout > 0 {
			set("--time-limit", strconv.Itoa(o.Timeout))
		}
	case "celery":
		if len(o.Queues) > 0 {
			set("--queues", strings.Join(o.Queues, ","))
		}
		if o.Processes > 0 {
			set("--concurrency", strconv.Itoa(o.Processes))
		}
		if o.MemoryMB > 0 {
			set("--max-memory-per-child", strconv.Itoa(o.MemoryMB*1024)) // KiB
		}
		if o.Timeout > 0 {
			set("--time-limit", strconv.Itoa(o.Timeout))
		}
	}
	return out
}

// check validates the options for the worker they are given to.
func (o workerOptions) check(worker string) error {
	custom := isCustomWorker(worker)
	if custom {
		switch {
		case strings.TrimSpace(o.Command) == "" || len(o.Command) > 1000 || !utf8.ValidString(o.Command):
			return protocol.Invalid("command: a command line of 1 to 1000 characters")
		case strings.ContainsFunc(o.Command, func(r rune) bool { return r < 0x20 || r == 0x7f }):
			return protocol.Invalid("command: one line, no control characters")
		case o.StopTimeout < 0 || o.StopTimeout > maxCustomStop:
			return protocol.Invalid(fmt.Sprintf("stop_timeout: 1-%d seconds (0 = %d)", maxCustomStop, defaultCustomStop))
		case len(o.Queues) > 0 || o.MemoryMB != 0 || o.Timeout != 0:
			return protocol.Invalid("queues, memory_mb, timeout: the command of a custom worker says these itself")
		}
	} else if o.Command != "" || o.StopTimeout != 0 {
		return protocol.Invalid("command, stop_timeout: only for a custom worker")
	}
	if o.Processes < 0 || o.Processes > maxWorkerProcesses {
		return protocol.Invalid(fmt.Sprintf("processes: 1-%d", maxWorkerProcesses))
	}
	if custom {
		return nil
	}
	if !slices.Contains(tunableWorkers, worker) {
		if len(o.Queues) > 0 || o.Processes > 1 || o.MemoryMB != 0 || o.Timeout != 0 {
			return protocol.Invalid("worker " + worker + " has no settings here")
		}
		return nil
	}
	if len(o.Queues) > 20 {
		return protocol.Invalid("queues: at most 20")
	}
	for i, q := range o.Queues {
		if !queueNameRe.MatchString(q) {
			return protocol.Invalid(fmt.Sprintf("queues: %q (letters, digits, . _ : -)", q))
		}
		if slices.Contains(o.Queues[:i], q) {
			return protocol.Invalid("queues: " + q + " is there twice")
		}
	}
	if o.MemoryMB != 0 && (o.MemoryMB < 32 || o.MemoryMB > 8192) {
		return protocol.Invalid("memory_mb: 32-8192")
	}
	if o.Timeout != 0 && (o.Timeout < 5 || o.Timeout > 86400) {
		return protocol.Invalid("timeout: 5-86400 seconds")
	}
	return nil
}

func (o workerOptions) empty() bool {
	return len(o.Queues) == 0 && o.Processes <= 1 && o.MemoryMB == 0 && o.Timeout == 0 && o.Command == "" && o.StopTimeout == 0
}

// withWorker returns the state's workers with one of them set (nil = gone).
// The map is copied: the caller keeps the state it came from for a rollback.
func withWorker(all map[string]workerOptions, worker string, o *workerOptions) map[string]workerOptions {
	out := map[string]workerOptions{}
	for k, v := range all {
		if k != worker {
			out[k] = v
		}
	}
	if o != nil && !o.empty() {
		out[worker] = *o
	}
	if len(out) == 0 {
		return nil
	}
	return out
}

// customUnitData runs the operator's command line in the release, with the
// tools the site's console and deploys have on PATH.
func customUnitData(env *Env, l siteLayout, typ string, spec workerSpec) unitData {
	path := l.ToolsPath
	var vars []string
	switch l.Mode {
	case "node":
		vars = append(vars, "NODE_ENV=production")
	case "python":
		venv := filepath.Join(l.Home, "releases", "%i", ".venv")
		path = filepath.Join(venv, "bin") + ":" + path
		vars = append(vars, "VIRTUAL_ENV="+venv, "PYTHONUNBUFFERED=1", "PYTHONDONTWRITEBYTECODE=1")
	}
	worker, _, _ := workerOf(typ)
	return unitData{
		Description: fmt.Sprintf("WSPanel worker %s for %s", strings.TrimPrefix(worker, customWorkerPrefix), l.Domain),
		User:        l.User,
		Home:        l.Home,
		ExecStart:   "/bin/bash -c " + unitQuote(runWorkerCommand),
		Environment: append(vars, "PATH="+path),
		Extra:       append([]string{"EnvironmentFile=" + workerCommandFile(env, l.User, typ)}, noBindExtra...),
		StopTimeout: spec.StopTimeout,
	}
}

// unitQuote makes one argument of an ExecStart= line: nothing in it is a
// specifier, a variable or an escape of systemd's.
func unitQuote(s string) string {
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`, "%", "%%", "$", "$$").Replace(s) + `"`
}

// applyWorker brings a worker's units to its options: each process has its
// template, what is over the number goes. Running processes take the change
// at their next start (see nudgeWorkers), new ones start.
func applyWorker(ctx context.Context, env *Env, l siteLayout, worker string, rb *undo) (started bool, err error) {
	want := workerProcesses(worker, l.Workers[worker])
	for _, typ := range installedWorkers(env.Cfg, l.User) {
		if w, _, _ := workerOf(typ); w == worker && !slices.Contains(want, typ) {
			if err := removeWorker(ctx, env, l, typ); err != nil {
				return false, err
			}
		}
	}
	for _, typ := range want {
		spec, ok := workerSpecOf(l, typ)
		if !ok {
			return started, fmt.Errorf("worker %s has no command on this site", typ)
		}
		if err := writeWorkerTemplate(ctx, env, l, typ, spec, rb); err != nil {
			return started, err
		}
	}
	for _, typ := range want {
		spec, _ := workerSpecOf(l, typ)
		ok, err := startWorkerRelease(ctx, env, l, typ, spec, func(string, ...any) {})
		if err != nil {
			return started, err
		}
		started = started || ok
	}
	return started, nil
}

// nudgeWorkers restarts a site's running workers without cutting a job off,
// so they take what changed (their settings, the env file). A consumer is
// only told to stop: it finishes the job it holds however long that takes
// and systemd starts it again. The others are restarted within their stop
// timeout. Nothing waits here.
func nudgeWorkers(ctx context.Context, env *Env, l siteLayout, types []string) {
	for _, typ := range types {
		unit := currentWorkerUnit(env, l, typ)
		if isDraining(typ) {
			// Only the main process: Horizon's and Celery's children are theirs to stop.
			_, _ = env.Exec.Run(ctx, "systemctl", "kill", "--kill-whom=main", "--signal=SIGTERM", unit)
			continue
		}
		_, _ = env.Exec.Run(ctx, "systemctl", "try-restart", "--no-block", unit)
	}
}

// workerSet (worker.set) changes the settings of a worker the site has.
func workerSet(ctx context.Context, env *Env, raw json.RawMessage) (_ any, err error) {
	var p workerParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.App != "" || p.PublicPort != 0 {
		return nil, protocol.Invalid("app, public_port: only when a worker is added")
	}
	st, l, err := resolveWorker(env, p)
	if err != nil {
		return nil, err
	}
	if !hasWorker(env, l.User, p.Worker) {
		return nil, protocol.NotFound("worker " + p.Worker + " does not exist for " + p.Domain)
	}
	if err := p.check(p.Worker); err != nil {
		return nil, err
	}
	before := installedWorkers(env.Cfg, l.User)
	prev := st
	st.Workers = withWorker(st.Workers, p.Worker, &p.workerOptions)
	if l, err = layout(env.Cfg, st); err != nil {
		return nil, err
	}
	var rollback undo
	defer func() {
		if err != nil {
			rollback.run()
		}
	}()
	if err = saveSiteState(env, st); err != nil {
		return nil, err
	}
	rollback.add(func() { _ = saveSiteState(env, prev) })
	started, err := applyWorker(ctx, env, l, p.Worker, &rollback)
	if err != nil {
		return nil, err
	}
	// Those that ran already still run with the old settings.
	var running []string
	for _, typ := range workerProcesses(p.Worker, p.workerOptions) {
		if slices.Contains(before, typ) {
			running = append(running, typ)
		}
	}
	nudgeWorkers(ctx, env, l, running)
	return map[string]any{"worker": p.Worker, "domain": p.Domain, "processes": len(workerProcesses(p.Worker, p.workerOptions)), "started": started}, nil
}

type workerView struct {
	Worker string `json:"worker"`
	workerOptions
}

// workerList (worker.list): the site's workers and what they are set to.
func workerList(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p domainParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	out := []workerView{}
	for _, typ := range installedWorkers(env.Cfg, l.User) {
		if worker, n, _ := workerOf(typ); n == 1 {
			o := st.Workers[worker]
			if worker != "celery" {
				o.Processes = max(1, o.Processes)
			}
			out = append(out, workerView{worker, o})
		}
	}
	return map[string]any{"domain": p.Domain, "workers": out, "max_processes": maxWorkerProcesses}, nil
}

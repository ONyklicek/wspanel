package ops

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/validate"
)

// Slots across versions of the agent: one before 1.29 knows a single slot of
// a worker site and restarts its PHP workers in place.

// slotRun is a slot's running process.
type slotRun struct {
	release string // the release it was started in
	started uint64 // monotonic, microseconds
}

// slotProcess reads a unit's process; false: it does not run. (A variable
// for the tests.)
var slotProcess = func(ctx context.Context, env *Env, l siteLayout) (slotRun, bool) {
	res, err := env.Exec.Run(ctx, "systemctl", "show", "-p", "ActiveState", "-p", "MainPID", "-p", "ExecMainStartTimestampMonotonic", l.AppUnit)
	if err != nil {
		return slotRun{}, false
	}
	v := map[string]string{}
	for _, line := range strings.Split(string(res.Stdout), "\n") {
		if k, val, ok := strings.Cut(strings.TrimSpace(line), "="); ok {
			v[k] = val
		}
	}
	pid, _ := strconv.Atoi(v["MainPID"])
	if v["ActiveState"] != "active" || pid <= 1 {
		return slotRun{}, false
	}
	cwd, err := os.Readlink(filepath.Join("/proc", strconv.Itoa(pid), "cwd"))
	if err != nil {
		return slotRun{}, false
	}
	rel, ok := strings.CutPrefix(cwd, filepath.Join(l.Home, "releases")+"/")
	if !ok {
		return slotRun{}, false
	}
	rel, _, _ = strings.Cut(strings.TrimSuffix(rel, " (deleted)"), "/")
	started, _ := strconv.ParseUint(v["ExecMainStartTimestampMonotonic"], 10, 64)
	return slotRun{rel, started}, true
}

// otherSlot is the site as if its other slot served.
func otherSlot(st siteState) siteState {
	st.Slot = map[bool]string{true: "", false: "b"}[st.Slot == "b"]
	return st
}

// settleSlots corrects a state that names a slot left behind: its process
// runs an earlier release while the other slot was started later with the
// current one (deployed by an older agent, or a switch cut off half-way).
// Visitors would get old code. Runs at the agent's start, under its lock.
func settleSlots(ctx context.Context, env *Env, logf func(string, ...any)) {
	for _, st := range allSiteStates(env.Cfg) {
		if st.Disabled || st.Mode != "worker" && !validate.AppMode(st.Mode) {
			continue
		}
		st, l, err := loadSite(env, st.Domain)
		if err != nil {
			continue
		}
		next := otherSlot(st)
		nl, err := layout(env.Cfg, next)
		if err != nil || nl.AppUnit == l.AppUnit {
			continue
		}
		current, err := currentRelease(l)
		if err != nil {
			continue
		}
		serving, ok := slotProcess(ctx, env, l)
		if !ok || serving.release == current {
			continue
		}
		other, ok := slotProcess(ctx, env, nl)
		if !ok || other.started < serving.started {
			continue
		}
		// An older agent's worker process loads new releases without a
		// restart: where it was started says nothing. It is the first slot.
		if other.release != current && (st.Mode != "worker" || next.Slot != "") {
			continue
		}
		if probeSlot(ctx, env, nl)["ok"] != true {
			logf("%s: %s runs release %s, not the current %s, and the other slot does not answer", st.Domain, l.AppUnit, serving.release, current)
			continue
		}
		var rb undo
		if err := writeUpstream(env, nl, &rb); err == nil {
			err = saveSiteState(env, next)
		}
		if err != nil {
			rb.run()
			logf("%s: moving to %s: %v", st.Domain, nl.AppUnit, err)
			continue
		}
		logf("%s: %s ran the earlier release %s; %s with %s serves now", st.Domain, l.AppUnit, serving.release, nl.AppUnit, current)
	}
}

// FirstSlots moves every worker site to its first slot, with a process that
// follows `current`: what an agent before 1.29 expects (wspanel-rollback
// calls it; the agent is stopped meanwhile). Visitors notice nothing. A site
// that cannot be moved is reported and left as it is.
func FirstSlots(ctx context.Context, env *Env, out io.Writer) error {
	if mirrorSuppressesSites(env) {
		return nil
	}
	var errs []error
	var left []siteLayout
	for _, st := range allSiteStates(env.Cfg) {
		if st.Mode != "worker" {
			continue
		}
		old, err := firstSlot(ctx, env, st.Domain, out)
		if err != nil {
			errs = append(errs, fmt.Errorf("%s: %w", st.Domain, err))
			continue
		}
		left = append(left, old...)
	}
	// Nobody finishes the drains once this process ends: half a minute for
	// the requests in flight, then a stop (which waits for them once more).
	wait, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	for _, l := range left {
		waitDrained(wait, l.AppUnit)
		cancelDrain(l.AppUnit)
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", l.AppUnit)
	}
	return errors.Join(errs...)
}

// firstSlot moves one site; it returns the slot left finishing its requests.
func firstSlot(ctx context.Context, env *Env, domain string, out io.Writer) ([]siteLayout, error) {
	st, l, err := loadSite(env, domain)
	if err != nil {
		return nil, err
	}
	if st.Disabled {
		if st.Slot == "" {
			return nil, nil
		}
		st.Slot = ""
		if l, err = layout(env.Cfg, st); err != nil {
			return nil, err
		}
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
		d := &deployment{env: env, l: l, log: out}
		err := d.reinstallApp(ctx)
		_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", l.AppUnit)
		return nil, errors.Join(err, writeUpstream(env, l, &undo{}))
	}
	release, err := currentRelease(l)
	if err != nil {
		return nil, err
	}
	// From the first slot over the second and back: its process may be tied
	// to a release, which an older agent's restart of the workers keeps.
	d := &deployment{env: env, l: l, release: release, log: out, followCurrent: true}
	if st.Slot == "" {
		if err := d.blueGreen(ctx); err != nil {
			return nil, err
		}
		wait, cancel := context.WithTimeout(ctx, 30*time.Second)
		waitDrained(wait, l.AppUnit)
		cancel()
	}
	second := d.l
	if err := d.blueGreen(ctx); err != nil {
		return nil, err
	}
	return []siteLayout{second}, nil
}

// waitDrained waits until the slot has finished its requests, or ctx ends.
func waitDrained(ctx context.Context, unit string) {
	for {
		drains.Lock()
		busy := drains.units[unit] != nil
		drains.Unlock()
		if !busy {
			return
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(200 * time.Millisecond):
		}
	}
}

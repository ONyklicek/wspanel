package ops

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Zero-downtime switches of a site's own process (worker, Node and Python
// sites). Such a site has two slots, each a unit with its own port or socket.
// A deploy starts the idle slot pinned to the new release; only when it
// answers does the edge send new requests there. The old slot gets no new
// ones, finishes those it has and stops. A release that does not answer is
// never seen by a visitor.
//
// Classic sites have no process of their own: see fpmrenew.go.

// drainMax bounds how long an old slot may finish its requests: the edge
// closes WebSockets and event streams of a replaced configuration after 5
// minutes (stream_close_delay) and ends its requests then (grace_period).
const drainMax = 5*time.Minute + 15*time.Second

// slotStartTries: probes of a starting process, a second apart.
const slotStartTries = 60

// probeSlot asks a starting slot (a variable for the tests).
var probeSlot = probeSite

var errNotAnswering = errors.New("the release does not answer")

// ownProcess: the site runs in a process of its own (it has slots).
func ownProcess(l siteLayout) bool { return l.Mode == "worker" || validate.AppMode(l.Mode) }

// pinned is the layout whose process runs from the given release itself, not
// from wherever `current` points: the old slot must not see the new code when
// the link moves, and the new one starts before it does.
func (l siteLayout) pinned(release string) siteLayout {
	l.AppDir = filepath.Join(l.Home, "releases", release)
	if l.Mode == "worker" {
		_, l.WorkerFile, l.WorkerEnv = workerEntry(l.Framework, l.AppDir)
	}
	return l
}

// installApp writes the site's process (a worker site's FrankenPHP config,
// the unit) and starts it.
func installApp(ctx context.Context, env *Env, l siteLayout, rb *undo) (bool, error) {
	if err := writeInstanceConfig(ctx, env, l, rb); err != nil {
		return false, err
	}
	data, entry, err := appUnitData(env, l)
	if err != nil {
		return false, err
	}
	return installUnit(ctx, env, l.AppUnitFile, data, entry, rb)
}

// writeInstanceConfig writes and checks a worker site's FrankenPHP config
// (nothing in other modes).
func writeInstanceConfig(ctx context.Context, env *Env, l siteLayout, rb *undo) error {
	if l.Mode != "worker" {
		return nil
	}
	cfg, err := render("instance.caddy.tmpl", l)
	if err != nil {
		return err
	}
	group, err := lookupGroupOwner(env, l.User)
	if err != nil {
		return err
	}
	if err := env.FS.MkdirAll(env.Cfg.SiteConfigDir, 0o755, fsx.Root); err != nil {
		return err
	}
	old, readErr := os.ReadFile(l.InstanceConfig)
	// Readable by the site's group (the instance runs as the site user), not writable.
	if err := env.FS.WriteFile(l.InstanceConfig, cfg, 0o640, group); err != nil {
		return err
	}
	rb.add(func() {
		if readErr == nil {
			_ = env.FS.WriteFile(l.InstanceConfig, old, 0o640, group)
		} else {
			_ = os.Remove(l.InstanceConfig)
		}
	})
	return validateCaddy(ctx, env, "worker instance", l.InstanceConfig)
}

// unpinApp writes the serving slot's files for `current` again, without a
// restart: the process runs on from its release, which is the current one
// now. What is on disk (a backup, the mirror's copy, a later start) then
// never names a release that is gone by then.
func unpinApp(ctx context.Context, env *Env, l siteLayout) error {
	var rb undo
	err := writeInstanceConfig(ctx, env, l, &rb)
	if err == nil {
		var data unitData
		if data, _, err = appUnitData(env, l); err == nil {
			var unit []byte
			if unit, err = render("unit.service.tmpl", data); err == nil {
				err = env.FS.WriteFile(l.AppUnitFile, unit, 0o644, fsx.Root)
			}
		}
	}
	if err != nil {
		rb.run()
		return err
	}
	_, err = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

// slotSwitch is a started slot that visitors do not reach yet.
type slotSwitch struct {
	from     siteState // the site as it was when the slot started
	slot     string
	old, new siteLayout
}

// lock runs f under the agent's lock, unless the caller holds it.
func (d *deployment) lock(f func() error) error {
	if d.unlocked {
		return withMutate(d.env, f)
	}
	return f()
}

// startSlot starts the idle slot with the release and waits until it
// answers. errNotAnswering: it did not and is stopped again; visitors never
// left the old slot.
func (d *deployment) startSlot(ctx context.Context, release string) (*slotSwitch, error) {
	sw := &slotSwitch{}
	err := d.lock(func() error {
		st, cur, err := loadSite(d.env, d.l.Domain)
		if err != nil {
			return err
		}
		if validate.AppMode(st.Mode) && st.PortB == 0 {
			if st.PortB, err = allocatePort(d.env); err != nil {
				return err
			}
			if err := saveSiteState(d.env, st); err != nil {
				return err
			}
		}
		next := st
		next.Slot = "b"
		if st.Slot == "b" {
			next.Slot = ""
		}
		nl, err := layout(d.env.Cfg, next)
		if err != nil {
			return err
		}
		if !d.followCurrent {
			nl = nl.pinned(release)
		}
		sw.from, sw.slot, sw.old, sw.new = st, next.Slot, cur, nl
		// The slot may still be finishing requests of the release before.
		cancelDrain(nl.AppUnit)
		if fsx.Exists(nl.AppUnitFile) {
			_, _ = d.env.Exec.Run(ctx, "systemctl", "stop", nl.AppUnit)
		}
		var rb undo
		started, err := installApp(ctx, d.env, nl, &rb)
		if err != nil {
			rb.run()
			return err
		}
		if !started {
			rb.run()
			_, entry, _ := appUnitData(d.env, nl)
			return fmt.Errorf("the new release has no %s", entry)
		}
		return nil
	})
	if err != nil {
		return nil, err
	}
	d.logf("started %s with the release (%s); visitors stay on %s until it answers\n", sw.new.AppUnit, sw.new.Upstream, sw.old.AppUnit)
	var why string
	for i := range slotStartTries {
		res := probeSlot(ctx, d.env, sw.new)
		if res["ok"] == true {
			d.logf("%s answers: HTTP %v\n", sw.new.AppUnit, res["status"])
			return sw, nil
		}
		why = strings.TrimSpace(fmt.Sprint(or(textOf(res["error"]), "HTTP "+textOf(res["status"]))))
		// A process that is up and answers an error will not get better by
		// waiting a minute; one that is still starting refuses connections.
		if res["status"] != nil && i >= 9 {
			break
		}
		select {
		case <-ctx.Done():
			d.dropSlot(ctx, sw)
			return nil, ctx.Err()
		case <-time.After(time.Second):
		}
	}
	d.dropSlot(ctx, sw)
	return nil, fmt.Errorf("%w: %s", errNotAnswering, why)
}

func textOf(v any) string {
	if v == nil {
		return ""
	}
	return fmt.Sprint(v)
}

// dropSlot stops a started slot that visitors never reached.
func (d *deployment) dropSlot(ctx context.Context, sw *slotSwitch) {
	_, _ = d.env.Exec.Run(context.WithoutCancel(ctx), "systemctl", "disable", "--now", sw.new.AppUnit)
}

// commitSlot sends visitors to the started slot and lets the old one finish.
// The caller holds the agent's lock.
func (d *deployment) commitSlot(ctx context.Context, sw *slotSwitch) error {
	fail := func(err error) error {
		d.dropSlot(ctx, sw)
		return err
	}
	// The site must still be what the slot was started for.
	now, _, err := loadSite(d.env, d.l.Domain)
	if err != nil {
		return fail(err)
	}
	was := sw.from
	if now.Disabled || now.Mode != was.Mode || now.Slot != was.Slot || now.NodeVersion != was.NodeVersion ||
		now.PythonVersion != was.PythonVersion || now.PythonApp != was.PythonApp || !maps.Equal(now.PHPSettings, was.PHPSettings) {
		return fail(protocol.Conflict("the site's settings changed meanwhile; not switching"))
	}
	now.Slot = sw.slot
	nl, err := layout(d.env.Cfg, now)
	if err != nil {
		return fail(err)
	}
	// The edge reads the address for each request. Only a site block from
	// before that (it names the slot itself) has to be written and reloaded.
	write := func(rb *undo) error { return writeUpstream(d.env, nl, rb) }
	if block, err := os.ReadFile(nl.EdgeFile); err != nil || !strings.Contains(string(block), "{file."+nl.UpstreamFile+"}") {
		write = func(rb *undo) error { return writeEdge(ctx, d.env, nl, rb) }
	}
	var rb undo
	if err := write(&rb); err != nil {
		rb.run()
		return fail(err)
	}
	if err := saveSiteState(d.env, now); err != nil {
		rb.run()
		return fail(err)
	}
	d.l = nl
	d.logf("the edge sends new requests to %s; %s finishes those it has\n", nl.AppUnit, sw.old.AppUnit)
	if err := unpinApp(ctx, d.env, nl); err != nil {
		d.logf("%s: its files still name the release: %v\n", nl.AppUnit, err)
	}
	_, _ = d.env.Exec.Run(ctx, "systemctl", "disable", sw.old.AppUnit)
	drainSlot(ctx, d.env, sw.old)
	return nil
}

// blueGreen moves the site to the other slot, running the current release
// (a restart, or a release `current` already points at).
func (d *deployment) blueGreen(ctx context.Context) error {
	release, err := currentRelease(d.l)
	if err != nil {
		return err
	}
	sw, err := d.startSlot(ctx, release)
	if err != nil {
		return err
	}
	return d.lock(func() error { return d.commitSlot(ctx, sw) })
}

// ---------------------------------------------------------------- draining

// drains: old slots finishing their requests, by unit.
var drains = struct {
	sync.Mutex
	units map[string]context.CancelFunc
}{units: map[string]context.CancelFunc{}}

// cancelDrain: the slot is about to be used again; nobody else may stop it.
func cancelDrain(unit string) {
	drains.Lock()
	defer drains.Unlock()
	if cancel := drains.units[unit]; cancel != nil {
		cancel()
		delete(drains.units, unit)
	}
}

// drainSlot stops a slot the edge no longer sends to once it has no
// connection left, at the latest after drainMax. A plain stop would cut the
// requests in flight: Node without a SIGTERM handler exits at once. It runs
// on its own; an agent restarted meanwhile picks it up (DrainIdleSlots).
func drainSlot(ctx context.Context, env *Env, l siteLayout) {
	if env.Cfg.DryRun {
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", "--no-block", l.AppUnit)
		return
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), drainMax+time.Minute)
	cancelDrain(l.AppUnit)
	drains.Lock()
	drains.units[l.AppUnit] = cancel
	drains.Unlock()
	go func() {
		defer cancel()
		deadline := time.Now().Add(drainMax)
		for quiet := 0; quiet < 3 && time.Now().Before(deadline); {
			select {
			case <-ctx.Done():
				return
			case <-time.After(time.Second):
			}
			if n, err := slotConnections(l); err == nil && n == 0 {
				quiet++
			} else {
				quiet = 0
			}
		}
		// Under the drains' lock: a deploy that wants the slot either
		// cancelled this already or waits until the stop is given.
		drains.Lock()
		defer drains.Unlock()
		if ctx.Err() != nil {
			return
		}
		delete(drains.units, l.AppUnit)
		_, _ = env.Exec.Run(ctx, "systemctl", "stop", "--no-block", l.AppUnit)
	}()
}

// awaitDrain waits until the slot a deploy will need has finished the
// requests of the release before it (a deploy right after another).
func (d *deployment) awaitDrain(ctx context.Context) {
	st, _, err := loadSite(d.env, d.l.Domain)
	if err != nil {
		return
	}
	idle, err := layout(d.env.Cfg, otherSlot(st))
	if err != nil {
		return
	}
	draining := func() bool {
		drains.Lock()
		defer drains.Unlock()
		return drains.units[idle.AppUnit] != nil
	}
	for told := false; draining(); told = true {
		if !told {
			d.logf("\nwaiting for %s to finish the requests of the release before\n", idle.AppUnit)
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(time.Second):
		}
	}
}

// slotConnections counts the connections open to the slot's port or socket.
func slotConnections(l siteLayout) (int, error) {
	if sock, ok := strings.CutPrefix(l.Upstream, "unix/"); ok {
		b, err := os.ReadFile("/proc/net/unix")
		return unixConnections(string(b), sock), err
	}
	b, err := os.ReadFile("/proc/net/tcp")
	return tcpConnections(string(b), l.Port), err
}

// tcpConnections: established (01) connections accepted on the local port.
func tcpConnections(table string, port int) int {
	n := 0
	for _, line := range strings.Split(table, "\n") {
		f := strings.Fields(line)
		if len(f) < 4 || f[3] != "01" {
			continue
		}
		_, hex, _ := strings.Cut(f[1], ":")
		if p, err := strconv.ParseUint(hex, 16, 16); err == nil && int(p) == port {
			n++
		}
	}
	return n
}

// unixConnections: connected (03) sockets accepted on the path. Columns:
// Num RefCount Protocol Flags Type St Inode Path.
func unixConnections(table, path string) int {
	n := 0
	for _, line := range strings.Split(table, "\n") {
		if f := strings.Fields(line); len(f) == 8 && f[5] == "03" && f[7] == path {
			n++
		}
	}
	return n
}

// DrainIdleSlots: at the agent's start, slots left running by a switch the
// previous agent did not see to its end finish and stop.
func DrainIdleSlots(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	_ = withMutate(env, func() error {
		settleSlots(ctx, env, logf) // first: which one is idle
		for _, st := range allSiteStates(env.Cfg) {
			if st.Mode != "worker" && !validate.AppMode(st.Mode) {
				continue
			}
			st = otherSlot(st)
			idle, err := layout(env.Cfg, st)
			if err != nil || !fsx.Exists(idle.AppUnitFile) || idle.AppUnit == appUnitNameB(idle.User) && st.Mode != "worker" && st.PortB == 0 {
				continue
			}
			if _, err := env.Exec.Run(ctx, "systemctl", "is-active", "--quiet", idle.AppUnit); err == nil {
				_, _ = env.Exec.Run(ctx, "systemctl", "disable", idle.AppUnit)
				drainSlot(ctx, env, idle)
			}
		}
		return nil
	})
}

// removeSlots removes the slots' units of a site that moves to another mode
// (next, which starts in the first slot and has written its unit already) or
// is deleted (next "").
func removeSlots(ctx context.Context, env *Env, l siteLayout, next string) {
	names := []string{appUnitNameB(l.User)}
	if next != "worker" && !validate.AppMode(next) {
		names = append(names, appUnitName(l.User))
	}
	for _, name := range names {
		cancelDrain(name)
		if fileIn(env.Cfg.SystemdDir, name) {
			_ = removeUnit(ctx, env, filepath.Join(env.Cfg.SystemdDir, name))
		}
	}
}

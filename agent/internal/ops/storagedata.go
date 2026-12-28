package ops

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Databases and mail to another disk. Their files are copied while they run,
// which gives no usable copy yet, only less to do later: then the service
// stops, what changed is copied again, the folder is switched and the service
// starts. The original goes only once it runs from the new disk.

// servicePlaces: the folders a service has open, those with something in them.
// One whose disk is gone looks empty and is kept: that is what has to be seen.
func servicePlaces(env *Env) []autoPlace {
	tab, _ := readFstab(env)
	return slices.DeleteFunc(autoPlaces(env), func(p autoPlace) bool {
		if !isServicePlace(p.Kind) {
			return true
		}
		if env.Cfg.DryRun || !emptyFolder(p.Path) {
			return false
		}
		from := boundFrom(tab, p.Path)
		return from == "" || sameFolder(hostPath(from), p.Path)
	})
}

func isServicePlace(kind string) bool {
	return !slices.Contains([]string{backupsKind, gameBackKind, "sites", "games"}, kind)
}

// movablePlaces: everything storage.move takes.
func movablePlaces(env *Env) []storagePlace {
	out := storagePlaces(env)
	for _, p := range servicePlaces(env) {
		out = append(out, p.storagePlace)
	}
	return out
}

// placeUnits: the services that have the folder open.
func placeUnits(ctx context.Context, env *Env, kind string) ([]string, error) {
	dedicated := []string{}
	for _, i := range allDBInstances(env) {
		dedicated = append(dedicated, i.unit())
	}
	switch kind {
	case "mariadb":
		return []string{"mariadb.service"}, nil
	case "mongodb":
		return []string{"mongod.service"}, nil
	case "mail":
		return []string{"dovecot.service"}, nil
	case "db_instances":
		return dedicated, nil
	case "postgresql":
		// Its clusters one by one: postgresql.service would take the sites'
		// dedicated ones along.
		res, err := env.Exec.Run(ctx, "systemctl", "list-units", "--all", "--full", "--plain", "--no-legend", "postgresql@*.service")
		if err != nil {
			return nil, err
		}
		out := []string{}
		for _, l := range strings.Split(res.Stdout, "\n") {
			if f := strings.Fields(l); len(f) > 0 && strings.HasPrefix(f[0], "postgresql@") && !slices.Contains(dedicated, f[0]) {
				out = append(out, f[0])
			}
		}
		return out, nil
	}
	return nil, nil
}

// startedUnits: those of them that are not stopped.
func startedUnits(ctx context.Context, env *Env, units []string) ([]string, error) {
	if len(units) == 0 {
		return nil, nil
	}
	states, err := unitStates(ctx, env, units)
	if err != nil {
		return nil, err
	}
	out := []string{}
	for _, s := range states {
		if s.Active != "inactive" && s.Active != "failed" {
			out = append(out, s.Unit)
		}
	}
	return out, nil
}

// ---------------------------------------------------------------- nobody else

// aloneWithData waits until no backup, no change from the panel and no copying
// of the mirror runs, and keeps them all out until the returned func is called.
// Never holds one of them while waiting for another: they wait for each other.
func aloneWithData(ctx context.Context, env *Env) (func(), error) {
	for {
		if st := currentMirror(env); st.Role == roleFenced {
			return nil, protocol.Conflict("this server is taken out of the mirror's service: move the data when it serves again")
		}
		if free := tryAlone(env); free != nil {
			return free, nil
		}
		select {
		case <-ctx.Done():
			return nil, protocol.Conflict("the data is in use by another operation: try again later")
		case <-time.After(backupLockTry):
		}
	}
}

func tryAlone(env *Env) func() {
	var held undo
	select {
	case syncRunning <- struct{}{}:
	default:
		return nil
	}
	held.add(func() { <-syncRunning })
	now, cancel := context.WithCancel(context.Background())
	cancel() // one try
	free, err := backupLock(now, env, syscall.LOCK_EX)
	if err != nil {
		held.run()
		return nil
	}
	held.add(free)
	if env.Mutate != nil {
		if !env.Mutate.TryLock() {
			held.run()
			return nil
		}
		held.add(env.Mutate.Unlock)
	}
	if currentMirror(env).Role != "" {
		// No automatic takeover by a node whose databases are stopped.
		if mirrorRuntime.currentAction() != "" || !mirrorRuntime.setAction("storage") {
			held.run()
			return nil
		}
		held.add(func() { mirrorRuntime.setAction("") })
	}
	return held.run
}

// ---------------------------------------------------------------- stopped

// runtimeUnits: systemd's directory that a restart of the server empties.
var runtimeUnits = "/run/systemd/system"

// stoppedFor (state directory): what is stopped for a move, so that an agent
// that died in the middle starts it again.
type stoppedFor struct {
	Kind    string   `json:"kind"`
	Units   []string `json:"units"`   // nobody may start them
	Running []string `json:"running"` // to be started again

	upAt time.Time
}

func stoppedPath(env *Env) string { return filepath.Join(env.Cfg.StateDir, "storage-move.json") }

func blockPath(unit string) string {
	return filepath.Join(runtimeUnits, unit+".d", "wspanel-moving.conf")
}

// blockUnits: a start fails while the data is on the way, whoever asks for it
// (the panel, an upgrade of the package, a socket).
func blockUnits(ctx context.Context, env *Env, units []string) error {
	for _, u := range units {
		if err := env.FS.MkdirAll(filepath.Dir(blockPath(u)), 0o755, fsx.Root); err != nil {
			return err
		}
		if err := env.FS.WriteFile(blockPath(u), []byte("# WSPanel agent: its data is being moved to another disk.\n[Unit]\nAssertPathExists=/run/wspanel-storage-moved\n"), 0o644, fsx.Root); err != nil {
			return err
		}
	}
	_, err := env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

func unblockUnits(ctx context.Context, env *Env, units []string) error {
	for _, u := range units {
		if err := os.Remove(blockPath(u)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
		_ = os.Remove(filepath.Dir(blockPath(u))) // only when empty
	}
	_, err := env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

func stopForMove(ctx context.Context, env *Env, kind string) (*stoppedFor, error) {
	units, err := placeUnits(ctx, env, kind)
	if err != nil {
		return nil, err
	}
	running, err := startedUnits(ctx, env, units)
	if err != nil {
		return nil, err
	}
	s := &stoppedFor{Kind: kind, Units: units, Running: running}
	b, err := json.Marshal(s)
	if err != nil {
		return nil, err
	}
	if err := env.FS.WriteFile(stoppedPath(env), b, 0o600, fsx.Root); err != nil {
		return nil, err
	}
	err = blockUnits(ctx, env, units)
	if err == nil && len(running) > 0 {
		_, err = env.Exec.Run(ctx, "systemctl", append([]string{"stop"}, running...)...)
	}
	if err == nil {
		var left []string
		if left, err = startedUnits(ctx, env, units); err == nil && len(left) > 0 {
			err = fmt.Errorf("%s does not stop", strings.Join(left, ", "))
		}
	}
	if err != nil {
		return nil, errors.Join(err, s.start(context.WithoutCancel(ctx), env))
	}
	return s, nil
}

// serviceSettle: a server that cannot use its data ends within moments.
var serviceSettle = 5 * time.Second

// start: what ran runs again, and stays up.
func (s *stoppedFor) start(ctx context.Context, env *Env) error {
	if err := unblockUnits(ctx, env, s.Units); err != nil {
		return err
	}
	// The mirror's other node took over meanwhile: mail is not served here.
	if len(s.Running) > 0 && !(s.Kind == "mail" && mirrorSuppressesSites(env)) {
		_, _ = env.Exec.Run(ctx, "systemctl", append([]string{"reset-failed"}, s.Running...)...)
		if _, err := env.Exec.Run(ctx, "systemctl", append([]string{"start"}, s.Running...)...); err != nil {
			return err
		}
		s.upAt = time.Now()
		time.Sleep(serviceSettle)
		states, err := unitStates(ctx, env, s.Running)
		if err != nil {
			return err
		}
		for _, u := range states {
			if u.Active != "active" {
				return fmt.Errorf("%s does not run (%s)", u.Unit, u.Active)
			}
		}
	}
	if err := os.Remove(stoppedPath(env)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

// stopAgain: what did not start right must not touch the data while the
// original is put back.
func (s *stoppedFor) stopAgain(ctx context.Context, env *Env) {
	_ = blockUnits(ctx, env, s.Units)
	if len(s.Running) > 0 {
		_, _ = env.Exec.Run(ctx, "systemctl", append([]string{"stop"}, s.Running...)...)
	}
}

// startAfterMove (the agent's start): a move the agent did not finish left
// its services stopped. fstab says where the whole data is.
func startAfterMove(ctx context.Context, env *Env) error {
	b, err := os.ReadFile(stoppedPath(env))
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	var s stoppedFor
	if err := json.Unmarshal(b, &s); err != nil {
		return err
	}
	if i := slices.IndexFunc(autoPlaces(env), func(p autoPlace) bool { return p.Kind == s.Kind }); i >= 0 {
		p := autoPlaces(env)[i]
		if err := placeReady(ctx, env, p.storagePlace); err != nil {
			return err
		}
		if err := diskNeeded(ctx, env, p.storagePlace); err != nil {
			return err
		}
	}
	return s.start(ctx, env)
}

// diskNeeded: the service waits for the folder's disk when fstab binds it
// from one, and only then.
func diskNeeded(ctx context.Context, env *Env, place storagePlace) error {
	i := slices.IndexFunc(autoPlaces(env), func(p autoPlace) bool { return p.Kind == place.Kind })
	if i < 0 {
		return nil
	}
	p := autoPlaces(env)[i]
	tab, err := readFstab(env)
	if err != nil {
		return err
	}
	if boundFrom(tab, p.Path) != "" {
		return needDisk(ctx, env, p)
	}
	for _, u := range p.dropIns(env) {
		if err := os.Remove(filepath.Join(env.Cfg.SystemdDir, u+".d", "wspanel-storage.conf")); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	_, err = env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

// mountedInside: something else mounted in the folder; it would be copied as
// if it were part of it, and keep the folder from being renamed.
func mountedInside(mounts, dir string) string {
	for _, l := range strings.Split(mounts, "\n") {
		if f := strings.Fields(l); len(f) > 1 && strings.HasPrefix(f[1], dir+"/") {
			return f[1]
		}
	}
	return ""
}

func hostMounts() string {
	b, _ := os.ReadFile("/proc/1/mounts")
	return string(b)
}

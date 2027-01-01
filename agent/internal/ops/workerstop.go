package ops

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"

	"wspanel/agent/internal/fsx"
)

// RenderWorkerStopOnStart brings the stop timeout of existing sites'
// draining workers (Horizon, queue, Pulse, Messenger, Celery) from the hour
// they used to have to workerStopTimeout after an upgrade; the hour is now
// the old instance's alone, at a deploy. Only that line changes, nothing
// restarts. Without it a reboot waited for those units up to an hour, and
// so did a database's restart that systemd ordered after their stop.
func RenderWorkerStopOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	n := 0
	_ = withMutate(env, func() error {
		n = renderWorkerStop(env)
		if n > 0 {
			_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
		}
		return nil
	})
	if n > 0 {
		logf("gave %d worker template(s) a %ds stop timeout", n, workerStopTimeout)
	}
}

// RenderCleanStopOnStart: the units of existing sites take the exit status
// of an ordinary stop (143) for what it is. Without it a worker that was
// stopped with its site (a mirror's node that does not serve) counted as
// failed, and was reported. Nothing restarts.
func RenderCleanStopOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	n := 0
	_ = withMutate(env, func() error {
		if n = renderCleanStop(env); n > 0 {
			_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
		}
		return nil
	})
	if n > 0 {
		logf("%d unit(s) of the sites take a stop for a success", n)
	}
	if mirrorSuppressesSites(env) {
		fenceMu.Lock()
		defer fenceMu.Unlock()
		if r := currentMirror(env).Role; r == roleFenced || r == roleStandby {
			forgetStopped(ctx, env)
		}
	}
}

func renderCleanStop(env *Env) int {
	const signal, clean = "KillSignal=SIGTERM", "SuccessExitStatus=143"
	n := 0
	files, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, "wspanel-web_*.service"))
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil || !strings.HasPrefix(string(b), "# Managed by WSPanel agent") {
			continue
		}
		lines := strings.Split(string(b), "\n")
		i := slices.Index(lines, signal)
		if i < 0 || !slices.Contains(lines, "Restart=always") || slices.Contains(lines, clean) {
			continue
		}
		lines = slices.Insert(lines, i+1, clean)
		if env.FS.WriteFile(f, []byte(strings.Join(lines, "\n")), 0o644, fsx.Root) == nil {
			n++
		}
	}
	return n
}

// forgetStopped: the sites' units are off on purpose on a node that does not
// serve; one that did not end nicely is no failure there. Nor is a disk
// stopped while it was still connecting (a server that came back from a
// restart as the standby).
func forgetStopped(ctx context.Context, env *Env) {
	_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", "wspanel-web_*", "wspanel-mount-*")
}

func renderWorkerStop(env *Env) int {
	old := fmt.Sprintf("TimeoutStopSec=%d", workerDrainTimeout)
	want := fmt.Sprintf("TimeoutStopSec=%d", workerStopTimeout)
	n := 0
	files, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, "wspanel-*-*@.service"))
	for _, f := range files {
		typ := strings.TrimSuffix(f[strings.LastIndex(f, "-")+1:], "@.service")
		if !slices.Contains(drainingWorkers, typ) {
			continue
		}
		b, err := os.ReadFile(f)
		if err != nil || !strings.HasPrefix(string(b), "# Managed by WSPanel agent") {
			continue
		}
		lines := strings.Split(string(b), "\n")
		changed := false
		for i, line := range lines {
			if line == old {
				lines[i], changed = want, true
			}
		}
		if changed && env.FS.WriteFile(f, []byte(strings.Join(lines, "\n")), 0o644, fsx.Root) == nil {
			n++
		}
	}
	return n
}

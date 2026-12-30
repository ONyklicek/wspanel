package ops

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"

	"wspanel/agent/internal/fsx"
)

// At a shutdown systemd stops everything at once: a site's Valkey and the
// databases were gone within a second, and Horizon, which cannot finish
// without them, hung until its timeout killed it. The server went down two
// minutes later, and so did a mirror's takeover wait.
//
// The workers are not ordered after the databases for it: systemd would then
// hold a database's restart until an old worker finishes its job after a
// deploy, up to an hour. A unit of its own stands between them instead. It
// does nothing while the server runs; at a shutdown the databases stop after
// it, and it stops once the workers have.
const finishUnit = "wspanel-workers-finish.service"

const finishBefore = "Before=" + finishUnit

// The workers left after workerFinishMax seconds are killed: one that still
// finishes an old release's job may have an hour of its own.
const finishUnitBody = `# Managed by WSPanel agent: at a shutdown the sites' workers finish before their databases stop.
[Unit]
Description=WSPanel: the sites' workers finish before their databases stop
After=mariadb.service postgresql.service mongod.service valkey-server.service redis-server.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/bin/true
ExecStop=/bin/sh -c '[ "$$(systemctl is-system-running)" = stopping ] || exit 0; left() { systemctl list-units --plain --no-legend --no-pager --state=active,deactivating "wspanel-web_*@*.service" | cut -d" " -f1; }; i=0; while [ $$i -lt 100 ]; do [ -n "$$(left)" ] || exit 0; sleep 1; i=$$((i+1)); done; systemctl kill --signal=SIGKILL $$(left)'
TimeoutStopSec=130

[Install]
WantedBy=multi-user.target
`

// RenderWorkersFinishOnStart installs the unit and orders the sites' own
// Valkey and database servers before it. Nothing restarts.
func RenderWorkersFinishOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	if err := withMutate(env, func() error { return renderWorkersFinish(ctx, env) }); err != nil {
		logf("%s: %v", finishUnit, err)
	}
}

func renderWorkersFinish(ctx context.Context, env *Env) error {
	changed := false
	write := func(path, body string) error {
		if old, err := os.ReadFile(path); err == nil && string(old) == body {
			return nil
		}
		changed = true
		return env.FS.WriteFile(path, []byte(body), 0o644, fsx.Root)
	}
	if err := write(filepath.Join(env.Cfg.SystemdDir, finishUnit), finishUnitBody); err != nil {
		return err
	}
	// Holds for every wspanel-db-<id>.service.
	dir := filepath.Join(env.Cfg.SystemdDir, "wspanel-db-.service.d")
	if err := env.FS.MkdirAll(dir, 0o755, fsx.Root); err != nil {
		return err
	}
	if err := write(filepath.Join(dir, "20-workers-finish.conf"), "# Managed by WSPanel agent.\n[Unit]\n"+finishBefore+"\n"); err != nil {
		return err
	}
	files, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, "wspanel-web_*-valkey.service"))
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil || !strings.HasPrefix(string(b), "# Managed by WSPanel agent") {
			continue
		}
		lines := strings.Split(string(b), "\n")
		i := slices.Index(lines, "After=network.target")
		if i < 0 || slices.Contains(lines, finishBefore) {
			continue
		}
		if err := write(f, strings.Join(slices.Insert(lines, i+1, finishBefore), "\n")); err != nil {
			return err
		}
	}
	if changed {
		if _, err := env.Exec.Run(ctx, "systemctl", "daemon-reload"); err != nil {
			return err
		}
	}
	_, err := env.Exec.Run(ctx, "systemctl", "enable", "--now", finishUnit)
	return err
}

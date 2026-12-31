package ops

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"

	"wspanel/agent/internal/fsx"
)

// RenderFixedPortsOnStart brings the units of existing sites from
// SocketBindDeny=any to denyFixedPorts after an upgrade, so that their
// workers and scheduler can reach a SQL Server. Only that line changes and
// nothing restarts here.
func RenderFixedPortsOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	n := 0
	_ = withMutate(env, func() error {
		if n = renderFixedPorts(env); n > 0 {
			_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
		}
		return nil
	})
	if n > 0 {
		logf("%d unit(s) of the sites may take a free local port", n)
	}
}

func renderFixedPorts(env *Env) int {
	n := 0
	files, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, "wspanel-web_*.service"))
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil || !strings.HasPrefix(string(b), "# Managed by WSPanel agent") {
			continue
		}
		lines := strings.Split(string(b), "\n")
		i := slices.Index(lines, "SocketBindDeny=any")
		if i < 0 {
			continue
		}
		lines[i] = denyFixedPorts
		if env.FS.WriteFile(f, []byte(strings.Join(lines, "\n")), 0o644, fsx.Root) == nil {
			n++
		}
	}
	return n
}

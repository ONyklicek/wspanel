package ops

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// When the server started, and how the run before it ended: by a command, or
// not (a crash, a power cut). The panel announces both.

var bootIDFile = "/proc/sys/kernel/random/boot_id"

func bootID() string {
	b, _ := os.ReadFile(bootIDFile)
	return strings.TrimSpace(string(b))
}

// shutdownNote: the last shutdown this agent was told of.
type shutdownNote struct {
	BootID string    `json:"boot_id"` // the run it ended
	At     time.Time `json:"at"`
}

func shutdownNoteFile(env *Env) string { return filepath.Join(env.Cfg.StateDir, "last-shutdown.json") }

// Goodbye: the agent ends. When its server shuts down or restarts, that is
// noted for the next start and told to the mirror's other node.
func Goodbye(env *Env) {
	if env.Cfg.DryRun {
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), 4*time.Second)
	defer cancel()
	// Its exit status is not zero then: the word is what counts.
	if res, _ := env.Exec.Run(ctx, "systemctl", "is-system-running"); strings.TrimSpace(res.Stdout) != "stopping" {
		return
	}
	noteShutdown(env, time.Now())
	mirrorGoodbye(ctx, env)
}

func noteShutdown(env *Env, at time.Time) {
	if b, err := json.Marshal(shutdownNote{BootID: bootID(), At: at.UTC()}); err == nil {
		// A torn one (the power goes now) does not parse: as if there were none.
		_ = os.WriteFile(shutdownNoteFile(env), b, 0o600)
	}
}

// sysBoot: this run of the server, the restart that is scheduled, and the
// last shutdown by a command.
func sysBoot(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	name, _ := os.Hostname()
	out := map[string]any{"hostname": name, "boot_id": bootID(), "booted_at": bootedAt(), "scheduled": scheduledReboot(), "shutdown": nil}
	var n shutdownNote
	if b, err := os.ReadFile(shutdownNoteFile(env)); err == nil && json.Unmarshal(b, &n) == nil && n.BootID != "" {
		out["shutdown"] = n
	}
	return out, nil
}

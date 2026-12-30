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

// shutdownNote: a shutdown this agent was told of. The last few are kept: two
// restarts may follow each other before the panel asks.
type shutdownNote struct {
	BootID string    `json:"boot_id"` // the run it ended
	At     time.Time `json:"at"`
}

const shutdownNotes = 10

func shutdownNoteFile(env *Env) string { return filepath.Join(env.Cfg.StateDir, "shutdowns.json") }

func shutdowns(env *Env) []shutdownNote {
	notes := []shutdownNote{}
	if b, err := os.ReadFile(shutdownNoteFile(env)); err != nil || json.Unmarshal(b, &notes) != nil {
		return []shutdownNote{}
	}
	return notes
}

// Goodbye: the agent is told to end (its jobs may still run). When its server
// shuts down or restarts, that is noted for the next start and told to the
// mirror's other node.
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
	notes := append(shutdowns(env), shutdownNote{BootID: bootID(), At: at.UTC()})
	if b, err := json.Marshal(notes[max(0, len(notes)-shutdownNotes):]); err == nil {
		// A torn one (the power goes now) does not parse: as if there were none.
		_ = os.WriteFile(shutdownNoteFile(env), b, 0o600)
	}
}

// sysBoot: this run of the server, the restart that is scheduled, and the
// last shutdowns by a command.
func sysBoot(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	name, _ := os.Hostname()
	return map[string]any{"hostname": name, "boot_id": bootID(), "booted_at": bootedAt(), "scheduled": scheduledReboot(), "shutdowns": shutdowns(env)}, nil
}

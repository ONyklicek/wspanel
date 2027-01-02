package ops

import (
	"encoding/base64"
	"os"
	"path/filepath"

	"wspanel/agent/internal/fsx"
)

// A custom worker's command line. Units can be read by every user of the
// server (the files, and systemctl show), the command may carry a token: it
// stays in a root-only file that systemd reads (EnvironmentFile=).

func workerCommandFile(env *Env, user, typ string) string {
	return filepath.Join(env.Cfg.SiteConfigDir, "worker-commands", user+"-"+typ+".env")
}

// runWorkerCommand runs the command line from workerCommandFile (base64: no
// quoting of systemd's to get through). exec: the signals reach the command.
const runWorkerCommand = `c=$(echo "$WSPANEL_COMMAND" | /usr/bin/base64 -d) && unset WSPANEL_COMMAND && exec /bin/bash -c "$c"`

func writeWorkerCommand(env *Env, user, typ, command string, rb *undo) error {
	path := workerCommandFile(env, user, typ)
	if err := env.FS.MkdirAll(filepath.Dir(path), 0o700, fsx.Root); err != nil {
		return err
	}
	old, readErr := os.ReadFile(path)
	rb.add(func() {
		if readErr == nil {
			_ = env.FS.WriteFile(path, old, 0o600, fsx.Root)
		} else {
			removeWorkerCommand(env, user, typ)
		}
	})
	return env.FS.WriteFile(path, []byte("WSPANEL_COMMAND="+base64.StdEncoding.EncodeToString([]byte(command))+"\n"), 0o600, fsx.Root)
}

func removeWorkerCommand(env *Env, user, typ string) {
	_ = os.Remove(workerCommandFile(env, user, typ))
}

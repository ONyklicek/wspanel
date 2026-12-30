package ops

import (
	"bytes"
	"context"
	_ "embed"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"wspanel/agent/internal/executor"
)

// Folia has no save-all: a plugin of the panel's own (games/folia-save) saves
// the running world on request, so that its backup is complete too.
const foliaSavePlugin = "WSPanelSave.jar"

//go:embed files/WSPanelSave.jar
var foliaSaveJar []byte

// Vars for the tests.
var (
	foliaSavePoll = time.Second
	foliaSaveMax  = 10 * time.Minute
)

func isFolia(env *Env, g gameState) bool {
	src, err := gameSourceOf(env, g)
	return err == nil && src.Type == "papermc" && src.Project == "folia"
}

// ensureFoliaSave puts the plugin among the server's; it loads with its next
// start. (install replaces the file: a running server keeps the old one open.)
func ensureFoliaSave(ctx context.Context, env *Env, g gameState) error {
	if !isFolia(env, g) {
		return nil
	}
	dir := addonDir(env, g)
	path := filepath.Join(dir, foliaSavePlugin)
	if b, err := readGameFile(path); err == nil && bytes.Equal(b, foliaSaveJar) {
		return nil
	}
	if err := asUser(ctx, env, g.user(), "/usr/bin/mkdir", "-p", "--", dir); err != nil {
		return err
	}
	return writeAsUser(ctx, env, g, path, foliaSaveJar, "0640")
}

// saveFolia has the plugin save the world and waits for it. known: the
// server has the plugin loaded.
func saveFolia(ctx context.Context, g gameState) (saved, known bool) {
	ctx, cancel := context.WithTimeout(ctx, foliaSaveMax)
	defer cancel()
	out, err := rconExec(ctx, g.RconPort, g.RconPassword, "wspanel-save")
	for err == nil {
		switch {
		case strings.Contains(out, "wspanel-save: saved"):
			return true, true
		case !strings.Contains(out, "wspanel-save: saving"):
			return false, strings.Contains(out, "wspanel-save: failed")
		}
		select {
		case <-ctx.Done():
			return false, true
		case <-time.After(foliaSavePoll):
		}
		out, err = rconExec(ctx, g.RconPort, g.RconPassword, "wspanel-save status")
	}
	return false, true
}

// tarChangedRe: what tar says of a file written to while it was read.
var tarChangedRe = regexp.MustCompile(`(?m)^(?:/usr/bin/)?tar: (data/.+): (?:file changed as we read it|File shrank by \d+ bytes?; padding with zeros)$`)

// packGame packs a game's data into f. A running server writes meanwhile and
// tar then ends with 1: that is no failure, and the files it touched are
// added once more, where unpacking (--ignore-zeros) takes the later copy.
func packGame(ctx context.Context, env *Env, g gameState, excludes []string, f io.Writer) (executor.Result, error) {
	base := append(userCreds(g.user()), "/usr/bin/tar", "-czf", "-", "--quoting-style=literal", "-C", gameHome(env, g.ID))
	args := append([]string{}, base...)
	for _, ex := range excludes {
		args = append(args, "--exclude=data/"+strings.TrimSuffix(ex, "/"))
	}
	res, err := env.Exec.RunIO(ctx, nil, f, "setpriv", append(args, "data")...)
	for round := 0; round < 3; round++ {
		if err != nil && (res.ExitCode != 1 || ctx.Err() != nil) {
			return res, err
		}
		err = nil // changed or gone while it was read
		names := []string{}
		for _, m := range tarChangedRe.FindAllStringSubmatch(res.Stderr, -1) {
			names = append(names, m[1])
		}
		if len(names) == 0 {
			break
		}
		// With --ignore-failed-read tar tells of a change, but ends with 0.
		res, err = env.Exec.RunIO(ctx, strings.NewReader(strings.Join(names, "\x00")+"\x00"), f, "setpriv",
			append(append([]string{}, base...), "--no-recursion", "--ignore-failed-read", "--null", "-T", "-")...)
	}
	if err != nil && res.ExitCode == 1 && ctx.Err() == nil {
		err = nil // a file written to all the time, such as a plugin's log
	}
	return res, err
}

// unpackGame puts a backup's data into the server's home.
func unpackGame(ctx context.Context, env *Env, g gameState, f *os.File) error {
	args := append(userCreds(g.user()), "/usr/bin/tar", "-xzf", "-", "-C", gameHome(env, g.ID), "--ignore-zeros", "--no-same-owner", "--no-same-permissions", "data")
	_, err := env.Exec.RunIO(ctx, f, nil, "setpriv", args...)
	return err
}

package ops

import (
	"archive/zip"
	"bytes"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
)

// The jar the agent carries is built from the sources beside the games.
func TestTheSavingPluginIsForFolia(t *testing.T) {
	r, err := zip.NewReader(bytes.NewReader(foliaSaveJar), int64(len(foliaSaveJar)))
	if err != nil {
		t.Fatal(err)
	}
	f, err := r.Open("plugin.yml")
	if err != nil {
		t.Fatal(err)
	}
	in, _ := io.ReadAll(f)
	src, _ := os.ReadFile("../../../games/folia-save/plugin.yml")
	if !bytes.Equal(in, src) || !strings.Contains(string(in), "folia-supported: true") {
		t.Errorf("build the jar again (games/folia-save/build.sh): %s", in)
	}
}

func TestFoliaIsBackedUpWhileItRuns(t *testing.T) {
	poll := foliaSavePoll
	foliaSavePoll = time.Millisecond
	t.Cleanup(func() { foliaSavePoll = poll })
	var mu sync.Mutex
	var asked, answers []string
	port := fakeRcon(t, "secret", func(cmd string) string {
		mu.Lock()
		defer mu.Unlock()
		asked = append(asked, cmd)
		if strings.HasPrefix(cmd, "wspanel-save") {
			a := answers[0]
			answers = answers[1:]
			return a
		}
		if strings.HasSuffix(cmd, "save-all flush") {
			return "Unknown or incomplete command"
		}
		return "Automatic saving is now disabled"
	})
	env, dr := gameTestEnv(t)
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if strings.Contains(c.String(), "/usr/bin/tar") {
			mu.Lock()
			asked = append(asked, "tar")
			mu.Unlock()
		}
		return executor.Result{Stdout: "ActiveState=active\n"}, nil
	}
	if _, err := call(t, env, gamePackageUpload, map[string]string{"manifest": foliaPkg}); err != nil {
		t.Fatal(err)
	}
	saveGame(env, gameState{ID: 5, Name: "x", Game: "minecraft", Flavor: "folia", Version: "1.21.11", RconPort: port, RconPassword: "secret"})
	for name, c := range map[string]struct {
		answers               []string
		unsaved, afterRestart bool
	}{
		"saved":            {[]string{"wspanel-save: saving", "wspanel-save: saving", "wspanel-save: saved 12"}, false, false},
		"no plugin yet":    {[]string{"Unknown or incomplete command"}, true, true},
		"internals differ": {[]string{"wspanel-save: failed NoSuchMethodException"}, true, false},
	} {
		asked, answers = nil, c.answers
		for _, f := range listLocal(gameTarget(env, 5)) {
			os.Remove(filepath.Join(gameBackupDir(env, 5), f.File))
		}
		out, err := call(t, env, gameBackup, map[string]any{"id": 5})
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		m := out.(map[string]any)
		if (m["unsaved"] == true) != c.unsaved || (m["after_restart"] == true) != c.afterRestart {
			t.Errorf("%s: %v", name, m)
		}
		if len(answers) != 0 || len(asked) < 2 || !slices.Equal(asked[len(asked)-2:], []string{"tar", "minecraft:save-on"}) {
			t.Errorf("%s: packed only after the save, saving goes on after it: %q", name, asked)
		}
	}
}

// A running server writes while its data is packed: what it touched is packed
// again, and a file written to all the time does not lose the backup.
func TestFilesWrittenToDuringABackup(t *testing.T) {
	env, dr := gameTestEnv(t)
	g := gameState{ID: 5, Name: "x", Game: "minecraft", Flavor: "paper"}
	changed := "/usr/bin/tar: data/world/region/r.0.0.mca: file changed as we read it\n/usr/bin/tar: data/a b.log: File shrank by 5 bytes; padding with zeros\n"
	pack := func(results ...executor.Result) ([]executor.Call, error) {
		var calls []executor.Call
		dr.Responder = func(c executor.Call) (executor.Result, error) {
			r := results[min(len(calls), len(results)-1)]
			calls = append(calls, c)
			if r.ExitCode != 0 {
				return r, errors.New("exit")
			}
			return r, nil
		}
		_, err := packGame(t.Context(), env, g, nil, io.Discard)
		return calls, err
	}
	calls, err := pack(executor.Result{ExitCode: 1, Stderr: changed}, executor.Result{})
	if err != nil || len(calls) != 2 || calls[1].Stdin != "data/world/region/r.0.0.mca\x00data/a b.log\x00" {
		t.Errorf("packed again: %v %+v", err, calls)
	}
	if calls, err = pack(executor.Result{ExitCode: 1, Stderr: changed}, executor.Result{Stderr: changed}, executor.Result{}); err != nil || len(calls) != 3 {
		t.Errorf("changed again, which tar only tells: %v, %d calls", err, len(calls))
	}
	if calls, err = pack(executor.Result{ExitCode: 1, Stderr: changed}); err != nil || len(calls) != 4 {
		t.Errorf("written to all the time: %v, %d calls", err, len(calls))
	}
	if calls, err = pack(executor.Result{ExitCode: 1, Stderr: "/usr/bin/tar: data/x: File removed before we read it\n"}); err != nil || len(calls) != 1 {
		t.Errorf("gone meanwhile: %v, %d calls", err, len(calls))
	}
	if _, err = pack(executor.Result{ExitCode: 2, Stderr: changed + "No space left on device"}); err == nil {
		t.Error("a real failure must fail the backup")
	}
	if _, err = pack(executor.Result{ExitCode: 1, Stderr: changed}, executor.Result{ExitCode: 2}); err == nil {
		t.Error("a failure while packing again must fail the backup")
	}
}

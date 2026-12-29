package ops

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
)

func jsonOf(t *testing.T, v any) string {
	t.Helper()
	b, err := json.Marshal(v)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func TestHowTheScheduledBackupsEnded(t *testing.T) {
	env, dr, _ := backupEnv(t)
	for _, name := range []string{"shop", "blog", "novy", "stary"} {
		if _, err := call(t, env, dbSchedule, map[string]any{"engine": "mariadb", "name": name, "frequency": "daily", "keep": 7}); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := call(t, env, siteBackupSchedule, map[string]any{"domain": "app.example.com", "frequency": "daily", "keep": 7, "databases": []any{}}); err != nil {
		t.Fatal(err)
	}
	// The dump of blog was made; its copy off-site was not.
	dir := filepath.Join(env.Cfg.BackupDir, "mariadb/blog")
	if err := os.MkdirAll(dir, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "blog-20261229T030000Z.sql.gz"), []byte("x"), 0o640); err != nil {
		t.Fatal(err)
	}
	// The server was restarted since this one was backed up.
	dir = filepath.Join(env.Cfg.BackupDir, "mariadb/stary")
	if err := os.MkdirAll(dir, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "stary-20261228T030000Z.sql.gz"), []byte("x"), 0o640); err != nil {
		t.Fatal(err)
	}
	start := time.Date(2026, 12, 29, 2, 59, 50, 0, time.UTC).Unix()
	state := map[string]string{
		"shop":  fmt.Sprintf("ActiveState=failed\nResult=exit-code\nExecMainStartTimestamp=@%d\nExecMainExitTimestamp=@%d", start, start+20),
		"blog":  fmt.Sprintf("ActiveState=failed\nResult=exit-code\nExecMainStartTimestamp=@%d\nExecMainExitTimestamp=@%d", start, start+30),
		"novy":  "ActiveState=inactive\nResult=success\nExecMainStartTimestamp=\nExecMainExitTimestamp=",
		"stary": "ActiveState=inactive\nResult=success\nExecMainStartTimestamp=\nExecMainExitTimestamp=",
		"web_":  fmt.Sprintf("ActiveState=inactive\nResult=success\nExecMainStartTimestamp=@%d\nExecMainExitTimestamp=@%d", start, start+40),
	}
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		line := c.String()
		if c.Name == "journalctl" && strings.Contains(line, "mariadb-shop") {
			return executor.Result{Stdout: "time=x level=INFO msg=\"scheduled backup\" result=<nil>\ntime=x level=ERROR msg=\"backup failed\" err=\"dump shop failed: \\\"disk\\\" full\"\nsystemd noise\n"}, nil
		}
		if c.Name != "systemctl" || c.Args[0] != "show" {
			return executor.Result{}, nil
		}
		blocks := []string{}
		for _, u := range c.Args[4:] {
			for k, v := range state {
				if strings.Contains(u, k) {
					blocks = append(blocks, v)
				}
			}
		}
		return executor.Result{Stdout: strings.Join(blocks, "\n\n") + "\n"}, nil
	}
	out, err := call(t, env, backupRuns, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	got := out.(map[string]any)["runs"].([]backupRun)
	want := []backupRun{
		{Domain: "app.example.com", At: start + 40, OK: true},
		{Engine: "mariadb", Name: "blog", At: start + 30, Made: true, Error: "exit-code"},
		{Engine: "mariadb", Name: "shop", At: start + 20, Error: `dump shop failed: "disk" full`},
		{Engine: "mariadb", Name: "stary", At: time.Date(2026, 12, 28, 3, 0, 0, 0, time.UTC).Unix(), OK: true},
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("%s", jsonOf(t, got))
	}
}

func TestGameCrashesAreToldFromCleanEnds(t *testing.T) {
	env, dr := gameTestEnv(t)
	now := time.Now().Unix()
	journal := func(unit string, result string, ago ...int64) string {
		s := ""
		for _, a := range ago {
			s += fmt.Sprintf("%d.123456 host systemd[1]: %s: Main process exited, code=exited, status=1/FAILURE\n%d.123457 host systemd[1]: %s: Failed with result '%s'.\n%d.2 host systemd[1]: %s: Scheduled restart job, restart counter is at 1.\n", now-a, unit, now-a, unit, result, now-a+10, unit)
		}
		return s
	}
	type state struct{ show, journal string }
	units := map[string]state{}
	add := func(id int, show, result string, ago ...int64) {
		g := gameState{ID: id, Name: "G", Game: "factorio", Flavor: "stable", Version: "2.1.24", Port: 34000 + id, MemoryMB: 1024}
		if err := saveGame(env, g); err != nil {
			t.Fatal(err)
		}
		units[g.unit()] = state{show, journal(g.unit(), result, ago...)}
	}
	add(1, "ActiveState=active\nSubState=running\nResult=success\nNRestarts=0", "exit-code", 3600) // started by hand since
	add(2, "ActiveState=active\nSubState=running\nResult=success\nNRestarts=1", "oom-kill", 9000, 3600)
	add(3, "ActiveState=activating\nSubState=auto-restart\nResult=signal\nNRestarts=1", "signal", 100, 5)
	add(4, "ActiveState=active\nSubState=running\nResult=success\nNRestarts=5", "exit-code", 900, 500, 60) // falls again and again
	add(5, "ActiveState=active\nSubState=running\nResult=success\nNRestarts=2", "")                        // /stop in the console
	add(6, "ActiveState=inactive\nSubState=dead\nResult=success\nNRestarts=2", "exit-code", 60)            // stopped by hand
	asked := []string{}
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "journalctl" {
			u := strings.TrimPrefix(c.Args[1], "UNIT=")
			asked = append(asked, u)
			return executor.Result{Stdout: units[u].journal}, nil
		}
		blocks := []string{}
		for _, u := range c.Args[4:] {
			blocks = append(blocks, units[u].show)
		}
		return executor.Result{Stdout: strings.Join(blocks, "\n\n") + "\n"}, nil
	}
	out, err := call(t, env, gameCrashes, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	got := out.(map[string]any)["crashes"].([]gameCrash)
	want := []gameCrash{
		{ID: 2, Count: 1, Last: now - 3600, Result: "oom-kill"},
		{ID: 3, Count: 2, Last: now - 5, Result: "signal", Down: true},
		{ID: 4, Count: 3, Last: now - 60, Result: "exit-code", Down: true},
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("%s", jsonOf(t, got))
	}
	if len(asked) != 4 {
		t.Errorf("the journal was read for %v", asked)
	}
}

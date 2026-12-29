package ops

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/validate"
)

// What fails while nobody looks: backups run by their timers (the panel does
// not start them) and game servers systemd starts again by itself.

// unitProps: the properties of each unit, in their order. A time is unix
// seconds, 0 = never.
func unitProps(ctx context.Context, env *Env, units []string, props string) ([]map[string]string, error) {
	if len(units) == 0 {
		return nil, nil
	}
	res, err := env.Exec.Run(ctx, "systemctl", append([]string{"show", "--timestamp=unix", "--property=" + props, "--"}, units...)...)
	if err != nil {
		return nil, err
	}
	out := make([]map[string]string, len(units))
	blocks := strings.Split(strings.TrimSpace(res.Stdout), "\n\n")
	for i := range units {
		out[i] = map[string]string{}
		if i >= len(blocks) {
			continue
		}
		for _, line := range strings.Split(blocks[i], "\n") {
			if k, v, ok := strings.Cut(strings.TrimSpace(line), "="); ok {
				out[i][k] = v
			}
		}
	}
	return out, nil
}

func unixProp(v string) int64 {
	n, _ := strconv.ParseInt(strings.TrimPrefix(v, "@"), 10, 64)
	return max(n, 0)
}

type backupRun struct {
	Domain string `json:"domain,omitempty"` // a site's backup
	Engine string `json:"engine,omitempty"` // or a database's
	Name   string `json:"name,omitempty"`
	At     int64  `json:"at"` // when it ended
	OK     bool   `json:"ok"`
	// Made: the backup itself is there, only its off-site copy failed.
	Made  bool   `json:"made,omitempty"`
	Error string `json:"error,omitempty"`
}

var (
	siteBackupExecRe = regexp.MustCompile(`(?m)^ExecStart=.* -site-backup (\S+)$`)
	dbBackupExecRe   = regexp.MustCompile(`(?m)^ExecStart=.* -backup ([a-z]+)/([a-z0-9_]+) -keep \d+$`)
	logErrRe         = regexp.MustCompile(`level=ERROR .*\berr=("(?:[^"\\]|\\.)*"|\S+)\s*$`)
)

// backupRuns: how the last scheduled backup of every site and database ended.
// systemd forgets with a restart of the server; the newest backup that is
// there then says when one last succeeded.
func backupRuns(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	runs, units := []backupRun{}, []string{}
	for _, pattern := range []string{"wspanel-sitebackup-*.timer", "wspanel-backup-*.timer"} {
		timers, _ := filepath.Glob(filepath.Join(env.Cfg.SystemdDir, pattern))
		for _, t := range timers {
			unit := strings.TrimSuffix(filepath.Base(t), ".timer") + ".service"
			b, err := os.ReadFile(filepath.Join(env.Cfg.SystemdDir, unit))
			if err != nil {
				continue
			}
			var r backupRun
			if m := siteBackupExecRe.FindSubmatch(b); m != nil && validate.Domain(string(m[1])) == nil {
				r.Domain = string(m[1])
			} else if m := dbBackupExecRe.FindSubmatch(b); m != nil {
				r.Engine, r.Name = string(m[1]), string(m[2])
			} else {
				continue
			}
			runs, units = append(runs, r), append(units, unit)
		}
	}
	props, err := unitProps(ctx, env, units, "ActiveState,Result,ExecMainStartTimestamp,ExecMainExitTimestamp")
	if err != nil {
		return nil, err
	}
	out := []backupRun{}
	for i, r := range runs {
		p := props[i]
		if p["ActiveState"] == "activating" {
			continue // it runs now
		}
		var made []backupInfo
		if r.Domain != "" {
			made = listSiteBackups(env, r.Domain)
		} else {
			made = listBackups(env, r.Engine, r.Name)
		}
		if r.At = unixProp(p["ExecMainExitTimestamp"]); r.At == 0 {
			if len(made) > 0 {
				r.At, r.OK = made[0].Created.Unix(), true
				out = append(out, r)
			}
			continue
		}
		if r.OK = p["Result"] == "success"; !r.OK {
			r.Made = len(made) > 0 && made[0].Created.Unix() >= unixProp(p["ExecMainStartTimestamp"])
			r.Error = lastLoggedError(ctx, env, units[i])
			if r.Error == "" {
				r.Error = p["Result"]
			}
		}
		out = append(out, r)
	}
	return map[string]any{"runs": out}, nil
}

// lastLoggedError: why the agent's own one-shot mode ended (its last ERROR line).
func lastLoggedError(ctx context.Context, env *Env, unit string) string {
	res, err := env.Exec.Run(ctx, "journalctl", "_SYSTEMD_UNIT="+unit, "-n", "20", "-o", "cat", "--no-pager")
	if err != nil {
		return ""
	}
	last := ""
	for _, line := range strings.Split(res.Stdout, "\n") {
		if m := logErrRe.FindStringSubmatch(line); m != nil {
			last = m[1]
			if s, err := strconv.Unquote(last); err == nil {
				last = s
			}
		}
	}
	return last
}

const (
	crashWindow = 24 * time.Hour
	loopWindow  = 20 * time.Minute // pauses between starts grow to five minutes
	loopCrashes = 3
)

type gameCrash struct {
	ID     int    `json:"id"`
	Count  int    `json:"count"` // within a day
	Last   int64  `json:"last"`
	Result string `json:"result"` // systemd's: exit-code, signal, oom-kill, ...
	// Down: it does not run, or falls again and again.
	Down bool `json:"down"`
}

// systemd's own line when a service ended with a failure ("-o short-unix").
// A clean end (/stop in the console), though started again too, has none.
var failedResultRe = regexp.MustCompile(`^(\d+)(?:\.\d+)? .*: Failed with result '([a-z-]+)'\.?$`)

// gameCrashes: the game servers that crashed within a day and nobody started
// or stopped since.
func gameCrashes(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	games := allGames(env)
	units := make([]string, len(games))
	for i, g := range games {
		units[i] = g.unit()
	}
	props, err := unitProps(ctx, env, units, "ActiveState,SubState,Result,NRestarts")
	if err != nil {
		return nil, err
	}
	out := []gameCrash{}
	now := time.Now()
	for i, g := range games {
		p := props[i]
		restarts, _ := strconv.Atoi(p["NRestarts"]) // since somebody started it
		waits := strings.HasPrefix(p["SubState"], "auto-restart") && p["Result"] != "success"
		if p["ActiveState"] != "failed" && !waits && (restarts == 0 || p["ActiveState"] == "inactive") {
			continue
		}
		// _PID=1: only systemd says so, not what the game prints.
		res, err := env.Exec.Run(ctx, "journalctl", "_PID=1", "UNIT="+g.unit(), "--since", "@"+strconv.FormatInt(now.Add(-crashWindow).Unix(), 10), "-n", "5000", "-o", "short-unix", "--no-pager")
		if err != nil {
			return nil, err
		}
		times, result := []int64{}, ""
		for _, line := range strings.Split(res.Stdout, "\n") {
			if m := failedResultRe.FindStringSubmatch(strings.TrimSpace(line)); m != nil {
				t, _ := strconv.ParseInt(m[1], 10, 64)
				times, result = append(times, t), m[2]
			}
		}
		down := p["ActiveState"] == "failed" || waits
		// Crashes before somebody last started it are dealt with.
		if limit := restarts + 1; !down && len(times) > restarts {
			times = times[len(times)-restarts:]
		} else if down && len(times) > limit {
			times = times[len(times)-limit:]
		}
		if len(times) == 0 {
			if !down {
				continue // it only ended by itself, cleanly
			}
			times, result = []int64{now.Unix()}, p["Result"] // the journal is gone
		}
		recent := 0
		for _, t := range times {
			if t >= now.Add(-loopWindow).Unix() {
				recent++
			}
		}
		out = append(out, gameCrash{ID: g.ID, Count: len(times), Last: times[len(times)-1], Result: result, Down: down || recent >= loopCrashes})
	}
	return map[string]any{"crashes": out}, nil
}

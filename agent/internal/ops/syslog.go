package ops

import (
	"context"
	"encoding/json"
	"io"
	"os"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/protocol"
)

// sysLog shows the server's logs to the administrator (Server → Logy): one
// of a fixed set of sources, a time window, optionally only warnings and
// errors, and a text filter applied here (never handed to journalctl as a
// pattern).
func sysLog(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Source   string `json:"source"`
		Since    string `json:"since,omitempty"`    // 15m | 1h | 24h | 7d
		Priority string `json:"priority,omitempty"` // all | warning | err
		Filter   string `json:"filter,omitempty"`
		Lines    int    `json:"lines,omitempty"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	units := map[string][]string{
		"mail":     {"postfix@-.service", "dovecot.service", "rspamd.service", "opendkim.service", "postsrsd.service"},
		"proxy":    {env.Cfg.ProxyUnit, env.Cfg.WebUnit},
		"ssh":      {"ssh.service"},
		"security": {"fail2ban.service"},
		"dns":      {"pdns.service"},
		"agent":    {"panel-agent.service"},
		"system":   nil, // the whole journal
	}
	list, ok := units[p.Source]
	ago := map[string]time.Duration{"": time.Hour, "15m": 15 * time.Minute, "1h": time.Hour, "24h": 24 * time.Hour, "7d": 7 * 24 * time.Hour}[p.Since]
	if !ok {
		return nil, protocol.Invalid("source: mail, proxy, ssh, security, dns, agent or system")
	}
	since := map[string]string{"": "-1h", "15m": "-15min", "1h": "-1h", "24h": "-1day", "7d": "-7days"}[p.Since]
	if since == "" {
		return nil, protocol.Invalid("since: 15m, 1h, 24h or 7d")
	}
	if p.Lines <= 0 || p.Lines > 2000 {
		p.Lines = 500
	}
	if p.Source == "dns" && !env.Cfg.DryRun && pdnsEnabled(env) != nil {
		return map[string]any{"source": p.Source, "lines": nil, "missing": true}, nil
	}
	if len(p.Filter) > 200 || strings.ContainsAny(p.Filter, "\x00\n") {
		return nil, protocol.Invalid("filter: one line, at most 200 characters")
	}
	args := []string{"--since", since, "--no-pager", "--output", "short-iso", "--quiet"}
	for _, u := range list {
		if u != "" {
			args = append(args, "--unit", u)
		}
	}
	switch p.Priority {
	case "", "all":
		if p.Source == "system" {
			args = append(args, "--priority", "warning") // everything would be every site's noise
		}
	case "warning", "err":
		args = append(args, "--priority", p.Priority)
	default:
		return nil, protocol.Invalid("priority: all, warning or err")
	}
	// Without a filter journalctl cuts the tail itself; with one, read more and filter here.
	n := p.Lines
	if p.Filter != "" {
		n = 50000
	}
	args = append(args, "--lines", strconv.Itoa(n))
	var lines []string
	if own, ok := fail2banLog(time.Now().Add(-ago), p.Priority); ok && p.Source == "security" {
		lines = own
		if p.Filter == "" && len(lines) > p.Lines {
			lines = lines[len(lines)-p.Lines:]
		}
	} else {
		res, err := env.Exec.Run(ctx, "journalctl", args...)
		if err != nil {
			return nil, err
		}
		lines = strings.Split(strings.TrimRight(res.Stdout, "\n"), "\n")
	}
	if p.Filter != "" {
		f := strings.ToLower(p.Filter)
		kept := lines[:0]
		for _, l := range lines {
			if strings.Contains(strings.ToLower(l), f) {
				kept = append(kept, l)
			}
		}
		lines = kept
		if len(lines) > p.Lines {
			lines = lines[len(lines)-p.Lines:]
		}
	}
	if len(lines) == 1 && lines[0] == "" {
		lines = nil
	}
	return map[string]any{"source": p.Source, "lines": lines}, nil
}

// Debian's fail2ban writes to a file of its own; the journal only knows that
// it started.
var fail2banFile = "/var/log/fail2ban.log"

const fail2banRead = 8 << 20 // of the end of each file

// fail2banLog: its records since then, also from the file rotated last.
func fail2banLog(since time.Time, priority string) ([]string, bool) {
	from := since.Format("2006-01-02 15:04:05")
	levels := map[string][]string{"warning": {" WARNING ", " ERROR ", " CRITICAL "}, "err": {" ERROR ", " CRITICAL "}}[priority]
	lines, found := []string{}, false
	for _, name := range []string{fail2banFile + ".1", fail2banFile} {
		b, err := fileTail(name, fail2banRead)
		if err != nil {
			continue
		}
		found = true
		keep := false
		for _, l := range strings.Split(strings.TrimRight(string(b), "\n"), "\n") {
			if len(l) > 19 && l[4] == '-' && l[13] == ':' { // else the rest of the record above
				keep = l[:19] >= from && (levels == nil || slices.ContainsFunc(levels, func(v string) bool { return strings.Contains(l[:min(len(l), 90)], v) }))
			}
			if keep {
				lines = append(lines, l)
			}
		}
	}
	return lines, found
}

func fileTail(name string, most int64) ([]byte, error) {
	f, err := os.Open(name)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	if fi, err := f.Stat(); err == nil && fi.Size() > most {
		if _, err := f.Seek(-most, io.SeekEnd); err != nil {
			return nil, err
		}
	}
	return io.ReadAll(io.LimitReader(f, most))
}

package ops

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/protocol"
)

// Sign-ins to the server over SSH: what sshd let in, who is connected now,
// and the end of such a connection. The names are sys.*, not ssh.*: they are
// about the node itself and work on a mirror's standby too.

type sshLogin struct {
	At      int64  `json:"at"` // microseconds: what the next question starts after
	User    string `json:"user"`
	Address string `json:"address"`
	Method  string `json:"method"`         // publickey | password | keyboard-interactive/pam | …
	Key     string `json:"key,omitempty"`  // its fingerprint: the agent sees no home folder to read its name
	Site    string `json:"site,omitempty"` // a site's own account
}

var sshAccepted = regexp.MustCompile(`^Accepted ([a-z][a-z0-9/-]{0,60}) for ([^\s]{1,64}) from ([0-9A-Fa-f:.%a-z]{2,80}) port [0-9]+(?: ssh2)?(?:: ([A-Za-z0-9-]+) (SHA256:[A-Za-z0-9+/]{43})(?: .*)?)?$`)

const (
	sshLoginsBack = 24 * time.Hour // the panel was away: no further than this
	sshLoginsMost = 500
)

// sysSSHLogins lists the sign-ins after a moment. since 0: only what the time
// is, so that a panel asking for the first time reports nothing old.
func sysSSHLogins(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Since int64 `json:"since"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	now := time.Now()
	if p.Since < 0 {
		return nil, protocol.Invalid("since: microseconds since 1970")
	}
	logins := []sshLogin{}
	if p.Since == 0 {
		return map[string]any{"now": now.UnixMicro(), "logins": logins}, nil
	}
	p.Since = max(p.Since, now.Add(-sshLoginsBack).UnixMicro())
	sites := siteAccounts(env)
	server, site := lastLogins{}, lastLogins{}
	out := &lineWriter{line: func(line []byte) {
		var e struct {
			At      string `json:"__REALTIME_TIMESTAMP"`
			Message any    `json:"MESSAGE"` // an array of bytes when it is not text
		}
		if json.Unmarshal(line, &e) != nil {
			return
		}
		at, _ := strconv.ParseInt(e.At, 10, 64)
		text, _ := e.Message.(string)
		m := sshAccepted.FindStringSubmatch(text)
		if m == nil || at <= p.Since {
			return
		}
		l := sshLogin{At: at, Method: m[1], User: m[2], Address: m[3], Key: m[5], Site: sites[m[2]]}
		if l.Site != "" {
			site.add(l)
		} else {
			server.add(l)
		}
	}}
	// _UID and _COMM are the kernel's word for who wrote it: a line that a
	// site logs under the name of sshd is not taken. All of them are read: a
	// limit here would let a site sign in until the server's are pushed out.
	ctx, cancel := context.WithTimeout(ctx, time.Minute)
	defer cancel()
	res, err := env.Exec.RunIO(ctx, nil, out, "journalctl", "_UID=0", "_COMM=sshd", "_COMM=sshd-session", "--since", "@"+strconv.FormatInt(p.Since/1e6, 10),
		"--grep", "^Accepted ", "--output", "json", "--output-fields", "MESSAGE", "--no-pager", "--quiet")
	if err != nil && (res.ExitCode != 1 || out.some || strings.TrimSpace(res.Stderr) != "") {
		return nil, err // 1 and nothing said: no such line
	}
	logins = append(server.logins, site.logins...)
	slices.SortStableFunc(logins, func(a, b sshLogin) int { return cmp.Compare(a.At, b.At) })
	return map[string]any{"now": now.UnixMicro(), "logins": append([]sshLogin{}, logins...), "dropped": server.dropped}, nil
}

// lastLogins keeps the newest; the server's accounts and the sites' each
// have their own, so that neither hides the other.
type lastLogins struct {
	logins  []sshLogin
	dropped int
}

func (k *lastLogins) add(l sshLogin) {
	if len(k.logins) >= sshLoginsMost {
		k.logins = k.logins[1:]
		k.dropped++
	}
	k.logins = append(k.logins, l)
}

// lineWriter hands over a command's output line by line, however long it is.
type lineWriter struct {
	line func([]byte)
	rest []byte
	some bool
}

const longestLine = 64 << 10 // nothing of sshd's comes near it

func (w *lineWriter) Write(p []byte) (int, error) {
	n := len(p)
	w.some = w.some || n > 0
	for {
		i := bytes.IndexByte(p, '\n')
		if i < 0 {
			break
		}
		if len(w.rest)+i <= longestLine {
			w.line(append(w.rest, p[:i]...))
		}
		w.rest, p = nil, p[i+1:]
	}
	if len(w.rest) <= longestLine {
		w.rest = append(w.rest, p...)
	}
	return n, nil
}

type sshSession struct {
	ID      string `json:"id"`
	Leader  int    `json:"leader"` // sent back to end it: the number alone may be another's by then
	User    string `json:"user"`
	Address string `json:"address"`
	TTY     string `json:"tty,omitempty"` // empty: SFTP, a command, a tunnel
	Since   string `json:"since,omitempty"`
	Site    string `json:"site,omitempty"`
}

var sshSessionID = regexp.MustCompile(`^[0-9a-z]{1,20}$`)

func sysSSHSessions(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	res, err := env.Exec.Run(ctx, "loginctl", "list-sessions", "--no-legend", "--no-pager")
	if err != nil {
		return nil, err
	}
	sessions := []sshSession{}
	for _, line := range strings.Split(res.Stdout, "\n") {
		f := strings.Fields(line)
		if len(f) == 0 || !sshSessionID.MatchString(f[0]) {
			continue
		}
		// One by one: a session that has just ended fails only its own question.
		if s, ok := readSSHSession(ctx, env, f[0]); ok {
			sessions = append(sessions, s)
		}
	}
	sites := siteAccounts(env)
	for i := range sessions {
		sessions[i].Site = sites[sessions[i].User]
	}
	return map[string]any{"sessions": sessions}, nil
}

// readSSHSession: false for one that is over, or is not sshd's.
func readSSHSession(ctx context.Context, env *Env, id string) (sshSession, bool) {
	res, err := env.Exec.Run(ctx, "loginctl", "show-session", id, "--no-pager",
		"-p", "Id", "-p", "Name", "-p", "RemoteHost", "-p", "Service", "-p", "Class", "-p", "State", "-p", "Leader", "-p", "TTY", "-p", "TimestampMonotonic")
	if err != nil {
		return sshSession{}, false
	}
	v := map[string]string{}
	for _, l := range strings.Split(res.Stdout, "\n") {
		if k, val, ok := strings.Cut(l, "="); ok {
			v[k] = val
		}
	}
	leader, _ := strconv.Atoi(v["Leader"])
	if v["Id"] != id || v["Service"] != "sshd" || !strings.HasPrefix(v["Class"], "user") || v["State"] == "closing" || leader <= 1 {
		return sshSession{}, false
	}
	s := sshSession{ID: id, Leader: leader, User: v["Name"], Address: v["RemoteHost"], TTY: v["TTY"]}
	if at, err := strconv.ParseInt(v["TimestampMonotonic"], 10, 64); err == nil && at > 0 {
		if up := uptimeSeconds(); up > 0 {
			ago := time.Duration(up*1e6-float64(at)) * time.Microsecond
			s.Since = time.Now().Add(-max(ago, 0)).UTC().Format(time.RFC3339)
		}
	}
	return s, true
}

// sysSSHEnd ends one connection with all that runs in it. Whoever it was can
// sign in again: that is a matter of the key, the password or the firewall.
func sysSSHEnd(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		ID     string `json:"id"`
		Leader int    `json:"leader"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !sshSessionID.MatchString(p.ID) {
		return nil, protocol.Invalid("id: a session from sys.ssh_sessions")
	}
	s, ok := readSSHSession(ctx, env, p.ID)
	if !ok || s.Leader != p.Leader {
		return nil, protocol.Conflict("the connection has already ended")
	}
	if _, err := env.Exec.Run(ctx, "loginctl", "terminate-session", p.ID); err != nil {
		return nil, err
	}
	return map[string]any{"user": s.User, "address": s.Address}, nil
}

// uptimeSeconds: 0 when it cannot be told (tests set their own).
var uptimeSeconds = func() float64 {
	b, err := os.ReadFile("/proc/uptime")
	if err != nil {
		return 0
	}
	first, _, _ := strings.Cut(string(b), " ")
	up, _ := strconv.ParseFloat(first, 64)
	return up
}

// siteAccounts: the sites' own accounts, by name.
func siteAccounts(env *Env) map[string]string {
	out := map[string]string{}
	for _, st := range allSiteStates(env.Cfg) {
		if l, err := layout(env.Cfg, st); err == nil {
			out[l.User] = st.Domain
		}
	}
	return out
}

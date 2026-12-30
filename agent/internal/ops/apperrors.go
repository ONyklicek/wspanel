package ops

import (
	"bytes"
	"context"
	"crypto/sha1"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
)

// Application errors of a site, from the logs it already writes: PHP's error
// log (fatal errors, uncaught exceptions, warnings) and Monolog's logs of
// Laravel (storage/logs) and Symfony (var/log). Each call reads what was
// added since the last one, as the site user (its files, its links), and
// returns the errors grouped by a fingerprint: the exception's type and the
// place in the app's own code it came from, so one bug is one issue however
// often it happens and whatever ids its message carries.

type appErrorFile struct {
	Path   string
	Format string // php | monolog
}

type appErrorCursor struct {
	Inode  uint64 `json:"inode"`
	Offset int64  `json:"offset"`
	// The file's first bytes: a copy (the mirror's, a restored site) has
	// another inode and the same beginning, a rotated log another one.
	Head    string `json:"head,omitempty"`
	HeadLen int64  `json:"head_len,omitempty"`
}

type appErrorEvent struct {
	Time     int64
	Level    string // error | warning
	Type     string
	Message  string
	Location string // "~/app/Http/X.php:12", release dirs taken out
	Trace    []string
	Release  string
	Source   string // php | laravel | symfony
}

type appErrorIssue struct {
	Fingerprint string          `json:"fingerprint"`
	Level       string          `json:"level"`
	Type        string          `json:"type"`
	Message     string          `json:"message"`
	Location    string          `json:"location"`
	Source      string          `json:"source"`
	Trace       []string        `json:"trace"`
	Count       int64           `json:"count"`
	First       int64           `json:"first"`
	Last        int64           `json:"last"`
	Release     string          `json:"release,omitempty"`
	Hours       map[int64]int64 `json:"hours"` // start of the hour (unix) -> events
}

const (
	appErrorChunk    = 4 << 20 // read at most this much of a file per call
	appErrorFirstEnd = 1 << 20 // a file seen the first time: only its last MiB
	appErrorHead     = 512     // bytes that tell a copied log from a new one
)

func appErrorCursorPath(env *Env, domain string) string {
	return filepath.Join(env.Cfg.StateDir, "errors", domain+".json")
}

// siteErrors (site.errors): what the site's logs gained since the last call.
func siteErrors(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	cursors := map[string]appErrorCursor{}
	if b, err := os.ReadFile(appErrorCursorPath(env, p.Domain)); err == nil {
		_ = json.Unmarshal(b, &cursors)
	}
	var events []appErrorEvent
	more := false
	seen := map[string]bool{}
	for _, f := range appErrorFiles(ctx, env, l, st.Framework) {
		inode, size, ok := siteFileStat(ctx, env, l.User, f.Path)
		if !ok {
			continue
		}
		seen[f.Path] = true
		c, known := cursors[f.Path]
		if known && c.Inode != inode && c.HeadLen > 0 && c.Offset <= size &&
			appErrorHeadSum(siteFileRange(ctx, env, l.User, f.Path, 0, c.HeadLen), c.HeadLen) == c.Head {
			c.Inode = inode // the same log in another file: read on, not again
		}
		if !known || c.Inode != inode || c.Offset > size {
			c = appErrorCursor{Inode: inode}
			if !known && size > appErrorFirstEnd {
				c.Offset = size - appErrorFirstEnd // history before the panel looked: its tail only
			}
		}
		if c.Offset >= size {
			cursors[f.Path] = withAppErrorHead(ctx, env, l.User, f.Path, c)
			continue
		}
		chunk := siteFileRange(ctx, env, l.User, f.Path, c.Offset, appErrorChunk)
		if !known && c.Offset > 0 { // started mid-file: from the next line
			if i := bytes.IndexByte(chunk, '\n'); i >= 0 {
				c.Offset += int64(i + 1)
				chunk = chunk[i+1:]
			}
		}
		evs, used := parseAppErrors(chunk, f.Format, l.Home, sourceOf(f, st.Framework))
		events = append(events, evs...)
		c.Offset += int64(used)
		if c.Offset < size && int64(len(chunk)) >= appErrorChunk {
			more = true
		}
		cursors[f.Path] = withAppErrorHead(ctx, env, l.User, f.Path, c)
	}
	for path := range cursors { // rotated away
		if !seen[path] {
			delete(cursors, path)
		}
	}
	b, _ := json.Marshal(cursors)
	if err := env.FS.MkdirAll(filepath.Dir(appErrorCursorPath(env, p.Domain)), 0o700, fsx.Root); err != nil {
		return nil, err
	}
	if err := env.FS.WriteFile(appErrorCursorPath(env, p.Domain), b, 0o600, fsx.Root); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "issues": groupAppErrors(events), "more": more}, nil
}

// withAppErrorHead: the cursor with the beginning of what it has read (until
// that is long enough, again each time it grows).
func withAppErrorHead(ctx context.Context, env *Env, user, path string, c appErrorCursor) appErrorCursor {
	n := min(c.Offset, appErrorHead)
	if n == c.HeadLen {
		return c
	}
	c.HeadLen, c.Head = 0, ""
	if sum := appErrorHeadSum(siteFileRange(ctx, env, user, path, 0, n), n); sum != "" {
		c.HeadLen, c.Head = n, sum
	}
	return c
}

// appErrorHeadSum: empty when fewer than n bytes were read.
func appErrorHeadSum(b []byte, n int64) string {
	if int64(len(b)) < n {
		return ""
	}
	sum := sha1.Sum(b[:n])
	return hex.EncodeToString(sum[:])
}

func sourceOf(f appErrorFile, framework string) string {
	if f.Format == "php" {
		return "php"
	}
	if framework == "symfony" {
		return "symfony"
	}
	return "laravel"
}

// appErrorFiles: the logs to read. Monolog's daily files rotate by name;
// those changed in the last two days are read.
func appErrorFiles(ctx context.Context, env *Env, l siteLayout, framework string) []appErrorFile {
	files := []appErrorFile{{Path: filepath.Join(l.Home, "logs", "php-error.log"), Format: "php"}}
	var dir string
	switch framework {
	case "laravel":
		dir = filepath.Join(l.Home, "shared", "storage", "logs")
	case "symfony":
		dir = filepath.Join(l.Home, "shared", "var", "log")
	default:
		return files
	}
	var out bytes.Buffer
	if _, err := env.Exec.RunIO(ctx, nil, &out, "setpriv", append(userCreds(l.User), "/usr/bin/find", dir, "-maxdepth", "1", "-type", "f", "-name", "*.log", "-mtime", "-2", "-printf", "%f\n")...); err != nil {
		return files
	}
	names := strings.Fields(out.String())
	sort.Strings(names)
	for _, n := range names {
		if len(names) > 10 {
			break
		}
		files = append(files, appErrorFile{Path: filepath.Join(dir, n), Format: "monolog"})
	}
	return files
}

// siteFileStat: a file's inode and size, as the site user sees it.
func siteFileStat(ctx context.Context, env *Env, user, path string) (uint64, int64, bool) {
	var out bytes.Buffer
	if _, err := env.Exec.RunIO(ctx, nil, &out, "setpriv", append(userCreds(user), "/usr/bin/stat", "-L", "-c", "%i %s %F", "--", path)...); err != nil {
		return 0, 0, false
	}
	f := strings.Fields(out.String())
	if len(f) < 3 || f[2] != "regular" {
		return 0, 0, false
	}
	inode, err1 := strconv.ParseUint(f[0], 10, 64)
	size, err2 := strconv.ParseInt(f[1], 10, 64)
	return inode, size, err1 == nil && err2 == nil
}

// siteFileRange: up to n bytes of a file from offset, read as the site user.
func siteFileRange(ctx context.Context, env *Env, user, path string, offset, n int64) []byte {
	var out bytes.Buffer
	_, _ = env.Exec.RunIO(ctx, nil, &out, "setpriv", append(userCreds(user), "/usr/bin/dd", "if="+path, "bs=65536",
		"skip="+strconv.FormatInt(offset, 10), "count="+strconv.FormatInt(n, 10), "iflag=skip_bytes,count_bytes", "status=none")...)
	return out.Bytes()
}

var (
	phpErrHeadRe   = regexp.MustCompile(`^\[(\d{2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2})(?: ([A-Za-z_/+-]+))?\] PHP (Fatal error|Parse error|Recoverable fatal error|Warning|Notice|Deprecated|Strict Standards):\s+(.*)$`)
	phpUncaughtRe  = regexp.MustCompile(`^Uncaught ([\w\\]+): (.*) in (\S+):(\d+)$`)
	phpInLineRe    = regexp.MustCompile(`^(.*) in (\S+) on line (\d+)$`)
	monologHeadRe  = regexp.MustCompile(`^\[(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)(?:\.\d+)?([+-]\d\d:?\d\d|Z)?\] [\w.-]+\.(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING|NOTICE|INFO|DEBUG): (.*)$`)
	monologExcRe   = regexp.MustCompile(`\[object\] \(([\w\\]+)\(code: [^)]*\): (.*) at (.+?):(\d+)\)`)
	frameRe        = regexp.MustCompile(`^#\d+ (.+)$`)
	releaseRe      = regexp.MustCompile(`/releases/([^/]+)/`)
	errNumberRe    = regexp.MustCompile(`\b\d+\b`)
	errQuotedRe    = regexp.MustCompile(`"[^"]*"|'[^']*'`)
	phpEntryClosed = regexp.MustCompile(`thrown in \S+ on line \d+\s*$`)
)

// parseAppErrors reads whole entries of a chunk and returns them with the
// bytes consumed: an entry still being written (its stack incomplete) is left
// for the next call.
func parseAppErrors(chunk []byte, format, home, source string) ([]appErrorEvent, int) {
	head := phpErrHeadRe
	if format == "monolog" {
		head = monologHeadRe
	}
	lines := bytes.SplitAfter(chunk, []byte("\n"))
	type entry struct {
		start int
		lines []string
	}
	var entries []entry
	pos := 0
	for _, raw := range lines {
		if len(raw) == 0 || raw[len(raw)-1] != '\n' { // an unfinished last line
			break
		}
		line := strings.TrimRight(string(raw), "\r\n")
		if head.MatchString(line) {
			entries = append(entries, entry{start: pos, lines: []string{line}})
		} else if len(entries) > 0 && len(entries[len(entries)-1].lines) < 200 {
			entries[len(entries)-1].lines = append(entries[len(entries)-1].lines, line)
		}
		pos += len(raw)
	}
	used := pos
	// The last entry, when it is a stack still being written, waits.
	if n := len(entries); n > 0 {
		last := strings.Join(entries[n-1].lines, "\n")
		open := false
		if format == "php" {
			open = strings.Contains(last, "Stack trace:") && !phpEntryClosed.MatchString(last)
		} else {
			open = strings.Contains(last, "[stacktrace]") && !strings.Contains(last, "{main}")
		}
		if open && len(chunk) < appErrorChunk {
			used = entries[n-1].start
			entries = entries[:n-1]
		}
	}
	var out []appErrorEvent
	for _, e := range entries {
		var ev appErrorEvent
		var ok bool
		if format == "php" {
			ev, ok = parsePHPError(e.lines, home)
		} else {
			ev, ok = parseMonolog(e.lines, home)
		}
		if ok {
			ev.Source = source
			out = append(out, ev)
		}
	}
	return out, used
}

// cleanPath: a path as the site's own, without the release it ran from.
func cleanPath(p, home string) (string, string) {
	release := ""
	if m := releaseRe.FindStringSubmatch(p); m != nil {
		release = m[1]
		p = strings.Replace(p, "/releases/"+m[1]+"/", "/current/", 1)
	}
	return strings.ReplaceAll(p, home+"/", "~/"), release
}

func parsePHPError(lines []string, home string) (appErrorEvent, bool) {
	m := phpErrHeadRe.FindStringSubmatch(lines[0])
	if m == nil {
		return appErrorEvent{}, false
	}
	level := map[string]string{"Warning": "warning", "Notice": "notice", "Deprecated": "notice", "Strict Standards": "notice"}[m[3]]
	if level == "notice" {
		return appErrorEvent{}, false // notices and deprecations: too much noise for an error list
	}
	if level == "" {
		level = "error"
	}
	ev := appErrorEvent{Level: level, Type: m[3], Time: phpLogTime(m[1], m[2])}
	msg := m[4]
	if u := phpUncaughtRe.FindStringSubmatch(msg); u != nil {
		ev.Type, ev.Message = u[1], u[2]
		ev.Location, ev.Release = cleanPath(u[3]+":"+u[4], home)
	} else if u := phpInLineRe.FindStringSubmatch(msg); u != nil {
		ev.Message = u[1]
		ev.Location, ev.Release = cleanPath(u[2]+":"+u[3], home)
	} else {
		ev.Message = msg
	}
	for _, l := range lines[1:] {
		if f := frameRe.FindStringSubmatch(strings.TrimSpace(l)); f != nil && len(ev.Trace) < 40 {
			frame, _ := cleanPath(f[1], home)
			ev.Trace = append(ev.Trace, frame)
		}
	}
	return ev, true
}

func phpLogTime(s, zone string) int64 {
	loc := time.UTC
	if zone != "" {
		if l, err := time.LoadLocation(zone); err == nil {
			loc = l
		}
	}
	t, err := time.ParseInLocation("02-Jan-2006 15:04:05", s, loc)
	if err != nil {
		return time.Now().Unix()
	}
	return t.Unix()
}

func parseMonolog(lines []string, home string) (appErrorEvent, bool) {
	m := monologHeadRe.FindStringSubmatch(lines[0])
	if m == nil {
		return appErrorEvent{}, false
	}
	switch m[3] {
	case "EMERGENCY", "ALERT", "CRITICAL", "ERROR":
	default:
		return appErrorEvent{}, false
	}
	ev := appErrorEvent{Level: "error", Type: strings.ToLower(m[3]), Time: monologTime(m[1], m[2])}
	// The exception sits in the JSON context: its backslashes and quotes escaped.
	all := jsonUnescape.Replace(strings.Join(lines, "\n"))
	lines = strings.Split(all, "\n")
	if x := monologExcRe.FindStringSubmatch(lines[0]); x != nil { // the exception is on the entry's first line
		ev.Type, ev.Message = x[1], x[2]
		ev.Location, ev.Release = cleanPath(x[3]+":"+x[4], home)
	} else {
		msg := m[4]
		if i := strings.Index(msg, " {"); i > 0 { // the context
			msg = msg[:i]
		}
		ev.Message = msg
	}
	for _, l := range lines[1:] {
		if f := frameRe.FindStringSubmatch(strings.TrimSpace(l)); f != nil && len(ev.Trace) < 40 {
			frame, _ := cleanPath(f[1], home)
			ev.Trace = append(ev.Trace, frame)
		}
	}
	if len(ev.Message) > 1000 {
		ev.Message = ev.Message[:1000] + "…"
	}
	return ev, true
}

var jsonUnescape = strings.NewReplacer(`\\`, `\`, `\"`, `"`, `\/`, `/`)

func monologTime(s, zone string) int64 {
	s = strings.Replace(s, "T", " ", 1)
	loc := time.Local
	if zone != "" {
		if t, err := time.Parse("2006-01-02 15:04:05-07:00", s+normalizeZone(zone)); err == nil {
			return t.Unix()
		}
	}
	t, err := time.ParseInLocation("2006-01-02 15:04:05", s, loc)
	if err != nil {
		return time.Now().Unix()
	}
	return t.Unix()
}

func normalizeZone(z string) string {
	if z == "Z" {
		return "+00:00"
	}
	if len(z) == 5 { // +0100
		return z[:3] + ":" + z[3:]
	}
	return z
}

// appFrameOf: where in the app's own code an error came from: its location
// when that is the app's, else the first frame that is.
func appFrameOf(ev appErrorEvent) string {
	if ev.Location != "" && !strings.Contains(ev.Location, "/vendor/") {
		return ev.Location
	}
	for _, f := range ev.Trace {
		if !strings.Contains(f, "/vendor/") && !strings.Contains(f, "[internal function]") {
			if i := strings.Index(f, "): "); i > 0 { // "~/app/X.php(12): fn()" -> the place
				return f[:i+1]
			}
			return f
		}
	}
	return ev.Location
}

func fingerprintOf(ev appErrorEvent) string {
	key := ev.Type + "|" + appFrameOf(ev)
	if strings.HasPrefix(ev.Type, "Warning") || ev.Type == "Fatal error" || ev.Type == "Parse error" || ev.Type == "error" || ev.Type == "critical" ||
		ev.Type == "alert" || ev.Type == "emergency" || ev.Type == "Recoverable fatal error" {
		// No exception class: the message tells errors apart (its values taken out).
		key += "|" + errNumberRe.ReplaceAllString(errQuotedRe.ReplaceAllString(ev.Message, "?"), "?")
	}
	sum := sha1.Sum([]byte(key))
	return hex.EncodeToString(sum[:10])
}

func groupAppErrors(events []appErrorEvent) []appErrorIssue {
	by := map[string]*appErrorIssue{}
	var order []string
	for _, ev := range events {
		fp := fingerprintOf(ev)
		is := by[fp]
		if is == nil {
			is = &appErrorIssue{Fingerprint: fp, Level: ev.Level, Type: ev.Type, Source: ev.Source, First: ev.Time, Hours: map[int64]int64{}}
			by[fp] = is
			order = append(order, fp)
		}
		is.Count++
		is.Hours[ev.Time/3600*3600]++
		if ev.Time < is.First {
			is.First = ev.Time
		}
		if ev.Time >= is.Last { // the newest occurrence describes the issue
			is.Last, is.Message, is.Location, is.Trace = ev.Time, ev.Message, ev.Location, ev.Trace
			if ev.Release != "" {
				is.Release = ev.Release
			}
		}
	}
	out := make([]appErrorIssue, 0, len(order))
	for _, fp := range order {
		if by[fp].Trace == nil {
			by[fp].Trace = []string{}
		}
		out = append(out, *by[fp])
	}
	return out
}

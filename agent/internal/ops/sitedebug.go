package ops

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Diagnostics of a classic (PHP-FPM) site: the pool's live status, the
// OPcache of its PHP version, the stacks of slow requests, and Xdebug step
// debugging switched on for a while. Everything the agent reads lives in
// root-only directories; nothing is read from the site's own tree as root.

// ensureFPMDirs: the root-only directories a pool's status socket and slow
// log go to, now and after a reboot (/run is empty then). A pool naming a
// missing directory would stop the FPM master of every site on that version.
func ensureFPMDirs(env *Env) error {
	if env.Cfg.FPMStatusDir == "" || env.Cfg.FPMSlowLogDir == "" {
		return nil
	}
	for _, d := range []string{env.Cfg.FPMStatusDir, env.Cfg.FPMSlowLogDir} {
		if err := env.FS.MkdirAll(d, 0o700, fsx.Root); err != nil {
			return err
		}
	}
	conf := fmt.Sprintf("# Managed by WSPanel agent: PHP-FPM status sockets (root only).\nd %s 0700 root root -\n", env.Cfg.FPMStatusDir)
	path := filepath.Join(env.Cfg.TmpfilesDir, "wspanel-fpm.conf")
	if old, err := os.ReadFile(path); err == nil && string(old) == conf {
		return nil
	}
	return env.FS.WriteFile(path, []byte(conf), 0o644, fsx.Root)
}

// ---------------------------------------------------------------- FastCGI

// fcgiGet sends one GET request over FastCGI to a unix socket and returns the
// body (headers cut off). Enough for FPM's status page and a status script.
func fcgiGet(ctx context.Context, socket string, params map[string]string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	_, body, err := fcgiDo(ctx, socket, params)
	return body, err
}

// fcgiDo is the request itself, bounded by ctx only; it returns the HTTP
// status (the Status header, 200 without one) and the body.
func fcgiDo(ctx context.Context, socket string, params map[string]string) (int, []byte, error) {
	var d net.Dialer
	conn, err := d.DialContext(ctx, "unix", socket)
	if err != nil {
		return 0, nil, err
	}
	defer conn.Close()
	if dl, ok := ctx.Deadline(); ok {
		_ = conn.SetDeadline(dl)
	}
	const id = 1
	record := func(typ byte, content []byte) []byte {
		pad := (8 - len(content)%8) % 8
		h := []byte{1, typ, 0, id, byte(len(content) >> 8), byte(len(content)), byte(pad), 0}
		return append(append(h, content...), make([]byte, pad)...)
	}
	var req bytes.Buffer
	req.Write(record(1, []byte{0, 1, 0, 0, 0, 0, 0, 0})) // BEGIN_REQUEST: responder, close
	var p bytes.Buffer
	size := func(n int) {
		if n < 128 {
			p.WriteByte(byte(n))
			return
		}
		_ = binary.Write(&p, binary.BigEndian, uint32(n)|1<<31)
	}
	keys := make([]string, 0, len(params))
	for k := range params {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		size(len(k))
		size(len(params[k]))
		p.WriteString(k)
		p.WriteString(params[k])
	}
	req.Write(record(4, p.Bytes())) // PARAMS
	req.Write(record(4, nil))
	req.Write(record(5, nil)) // STDIN
	if _, err := conn.Write(req.Bytes()); err != nil {
		return 0, nil, err
	}
	var out bytes.Buffer
	r := bufio.NewReader(conn)
	for {
		h := make([]byte, 8)
		if _, err := io.ReadFull(r, h); err != nil {
			return 0, nil, err
		}
		n, pad := int(h[4])<<8|int(h[5]), int(h[6])
		body := make([]byte, n+pad)
		if _, err := io.ReadFull(r, body); err != nil {
			return 0, nil, err
		}
		switch h[1] {
		case 6: // STDOUT
			if out.Len()+n > 4<<20 {
				return 0, nil, errors.New("fastcgi: answer too large")
			}
			out.Write(body[:n])
		case 3: // END_REQUEST
			resp, status := out.Bytes(), 200
			if i := bytes.Index(resp, []byte("\r\n\r\n")); i >= 0 {
				for _, h := range strings.Split(string(resp[:i]), "\r\n") {
					if k, v, _ := strings.Cut(h, ":"); strings.EqualFold(k, "Status") {
						if f := strings.Fields(v); len(f) > 0 {
							status, _ = strconv.Atoi(f[0])
						}
					}
				}
				resp = resp[i+4:]
			}
			return status, resp, nil
		}
	}
}

// fpmPoolStatus: the pool's own status page (pm.status_listen), with the
// requests in flight.
func fpmPoolStatus(ctx context.Context, l siteLayout) (map[string]any, error) {
	body, err := fcgiGet(ctx, l.StatusSocket, map[string]string{
		"SCRIPT_NAME": "/wsp-fpm-status", "SCRIPT_FILENAME": "/wsp-fpm-status", "REQUEST_URI": "/wsp-fpm-status?json&full",
		"QUERY_STRING": "json&full", "REQUEST_METHOD": "GET", "SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1",
	})
	if err != nil {
		return nil, err
	}
	var st struct {
		StartSince         int64 `json:"start since"`
		AcceptedConn       int64 `json:"accepted conn"`
		ListenQueue        int64 `json:"listen queue"`
		MaxListenQueue     int64 `json:"max listen queue"`
		IdleProcesses      int64 `json:"idle processes"`
		ActiveProcesses    int64 `json:"active processes"`
		TotalProcesses     int64 `json:"total processes"`
		MaxActiveProcesses int64 `json:"max active processes"`
		MaxChildrenReached int64 `json:"max children reached"`
		SlowRequests       int64 `json:"slow requests"`
		Processes          []struct {
			State           string  `json:"state"`
			Requests        int64   `json:"requests"`
			RequestDuration int64   `json:"request duration"` // µs
			RequestMethod   string  `json:"request method"`
			RequestURI      string  `json:"request uri"`
			LastRequestCPU  float64 `json:"last request cpu"`
			LastRequestMem  int64   `json:"last request memory"`
		} `json:"processes"`
	}
	if err := json.Unmarshal(body, &st); err != nil {
		return nil, fmt.Errorf("fpm status: %w", err)
	}
	running := []map[string]any{}
	var mem int64
	for _, p := range st.Processes {
		if p.LastRequestMem > mem {
			mem = p.LastRequestMem
		}
		if p.State != "Running" {
			continue
		}
		uri, _, _ := strings.Cut(p.RequestURI, "?") // a query may carry tokens
		running = append(running, map[string]any{"method": p.RequestMethod, "uri": uri, "ms": p.RequestDuration / 1000})
	}
	return map[string]any{
		"since": st.StartSince, "accepted": st.AcceptedConn, "queue": st.ListenQueue, "max_queue": st.MaxListenQueue,
		"idle": st.IdleProcesses, "active": st.ActiveProcesses, "total": st.TotalProcesses, "max_active": st.MaxActiveProcesses,
		"max_children": l.FPMChildren, "max_children_reached": st.MaxChildrenReached, "slow_requests": st.SlowRequests,
		"peak_memory": mem, "running": running,
	}, nil
}

// opcacheStatus: OPcache of one PHP version (shared by all its pools), read
// through the idle pool (root-only socket, runs as nobody).
func opcacheStatus(ctx context.Context, env *Env, version string) (map[string]any, error) {
	if !fsx.Exists(env.Cfg.OpcacheScript) {
		return nil, errors.New("the OPcache status script is missing")
	}
	socket := "/run/php/php-fpm-idle-" + version + ".sock"
	body, err := fcgiGet(ctx, socket, map[string]string{
		"SCRIPT_FILENAME": env.Cfg.OpcacheScript, "SCRIPT_NAME": "/opcache-status.php", "REQUEST_METHOD": "GET",
		"SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1",
	})
	if err != nil {
		return nil, err
	}
	var out map[string]any
	if err := json.Unmarshal(body, &out); err != nil {
		return nil, fmt.Errorf("opcache status: %w", err)
	}
	return out, nil
}

// ---------------------------------------------------------------- slow log

type slowEntry struct {
	Time   string   `json:"time"`
	Script string   `json:"script"`
	Trace  []string `json:"trace"` // "function() /path/file.php:12", innermost first
}

var slowHeadRe = regexp.MustCompile(`^\[(\d{2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2})\]\s+\[pool [^\]]+\] pid \d+$`)
var slowFrameRe = regexp.MustCompile(`^\[0x[0-9a-f]+\] (.*)$`)

func parseSlowLog(r io.Reader, home string) []slowEntry {
	var out []slowEntry
	var cur *slowEntry
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	trim := func(s string) string { p, _ := cleanPath(s, home); return p } // releases/<id>/ -> current/, home -> ~
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		switch {
		case slowHeadRe.MatchString(line):
			out = append(out, slowEntry{Time: slowHeadRe.FindStringSubmatch(line)[1]})
			cur = &out[len(out)-1]
		case cur == nil:
		case strings.HasPrefix(line, "script_filename = "):
			cur.Script = trim(strings.TrimPrefix(line, "script_filename = "))
		case slowFrameRe.MatchString(line) && len(cur.Trace) < 30:
			cur.Trace = append(cur.Trace, trim(slowFrameRe.FindStringSubmatch(line)[1]))
		}
	}
	return out
}

// appFrame: the innermost frame of the app's own code (not vendor/), where a
// slow request is worth looking first; the innermost frame without one.
func appFrame(trace []string) string {
	for _, f := range trace {
		if !strings.Contains(f, "/vendor/") {
			return f
		}
	}
	if len(trace) > 0 {
		return trace[0]
	}
	return ""
}

const slowLogMax = 8 << 20

// readSlowLog: the newest entries and the places they were caught, grouped.
// A log past the limit is emptied after reading (FPM appends to it).
func readSlowLog(path, home string) (entries []slowEntry, groups []map[string]any, err error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if errors.Is(err, os.ErrNotExist) {
		return []slowEntry{}, []map[string]any{}, nil
	}
	if err != nil {
		return nil, nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		return nil, nil, errors.New("slow log: not a regular file")
	}
	if fi.Size() > 2<<20 {
		_, _ = f.Seek(fi.Size()-2<<20, io.SeekStart)
	}
	all := parseSlowLog(f, home)
	if fi.Size() > slowLogMax {
		_ = os.Truncate(path, 0)
	}
	byPlace := map[string]map[string]any{}
	for _, e := range all {
		place := appFrame(e.Trace)
		g := byPlace[place]
		if g == nil {
			g = map[string]any{"place": place, "count": 0, "last": e.Time, "script": e.Script}
			byPlace[place] = g
		}
		g["count"] = g["count"].(int) + 1
		g["last"] = e.Time
	}
	groups = make([]map[string]any, 0, len(byPlace))
	for _, g := range byPlace {
		groups = append(groups, g)
	}
	sort.Slice(groups, func(i, j int) bool {
		a, b := groups[i]["count"].(int), groups[j]["count"].(int)
		return a > b || (a == b && groups[i]["place"].(string) < groups[j]["place"].(string))
	})
	if len(all) > 30 {
		all = all[len(all)-30:]
	}
	for i, j := 0, len(all)-1; i < j; i, j = i+1, j-1 { // newest first
		all[i], all[j] = all[j], all[i]
	}
	return all, groups, nil
}

// ---------------------------------------------------------------- ops

func debugSite(env *Env, domain string) (siteState, siteLayout, error) {
	st, l, err := loadSite(env, domain)
	if err != nil {
		return st, l, err
	}
	if st.Mode != "classic" {
		return st, l, protocol.Invalid("diagnostics: only classic (PHP-FPM) sites")
	}
	return st, l, nil
}

// siteDebug: everything the site's Diagnostics tab shows.
func siteDebug(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := debugSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	out := map[string]any{"domain": p.Domain, "php_version": l.PHPVersion, "slow_after": l.SlowAfter, "profile_period": l.ProfilePeriod}
	if pool, err := fpmPoolStatus(ctx, l); err == nil {
		out["pool"] = pool
	} else {
		out["pool_error"] = "unavailable"
	}
	if oc, err := opcacheStatus(ctx, env, l.PHPVersion); err == nil {
		out["opcache"] = oc
	} else {
		out["opcache_error"] = "unavailable"
	}
	entries, groups, err := readSlowLog(l.SlowLog, l.Home)
	if err != nil {
		return nil, err
	}
	out["slow"], out["slow_groups"] = entries, groups
	installed, _ := phpPackages(ctx, env, l.PHPVersion)
	xd := map[string]any{"installed": containsStr(installed, "xdebug") || env.Cfg.DryRun, "on": l.Xdebug, "socket": l.XdebugSocket, "user": l.User}
	if l.Xdebug {
		xd["until"], xd["trigger"] = st.Debug.XdebugUntil, st.Debug.XdebugTrigger
	}
	out["xdebug"] = xd
	return out, nil
}

func containsStr(s []string, v string) bool {
	for _, x := range s {
		if x == v {
			return true
		}
	}
	return false
}

// siteDebugSet switches the slow-request log and Xdebug of a site.
func siteDebugSet(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain        string `json:"domain"`
		SlowAfter     *int   `json:"slow_after,omitempty"`     // seconds; 0 = off
		XdebugMinutes *int   `json:"xdebug_minutes,omitempty"` // 0 = off
		ClearSlowLog  bool   `json:"clear_slowlog,omitempty"`
		ProfilePeriod *int   `json:"profile_period,omitempty"` // ms; 0 = off
		TraceRatio    *int   `json:"trace_ratio,omitempty"`    // percent; 0 = only slow ones
		TraceSlow     *int   `json:"trace_slow,omitempty"`     // ms; 0 = no slow rule
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := debugSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	d := debugConfig{}
	if st.Debug != nil {
		d = *st.Debug
	}
	if p.SlowAfter != nil {
		if *p.SlowAfter < 0 || *p.SlowAfter > 60 {
			return nil, protocol.Invalid("slow_after: 0-60 seconds")
		}
		d.SlowAfter = *p.SlowAfter
	}
	if p.XdebugMinutes != nil {
		m := *p.XdebugMinutes
		if m < 0 || m > 8*60 {
			return nil, protocol.Invalid("xdebug_minutes: 0-480")
		}
		if m == 0 {
			d.XdebugUntil, d.XdebugTrigger = 0, ""
		} else {
			installed, _ := phpPackages(ctx, env, l.PHPVersion)
			if !containsStr(installed, "xdebug") && !env.Cfg.DryRun {
				return nil, protocol.Conflict("Xdebug is not installed for PHP " + l.PHPVersion)
			}
			if err := xdebugOffByDefault(env, l.PHPVersion); err != nil { // never on for the other sites
				return nil, err
			}
			d.XdebugUntil = time.Now().Add(time.Duration(m) * time.Minute).Unix()
			if d.XdebugTrigger == "" {
				b := make([]byte, 12)
				_, _ = rand.Read(b)
				d.XdebugTrigger = hex.EncodeToString(b)
			}
		}
	}
	if p.ProfilePeriod != nil {
		ms := *p.ProfilePeriod
		if ms != 0 && ms != 10 && ms != 20 && ms != 50 && ms != 100 {
			return nil, protocol.Invalid("profile_period: 0 (off), 10, 20, 50 or 100 ms")
		}
		if ms > 0 {
			if st.Xhprof != nil {
				return nil, protocol.Conflict("continuous profiling and XHProf cannot run together: switch XHProf off first")
			}
			installed, _ := phpPackages(ctx, env, l.PHPVersion)
			if !containsStr(installed, "excimer") && !env.Cfg.DryRun {
				return nil, protocol.Conflict("Excimer is not installed for PHP " + l.PHPVersion)
			}
			if !fsx.Exists(env.Cfg.ProfilePrepend) && !env.Cfg.DryRun {
				return nil, protocol.Conflict("the profiling prepend is missing; update the panel")
			}
		}
		d.ProfilePeriod = ms
	}
	if p.TraceRatio != nil || p.TraceSlow != nil {
		ratio, slow := d.TraceRatio, d.TraceSlow
		if p.TraceRatio != nil {
			ratio = *p.TraceRatio
		}
		if p.TraceSlow != nil {
			slow = *p.TraceSlow
		}
		if ratio < 0 || ratio > 100 || slow < 0 || (slow > 0 && slow < 100) || slow > 60000 {
			return nil, protocol.Invalid("trace_ratio: 0-100 %, trace_slow: 0 or 100-60000 ms")
		}
		if ratio > 0 || slow > 0 {
			if st.Xhprof != nil {
				return nil, protocol.Conflict("tracing and XHProf cannot run together: switch XHProf off first")
			}
			installed, _ := phpPackages(ctx, env, l.PHPVersion)
			if !containsStr(installed, "opentelemetry") && !env.Cfg.DryRun {
				return nil, protocol.Conflict("the opentelemetry extension is not installed for PHP " + l.PHPVersion)
			}
		}
		d.TraceRatio, d.TraceSlow = ratio, slow
	}
	if d == (debugConfig{}) {
		st.Debug = nil
	} else {
		st.Debug = &d
	}
	l2, err := layout(env.Cfg, st)
	if err != nil {
		return nil, err
	}
	// The site user may open a remote unix socket over SSH only while it
	// debugs (sshd: Match Group wspanel-xdebug), and only in its own tree.
	if _, err := env.Exec.Run(ctx, "groupadd", "-f", "wspanel-xdebug"); err != nil {
		return nil, err
	}
	if l2.Xdebug {
		_, err = env.Exec.Run(ctx, "gpasswd", "-a", l2.User, "wspanel-xdebug")
	} else {
		_, _ = env.Exec.Run(ctx, "gpasswd", "-d", l2.User, "wspanel-xdebug") // fails when not a member
	}
	if err != nil {
		return nil, err
	}
	if err := ensureFPMDirs(env); err != nil {
		return nil, err
	}
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	if err := rewritePool(ctx, env, l2); err != nil {
		return nil, err
	}
	// Xdebug: the site's own PHP-FPM instance while it debugs. Any change of
	// the site's observation re-renders it too (its pool is the same).
	if l2.Xdebug || p.XdebugMinutes != nil {
		if err := applyOwnFPM(ctx, env, l2); err != nil {
			return nil, err
		}
	}
	if p.ClearSlowLog || (p.SlowAfter != nil && *p.SlowAfter == 0) {
		if err := os.Truncate(l.SlowLog, 0); err != nil && !errors.Is(err, os.ErrNotExist) {
			return nil, err
		}
	}
	return map[string]any{"domain": p.Domain, "slow_after": d.SlowAfter, "xdebug_until": d.XdebugUntil, "xdebug_trigger": d.XdebugTrigger, "profile_period": d.ProfilePeriod, "trace_ratio": d.TraceRatio, "trace_slow": d.TraceSlow}, nil
}

// xdebugOffByDefault: once Xdebug is installed for a version it must not
// slow every site down (Debian's default mode is "develop"): off in the
// version's PHP-FPM and CLI. A debugging site runs its own instance with
// Xdebug on (xdebuginstance.go).
func xdebugOffByDefault(env *Env, version string) error {
	etc := filepath.Dir(filepath.Dir(config.ForVersion(env.Cfg.FPMPoolDir, version)))
	body := []byte("; Managed by WSPanel: Xdebug is off; a debugging site runs its own PHP-FPM with it on.\nxdebug.mode = off\n")
	for _, sapi := range []string{"fpm", "cli"} {
		dir := filepath.Join(etc, sapi, "conf.d")
		if !fsx.Exists(dir) && env.Cfg.DryRun {
			continue
		}
		if err := env.FS.WriteFile(filepath.Join(dir, "99-wspanel-xdebug.ini"), body, 0o644, fsx.Root); err != nil {
			return err
		}
	}
	return nil
}

// siteObserve (site.observe, async: apt): a site's continuous profiling or
// tracing switched on or off together with the extension it needs
// (Excimer, opentelemetry). Where the version does not load it for every
// site, it is on for this site only, installed when the server lacks it,
// and off again when the observation stops (unless the site had chosen it
// itself). The switch itself is site.debug_set's.
func siteObserve(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain        string `json:"domain"`
		ProfilePeriod *int   `json:"profile_period,omitempty"`
		TraceRatio    *int   `json:"trace_ratio,omitempty"`
		TraceSlow     *int   `json:"trace_slow,omitempty"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.ProfilePeriod == nil && p.TraceRatio == nil && p.TraceSlow == nil {
		return nil, protocol.Invalid("profile_period or trace_ratio/trace_slow")
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, l, err := debugSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	need := map[string]bool{}
	if p.ProfilePeriod != nil {
		need["excimer"] = *p.ProfilePeriod > 0
	}
	if p.TraceRatio != nil || p.TraceSlow != nil {
		ratio, slow := 0, 0
		if st.Debug != nil {
			ratio, slow = st.Debug.TraceRatio, st.Debug.TraceSlow
		}
		if p.TraceRatio != nil {
			ratio = *p.TraceRatio
		}
		if p.TraceSlow != nil {
			slow = *p.TraceSlow
		}
		need["opentelemetry"] = ratio > 0 || slow > 0
	}
	exts := slices.Sorted(maps.Keys(need))
	if need["excimer"] || need["opentelemetry"] {
		if err := notBeforePHP8(l, "profiling and tracing"); err != nil {
			return nil, err
		}
	}
	for _, e := range exts {
		if need[e] {
			if err := observeExtOn(ctx, env, p.Domain, e); err != nil {
				return nil, err
			}
		}
	}
	b, _ := json.Marshal(p)
	out, err := siteDebugSet(ctx, env, b)
	if err != nil {
		return nil, err
	}
	for _, e := range exts {
		if !need[e] {
			if err := observeExtOff(ctx, env, p.Domain, e); err != nil {
				return nil, err
			}
		}
	}
	st, _, err = loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	res := out.(map[string]any)
	res["extensions"] = nonNil(st.PHPExtensions)
	return res, nil
}

// observeExtOn: the extension on for the site, unless it already is (its
// own choice, or on for every site of the version).
func observeExtOn(ctx context.Context, env *Env, domain, pkg string) error {
	st, _, err := loadSite(env, domain)
	if err != nil {
		return err
	}
	if slices.Contains(st.PHPExtensions, pkg) {
		return nil
	}
	if installed, _ := phpPackages(ctx, env, st.PHPVersion); slices.Contains(installed, pkg) {
		if mods, err := resolveSiteModules(ctx, env, st.PHPVersion, []string{pkg}); err == nil && len(mods) == 0 {
			return nil // loaded for every site already
		}
	}
	// site.observe is a mutating operation: the server holds Mutate for it already.
	if _, err := addSiteExtensions(ctx, env, domain, []string{pkg}); err != nil {
		return fmt.Errorf("turning on %s for %s: %w", pkg, domain, err)
	}
	st, _, err = loadSite(env, domain)
	if err != nil {
		return err
	}
	if !slices.Contains(st.ObserveExt, pkg) {
		st.ObserveExt = append(st.ObserveExt, pkg)
	}
	return saveSiteState(env, st)
}

// observeExtOff: the extension the observation turned on goes off again.
func observeExtOff(ctx context.Context, env *Env, domain, pkg string) error {
	st, _, err := loadSite(env, domain)
	if err != nil {
		return err
	}
	if !slices.Contains(st.ObserveExt, pkg) {
		return nil
	}
	want := slices.DeleteFunc(slices.Clone(st.PHPExtensions), func(e string) bool { return e == pkg })
	mods, err := resolveSiteModules(ctx, env, st.PHPVersion, want)
	if err != nil {
		return err
	}
	if len(want) == 0 {
		want, mods = nil, nil
	}
	st.PHPExtensions, st.PHPExtModules = want, mods
	st.ObserveExt = slices.DeleteFunc(st.ObserveExt, func(e string) bool { return e == pkg })
	if err := saveSiteState(env, st); err != nil {
		return err
	}
	l, err := layout(env.Cfg, st)
	if err != nil {
		return err
	}
	return applySiteExtensions(ctx, env, l)
}

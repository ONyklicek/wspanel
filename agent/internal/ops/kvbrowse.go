package ops

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/peercred"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// The key browser for a site's own Valkey or Redis (Web → Valkey): its
// keys, their values by type, edits, a command line, the slow log and an
// overview. The agent talks RESP itself (resp.go) over 127.0.0.1 and the
// site's port: a privileged port only the site's unit may bind
// (portUnitExtra), so nothing else can stand in for the server, unlike the
// socket in a directory the site user owns. Keys travel base64-encoded
// ("id"): a key is any bytes. Values are a JSON string when they are UTF-8,
// else {"base64": …} (with "escaped" for display).

// kvAddr is where the site's server listens (tests point it elsewhere).
var kvAddr = func(env *Env, st siteState) string {
	return net.JoinHostPort("127.0.0.1", strconv.Itoa(st.Valkey.Port))
}

const (
	kvDatabases  = 16
	kvValueLimit = 1 << 20   // a string shown or edited in the browser
	kvItemLimit  = 256 << 10 // one element of a hash, list, set, zset or stream
)

type kvSiteParams struct {
	Domain string `json:"domain"`
	DB     int    `json:"db"`
}

// kvOpen connects to the site's server, authenticated, in the database asked for.
func kvOpen(ctx context.Context, env *Env, domain string, db int) (*respConn, siteState, siteLayout, error) {
	st, l, err := kvLoadSite(env, domain)
	if err != nil {
		return nil, st, l, err
	}
	if st.Valkey == nil {
		return nil, st, l, protocol.Conflict("site " + domain + " has no Valkey (switch it on in the site's settings)")
	}
	if db < 0 || db >= kvDatabases {
		return nil, st, l, protocol.Invalid(fmt.Sprintf("db: 0-%d", kvDatabases-1))
	}
	pw := kvPassword(env, l)
	if pw == "" {
		return nil, st, l, protocol.Conflict("the site's " + kvLabel(st.Valkey.server()) + " has no password file: save its settings again")
	}
	c, err := kvDial(ctx, env, st, l)
	if err != nil {
		return nil, st, l, protocol.Conflict(kvLabel(st.Valkey.server()) + " of " + domain + " is not running: " + err.Error())
	}
	rc := newRespConn(c)
	out, err := rc.Pipeline(ctx, [][][]byte{cmd("AUTH", pw), cmd("SELECT", db)})
	if err == nil {
		for _, v := range out {
			if v.isError() {
				err = v.err()
			}
		}
	}
	if err != nil {
		rc.Close()
		return nil, st, l, fmt.Errorf("%s: %w", kvLabel(st.Valkey.server()), err)
	}
	return rc, st, l, nil
}

// kvLoadSite: the site, or on the mirror's standby (which keeps the
// primary's sites in its copy of the primary's state, not as its own) the
// primary's site whose replica runs here.
func kvLoadSite(env *Env, domain string) (siteState, siteLayout, error) {
	st, l, err := loadSite(env, domain)
	if err == nil || validate.Domain(domain) != nil {
		return st, l, err
	}
	unitFile, _, _, _ := kvReplicaPaths(env, validate.SiteUser(domain))
	if !fsx.Exists(unitFile) {
		return st, l, err
	}
	sites, serr := kvSnapshotSites(env)
	if serr != nil {
		return st, l, err
	}
	for _, s := range sites {
		if s.Domain == domain {
			sl, lerr := layout(env.Cfg, s)
			return s, sl, lerr
		}
	}
	return st, l, err
}

// kvSnapshotSites: the primary's sites in the standby's copy (tests stand in for it).
var kvSnapshotSites = snapshotSites

// kvPassword: the site's password, read only (valkeyPassword would make a
// new one, which the server would not know). On the mirror's standby the
// site's own credential file is not there: the replica's config has it.
func kvPassword(env *Env, l siteLayout) string {
	if b, err := os.ReadFile(valkeyPaths(env, l).AuthFile); err == nil {
		if pw, ok := strings.CutPrefix(strings.TrimSpace(string(b)), "requirepass "); ok && pw != "" {
			return pw
		}
	}
	if b, err := os.ReadFile(kvReplicaConf(env, l.User)); err == nil {
		if m := requirepassRe.FindSubmatch(b); m != nil {
			return string(m[1])
		}
	}
	return ""
}

// kvReplicaConf: the standby replica's config (tests point it elsewhere).
var kvReplicaConf = func(env *Env, user string) string {
	_, conf, _, _ := kvReplicaPaths(env, user)
	return conf
}

// kvDial reaches the site's server: its port, or on the mirror's standby
// (where the site's own server does not run) the replica's socket. That
// socket is in a directory the site user owns, who could put a link to
// another site's socket there: the server at the other end must run as the
// site user, or the agent does not talk to it.
func kvDial(ctx context.Context, env *Env, st siteState, l siteLayout) (net.Conn, error) {
	d := net.Dialer{Timeout: 5 * time.Second}
	c, err := d.DialContext(ctx, "tcp", kvAddr(env, st))
	if err == nil {
		return c, nil
	}
	unitFile, _, _, socket := kvReplicaPaths(env, l.User)
	if !fsx.Exists(unitFile) {
		return nil, err
	}
	uc, uerr := kvDialUnix(ctx, kvReplicaSocket(env, l.User, socket), l.User)
	if errors.Is(uerr, errNotSiteServer) {
		return nil, fmt.Errorf("the replica's socket is not the site's own server")
	}
	if uerr != nil {
		return nil, err
	}
	return uc, nil
}

// kvReplicaSocket and kvPeerUID: where the standby's replica answers and
// who runs it (tests point them elsewhere).
var (
	kvSiteUID       = uidOf
	kvReplicaSocket = func(_ *Env, _ string, socket string) string { return socket }
	kvPeerUID       = func(c net.Conn) (uint32, error) {
		uc, ok := c.(*net.UnixConn)
		if !ok {
			return 0, errors.New("not a unix socket")
		}
		return peercred.UID(uc)
	}
)

// kvDo runs one command; a server error becomes the op's error.
func kvDo(ctx context.Context, rc *respConn, args ...any) (respValue, error) {
	v, err := rc.Do(ctx, cmd(args...))
	if err != nil {
		return v, err
	}
	if v.isError() {
		return v, kvServerError(v)
	}
	return v, nil
}

// kvServerError: the server refused, which is the person's business (a
// wrong type, a read-only replica on the mirror's standby), not the agent's.
func kvServerError(v respValue) error {
	msg := string(v.Str)
	if strings.HasPrefix(msg, "READONLY") {
		return protocol.Conflict("this server is the mirror's standby: its copy is read-only (" + msg + ")")
	}
	return protocol.Invalid(msg)
}

// --- bytes in and out ---

// kvBytes is a value from the panel: a JSON string, or {"base64": "…"}.
type kvBytes []byte

func (k *kvBytes) UnmarshalJSON(b []byte) error {
	var s string
	if json.Unmarshal(b, &s) == nil {
		*k = []byte(s)
		return nil
	}
	var o struct {
		Base64 *string `json:"base64"`
	}
	if err := json.Unmarshal(b, &o); err != nil || o.Base64 == nil {
		return errors.New(`a value is a string or {"base64": "…"}`)
	}
	d, err := base64.StdEncoding.DecodeString(*o.Base64)
	if err != nil {
		return fmt.Errorf("base64: %w", err)
	}
	*k = d
	return nil
}

// kvID decodes a key from its id (base64).
func kvID(field, id string) ([]byte, error) {
	if id == "" {
		return nil, protocol.Invalid(field + ": required")
	}
	b, err := base64.StdEncoding.DecodeString(id)
	if err != nil || len(b) == 0 {
		return nil, protocol.Invalid(field + ": a key, base64-encoded")
	}
	if len(b) > 64<<10 {
		return nil, protocol.Invalid(field + ": key longer than 64 KB")
	}
	return b, nil
}

// kvEscape writes bytes the way valkey-cli quotes them, without the quotes.
func kvEscape(b []byte) string {
	var sb strings.Builder
	for len(b) > 0 {
		r, size := utf8.DecodeRune(b)
		switch {
		case r == utf8.RuneError && size <= 1:
			fmt.Fprintf(&sb, `\x%02x`, b[0])
		case r == '\\' || r == '"':
			sb.WriteByte('\\')
			sb.WriteRune(r)
		case r == '\n':
			sb.WriteString(`\n`)
		case r == '\r':
			sb.WriteString(`\r`)
		case r == '\t':
			sb.WriteString(`\t`)
		case r < 0x20 || r == 0x7f:
			fmt.Fprintf(&sb, `\x%02x`, r)
		default:
			sb.WriteRune(r)
		}
		b = b[size:]
	}
	return sb.String()
}

// kvPrintable: shown as it is (UTF-8 without control characters).
func kvPrintable(b []byte) bool {
	if !utf8.Valid(b) {
		return false
	}
	for _, c := range b {
		if c < 0x20 && c != '\n' && c != '\r' && c != '\t' || c == 0x7f {
			return false
		}
	}
	return true
}

func kvKeyOut(b []byte) map[string]any {
	out := map[string]any{"id": base64.StdEncoding.EncodeToString(b)}
	if kvPrintable(b) && !bytes.ContainsAny(b, "\n\r\t") {
		out["key"] = string(b)
	} else {
		out["key"], out["binary"] = kvEscape(b), true
	}
	return out
}

// kvValue: a value for the panel, cut at limit bytes (truncated says so).
func kvValue(b []byte, limit int) (v any, truncated bool) {
	if len(b) > limit {
		b, truncated = b[:limit], true
		for i := 0; i < 3 && !utf8.Valid(b) && len(b) > 0; i++ { // a character cut in half
			b = b[:len(b)-1]
		}
	}
	if utf8.Valid(b) && kvPrintable(b) {
		return string(b), truncated
	}
	return map[string]any{"base64": base64.StdEncoding.EncodeToString(b), "escaped": kvEscape(b)}, truncated
}

func kvItem(m map[string]any, name string, b []byte) map[string]any {
	v, cut := kvValue(b, kvItemLimit)
	m[name] = v
	if cut {
		m[name+"_truncated"], m[name+"_bytes"] = true, len(b)
	}
	return m
}

// --- kv.info ---

var kvCmdstatRe = regexp.MustCompile(`^cmdstat_([^:]+):calls=(\d+),usec=(\d+),usec_per_call=([0-9.]+)(?:,rejected_calls=(\d+),failed_calls=(\d+))?`)

// kvParseInfo: INFO's "# Section" blocks as maps of their fields.
func kvParseInfo(s string) map[string]map[string]string {
	out := map[string]map[string]string{}
	section := "other"
	for _, line := range strings.Split(s, "\n") {
		line = strings.TrimRight(line, "\r")
		if name, ok := strings.CutPrefix(line, "# "); ok {
			section = strings.ToLower(strings.TrimSpace(name))
			continue
		}
		k, v, ok := strings.Cut(line, ":")
		if !ok || k == "" {
			continue
		}
		if out[section] == nil {
			out[section] = map[string]string{}
		}
		out[section][k] = v
	}
	return out
}

func kvInfo(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p kvSiteParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	rc, st, _, err := kvOpen(ctx, env, p.Domain, 0)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	out, err := rc.Pipeline(ctx, [][][]byte{cmd("INFO"), cmd("INFO", "commandstats")})
	if err != nil {
		return nil, err
	}
	if out[0].isError() {
		return nil, kvServerError(out[0])
	}
	info := kvParseInfo(string(out[0].Str))
	var dbs []map[string]any
	for i := 0; i < kvDatabases; i++ {
		d := map[string]any{"db": i, "keys": 0, "expires": 0, "avg_ttl": 0}
		if line, ok := info["keyspace"][fmt.Sprintf("db%d", i)]; ok {
			for _, kv := range strings.Split(line, ",") {
				k, v, _ := strings.Cut(kv, "=")
				n, _ := strconv.ParseInt(v, 10, 64)
				d[k] = n
			}
		}
		dbs = append(dbs, d)
	}
	var stats []map[string]any
	for _, line := range strings.Split(string(out[1].Str), "\n") {
		m := kvCmdstatRe.FindStringSubmatch(strings.TrimSpace(line))
		if m == nil {
			continue
		}
		calls, _ := strconv.ParseInt(m[2], 10, 64)
		usec, _ := strconv.ParseInt(m[3], 10, 64)
		per, _ := strconv.ParseFloat(m[4], 64)
		failed, _ := strconv.ParseInt(m[6], 10, 64)
		stats = append(stats, map[string]any{"command": strings.ReplaceAll(m[1], "|", " "), "calls": calls, "usec": usec, "usec_per_call": per, "failed": failed})
	}
	sort.Slice(stats, func(i, j int) bool { return stats[i]["calls"].(int64) > stats[j]["calls"].(int64) })
	if len(stats) > 40 {
		stats = stats[:40]
	}
	delete(info, "keyspace")
	return map[string]any{"domain": p.Domain, "server": st.Valkey.server(), "port": st.Valkey.Port, "info": info, "databases": dbs, "commands": stats}, nil
}

// --- kv.scan ---

var kvTypeRe = regexp.MustCompile(`^[A-Za-z0-9_-]{1,32}$`)

// kvGlob: a SCAN pattern with something to match (else the key itself is asked for).
func kvGlob(match string) bool { return strings.ContainsAny(match, `*?[\`) }

func kvScan(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		kvSiteParams
		Cursor string `json:"cursor"`
		Match  string `json:"match"`
		Type   string `json:"type"`
		Count  int    `json:"count"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Match == "" {
		p.Match = "*"
	}
	if len(p.Match) > 1024 {
		return nil, protocol.Invalid("match: up to 1024 characters")
	}
	if p.Type != "" && !kvTypeRe.MatchString(p.Type) {
		return nil, protocol.Invalid("type: a key type (string, hash, list, set, zset, stream…)")
	}
	if p.Cursor == "" {
		p.Cursor = "0"
	}
	if _, err := strconv.ParseUint(p.Cursor, 10, 64); err != nil {
		return nil, protocol.Invalid("cursor: a SCAN cursor")
	}
	if p.Count <= 0 || p.Count > 1000 {
		p.Count = 200
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, p.DB)
	if err != nil {
		return nil, err
	}
	defer rc.Close()

	var keys [][]byte
	cursor := p.Cursor
	if !kvGlob(p.Match) { // a key name: asked for directly, however big the database
		v, err := kvDo(ctx, rc, "TYPE", p.Match)
		if err != nil {
			return nil, err
		}
		if t := v.text(); t != "none" && (p.Type == "" || t == p.Type) {
			keys = append(keys, []byte(p.Match))
		}
		cursor = "0"
	} else {
		start := time.Now()
		// A rare pattern may need much of the keyspace: SCAN until the page
		// is full or two seconds have passed (the cursor says where to go on).
		for len(keys) < p.Count {
			args := []any{"SCAN", cursor, "MATCH", p.Match, "COUNT", 1000}
			if p.Type != "" {
				args = append(args, "TYPE", p.Type)
			}
			v, err := kvDo(ctx, rc, args...)
			if err != nil {
				return nil, err
			}
			if len(v.Arr) != 2 {
				return nil, errors.New("unexpected SCAN reply")
			}
			cursor = v.Arr[0].text()
			for _, k := range v.Arr[1].Arr {
				keys = append(keys, k.Str)
			}
			if cursor == "0" || time.Since(start) > 2*time.Second {
				break
			}
		}
	}
	list, err := kvDescribe(ctx, rc, keys)
	if err != nil {
		return nil, err
	}
	size, err := kvDo(ctx, rc, "DBSIZE")
	if err != nil {
		return nil, err
	}
	return map[string]any{"cursor": cursor, "done": cursor == "0", "keys": list, "total": size.integer()}, nil
}

// kvDescribe: each key with its type, time to live (ms, -1 none) and memory.
func kvDescribe(ctx context.Context, rc *respConn, keys [][]byte) ([]map[string]any, error) {
	list := []map[string]any{}
	if len(keys) == 0 {
		return list, nil
	}
	var cmds [][][]byte
	for _, k := range keys {
		cmds = append(cmds, cmd("TYPE", k), cmd("PTTL", k), cmd("MEMORY", "USAGE", k))
	}
	out, err := rc.Pipeline(ctx, cmds)
	if err != nil {
		return nil, err
	}
	for i, k := range keys {
		t, ttl, mem := out[3*i], out[3*i+1], out[3*i+2]
		if t.text() == "none" { // gone since SCAN saw it
			continue
		}
		m := kvKeyOut(k)
		m["type"], m["ttl_ms"] = t.text(), ttl.Int
		if !mem.isError() && !mem.Nil {
			m["bytes"] = mem.Int
		}
		list = append(list, m)
	}
	return list, nil
}

// --- kv.key ---

func kvKey(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		kvSiteParams
		ID     string `json:"id"`
		Cursor string `json:"cursor"` // hash, set: the HSCAN/SSCAN cursor; stream: the last id shown
		Offset int64  `json:"offset"` // list, zset: the first index
		Count  int    `json:"count"`
		Match  string `json:"match"` // hash, set: fields or members to show
		Rev    bool   `json:"rev"`   // zset: highest score first
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	key, err := kvID("id", p.ID)
	if err != nil {
		return nil, err
	}
	if p.Count <= 0 || p.Count > 500 {
		p.Count = 100
	}
	if p.Offset < 0 {
		p.Offset = 0
	}
	if p.Match == "" {
		p.Match = "*"
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, p.DB)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	head, err := rc.Pipeline(ctx, [][][]byte{cmd("TYPE", key), cmd("PTTL", key), cmd("OBJECT", "ENCODING", key), cmd("MEMORY", "USAGE", key)})
	if err != nil {
		return nil, err
	}
	typ := head[0].text()
	if typ == "none" {
		return nil, protocol.NotFound("key not found (it may have expired)")
	}
	out := kvKeyOut(key)
	out["type"], out["ttl_ms"], out["encoding"] = typ, head[1].Int, head[2].text()
	if !head[3].isError() {
		out["bytes"] = head[3].Int
	}
	length := func(args ...any) error {
		v, err := kvDo(ctx, rc, args...)
		out["length"] = v.integer()
		return err
	}
	// scan: HSCAN or SSCAN until a page is full (the cursor says where it stopped).
	scan := func(name string, pairs bool) ([]respValue, string, error) {
		cursor, start := p.Cursor, time.Now()
		if cursor == "" {
			cursor = "0"
		}
		if _, err := strconv.ParseUint(cursor, 10, 64); err != nil {
			return nil, "", protocol.Invalid("cursor: a scan cursor")
		}
		var items []respValue
		for i := 0; i < 50; i++ {
			v, err := kvDo(ctx, rc, name, key, cursor, "MATCH", p.Match, "COUNT", p.Count)
			if err != nil || len(v.Arr) != 2 {
				return nil, "", err
			}
			cursor = v.Arr[0].text()
			items = append(items, v.Arr[1].Arr...)
			n := len(items)
			if pairs {
				n /= 2
			}
			if cursor == "0" || n >= p.Count || time.Since(start) > 2*time.Second {
				break
			}
		}
		return items, cursor, nil
	}
	var items []map[string]any
	switch typ {
	case "string":
		if err := length("STRLEN", key); err != nil {
			return nil, err
		}
		v, err := kvDo(ctx, rc, "GETRANGE", key, 0, kvValueLimit)
		if err != nil {
			return nil, err
		}
		val, cut := kvValue(v.Str, kvValueLimit)
		out["value"], out["truncated"], out["sum"] = val, cut, kvSum(v.Str)
	case "hash":
		if err := length("HLEN", key); err != nil {
			return nil, err
		}
		arr, cursor, err := scan("HSCAN", true)
		if err != nil {
			return nil, err
		}
		for i := 0; i+1 < len(arr); i += 2 {
			m := kvItem(map[string]any{}, "field", arr[i].Str)
			m["field_id"] = base64.StdEncoding.EncodeToString(arr[i].Str)
			items = append(items, kvItem(m, "value", arr[i+1].Str))
		}
		out["cursor"] = cursor
	case "set":
		if err := length("SCARD", key); err != nil {
			return nil, err
		}
		arr, cursor, err := scan("SSCAN", false)
		if err != nil {
			return nil, err
		}
		for _, v := range arr {
			m := kvItem(map[string]any{}, "member", v.Str)
			m["member_id"] = base64.StdEncoding.EncodeToString(v.Str)
			items = append(items, m)
		}
		out["cursor"] = cursor
	case "list":
		if err := length("LLEN", key); err != nil {
			return nil, err
		}
		v, err := kvDo(ctx, rc, "LRANGE", key, p.Offset, p.Offset+int64(p.Count)-1)
		if err != nil {
			return nil, err
		}
		for i, e := range v.Arr {
			m := kvItem(map[string]any{"index": p.Offset + int64(i)}, "value", e.Str)
			m["value_id"] = base64.StdEncoding.EncodeToString(e.Str)
			items = append(items, m)
		}
		out["offset"] = p.Offset
	case "zset":
		if err := length("ZCARD", key); err != nil {
			return nil, err
		}
		args := []any{"ZRANGE", key, p.Offset, p.Offset + int64(p.Count) - 1}
		if p.Rev {
			args = append(args, "REV")
		}
		v, err := kvDo(ctx, rc, append(args, "WITHSCORES")...)
		if err != nil {
			return nil, err
		}
		for i := 0; i+1 < len(v.Arr); i += 2 {
			m := kvItem(map[string]any{"rank": p.Offset + int64(i/2)}, "member", v.Arr[i].Str)
			m["member_id"], m["score"] = base64.StdEncoding.EncodeToString(v.Arr[i].Str), v.Arr[i+1].text()
			items = append(items, m)
		}
		out["offset"] = p.Offset
	case "stream":
		if err := length("XLEN", key); err != nil {
			return nil, err
		}
		end := "+"
		if p.Cursor != "" {
			if !kvStreamIDRe.MatchString(p.Cursor) {
				return nil, protocol.Invalid("cursor: a stream entry id")
			}
			end = "(" + p.Cursor
		}
		v, err := kvDo(ctx, rc, "XREVRANGE", key, end, "-", "COUNT", p.Count)
		if err != nil {
			return nil, err
		}
		for _, e := range v.Arr {
			if len(e.Arr) != 2 {
				continue
			}
			var fields []map[string]any
			for i := 0; i+1 < len(e.Arr[1].Arr); i += 2 {
				fields = append(fields, kvItem(kvItem(map[string]any{}, "field", e.Arr[1].Arr[i].Str), "value", e.Arr[1].Arr[i+1].Str))
			}
			items = append(items, map[string]any{"id": e.Arr[0].text(), "fields": fields})
			out["cursor"] = e.Arr[0].text()
		}
		if len(v.Arr) < p.Count {
			out["cursor"] = ""
		}
		if g, err := kvDo(ctx, rc, "XINFO", "GROUPS", key); err == nil {
			var groups []map[string]any
			for _, grp := range g.Arr {
				m := map[string]any{}
				for i := 0; i+1 < len(grp.Arr); i += 2 {
					switch name := grp.Arr[i].text(); name {
					case "name", "last-delivered-id":
						m[name] = grp.Arr[i+1].text()
					case "consumers", "pending", "lag", "entries-read":
						if !grp.Arr[i+1].Nil {
							m[name] = grp.Arr[i+1].integer()
						}
					}
				}
				groups = append(groups, m)
			}
			out["groups"] = groups
		}
	case "ReJSON-RL": // Redis 8's JSON
		v, err := kvDo(ctx, rc, "JSON.GET", key)
		if err != nil {
			return nil, err
		}
		val, cut := kvValue(v.Str, kvValueLimit)
		out["value"], out["truncated"], out["sum"] = val, cut, kvSum(v.Str)
	default:
		out["unsupported"] = true // a module's type (TimeSeries, Bloom…): the console knows its commands
	}
	if items != nil || typ == "hash" || typ == "set" || typ == "list" || typ == "zset" || typ == "stream" {
		if items == nil {
			items = []map[string]any{}
		}
		out["items"] = items
	}
	return out, nil
}

var kvStreamIDRe = regexp.MustCompile(`^\d+-\d+$`)

// --- kv.edit ---

type kvEditParams struct {
	kvSiteParams
	ID     string  `json:"id"`
	Action string  `json:"action"`
	Value  kvBytes `json:"value"`
	// the element changed: a hash field, a set or zset member, a list index, a stream id
	Field   kvBytes `json:"field"`
	Old     kvBytes `json:"old"`     // the element as it was shown (field, member, list value)
	HasOld  bool    `json:"has_old"` // Old is given (an empty value is a value)
	Index   int64   `json:"index"`
	Score   string  `json:"score"`
	EntryID string  `json:"entry_id"`
	Fields  []struct {
		Field kvBytes `json:"field"`
		Value kvBytes `json:"value"`
	} `json:"fields"`
	TTLms  int64  `json:"ttl_ms"` // expire, create: 0 = no expiry
	NewID  string `json:"new_id"` // rename
	Type   string `json:"type"`   // create
	Head   bool   `json:"head"`   // push to the head of a list
	JSON   bool   `json:"json"`   // create a Redis 8 JSON document
	Keep   bool   `json:"keep"`   // set: keep the time to live
	Expect string `json:"expect"` // set, json_set: the value's SHA-256 as shown (refused when it changed)
}

var kvEditActions = []string{"set", "json_set", "delete", "rename", "expire", "create", "hset", "hdel", "lset", "lpush", "lrem", "sadd", "srem", "zadd", "zrem", "xadd", "xdel"}

func kvEdit(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p kvEditParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !contains(kvEditActions, p.Action) {
		return nil, protocol.Invalid("action: one of " + strings.Join(kvEditActions, ", "))
	}
	key, err := kvID("id", p.ID)
	if err != nil {
		return nil, err
	}
	if len(p.Value) > 64<<20 {
		return nil, protocol.Invalid("value: up to 64 MB")
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, p.DB)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	if p.Action != "create" {
		v, err := kvDo(ctx, rc, "EXISTS", key)
		if err != nil {
			return nil, err
		}
		if v.Int == 0 {
			return nil, protocol.NotFound("key not found (it may have expired or been deleted)")
		}
	}
	if err := kvApplyEdit(ctx, rc, key, p); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "action": p.Action, "id": p.ID, "changed": true}, nil
}

// kvTx runs commands in MULTI/EXEC, watching the key: nil reply = it changed meanwhile.
func kvTx(ctx context.Context, rc *respConn, key []byte, check func() error, cmds ...[][]byte) error {
	if _, err := kvDo(ctx, rc, "WATCH", key); err != nil {
		return err
	}
	if check != nil {
		if err := check(); err != nil {
			_, _ = rc.Do(ctx, cmd("UNWATCH"))
			return err
		}
	}
	all := append(append([][][]byte{cmd("MULTI")}, cmds...), cmd("EXEC"))
	out, err := rc.Pipeline(ctx, all)
	if err != nil {
		return err
	}
	for _, v := range out[:len(out)-1] {
		if v.isError() {
			return kvServerError(v)
		}
	}
	exec := out[len(out)-1]
	if exec.isError() {
		return kvServerError(exec)
	}
	if exec.Nil {
		return protocol.Conflict("the key changed meanwhile: reload it and try again")
	}
	for _, v := range exec.Arr {
		if v.isError() {
			return kvServerError(v)
		}
	}
	return nil
}

var errKVChanged = protocol.Conflict("the value changed meanwhile: reload it and try again")

// kvSum: how the panel names a value it showed (expect).
func kvSum(b []byte) string {
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:])
}

func kvApplyEdit(ctx context.Context, rc *respConn, key []byte, p kvEditParams) error {
	ttl := func() []any {
		if p.TTLms > 0 {
			return []any{"PX", p.TTLms}
		}
		return nil
	}
	expectSame := func(get ...any) func() error {
		if p.Expect == "" {
			return nil
		}
		return func() error {
			v, err := kvDo(ctx, rc, get...)
			if err != nil {
				return err
			}
			if kvSum(v.Str) != p.Expect {
				return errKVChanged
			}
			return nil
		}
	}
	switch p.Action {
	case "set": // a string's new value
		args := []any{"SET", key, []byte(p.Value)}
		if p.Keep {
			args = append(args, "KEEPTTL")
		}
		return kvTx(ctx, rc, key, expectSame("GET", key), cmd(args...))
	case "json_set":
		if !json.Valid(p.Value) {
			return protocol.Invalid("value: not valid JSON")
		}
		return kvTx(ctx, rc, key, expectSame("JSON.GET", key), cmd("JSON.SET", key, "$", []byte(p.Value)))
	case "delete":
		_, err := kvDo(ctx, rc, "UNLINK", key)
		return err
	case "rename":
		to, err := kvID("new_id", p.NewID)
		if err != nil {
			return err
		}
		v, err := kvDo(ctx, rc, "RENAMENX", key, to)
		if err == nil && v.Int == 0 {
			return protocol.Conflict("a key of that name exists already")
		}
		return err
	case "expire":
		if p.TTLms <= 0 {
			_, err := kvDo(ctx, rc, "PERSIST", key)
			return err
		}
		_, err := kvDo(ctx, rc, "PEXPIRE", key, p.TTLms)
		return err
	case "create":
		return kvCreate(ctx, rc, key, p, ttl())
	case "hset": // a field added or changed (renamed when Old is another field)
		if len(p.Field) == 0 {
			return protocol.Invalid("field: required")
		}
		cmds := [][][]byte{cmd("HSET", key, []byte(p.Field), []byte(p.Value))}
		if p.HasOld && !bytes.Equal(p.Old, p.Field) {
			cmds = append(cmds, cmd("HDEL", key, []byte(p.Old)))
		}
		return kvTx(ctx, rc, key, nil, cmds...)
	case "hdel":
		_, err := kvDo(ctx, rc, "HDEL", key, []byte(p.Field))
		return err
	case "lset", "lrem": // by index, only while the element there is still the one shown
		check := func() error {
			v, err := kvDo(ctx, rc, "LINDEX", key, p.Index)
			if err != nil {
				return err
			}
			if v.Nil || (p.HasOld && !bytes.Equal(v.Str, p.Old)) {
				return protocol.Conflict("the list changed meanwhile (a queue moves): reload it and try again")
			}
			return nil
		}
		if p.Action == "lset" {
			return kvTx(ctx, rc, key, check, cmd("LSET", key, p.Index, []byte(p.Value)))
		}
		mark := make([]byte, 16)
		_, _ = rand.Read(mark)
		tomb := "__wspanel_removed_" + hex.EncodeToString(mark)
		return kvTx(ctx, rc, key, check, cmd("LSET", key, p.Index, tomb), cmd("LREM", key, 1, tomb))
	case "lpush":
		op := "RPUSH"
		if p.Head {
			op = "LPUSH"
		}
		_, err := kvDo(ctx, rc, op, key, []byte(p.Value))
		return err
	case "sadd": // a member added (or one replaced by another)
		cmds := [][][]byte{cmd("SADD", key, []byte(p.Value))}
		if p.HasOld && !bytes.Equal(p.Old, p.Value) {
			cmds = append([][][]byte{cmd("SREM", key, []byte(p.Old))}, cmds...)
		}
		return kvTx(ctx, rc, key, nil, cmds...)
	case "srem":
		_, err := kvDo(ctx, rc, "SREM", key, []byte(p.Value))
		return err
	case "zadd":
		if _, err := strconv.ParseFloat(p.Score, 64); err != nil {
			return protocol.Invalid("score: a number")
		}
		cmds := [][][]byte{cmd("ZADD", key, p.Score, []byte(p.Value))}
		if p.HasOld && !bytes.Equal(p.Old, p.Value) {
			cmds = append([][][]byte{cmd("ZREM", key, []byte(p.Old))}, cmds...)
		}
		return kvTx(ctx, rc, key, nil, cmds...)
	case "zrem":
		_, err := kvDo(ctx, rc, "ZREM", key, []byte(p.Value))
		return err
	case "xadd":
		args, err := kvStreamFields(p)
		if err != nil {
			return err
		}
		_, err = kvDo(ctx, rc, append([]any{"XADD", key, "*"}, args...)...)
		return err
	case "xdel":
		if !kvStreamIDRe.MatchString(p.EntryID) {
			return protocol.Invalid("entry_id: a stream entry id")
		}
		_, err := kvDo(ctx, rc, "XDEL", key, p.EntryID)
		return err
	}
	return nil
}

func kvStreamFields(p kvEditParams) ([]any, error) {
	if len(p.Fields) == 0 {
		return nil, protocol.Invalid("fields: at least one field")
	}
	var args []any
	for _, f := range p.Fields {
		if len(f.Field) == 0 {
			return nil, protocol.Invalid("fields: a field without a name")
		}
		args = append(args, []byte(f.Field), []byte(f.Value))
	}
	return args, nil
}

// kvCreate makes a new key with its first value; an existing key is left alone.
func kvCreate(ctx context.Context, rc *respConn, key []byte, p kvEditParams, ttl []any) error {
	exists := func() error {
		v, err := kvDo(ctx, rc, "EXISTS", key)
		if err == nil && v.Int > 0 {
			return protocol.Conflict("a key of that name exists already")
		}
		return err
	}
	var c [][]byte
	switch p.Type {
	case "string":
		args := append([]any{"SET", key, []byte(p.Value), "NX"}, ttl...)
		v, err := kvDo(ctx, rc, args...)
		if err == nil && v.Nil {
			return protocol.Conflict("a key of that name exists already")
		}
		return err
	case "ReJSON-RL":
		if !json.Valid(p.Value) {
			return protocol.Invalid("value: not valid JSON")
		}
		c = cmd("JSON.SET", key, "$", []byte(p.Value), "NX")
	case "hash":
		if len(p.Field) == 0 {
			return protocol.Invalid("field: required")
		}
		c = cmd("HSET", key, []byte(p.Field), []byte(p.Value))
	case "list":
		c = cmd("RPUSH", key, []byte(p.Value))
	case "set":
		c = cmd("SADD", key, []byte(p.Value))
	case "zset":
		if _, err := strconv.ParseFloat(p.Score, 64); err != nil {
			return protocol.Invalid("score: a number")
		}
		c = cmd("ZADD", key, p.Score, []byte(p.Value))
	case "stream":
		args, err := kvStreamFields(p)
		if err != nil {
			return err
		}
		c = cmd(append([]any{"XADD", key, "*"}, args...)...)
	default:
		return protocol.Invalid("type: string, hash, list, set, zset, stream or ReJSON-RL")
	}
	cmds := [][][]byte{c}
	if len(ttl) > 0 {
		cmds = append(cmds, cmd("PEXPIRE", key, p.TTLms))
	}
	return kvTx(ctx, rc, key, exists, cmds...)
}

// --- kv.exec: the command line ---

// kvRefused: commands the console does not run. Server administration is
// the panel's (CONFIG, MODULE, ACL, replication, SHUTDOWN); a command that
// holds the connection (MONITOR, SUBSCRIBE, blocking pops) or changes it
// (SELECT, HELLO, MULTI) has no place in a console of single commands.
var kvRefused = map[string]string{
	"CONFIG": "the server's settings belong to the panel (Web → Nastavení → Valkey); CONFIG GET is allowed",
	"MODULE": "modules come with the server (Redis 8)", "DEBUG": "not available", "SHUTDOWN": "restart it from the panel",
	"REPLICAOF": "replication belongs to the mirror", "SLAVEOF": "replication belongs to the mirror", "SYNC": "replication belongs to the mirror",
	"PSYNC": "replication belongs to the mirror", "FAILOVER": "replication belongs to the mirror", "CLUSTER": "not a cluster", "MIGRATE": "not available",
	"MONITOR": "holds the connection", "SUBSCRIBE": "holds the connection", "PSUBSCRIBE": "holds the connection", "SSUBSCRIBE": "holds the connection",
	"BLPOP": "blocking: use LPOP", "BRPOP": "blocking: use RPOP", "BLMOVE": "blocking: use LMOVE", "BRPOPLPUSH": "blocking: use LMOVE", "BLMPOP": "blocking: use LMPOP",
	"BZPOPMIN": "blocking: use ZPOPMIN", "BZPOPMAX": "blocking: use ZPOPMAX", "BZMPOP": "blocking: use ZMPOP", "WAIT": "blocking", "WAITAOF": "blocking",
	"SELECT": "choose the database above the console", "SWAPDB": "not available", "HELLO": "not available", "AUTH": "the panel signs in itself", "RESET": "not available", "QUIT": "not needed",
	"MULTI": "each line runs on its own: use EVAL for several commands at once", "EXEC": "each line runs on its own", "DISCARD": "each line runs on its own",
	"WATCH": "each line runs on its own", "UNWATCH": "each line runs on its own", "SAVE": "blocks the server: use BGSAVE",
}

// kvConsoleCheck says why a command is not run (nil: it is).
func kvConsoleCheck(args [][]byte) error {
	if len(args) == 0 {
		return protocol.Invalid("empty command")
	}
	name := strings.ToUpper(string(args[0]))
	sub := ""
	if len(args) > 1 {
		sub = strings.ToUpper(string(args[1]))
	}
	switch {
	case name == "CONFIG" && sub == "GET":
		return nil
	case name == "ACL" && (sub == "WHOAMI" || sub == "CAT"):
		return nil
	case name == "ACL":
		return protocol.Invalid("ACL: the site's user is the panel's (ACL WHOAMI and ACL CAT are allowed)")
	case name == "CLIENT" && contains([]string{"KILL", "PAUSE", "UNPAUSE", "REPLY", "TRACKING", "NO-EVICT", "NO-TOUCH", "CACHING", "SETINFO"}, sub):
		return protocol.Invalid("CLIENT " + sub + ": not available in the console")
	case (name == "XREAD" || name == "XREADGROUP") && kvHasArg(args[1:], "BLOCK"):
		return protocol.Invalid(name + " … BLOCK: blocking commands do not run in the console")
	}
	if why, ok := kvRefused[name]; ok {
		return protocol.Invalid(name + ": " + why)
	}
	return nil
}

func kvHasArg(args [][]byte, want string) bool {
	for _, a := range args {
		if strings.EqualFold(string(a), want) {
			return true
		}
	}
	return false
}

// kvSplitLine splits a command line the way valkey-cli does: spaces between
// arguments, "double quotes" with \n \r \t \b \a \\ \" and \xHH, 'single
// quotes' with \' only.
func kvSplitLine(line string) ([][]byte, error) {
	var args [][]byte
	i := 0
	for {
		for i < len(line) && (line[i] == ' ' || line[i] == '\t' || line[i] == '\n' || line[i] == '\r') {
			i++
		}
		if i >= len(line) {
			return args, nil
		}
		var cur []byte
		inDouble, inSingle, done := false, false, false
		for !done {
			if i >= len(line) {
				if inDouble || inSingle {
					return nil, protocol.Invalid("unbalanced quotes")
				}
				break
			}
			c := line[i]
			switch {
			case inDouble:
				switch {
				case c == '\\' && i+3 < len(line) && line[i+1] == 'x' && isHex(line[i+2]) && isHex(line[i+3]):
					b, _ := hex.DecodeString(line[i+2 : i+4])
					cur = append(cur, b[0])
					i += 3
				case c == '\\' && i+1 < len(line):
					i++
					switch line[i] {
					case 'n':
						cur = append(cur, '\n')
					case 'r':
						cur = append(cur, '\r')
					case 't':
						cur = append(cur, '\t')
					case 'b':
						cur = append(cur, '\b')
					case 'a':
						cur = append(cur, '\a')
					default:
						cur = append(cur, line[i])
					}
				case c == '"':
					if i+1 < len(line) && line[i+1] != ' ' && line[i+1] != '\t' {
						return nil, protocol.Invalid("a closing quote must be followed by a space")
					}
					done = true
				default:
					cur = append(cur, c)
				}
			case inSingle:
				switch {
				case c == '\\' && i+1 < len(line) && line[i+1] == '\'':
					i++
					cur = append(cur, '\'')
				case c == '\'':
					if i+1 < len(line) && line[i+1] != ' ' && line[i+1] != '\t' {
						return nil, protocol.Invalid("a closing quote must be followed by a space")
					}
					done = true
				default:
					cur = append(cur, c)
				}
			default:
				switch c {
				case ' ', '\t', '\n', '\r':
					done = true
				case '"':
					inDouble = true
				case '\'':
					inSingle = true
				default:
					cur = append(cur, c)
				}
			}
			i++
		}
		args = append(args, cur)
	}
}

func isHex(c byte) bool {
	return c >= '0' && c <= '9' || c >= 'a' && c <= 'f' || c >= 'A' && c <= 'F'
}

// kvFormat writes a reply the way valkey-cli shows it.
func kvFormat(sb *strings.Builder, v respValue, indent string) {
	switch {
	case v.Nil:
		sb.WriteString("(nil)\n")
	case v.Kind == '+':
		sb.WriteString(string(v.Str) + "\n")
	case v.Kind == '-':
		sb.WriteString("(error) " + string(v.Str) + "\n")
	case v.Kind == ':':
		sb.WriteString("(integer) " + strconv.FormatInt(v.Int, 10) + "\n")
	case v.Kind == '$':
		if len(v.Str) > kvValueLimit {
			sb.WriteString(`"` + kvEscape(v.Str[:kvValueLimit]) + `"… (` + strconv.Itoa(len(v.Str)) + " bytes)\n")
			return
		}
		sb.WriteString(`"` + kvEscape(v.Str) + "\"\n")
	case v.Kind == '*':
		if len(v.Arr) == 0 {
			sb.WriteString("(empty array)\n")
			return
		}
		width := len(strconv.Itoa(len(v.Arr)))
		for i, e := range v.Arr {
			if i > 0 {
				sb.WriteString(indent)
			}
			label := fmt.Sprintf("%*d) ", width, i+1)
			sb.WriteString(label)
			kvFormat(sb, e, indent+strings.Repeat(" ", len(label)))
		}
	}
}

func kvExec(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		kvSiteParams
		Line string `json:"line"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if len(p.Line) > 1<<20 {
		return nil, protocol.Invalid("line: up to 1 MB")
	}
	args, err := kvSplitLine(p.Line)
	if err != nil {
		return nil, err
	}
	if err := kvConsoleCheck(args); err != nil {
		return nil, err
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, p.DB)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	start := time.Now()
	v, err := rc.Do(ctx, args)
	if err != nil {
		return nil, err
	}
	var sb strings.Builder
	kvFormat(&sb, v, "")
	return map[string]any{"output": strings.TrimRight(sb.String(), "\n"), "error": v.isError(), "ms": time.Since(start).Milliseconds()}, nil
}

// --- kv.slowlog ---

func kvSlowlog(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		kvSiteParams
		Reset bool `json:"reset"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, 0)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	if p.Reset {
		if _, err := kvDo(ctx, rc, "SLOWLOG", "RESET"); err != nil {
			return nil, err
		}
	}
	out, err := rc.Pipeline(ctx, [][][]byte{cmd("SLOWLOG", "GET", 128), cmd("CONFIG", "GET", "slowlog-log-slower-than")})
	if err != nil {
		return nil, err
	}
	if out[0].isError() {
		return nil, kvServerError(out[0])
	}
	entries := []map[string]any{}
	for _, e := range out[0].Arr {
		if len(e.Arr) < 4 {
			continue
		}
		var args []string
		for i, a := range e.Arr[3].Arr {
			if i >= 16 {
				args = append(args, "…")
				break
			}
			s := kvEscape(a.Str)
			if len(s) > 200 {
				s = s[:200] + "…"
			}
			args = append(args, s)
		}
		m := map[string]any{"id": e.Arr[0].Int, "time": e.Arr[1].Int, "duration_us": e.Arr[2].Int, "command": strings.Join(args, " ")}
		if len(e.Arr) >= 6 {
			m["client"], m["client_name"] = e.Arr[4].text(), e.Arr[5].text()
		}
		entries = append(entries, m)
	}
	threshold := int64(0)
	if len(out[1].Arr) == 2 {
		threshold = out[1].Arr[1].integer()
	}
	return map[string]any{"entries": entries, "slower_than_us": threshold}, nil
}

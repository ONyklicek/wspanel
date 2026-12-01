package ops

import (
	"bufio"
	"compress/gzip"
	"container/heap"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"wspanel/agent/internal/protocol"
)

// The key browser's longer work, as background jobs: where the memory goes
// (kv.analyze), changes to every key matching a pattern (kv.bulk), and
// export and import (kv.export, kv.import).
//
// The export format is JSON Lines, one line per key or per part of a big
// key ("append": the same key continues), so neither side ever holds a
// whole big value: a header line, then
//   {"db":0,"key":"k","type":"hash","ttl_ms":-1,"value":[["field","value"],…]}
// with strings as JSON strings when they are UTF-8, else {"base64": "…"}.
// Values by type: string a string, hash [[field, value]], list [item], set
// [member], zset [[member, "score"]], stream [{"id", "fields": [[f, v]]}]
// (consumer groups as "groups": [[name, last id]], their pending entries
// are not kept), ReJSON-RL the JSON document. It loads into Valkey and Redis
// alike, of any version, unlike an RDB snapshot (format=rdb, the whole
// server as it is: for the same server).

const (
	kvExportDir   = "valkey-export"
	kvChunkBytes  = 4 << 20 // a string's part per line
	kvChunkItems  = 1000    // elements per line
	kvImportLine  = 256 << 20
	kvErrorSample = 10
)

// kvDatabasesOf: db (0-15), or every database with keys (-1).
func kvDatabasesOf(ctx context.Context, rc *respConn, db int) ([]int, error) {
	if db >= 0 {
		if db >= kvDatabases {
			return nil, protocol.Invalid(fmt.Sprintf("db: 0-%d, or -1 for all", kvDatabases-1))
		}
		return []int{db}, nil
	}
	v, err := kvDo(ctx, rc, "INFO", "keyspace")
	if err != nil {
		return nil, err
	}
	var dbs []int
	for k := range kvParseInfo(string(v.Str))["keyspace"] {
		if n, err := strconv.Atoi(strings.TrimPrefix(k, "db")); err == nil && n >= 0 && n < kvDatabases {
			dbs = append(dbs, n)
		}
	}
	sort.Ints(dbs)
	return dbs, nil
}

// kvEachBatch walks a database with SCAN, a batch of keys at a time.
func kvEachBatch(ctx context.Context, rc *respConn, match, typ string, fn func([][]byte) error) error {
	if match == "" {
		match = "*"
	}
	cursor := "0"
	for {
		if err := ctx.Err(); err != nil {
			return err
		}
		args := []any{"SCAN", cursor, "MATCH", match, "COUNT", 1000}
		if typ != "" {
			args = append(args, "TYPE", typ)
		}
		v, err := kvDo(ctx, rc, args...)
		if err != nil {
			return err
		}
		if len(v.Arr) != 2 {
			return errors.New("unexpected SCAN reply")
		}
		cursor = v.Arr[0].text()
		if len(v.Arr[1].Arr) > 0 {
			keys := make([][]byte, 0, len(v.Arr[1].Arr))
			for _, k := range v.Arr[1].Arr {
				keys = append(keys, k.Str)
			}
			if err := fn(keys); err != nil {
				return err
			}
		}
		if cursor == "0" {
			return nil
		}
	}
}

func kvCheckFilter(match, typ string) error {
	if len(match) > 1024 {
		return protocol.Invalid("match: up to 1024 characters")
	}
	if typ != "" && !kvTypeRe.MatchString(typ) {
		return protocol.Invalid("type: a key type")
	}
	return nil
}

// --- kv.analyze ---

type kvBig struct {
	key   []byte
	db    int
	typ   string
	bytes int64
}

type kvBigHeap []kvBig

func (h kvBigHeap) Len() int           { return len(h) }
func (h kvBigHeap) Less(i, j int) bool { return h[i].bytes < h[j].bytes }
func (h kvBigHeap) Swap(i, j int)      { h[i], h[j] = h[j], h[i] }
func (h *kvBigHeap) Push(x any)        { *h = append(*h, x.(kvBig)) }
func (h *kvBigHeap) Pop() any {
	old := *h
	x := old[len(old)-1]
	*h = old[:len(old)-1]
	return x
}

type kvTally struct {
	Count int64 `json:"count"`
	Bytes int64 `json:"bytes"`
}

// kvPrefixes: a key's namespaces, "a:*" and "a:b:*" for "a:b:c".
func kvPrefixes(key []byte) []string {
	s := string(key)
	var out []string
	for i, n := 0, 0; i < len(s) && n < 2; i++ {
		if s[i] == ':' {
			out = append(out, s[:i+1]+"*")
			n++
		}
	}
	return out
}

func kvAnalyze(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		DB     int    `json:"db"` // -1: every database
		Top    int    `json:"top"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Top <= 0 || p.Top > 200 {
		p.Top = 50
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, 0)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	dbs, err := kvDatabasesOf(ctx, rc, p.DB)
	if err != nil {
		return nil, err
	}
	start := time.Now()
	types := map[string]*kvTally{}
	prefixes := map[string]*kvTally{}
	perDB := map[string]*kvTally{}
	var total kvTally
	var noTTL, withTTL int64
	big := &kvBigHeap{}
	for _, db := range dbs {
		if _, err := kvDo(ctx, rc, "SELECT", db); err != nil {
			return nil, err
		}
		dbt := &kvTally{}
		perDB[strconv.Itoa(db)] = dbt
		err := kvEachBatch(ctx, rc, "*", "", func(keys [][]byte) error {
			var cmds [][][]byte
			for _, k := range keys {
				cmds = append(cmds, cmd("TYPE", k), cmd("MEMORY", "USAGE", k), cmd("PTTL", k))
			}
			out, err := rc.Pipeline(ctx, cmds)
			if err != nil {
				return err
			}
			for i, k := range keys {
				typ := out[3*i].text()
				if typ == "none" {
					continue
				}
				n := out[3*i+1].Int
				total.Count++
				total.Bytes += n
				dbt.Count++
				dbt.Bytes += n
				if types[typ] == nil {
					types[typ] = &kvTally{}
				}
				types[typ].Count++
				types[typ].Bytes += n
				if out[3*i+2].Int < 0 {
					noTTL++
				} else {
					withTTL++
				}
				for _, pre := range kvPrefixes(k) {
					t := prefixes[pre]
					if t == nil {
						if len(prefixes) >= 100000 { // a namespace per key: not namespaces
							continue
						}
						t = &kvTally{}
						prefixes[pre] = t
					}
					t.Count++
					t.Bytes += n
				}
				if big.Len() < p.Top || n > (*big)[0].bytes {
					heap.Push(big, kvBig{key: k, db: db, typ: typ, bytes: n})
					if big.Len() > p.Top {
						heap.Pop(big)
					}
				}
			}
			return nil
		})
		if err != nil {
			return nil, err
		}
	}
	keys := []map[string]any{}
	for big.Len() > 0 {
		b := heap.Pop(big).(kvBig)
		m := kvKeyOut(b.key)
		m["db"], m["type"], m["bytes"] = b.db, b.typ, b.bytes
		keys = append([]map[string]any{m}, keys...)
	}
	var pre []map[string]any
	for name, t := range prefixes {
		if t.Count > 1 {
			pre = append(pre, map[string]any{"prefix": kvEscape([]byte(name)), "count": t.Count, "bytes": t.Bytes})
		}
	}
	// Biggest first; on a tie the wider namespace (cache:* before cache:page:*),
	// not whatever order the map was walked in.
	sort.Slice(pre, func(i, j int) bool {
		if bi, bj := pre[i]["bytes"].(int64), pre[j]["bytes"].(int64); bi != bj {
			return bi > bj
		}
		return pre[i]["prefix"].(string) < pre[j]["prefix"].(string)
	})
	if len(pre) > p.Top {
		pre = pre[:p.Top]
	}
	if pre == nil {
		pre = []map[string]any{}
	}
	return map[string]any{"domain": p.Domain, "keys": total.Count, "bytes": total.Bytes, "types": types, "databases": perDB,
		"without_ttl": noTTL, "with_ttl": withTTL, "biggest": keys, "prefixes": pre, "elapsed_ms": time.Since(start).Milliseconds(),
		"analyzed_at": time.Now().UTC().Format(time.RFC3339)}, nil
}

// --- kv.bulk ---

func kvBulk(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		DB     int    `json:"db"`
		Match  string `json:"match"`
		Type   string `json:"type"`
		Action string `json:"action"` // delete, expire, persist
		TTLms  int64  `json:"ttl_ms"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Match == "" {
		return nil, protocol.Invalid("match: required (* for every key)")
	}
	if err := kvCheckFilter(p.Match, p.Type); err != nil {
		return nil, err
	}
	if !contains([]string{"delete", "expire", "persist"}, p.Action) {
		return nil, protocol.Invalid("action: delete, expire or persist")
	}
	if p.Action == "expire" && p.TTLms <= 0 {
		return nil, protocol.Invalid("ttl_ms: required for expire")
	}
	rc, _, _, err := kvOpen(ctx, env, p.Domain, p.DB)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	var matched, changed int64
	err = kvEachBatch(ctx, rc, p.Match, p.Type, func(keys [][]byte) error {
		var cmds [][][]byte
		for _, k := range keys {
			switch p.Action {
			case "delete":
				cmds = append(cmds, cmd("UNLINK", k))
			case "expire":
				cmds = append(cmds, cmd("PEXPIRE", k, p.TTLms))
			case "persist":
				cmds = append(cmds, cmd("PERSIST", k))
			}
		}
		out, err := rc.Pipeline(ctx, cmds)
		if err != nil {
			return err
		}
		for _, v := range out {
			if v.isError() {
				return kvServerError(v)
			}
			changed += v.Int
		}
		matched += int64(len(keys))
		return nil
	})
	if err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "db": p.DB, "action": p.Action, "matched": matched, "changed": changed}, nil
}

// --- kv.export ---

// kvBlob: bytes in the export, a string when UTF-8.
func kvBlob(b []byte) any {
	if utf8.Valid(b) {
		return string(b)
	}
	return map[string]string{"base64": base64.StdEncoding.EncodeToString(b)}
}

type kvLine struct {
	DB    int    `json:"db"`
	Key   any    `json:"key"` // kvBlob
	Type  string `json:"type"`
	TTLms int64  `json:"ttl_ms"`
	// ExpireAt: when the key expires (unix ms), as the server saw it. The
	// import keeps that moment, not the time left: a key does not live longer
	// for the time the file took to move.
	ExpireAt int64 `json:"expire_at_ms,omitempty"`
	Append   bool  `json:"append,omitempty"`
	Value    any   `json:"value"`
	Groups   any   `json:"groups,omitempty"`
}

var kvExportNameRe = regexp.MustCompile(`[^a-z0-9.-]+`)

func kvExport(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain   string `json:"domain"`
		DB       int    `json:"db"` // -1: every database
		Match    string `json:"match"`
		Type     string `json:"type"`
		Format   string `json:"format"`   // json (default) or rdb
		Compress bool   `json:"compress"` // json: gzip (.jsonl.gz)
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Format == "" {
		p.Format = "json"
	}
	if !contains([]string{"json", "rdb"}, p.Format) {
		return nil, protocol.Invalid("format: json or rdb")
	}
	if err := kvCheckFilter(p.Match, p.Type); err != nil {
		return nil, err
	}
	rc, st, l, err := kvOpen(ctx, env, p.Domain, 0)
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	scope := "all"
	if p.DB >= 0 {
		scope = "db" + strconv.Itoa(p.DB)
	}
	ext := ".jsonl"
	if p.Compress {
		ext = ".jsonl.gz"
	}
	if p.Format == "rdb" {
		scope, ext = "all", ".rdb"
	}
	name := kvExportNameRe.ReplaceAllString(strings.ToLower(p.Domain), "-") + "-" + st.Valkey.server() + "-" + scope + "-" + time.Now().UTC().Format("20060102-150405") + ext
	dir := filepath.Join(l.Home, kvExportDir)
	if err := asUser(ctx, env, l.User, "/usr/bin/install", "-d", "-m", "0700", dir); err != nil {
		return nil, err
	}
	path := filepath.Join(dir, name)
	out := map[string]any{"domain": p.Domain, "path": "/" + kvExportDir + "/" + name, "format": p.Format}
	if p.Format == "rdb" { // the server's own snapshot, made by its client as the site user
		if _, err := valkeyCLI(ctx, env, l, valkeyPaths(env, l).Socket, "--rdb", path); err != nil {
			return nil, err
		}
		return out, nil
	}
	dbs, err := kvDatabasesOf(ctx, rc, p.DB)
	if err != nil {
		return nil, err
	}
	header := kvExportHeader(ctx, rc, st.Valkey.server(), p.Domain, p.Match, p.Type)
	var stats kvExportStats
	pr, pw := io.Pipe()
	produced := make(chan error, 1)
	go func() {
		err := func() error {
			var w io.Writer = pw
			var zw *gzip.Writer
			if p.Compress {
				zw = gzip.NewWriter(pw)
				w = zw
			}
			var err error
			if stats, err = kvWriteExport(ctx, rc, w, header, dbs, p.Match, p.Type); err != nil {
				return err
			}
			if zw != nil {
				return zw.Close()
			}
			return nil
		}()
		produced <- err
		pw.CloseWithError(err)
	}()
	tmp := path + ".part"
	_, werr := env.Exec.RunIO(ctx, pr, io.Discard, "setpriv", append(userCreds(l.User), "/usr/bin/tee", tmp)...)
	_ = pr.CloseWithError(errors.New("export stopped")) // the producer never blocks on a reader that is gone
	perr := <-produced
	if perr != nil || werr != nil {
		_ = asUser(context.WithoutCancel(ctx), env, l.User, "/usr/bin/rm", "-f", tmp)
		if perr != nil {
			return nil, perr
		}
		return nil, werr
	}
	if err := asUser(ctx, env, l.User, "/usr/bin/mv", "-f", tmp, path); err != nil {
		return nil, err
	}
	out["keys"], out["skipped"], out["skipped_types"] = stats.Keys, stats.Skipped, stats.Types
	return out, nil
}

// kvExportFirst: the command reading the first part of a key of the type
// (nil for a type the format does not hold).
func kvExportFirst(typ string, key []byte) [][]byte {
	switch typ {
	case "string":
		return cmd("GETRANGE", key, 0, kvChunkBytes-1)
	case "hash":
		return cmd("HSCAN", key, "0", "COUNT", kvChunkItems)
	case "set":
		return cmd("SSCAN", key, "0", "COUNT", kvChunkItems)
	case "zset":
		return cmd("ZSCAN", key, "0", "COUNT", kvChunkItems)
	case "list":
		return cmd("LRANGE", key, 0, kvChunkItems-1)
	case "stream":
		return cmd("XRANGE", key, "-", "+", "COUNT", kvChunkItems)
	case "ReJSON-RL":
		return cmd("JSON.GET", key)
	}
	return nil
}

// kvExportBatch writes a batch of keys: their types, times to live and
// first parts come in three round trips for the whole batch (a million
// small keys are a thousand batches, not three million round trips); a key
// bigger than one part goes on alone.
func kvExportBatch(ctx context.Context, rc *respConn, enc *json.Encoder, db int, batch [][]byte, keys, skipped *int64, skippedTypes map[string]int64) error {
	var head [][][]byte
	for _, k := range batch {
		head = append(head, cmd("TYPE", k), cmd("PTTL", k))
	}
	hv, err := rc.Pipeline(ctx, head)
	if err != nil {
		return err
	}
	type job struct {
		key    []byte
		typ    string
		ttl    int64
		first  int // index of its first part in the replies
		groups int // a stream's XINFO GROUPS, or -1
	}
	var jobs []job
	var cmds [][][]byte
	for i, k := range batch {
		typ, ttl := hv[2*i].text(), hv[2*i+1].Int
		c := kvExportFirst(typ, k)
		if c == nil {
			if typ != "none" { // gone since SCAN saw it, or a module's type
				*skipped++
				skippedTypes[typ]++
			}
			continue
		}
		j := job{key: k, typ: typ, ttl: ttl, first: len(cmds), groups: -1}
		cmds = append(cmds, c)
		if typ == "stream" {
			j.groups = len(cmds)
			cmds = append(cmds, cmd("XINFO", "GROUPS", k))
		}
		jobs = append(jobs, j)
	}
	if len(cmds) == 0 {
		return nil
	}
	replies, err := rc.Pipeline(ctx, cmds)
	if err != nil {
		return err
	}
	for _, j := range jobs {
		var groups *respValue
		if j.groups >= 0 {
			groups = &replies[j.groups]
		}
		if replies[j.first].isError() {
			if strings.Contains(string(replies[j.first].Str), "WRONGTYPE") || strings.Contains(string(replies[j.first].Str), "no such key") {
				continue // changed or gone between the two round trips
			}
			return kvServerError(replies[j.first])
		}
		if err := kvExportKey(ctx, rc, enc, db, j.key, j.typ, j.ttl, replies[j.first], groups); err != nil {
			return err
		}
		*keys++
	}
	return nil
}

// kvExportKey writes one key in parts, from the reply to its first part on.
func kvExportKey(ctx context.Context, rc *respConn, enc *json.Encoder, db int, key []byte, typ string, ttl int64, first respValue, groups *respValue) error {
	line := kvLine{DB: db, Key: kvBlob(key), Type: typ, TTLms: ttl}
	if ttl > 0 {
		line.ExpireAt = time.Now().UnixMilli() + ttl
	}
	parts := 0
	emit := func(v any) error {
		line.Value, line.Append = v, parts > 0
		parts++
		if err := enc.Encode(line); err != nil {
			return err
		}
		line.Groups = nil
		return nil
	}
	// next: the reply to the part after the current one (the first is given).
	reply := first
	next := func(args ...any) error {
		v, err := kvDo(ctx, rc, args...)
		reply = v
		return err
	}
	// scanParts: HSCAN, SSCAN or ZSCAN in parts of pairs or members.
	scanParts := func(name string, pairs, score bool) error {
		for {
			if len(reply.Arr) != 2 {
				return errors.New("unexpected scan reply")
			}
			cursor := reply.Arr[0].text()
			var part []any
			arr := reply.Arr[1].Arr
			if pairs {
				for i := 0; i+1 < len(arr); i += 2 {
					second := kvBlob(arr[i+1].Str)
					if score {
						second = arr[i+1].text()
					}
					part = append(part, []any{kvBlob(arr[i].Str), second})
				}
			} else {
				for _, m := range arr {
					part = append(part, kvBlob(m.Str))
				}
			}
			if len(part) > 0 || parts == 0 && cursor == "0" {
				if err := emit(part); err != nil {
					return err
				}
			}
			if cursor == "0" {
				return nil
			}
			if err := next(name, key, cursor, "COUNT", kvChunkItems); err != nil {
				return err
			}
		}
	}
	switch typ {
	case "string":
		for off := int64(0); ; {
			if len(reply.Str) == 0 && off > 0 {
				return nil
			}
			if err := emit(kvBlob(reply.Str)); err != nil {
				return err
			}
			if len(reply.Str) < kvChunkBytes {
				return nil
			}
			off += kvChunkBytes
			if err := next("GETRANGE", key, off, off+kvChunkBytes-1); err != nil {
				return err
			}
		}
	case "hash":
		return scanParts("HSCAN", true, false)
	case "set":
		return scanParts("SSCAN", false, false)
	case "zset":
		return scanParts("ZSCAN", true, true)
	case "list":
		for off := int64(0); ; {
			if len(reply.Arr) == 0 && off > 0 {
				return nil
			}
			part := []any{}
			for _, e := range reply.Arr {
				part = append(part, kvBlob(e.Str))
			}
			if err := emit(part); err != nil {
				return err
			}
			if len(reply.Arr) < kvChunkItems {
				return nil
			}
			off += kvChunkItems
			if err := next("LRANGE", key, off, off+kvChunkItems-1); err != nil {
				return err
			}
		}
	case "stream":
		if groups != nil && !groups.isError() {
			var gs [][]string
			for _, grp := range groups.Arr {
				var name, last string
				for i := 0; i+1 < len(grp.Arr); i += 2 {
					switch grp.Arr[i].text() {
					case "name":
						name = grp.Arr[i+1].text()
					case "last-delivered-id":
						last = grp.Arr[i+1].text()
					}
				}
				gs = append(gs, []string{name, last})
			}
			if len(gs) > 0 {
				line.Groups = gs
			}
		}
		for {
			part := []any{}
			start := ""
			for _, e := range reply.Arr {
				if len(e.Arr) != 2 {
					continue
				}
				var fields []any
				for i := 0; i+1 < len(e.Arr[1].Arr); i += 2 {
					fields = append(fields, []any{kvBlob(e.Arr[1].Arr[i].Str), kvBlob(e.Arr[1].Arr[i+1].Str)})
				}
				part = append(part, map[string]any{"id": e.Arr[0].text(), "fields": fields})
				start = "(" + e.Arr[0].text()
			}
			if len(part) > 0 || parts == 0 {
				if err := emit(part); err != nil {
					return err
				}
			}
			if len(reply.Arr) < kvChunkItems {
				return nil
			}
			if err := next("XRANGE", key, start, "+", "COUNT", kvChunkItems); err != nil {
				return err
			}
		}
	case "ReJSON-RL":
		return emit(json.RawMessage(reply.Str))
	}
	return nil
}

// --- kv.import ---

type kvImportStats struct {
	Keys     int64    `json:"keys"`
	Skipped  int64    `json:"skipped"`  // existing keys kept (mode skip)
	Expired  int64    `json:"expired"`  // keys whose moment to expire passed on the way
	Evicted  int64    `json:"evicted"`  // keys the server threw out meanwhile for its memory limit
	Commands int64    `json:"commands"` // commands run (a command file)
	Errors   int64    `json:"errors"`
	Samples  []string `json:"error_samples"`
	// ByKey: the errors name the key, not the line (a copy has no file to point into).
	ByKey bool `json:"-"`
}

func (s *kvImportStats) fail(line int, err error) {
	s.Errors++
	if len(s.Samples) < kvErrorSample {
		s.Samples = append(s.Samples, fmt.Sprintf("line %d: %v", line, err))
	}
}

// failKey: a key that was not written, by its line or (a copy) by its name.
func (s *kvImportStats) failKey(line int, key []byte, err error) {
	if strings.Contains(err.Error(), "unknown command 'JSON.") {
		err = errors.New("a JSON document (ReJSON-RL): this server has no JSON module")
	}
	if !s.ByKey {
		s.fail(line, err)
		return
	}
	s.Errors++
	if len(s.Samples) < kvErrorSample {
		s.Samples = append(s.Samples, fmt.Sprintf("key %s: %v", kvEscape(key), err))
	}
}

func kvImport(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		DB     int    `json:"db"`     // -1: each key into its own database (an export); a command file starts in 0
		Upload string `json:"upload"` // a file the panel put into the artifact dir
		Path   string `json:"path"`   // or a file in the site's home ("/valkey-export/…")
		Format string `json:"format"` // json (an export), commands (one per line), rdb (a snapshot), or "" to tell by the file
		Mode   string `json:"mode"`   // replace (default) or skip existing keys
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Mode == "" {
		p.Mode = "replace"
	}
	if !contains([]string{"replace", "skip"}, p.Mode) {
		return nil, protocol.Invalid("mode: replace or skip")
	}
	if !contains([]string{"", "json", "commands", "rdb"}, p.Format) {
		return nil, protocol.Invalid("format: json, commands or rdb")
	}
	if p.DB < -1 || p.DB >= kvDatabases {
		return nil, protocol.Invalid(fmt.Sprintf("db: 0-%d, or -1", kvDatabases-1))
	}
	if (p.Upload == "") == (p.Path == "") {
		return nil, protocol.Invalid("upload or path: one of them")
	}
	rc, st, l, err := kvOpen(ctx, env, p.Domain, max(p.DB, 0))
	if err != nil {
		return nil, err
	}
	defer rc.Close()

	var src io.Reader
	inHome := ""
	if p.Upload != "" {
		f, _, err := openPanelFile(env, p.Upload, uploadNameRe)
		if err != nil {
			return nil, err
		}
		defer func() {
			f.Close()
			_ = os.Remove(filepath.Join(env.Cfg.ArtifactDir, p.Upload))
		}()
		src = f
	} else {
		clean := filepath.Clean("/" + p.Path)
		if clean == "/" || strings.ContainsRune(p.Path, 0) {
			return nil, protocol.Invalid("path: a file in the site's home")
		}
		inHome = filepath.Join(l.Home, clean)
		pr, pw := io.Pipe()
		go func() { // read as the site user: a link there leads only where the user may read
			_, err := env.Exec.RunIO(ctx, nil, pw, "setpriv", append(userCreds(l.User), "/usr/bin/cat", inHome)...)
			pw.CloseWithError(err)
		}()
		defer pr.CloseWithError(errors.New("import stopped"))
		src = pr
	}
	r, format, packed, err := kvSniff(src, p.Format)
	if err != nil {
		return nil, err
	}
	stats := &kvImportStats{Samples: []string{}}
	out := map[string]any{"domain": p.Domain, "format": format}
	err = kvCountEvictions(ctx, rc, out, stats, func() error {
		switch format {
		case "commands":
			return kvImportCommands(ctx, rc, r, stats)
		case "rdb":
			if packed {
				inHome = "" // unpacked on the way into a file of its own
			}
			es, err := kvImportRDB(ctx, env, st, l, r, inHome, rc, p.DB, p.Mode == "skip", stats)
			out["skipped_types"], out["unreadable"] = es.Types, es.Skipped
			return err
		default:
			return kvImportJSON(ctx, rc, r, p.DB, p.Mode == "skip", stats)
		}
	})
	if err != nil {
		return nil, err
	}
	for k, v := range stats.out() {
		out[k] = v
	}
	return out, nil
}

func (s *kvImportStats) out() map[string]any {
	return map[string]any{"keys": s.Keys, "skipped": s.Skipped, "expired": s.Expired, "evicted": s.Evicted, "commands": s.Commands, "errors": s.Errors, "error_samples": s.Samples}
}

// kvEvictions: how many keys the server has thrown out for its memory
// limit so far, and that limit (bytes, 0 none).
func kvEvictions(ctx context.Context, rc *respConn) (int64, int64) {
	v, err := kvDo(ctx, rc, "INFO", "all")
	if err != nil {
		return 0, 0
	}
	info := kvParseInfo(string(v.Str))
	n, _ := strconv.ParseInt(info["stats"]["evicted_keys"], 10, 64)
	limit, _ := strconv.ParseInt(info["memory"]["maxmemory"], 10, 64)
	return n, limit
}

// kvCountEvictions runs a write and adds to the stats what the server
// evicted meanwhile: a target smaller than the data loses keys silently
// otherwise (allkeys-lru), and the person must know.
func kvCountEvictions(ctx context.Context, rc *respConn, out map[string]any, stats *kvImportStats, write func() error) error {
	before, _ := kvEvictions(ctx, rc)
	err := write()
	after, limit := kvEvictions(context.WithoutCancel(ctx), rc)
	if after > before {
		stats.Evicted = after - before
		out["maxmemory"] = limit
	}
	return err
}

// kvSniff tells the file by its first bytes (a gzip is unpacked first): an
// RDB snapshot ("REDIS…", Valkey 9 "VALKEY…"), an export (a JSON object a
// line), else commands. A format given must be what the file is.
func kvSniff(src io.Reader, want string) (*bufio.Reader, string, bool, error) {
	r := bufio.NewReaderSize(src, 1<<20)
	packed := false
	if magic, _ := r.Peek(2); len(magic) == 2 && magic[0] == 0x1f && magic[1] == 0x8b {
		zr, err := gzip.NewReader(r)
		if err != nil {
			return nil, "", false, protocol.Invalid("the file is not a readable gzip: " + err.Error())
		}
		r, packed = bufio.NewReaderSize(zr, 1<<20), true
	}
	head, _ := r.Peek(512)
	got := "commands"
	if trimmed := strings.TrimLeft(string(head), " \t\r\n"); strings.HasPrefix(string(head), "REDIS") || strings.HasPrefix(string(head), "VALKEY") {
		got = "rdb"
	} else if strings.HasPrefix(trimmed, "{") {
		got = "json"
	}
	if want == "" {
		return r, got, packed, nil
	}
	if (want == "rdb") != (got == "rdb") {
		if got == "rdb" {
			return nil, "", false, protocol.Invalid("the file is an RDB snapshot: import it as one")
		}
		return nil, "", false, protocol.Invalid("the file is not an RDB snapshot")
	}
	return r, want, packed, nil
}

// kvReadLine: the next line (without its end), io.EOF after the last.
func kvReadLine(r *bufio.Reader) ([]byte, error) {
	var line []byte
	for {
		chunk, err := r.ReadSlice('\n')
		line = append(line, chunk...)
		if len(line) > kvImportLine {
			return nil, fmt.Errorf("a line longer than %d MB", kvImportLine>>20)
		}
		if errors.Is(err, bufio.ErrBufferFull) {
			continue
		}
		if err != nil && (err != io.EOF || len(line) == 0) {
			return nil, err
		}
		return []byte(strings.TrimRight(string(line), "\r\n")), nil
	}
}

func kvImportCommands(ctx context.Context, rc *respConn, r *bufio.Reader, stats *kvImportStats) error {
	for n := 1; ; n++ {
		raw, err := kvReadLine(r)
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
		line := strings.TrimSpace(string(raw))
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		args, err := kvSplitLine(line)
		if err != nil {
			stats.fail(n, err)
			continue
		}
		if len(args) == 2 && strings.EqualFold(string(args[0]), "SELECT") { // a dump moves between databases
			if db, err := strconv.Atoi(string(args[1])); err != nil || db < 0 || db >= kvDatabases {
				stats.fail(n, fmt.Errorf("SELECT: 0-%d", kvDatabases-1))
				continue
			}
		} else if err := kvConsoleCheck(args); err != nil {
			stats.fail(n, err)
			continue
		}
		v, err := rc.Do(ctx, args)
		if err != nil {
			return err
		}
		stats.Commands++
		if v.isError() {
			stats.fail(n, v.err())
		}
	}
}

// kvImportRow is one line of an export, parsed.
type kvImportRow struct {
	n      int             // line number
	DB     int             `json:"db"`
	Key    kvBytes         `json:"key"`
	Type   string          `json:"type"`
	TTLms  int64           `json:"ttl_ms"`
	ExpAt  int64           `json:"expire_at_ms"`
	Append bool            `json:"append"`
	Value  json.RawMessage `json:"value"`
	Groups [][]string      `json:"groups"`
}

// kvImportState follows a key across lines (and batches): its parts
// continue it, or are skipped with it.
type kvImportState struct {
	last     []byte
	lastDB   int
	skipping bool
	cur      int // the database selected
}

const kvImportBatchLines = 500

func kvImportJSON(ctx context.Context, rc *respConn, r *bufio.Reader, intoDB int, skipExisting bool, stats *kvImportStats) error {
	st := &kvImportState{lastDB: -1, cur: -1}
	var batch []kvImportRow
	size := 0
	flush := func() error {
		err := kvImportBatch(ctx, rc, batch, skipExisting, st, stats)
		batch, size = batch[:0], 0
		return err
	}
	for n := 1; ; n++ {
		raw, err := kvReadLine(r)
		if err == io.EOF {
			return flush()
		}
		if err != nil {
			return err
		}
		if len(strings.TrimSpace(string(raw))) == 0 {
			continue
		}
		var head struct {
			Export *int `json:"wspanel_kv_export"`
		}
		if n == 1 && json.Unmarshal(raw, &head) == nil && head.Export != nil {
			if *head.Export != 1 {
				return protocol.Invalid(fmt.Sprintf("export format %d: newer than this panel", *head.Export))
			}
			continue
		}
		var line kvImportRow
		if err := json.Unmarshal(raw, &line); err != nil || len(line.Key) == 0 {
			stats.fail(n, errors.New("not a line of an export"))
			continue
		}
		line.n = n
		if intoDB >= 0 {
			line.DB = intoDB
		}
		if line.DB < 0 || line.DB >= kvDatabases {
			stats.fail(n, fmt.Errorf("db %d", line.DB))
			continue
		}
		batch = append(batch, line)
		if size += len(raw); len(batch) >= kvImportBatchLines || size >= 16<<20 {
			if err := flush(); err != nil {
				return err
			}
		}
	}
}

// kvImportBatch writes a batch of lines in at most two round trips: which
// of the new keys exist (only when they are kept), then every write.
func kvImportBatch(ctx context.Context, rc *respConn, batch []kvImportRow, skipExisting bool, st *kvImportState, stats *kvImportStats) error {
	if len(batch) == 0 {
		return nil
	}
	cur := st.cur
	var cmds [][][]byte
	sel := func(db int) {
		if db != cur {
			cmds = append(cmds, cmd("SELECT", db))
			cur = db
		}
	}
	// Which keys starting here exist already (only asked when they are kept).
	exists := map[int]bool{}
	if skipExisting {
		var idx []int
		for i, l := range batch {
			if !l.Append {
				sel(l.DB)
				idx = append(idx, len(cmds))
				cmds = append(cmds, cmd("EXISTS", []byte(l.Key)))
				exists[i] = false
			}
		}
		if len(cmds) > 0 {
			out, err := rc.Pipeline(ctx, cmds)
			if err != nil {
				return err
			}
			k := 0
			for i, l := range batch {
				if !l.Append {
					if v := out[idx[k]]; v.isError() {
						return kvServerError(v)
					} else {
						exists[i] = v.Int > 0
					}
					k++
				}
			}
			st.cur = cur
		}
		cmds = cmds[:0]
	}
	type span struct {
		line, from, to int
		key            []byte
		first          bool // the key's first part: when it fails, the key is not there
	}
	var spans []span
	for i, l := range batch {
		same := l.Append && l.DB == st.lastDB && string(l.Key) == string(st.last)
		if !same {
			st.last, st.lastDB, st.skipping = []byte(l.Key), l.DB, false
			if l.Append { // the start of this key was not in the file
				stats.fail(l.n, errors.New("a continued key without its start"))
				st.skipping = true
				continue
			}
			if l.ExpAt > 0 && l.ExpAt <= time.Now().UnixMilli() {
				stats.Expired++
				st.skipping = true
				continue
			}
			if exists[i] {
				stats.Skipped++
				st.skipping = true
				continue
			}
			stats.Keys++
		} else if st.skipping {
			continue
		}
		write, err := kvImportCmds([]byte(l.Key), l.Type, l.Value, same)
		if err != nil {
			stats.failKey(l.n, l.Key, err)
			if !same {
				stats.Keys--
			}
			st.skipping = true
			continue
		}
		sel(l.DB)
		from := len(cmds)
		if !same && !skipExisting {
			cmds = append(cmds, cmd("UNLINK", []byte(l.Key))) // replace: what was there goes
		}
		cmds = append(cmds, write...)
		if !same {
			for _, g := range l.Groups {
				if len(g) == 2 && g[0] != "" {
					cmds = append(cmds, cmd("XGROUP", "CREATE", []byte(l.Key), g[0], g[1], "MKSTREAM"))
				}
			}
			if l.ExpAt > 0 {
				cmds = append(cmds, cmd("PEXPIREAT", []byte(l.Key), l.ExpAt))
			} else if l.TTLms > 0 { // a file from before the moment was kept
				cmds = append(cmds, cmd("PEXPIRE", []byte(l.Key), l.TTLms))
			}
		}
		spans = append(spans, span{l.n, from, len(cmds), l.Key, !same})
	}
	st.cur = cur
	if len(cmds) == 0 {
		return nil
	}
	out, err := rc.Pipeline(ctx, cmds)
	if err != nil {
		return err
	}
	for _, sp := range spans {
		for _, v := range out[sp.from:sp.to] {
			if v.isError() {
				stats.failKey(sp.line, sp.key, v.err())
				if sp.first {
					stats.Keys--
				}
				break
			}
		}
	}
	for _, v := range out { // a SELECT refused would put every later write elsewhere
		if v.isError() && strings.HasPrefix(string(v.Str), "ERR DB index") {
			return kvServerError(v)
		}
	}
	return nil
}

// kvImportCmds: the commands writing one line's value.
func kvImportCmds(key []byte, typ string, value json.RawMessage, appended bool) ([][][]byte, error) {
	list := func() ([]kvBytes, error) {
		var v []kvBytes
		err := json.Unmarshal(value, &v)
		return v, err
	}
	pairs := func() ([][2]json.RawMessage, error) {
		var v [][2]json.RawMessage
		err := json.Unmarshal(value, &v)
		return v, err
	}
	var cmds [][][]byte
	switch typ {
	case "string":
		var v kvBytes
		if err := json.Unmarshal(value, &v); err != nil {
			return nil, err
		}
		if appended {
			return [][][]byte{cmd("APPEND", key, []byte(v))}, nil
		}
		return [][][]byte{cmd("SET", key, []byte(v))}, nil
	case "list", "set":
		items, err := list()
		if err != nil {
			return nil, err
		}
		name := "RPUSH"
		if typ == "set" {
			name = "SADD"
		}
		for i := 0; i < len(items); i += 500 {
			args := []any{name, key}
			for _, it := range items[i:min(i+500, len(items))] {
				args = append(args, []byte(it))
			}
			cmds = append(cmds, cmd(args...))
		}
	case "hash", "zset":
		ps, err := pairs()
		if err != nil {
			return nil, err
		}
		for i := 0; i < len(ps); i += 500 {
			args := []any{"HSET", key}
			if typ == "zset" {
				args[0] = "ZADD"
			}
			for _, pr := range ps[i:min(i+500, len(ps))] {
				var a kvBytes
				if err := json.Unmarshal(pr[0], &a); err != nil {
					return nil, err
				}
				if typ == "zset" {
					var score string
					if err := json.Unmarshal(pr[1], &score); err != nil {
						return nil, err
					}
					if _, err := strconv.ParseFloat(score, 64); err != nil {
						return nil, fmt.Errorf("score %q", score)
					}
					args = append(args, score, []byte(a))
					continue
				}
				var b kvBytes
				if err := json.Unmarshal(pr[1], &b); err != nil {
					return nil, err
				}
				args = append(args, []byte(a), []byte(b))
			}
			cmds = append(cmds, cmd(args...))
		}
	case "stream":
		var entries []struct {
			ID     string               `json:"id"`
			Fields [][2]json.RawMessage `json:"fields"`
		}
		if err := json.Unmarshal(value, &entries); err != nil {
			return nil, err
		}
		for _, e := range entries {
			if !kvStreamIDRe.MatchString(e.ID) || len(e.Fields) == 0 {
				return nil, fmt.Errorf("stream entry %q", e.ID)
			}
			args := []any{"XADD", key, e.ID}
			for _, f := range e.Fields {
				var a, b kvBytes
				if json.Unmarshal(f[0], &a) != nil || json.Unmarshal(f[1], &b) != nil {
					return nil, fmt.Errorf("stream entry %s: a field", e.ID)
				}
				args = append(args, []byte(a), []byte(b))
			}
			cmds = append(cmds, cmd(args...))
		}
	case "ReJSON-RL":
		if appended || !json.Valid(value) {
			return nil, errors.New("a JSON document")
		}
		return [][][]byte{cmd("JSON.SET", key, "$", []byte(value))}, nil
	default:
		return nil, fmt.Errorf("type %q is not in the format", typ)
	}
	return cmds, nil
}

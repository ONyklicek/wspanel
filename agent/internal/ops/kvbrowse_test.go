package ops

import (
	"bytes"
	"context"
	"encoding/base64"
	"fmt"
	"io"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// kvServer starts a real Valkey or Redis for the site's browser (skipped
// where neither is installed) and points kvAddr at it.
func kvServer(t *testing.T) (*Env, *respConn) {
	t.Helper()
	bin := ""
	for _, name := range []string{"valkey-server", "redis-server"} {
		if p, err := exec.LookPath(name); err == nil {
			bin = p
			break
		}
	}
	if bin == "" {
		t.Skip("no valkey-server or redis-server")
	}
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "kv.example.com", "framework": "laravel", "php_version": "8.3"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, valkeySet, map[string]any{"domain": "kv.example.com", "enabled": true, "maxmemory_mb": 64}); err != nil {
		t.Fatal(err)
	}
	auth, _ := os.ReadFile(filepath.Join(env.Cfg.SiteConfigDir, "valkey-auth/web_kv_example_com.conf"))
	pw := strings.TrimSpace(strings.TrimPrefix(string(auth), "requirepass "))
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	port := l.Addr().(*net.TCPAddr).Port
	l.Close()
	sockDir, err := os.MkdirTemp("/tmp", "kv")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(sockDir) })
	kvTestSocket = filepath.Join(sockDir, "kv.sock")
	srv := exec.Command(bin, "--port", strconv.Itoa(port), "--bind", "127.0.0.1", "--unixsocket", kvTestSocket, "--requirepass", pw, "--save", "", "--appendonly", "no", "--dir", t.TempDir())
	if err := srv.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = srv.Process.Kill(); _ = srv.Wait() })
	addr := net.JoinHostPort("127.0.0.1", strconv.Itoa(port))
	old := kvAddr
	kvAddr = func(*Env, siteState) string { return addr }
	t.Cleanup(func() { kvAddr = old })
	for i := 0; ; i++ {
		c, err := net.Dial("tcp", addr)
		if err == nil {
			rc := newRespConn(c)
			t.Cleanup(func() { rc.Close() })
			if _, err := kvDo(context.Background(), rc, "AUTH", pw); err != nil {
				t.Fatal(err)
			}
			return env, rc
		}
		if i > 100 {
			t.Fatal(err)
		}
		time.Sleep(50 * time.Millisecond)
	}
}

// kvTestSocket: the unix socket of the server kvServer started.
var kvTestSocket string

func kvRun(t *testing.T, rc *respConn, args ...any) respValue {
	t.Helper()
	v, err := kvDo(context.Background(), rc, args...)
	if err != nil {
		t.Fatalf("%v: %v", args, err)
	}
	return v
}

func b64(s string) string { return base64.StdEncoding.EncodeToString([]byte(s)) }

func TestKVBrowseKeysAndValues(t *testing.T) {
	env, rc := kvServer(t)
	kvRun(t, rc, "SET", "user:1:name", "Alice")
	kvRun(t, rc, "PEXPIRE", "user:1:name", 600000)
	kvRun(t, rc, "HSET", "user:1", "name", "Alice", "mail", "a@example.com")
	kvRun(t, rc, "RPUSH", "queue:default", "a", "b", "c")
	kvRun(t, rc, "SADD", "tags", "x", "y")
	kvRun(t, rc, "ZADD", "board", 10, "alice", 20, "bob")
	kvRun(t, rc, "XADD", "events", "*", "kind", "login")
	kvRun(t, rc, "SET", []byte("bin\x00\xff"), []byte{0, 1, 0xfe})
	kvRun(t, rc, "SELECT", 1)
	kvRun(t, rc, "SET", "cache:1", "v")
	kvRun(t, rc, "SELECT", 0)

	out, err := call(t, env, kvScan, map[string]any{"domain": "kv.example.com", "db": 0, "match": "user:*"})
	if err != nil {
		t.Fatal(err)
	}
	keys := out.(map[string]any)["keys"].([]map[string]any)
	if len(keys) != 2 || out.(map[string]any)["total"] != int64(7) || out.(map[string]any)["done"] != true {
		t.Fatalf("scan user:*: %v", out)
	}
	for _, k := range keys {
		if k["key"] == "user:1:name" && (k["type"] != "string" || k["ttl_ms"].(int64) <= 0) {
			t.Errorf("a string with its time to live: %v", k)
		}
	}
	// a name without a pattern is looked up, not scanned for
	out, _ = call(t, env, kvScan, map[string]any{"domain": "kv.example.com", "db": 1, "match": "cache:1"})
	if keys := out.(map[string]any)["keys"].([]map[string]any); len(keys) != 1 || keys[0]["key"] != "cache:1" {
		t.Fatalf("db 1 by name: %v", out)
	}
	out, _ = call(t, env, kvScan, map[string]any{"domain": "kv.example.com", "db": 0, "type": "zset"})
	if keys := out.(map[string]any)["keys"].([]map[string]any); len(keys) != 1 || keys[0]["key"] != "board" {
		t.Fatalf("by type: %v", out)
	}
	out, _ = call(t, env, kvScan, map[string]any{"domain": "kv.example.com", "db": 0, "match": "bin*"})
	bin := out.(map[string]any)["keys"].([]map[string]any)[0]
	if bin["key"] != `bin\x00\xff` || bin["binary"] != true || bin["id"] != base64.StdEncoding.EncodeToString([]byte("bin\x00\xff")) {
		t.Fatalf("a binary key is escaped and named by its bytes: %v", bin)
	}

	for _, c := range []struct {
		id    string
		check func(map[string]any) bool
	}{
		{"user:1", func(m map[string]any) bool {
			return m["type"] == "hash" && m["length"] == int64(2) && len(m["items"].([]map[string]any)) == 2
		}},
		{"queue:default", func(m map[string]any) bool {
			it := m["items"].([]map[string]any)
			return m["length"] == int64(3) && it[2]["index"] == int64(2) && it[2]["value"] == "c"
		}},
		{"board", func(m map[string]any) bool {
			it := m["items"].([]map[string]any)
			return it[0]["member"] == "alice" && it[0]["score"] == "10"
		}},
		{"events", func(m map[string]any) bool {
			it := m["items"].([]map[string]any)
			return len(it) == 1 && it[0]["fields"].([]map[string]any)[0]["value"] == "login"
		}},
		{"tags", func(m map[string]any) bool { return m["length"] == int64(2) }},
	} {
		out, err := call(t, env, kvKey, map[string]any{"domain": "kv.example.com", "id": b64(c.id)})
		if err != nil || !c.check(out.(map[string]any)) {
			t.Errorf("%s: %v %v", c.id, out, err)
		}
	}
	out, _ = call(t, env, kvKey, map[string]any{"domain": "kv.example.com", "id": base64.StdEncoding.EncodeToString([]byte("bin\x00\xff"))})
	if v := out.(map[string]any)["value"].(map[string]any); v["base64"] != base64.StdEncoding.EncodeToString([]byte{0, 1, 0xfe}) || v["escaped"] != `\x00\x01\xfe` {
		t.Fatalf("a binary value: %v", out)
	}
	if _, err := call(t, env, kvKey, map[string]any{"domain": "kv.example.com", "id": b64("missing")}); code(err) != protocol.CodeNotFound {
		t.Fatalf("missing key: %v", err)
	}
}

func TestKVEdits(t *testing.T) {
	env, rc := kvServer(t)
	kvRun(t, rc, "SET", "s", "old")
	kvRun(t, rc, "PEXPIRE", "s", 600000)
	kvRun(t, rc, "HSET", "h", "a", "1")
	kvRun(t, rc, "RPUSH", "l", "a", "b", "c")
	kvRun(t, rc, "SADD", "set", "x")
	kvRun(t, rc, "ZADD", "z", 1, "m")
	edit := func(p map[string]any) error {
		t.Helper()
		p["domain"] = "kv.example.com"
		_, err := call(t, env, kvEdit, p)
		return err
	}

	// a string, only while it is what was shown, keeping its time to live
	if err := edit(map[string]any{"id": b64("s"), "action": "set", "value": "new", "keep": true, "expect": kvSum([]byte("stale"))}); code(err) != protocol.CodeConflict {
		t.Fatalf("a changed value must not be overwritten: %v", err)
	}
	if err := edit(map[string]any{"id": b64("s"), "action": "set", "value": "new", "keep": true, "expect": kvSum([]byte("old"))}); err != nil {
		t.Fatal(err)
	}
	if kvRun(t, rc, "GET", "s").text() != "new" || kvRun(t, rc, "PTTL", "s").Int <= 0 {
		t.Fatal("set with KEEPTTL")
	}
	// a hash field renamed
	if err := edit(map[string]any{"id": b64("h"), "action": "hset", "field": "b", "value": "2", "old": "a", "has_old": true}); err != nil {
		t.Fatal(err)
	}
	if kvRun(t, rc, "HGET", "h", "b").text() != "2" || kvRun(t, rc, "HEXISTS", "h", "a").Int != 0 {
		t.Fatal("hset rename")
	}
	// a list element removed by index, refused when the list moved
	if err := edit(map[string]any{"id": b64("l"), "action": "lrem", "index": 1, "old": "x", "has_old": true}); code(err) != protocol.CodeConflict {
		t.Fatalf("a moved list: %v", err)
	}
	if err := edit(map[string]any{"id": b64("l"), "action": "lrem", "index": 1, "old": "b", "has_old": true}); err != nil {
		t.Fatal(err)
	}
	if got := kvRun(t, rc, "LRANGE", "l", 0, -1); len(got.Arr) != 2 || got.Arr[1].text() != "c" {
		t.Fatalf("lrem: %v", got)
	}
	// a set member replaced, a zset score changed
	if err := edit(map[string]any{"id": b64("set"), "action": "sadd", "value": "y", "old": "x", "has_old": true}); err != nil {
		t.Fatal(err)
	}
	if kvRun(t, rc, "SISMEMBER", "set", "x").Int != 0 || kvRun(t, rc, "SISMEMBER", "set", "y").Int != 1 {
		t.Fatal("sadd replace")
	}
	if err := edit(map[string]any{"id": b64("z"), "action": "zadd", "value": "m", "score": "nan-ish"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("score must be a number: %v", err)
	}
	if err := edit(map[string]any{"id": b64("z"), "action": "zadd", "value": "m", "score": "2.5"}); err != nil {
		t.Fatal(err)
	}
	if kvRun(t, rc, "ZSCORE", "z", "m").text() != "2.5" {
		t.Fatal("zadd")
	}
	// new keys, binary values, rename, expiry, delete
	if err := edit(map[string]any{"id": b64("s"), "action": "create", "type": "string", "value": "x"}); code(err) != protocol.CodeConflict {
		t.Fatalf("create over an existing key: %v", err)
	}
	if err := edit(map[string]any{"id": b64("bin"), "action": "create", "type": "string", "value": map[string]string{"base64": base64.StdEncoding.EncodeToString([]byte{0xff, 0})}, "ttl_ms": 60000}); err != nil {
		t.Fatal(err)
	}
	if !bytes.Equal(kvRun(t, rc, "GET", "bin").Str, []byte{0xff, 0}) || kvRun(t, rc, "PTTL", "bin").Int <= 0 {
		t.Fatal("binary create with ttl")
	}
	if err := edit(map[string]any{"id": b64("st"), "action": "create", "type": "stream", "fields": []map[string]string{{"field": "f", "value": "v"}}}); err != nil {
		t.Fatal(err)
	}
	if err := edit(map[string]any{"id": b64("st"), "action": "rename", "new_id": b64("s")}); code(err) != protocol.CodeConflict {
		t.Fatalf("rename onto an existing key: %v", err)
	}
	if err := edit(map[string]any{"id": b64("st"), "action": "rename", "new_id": b64("stream2")}); err != nil {
		t.Fatal(err)
	}
	if err := edit(map[string]any{"id": b64("stream2"), "action": "expire", "ttl_ms": 0}); err != nil {
		t.Fatal(err)
	}
	if err := edit(map[string]any{"id": b64("stream2"), "action": "delete"}); err != nil {
		t.Fatal(err)
	}
	if kvRun(t, rc, "EXISTS", "stream2").Int != 0 {
		t.Fatal("delete")
	}
	if err := edit(map[string]any{"id": b64("gone"), "action": "delete"}); code(err) != protocol.CodeNotFound {
		t.Fatalf("a gone key: %v", err)
	}
}

func TestKVConsole(t *testing.T) {
	for line, want := range map[string][]string{
		`SET a "b c"`:          {"SET", "a", "b c"},
		`set 'it\'s' "\x41\n"`: {"set", "it's", "A\n"},
		`  GET   k  `:          {"GET", "k"},
		`HSET h "" ''`:         {"HSET", "h", "", ""},
	} {
		args, err := kvSplitLine(line)
		if err != nil {
			t.Fatalf("%s: %v", line, err)
		}
		var got []string
		for _, a := range args {
			got = append(got, string(a))
		}
		if fmt.Sprint(got) != fmt.Sprint(want) {
			t.Errorf("%s: %q, want %q", line, got, want)
		}
	}
	for _, bad := range []string{`GET "a`, `GET "a"b`} {
		if _, err := kvSplitLine(bad); err == nil {
			t.Errorf("%s must be refused", bad)
		}
	}

	env, rc := kvServer(t)
	for _, line := range []string{"CONFIG SET dir /tmp", "module load /x.so", "MONITOR", "BLPOP q 0", "XREAD BLOCK 0 STREAMS s $", "SELECT 2", "ACL SETUSER x on", "CLIENT KILL ID 1", "MULTI"} {
		if _, err := call(t, env, kvExec, map[string]any{"domain": "kv.example.com", "line": line}); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%q must be refused: %v", line, err)
		}
	}
	run := func(db int, line string) map[string]any {
		t.Helper()
		out, err := call(t, env, kvExec, map[string]any{"domain": "kv.example.com", "db": db, "line": line})
		if err != nil {
			t.Fatalf("%s: %v", line, err)
		}
		return out.(map[string]any)
	}
	if out := run(3, `SET greeting "hello world"`); out["output"] != "OK" {
		t.Fatalf("SET: %v", out)
	}
	if kvRun(t, rc, "SELECT", 3); kvRun(t, rc, "GET", "greeting").text() != "hello world" {
		t.Fatal("the console runs in the database chosen")
	}
	kvRun(t, rc, "RPUSH", "l", "a", "b")
	if out := run(3, "LRANGE l 0 -1"); out["output"] != "1) \"a\"\n2) \"b\"" {
		t.Fatalf("LRANGE: %q", out["output"])
	}
	if out := run(3, "CONFIG GET maxmemory-policy"); !strings.Contains(out["output"].(string), "maxmemory-policy") {
		t.Fatalf("CONFIG GET: %v", out)
	}
	if out := run(3, "INCR greeting"); out["error"] != true || !strings.HasPrefix(out["output"].(string), "(error) ") {
		t.Fatalf("a server error is output: %v", out)
	}
	if out := run(3, "GET nothing"); out["output"] != "(nil)" {
		t.Fatalf("nil: %v", out)
	}
}

func TestKVExportImportRoundTrip(t *testing.T) {
	env, rc := kvServer(t)
	big := strings.Repeat("0123456789", kvChunkBytes/10+5000) // more than a part
	kvRun(t, rc, "SET", "big", big)
	kvRun(t, rc, "SET", []byte("b\xff"), []byte{0, 0xff})
	kvRun(t, rc, "PEXPIRE", []byte("b\xff"), 600000)
	for i := 0; i < kvChunkItems+10; i++ {
		kvRun(t, rc, "HSET", "h", "f"+strconv.Itoa(i), i)
		kvRun(t, rc, "RPUSH", "l", i)
	}
	kvRun(t, rc, "SADD", "s", "a", "b")
	kvRun(t, rc, "ZADD", "z", 1.5, "a", -2, "b")
	kvRun(t, rc, "XADD", "x", "1-1", "f", "v")
	kvRun(t, rc, "XGROUP", "CREATE", "x", "workers", "0")
	kvRun(t, rc, "SELECT", 2)
	kvRun(t, rc, "SET", "other-db", "yes")

	out, err := call(t, env, kvExport, map[string]any{"domain": "kv.example.com", "db": -1})
	if err != nil {
		t.Fatal(err)
	}
	m := out.(map[string]any)
	if m["keys"] != int64(8) || !strings.HasPrefix(m["path"].(string), "/valkey-export/kv.example.com-valkey-all-") {
		t.Fatalf("export: %v", m)
	}
	var dump string
	for _, c := range env.Exec.(*executor.DryRun).Calls() {
		if c.Name == "setpriv" && strings.HasSuffix(c.String(), ".jsonl.part") {
			dump = c.Stdin
		}
	}
	if !strings.Contains(strings.SplitN(dump, "\n", 2)[0], `"wspanel_kv_export":1`) {
		t.Fatalf("the export is written as the site user:\n%.300s", dump)
	}
	kvRun(t, rc, "FLUSHALL")

	up := "up-" + strings.Repeat("ab", 16)
	if err := os.MkdirAll(env.Cfg.ArtifactDir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(env.Cfg.ArtifactDir, up), []byte(dump), 0o600); err != nil {
		t.Fatal(err)
	}
	out, err = call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "upload": up, "format": "json"})
	if err != nil {
		t.Fatal(err)
	}
	if r := out.(map[string]any); r["keys"] != int64(8) || r["errors"] != int64(0) {
		t.Fatalf("import: %v", r)
	}
	kvRun(t, rc, "SELECT", 0)
	if kvRun(t, rc, "GET", "big").text() != big || !bytes.Equal(kvRun(t, rc, "GET", []byte("b\xff")).Str, []byte{0, 0xff}) || kvRun(t, rc, "PTTL", []byte("b\xff")).Int <= 0 {
		t.Fatal("strings, binary, ttl")
	}
	if kvRun(t, rc, "HLEN", "h").Int != int64(kvChunkItems+10) || kvRun(t, rc, "LINDEX", "l", kvChunkItems+9).text() != strconv.Itoa(kvChunkItems+9) {
		t.Fatal("hash and list in parts")
	}
	if kvRun(t, rc, "ZSCORE", "z", "b").text() != "-2" || kvRun(t, rc, "SCARD", "s").Int != 2 {
		t.Fatal("zset, set")
	}
	if g := kvRun(t, rc, "XINFO", "GROUPS", "x"); len(g.Arr) != 1 || kvRun(t, rc, "XLEN", "x").Int != 1 {
		t.Fatalf("stream with its group: %v", g)
	}
	kvRun(t, rc, "SELECT", 2)
	if kvRun(t, rc, "GET", "other-db").text() != "yes" {
		t.Fatal("each key back into its database")
	}
	if fsx.Exists(filepath.Join(env.Cfg.ArtifactDir, up)) {
		t.Error("the upload is removed after the import")
	}
	// Once more, keeping what is there: every key is skipped, nothing written twice.
	kvRun(t, rc, "SELECT", 0)
	kvRun(t, rc, "SET", "big", "changed")
	if err := os.WriteFile(filepath.Join(env.Cfg.ArtifactDir, up), []byte(dump), 0o600); err != nil {
		t.Fatal(err)
	}
	out, err = call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "upload": up, "format": "json", "mode": "skip"})
	if r := out.(map[string]any); err != nil || r["keys"] != int64(0) || r["skipped"] != int64(8) || r["errors"] != int64(0) {
		t.Fatalf("skip mode: %v %v", out, err)
	}
	if kvRun(t, rc, "GET", "big").text() != "changed" || kvRun(t, rc, "HLEN", "h").Int != int64(kvChunkItems+10) {
		t.Fatal("skip mode keeps the keys as they are")
	}

	// a command file, and skip mode
	cmds := "# a dump\nSELECT 4\nSET a 1\nRPUSH q x y\nCONFIG SET dir /tmp\nINCR q\n"
	if err := os.WriteFile(filepath.Join(env.Cfg.ArtifactDir, up), []byte(cmds), 0o600); err != nil {
		t.Fatal(err)
	}
	out, err = call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": 0, "upload": up, "format": "commands"})
	if err != nil {
		t.Fatal(err)
	}
	if r := out.(map[string]any); r["commands"] != int64(4) || r["errors"] != int64(2) {
		t.Fatalf("commands: %v", r)
	}
	kvRun(t, rc, "SELECT", 4)
	if kvRun(t, rc, "LLEN", "q").Int != 2 {
		t.Fatal("SELECT in a command file")
	}
}

func TestKVAnalyzeAndBulk(t *testing.T) {
	env, rc := kvServer(t)
	for i := 0; i < 50; i++ {
		kvRun(t, rc, "SET", "cache:page:"+strconv.Itoa(i), strings.Repeat("x", 100))
	}
	kvRun(t, rc, "SET", "session:abc", strings.Repeat("y", 50000))
	kvRun(t, rc, "HSET", "user:1", "a", "b")
	out, err := call(t, env, kvAnalyze, map[string]any{"domain": "kv.example.com", "db": -1})
	if err != nil {
		t.Fatal(err)
	}
	m := out.(map[string]any)
	if m["keys"] != int64(52) || m["without_ttl"] != int64(52) {
		t.Fatalf("analyze: %v", m)
	}
	if b := m["biggest"].([]map[string]any); b[0]["key"] != "session:abc" {
		t.Fatalf("the biggest key first: %v", b[0])
	}
	if p := m["prefixes"].([]map[string]any); p[0]["prefix"] != "cache:*" || p[0]["count"] != int64(50) {
		t.Fatalf("namespaces: %v", p)
	}

	out, err = call(t, env, kvBulk, map[string]any{"domain": "kv.example.com", "match": "cache:*", "action": "expire", "ttl_ms": 60000})
	if err != nil || out.(map[string]any)["changed"] != int64(50) {
		t.Fatalf("bulk expire: %v %v", out, err)
	}
	out, err = call(t, env, kvBulk, map[string]any{"domain": "kv.example.com", "match": "*", "type": "string", "action": "delete"})
	if err != nil || out.(map[string]any)["changed"] != int64(51) {
		t.Fatalf("bulk delete by type: %v %v", out, err)
	}
	if kvRun(t, rc, "DBSIZE").Int != 1 {
		t.Fatal("only the hash stays")
	}
	if _, err := call(t, env, kvBulk, map[string]any{"domain": "kv.example.com", "action": "delete"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("a pattern is required: %v", err)
	}
}

// On the mirror's standby the site's own server does not run: the browser
// reads the replica through its socket, and only when the server at the
// other end runs as the site user.
func TestKVStandbyReadsTheReplicaSocket(t *testing.T) {
	env, rc := kvServer(t)
	kvRun(t, rc, "SET", "greeting", "from-replica")
	oldAddr, oldSock, oldUID, oldPeer := kvAddr, kvReplicaSocket, kvSiteUID, kvPeerUID
	t.Cleanup(func() { kvAddr, kvReplicaSocket, kvSiteUID, kvPeerUID = oldAddr, oldSock, oldUID, oldPeer })
	kvAddr = func(*Env, siteState) string { return "127.0.0.1:1" } // nothing listens: the site's server is not here
	kvReplicaSocket = func(*Env, string, string) string { return kvTestSocket }
	kvSiteUID = func(string) (int, bool) { return 1500, true }
	peer := uint32(1500)
	kvPeerUID = func(net.Conn) (uint32, error) { return peer, nil }
	get := func() (any, error) {
		return call(t, env, kvExec, map[string]any{"domain": "kv.example.com", "line": "GET greeting"})
	}

	if _, err := get(); code(err) != protocol.CodeConflict {
		t.Fatalf("without a replica it is not running: %v", err)
	}
	unitFile, _, _, _ := kvReplicaPaths(env, "web_kv_example_com")
	if err := os.WriteFile(unitFile, []byte("[Unit]\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	// The standby has no credential file of the site: the replica's config holds the password.
	auth := filepath.Join(env.Cfg.SiteConfigDir, "valkey-auth/web_kv_example_com.conf")
	pw, _ := os.ReadFile(auth)
	conf := filepath.Join(t.TempDir(), "replica.conf")
	if err := os.WriteFile(conf, []byte("replicaof 127.0.0.1 17400\nmasterauth x\n"+strings.TrimSpace(string(pw))+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	_ = os.Chmod(auth, 0o600)
	if err := os.Remove(auth); err != nil {
		t.Fatal(err)
	}
	oldConf := kvReplicaConf
	kvReplicaConf = func(*Env, string) string { return conf }
	t.Cleanup(func() { kvReplicaConf = oldConf })
	// Nor its state: the primary's sites are in the standby's copy of the primary's state.
	st, _, err := loadSite(env, "kv.example.com")
	if err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(siteStatePath(env.Cfg, "kv.example.com")); err != nil {
		t.Fatal(err)
	}
	for _, v := range env.Cfg.PHPVersions { // the standby has no pool of the primary's site
		_ = os.Remove(filepath.Join(config.ForVersion(env.Cfg.FPMPoolDir, v), "web_kv_example_com.conf"))
	}
	if _, _, err := loadSite(env, "kv.example.com"); err == nil {
		t.Fatal("the site must not load as a site of this node")
	}
	oldSnap := kvSnapshotSites
	kvSnapshotSites = func(*Env) ([]siteState, error) { return []siteState{st}, nil }
	t.Cleanup(func() { kvSnapshotSites = oldSnap })
	out, err := get()
	if err != nil || out.(map[string]any)["output"] != `"from-replica"` {
		t.Fatalf("the replica answers: %v %v", out, err)
	}
	peer = 1501 // another site's server behind a planted link
	if _, err := get(); code(err) != protocol.CodeConflict {
		t.Fatalf("a socket of another user must be refused: %v", err)
	}
}

// A reply of many small elements is refused before it fills the agent's
// memory: an element costs its place in memory, not only its bytes.
func TestKVReplyBudgetCountsElements(t *testing.T) {
	env, rc := kvServer(t)
	var cmds [][][]byte
	for i := 0; i < 3000; i++ {
		args := []any{"SADD", "many"}
		for j := 0; j < 200; j++ {
			args = append(args, strconv.Itoa(i*200+j))
		}
		cmds = append(cmds, cmd(args...))
	}
	if _, err := rc.Pipeline(context.Background(), cmds); err != nil {
		t.Fatal(err)
	}
	// 600 000 members of a few bytes each: under 6 MB of bytes, over 40 MB of elements.
	_, err := call(t, env, kvExec, map[string]any{"domain": "kv.example.com", "line": "SMEMBERS many"})
	if err == nil || !strings.Contains(err.Error(), "larger than") {
		t.Fatalf("a reply of 600 000 elements must be refused: %v", err)
	}
	out, err := call(t, env, kvExec, map[string]any{"domain": "kv.example.com", "line": "SCARD many"})
	if err != nil || out.(map[string]any)["output"] != "(integer) 600000" {
		t.Fatalf("%v %v", out, err)
	}
}

// kvExtraServer starts another real server (for a migration's source) on
// 127.0.0.1 with its data in dir; it returns its port and a connection.
func kvExtraServer(t *testing.T, dir string, args ...string) (int, *respConn) {
	t.Helper()
	bin, err := exec.LookPath("valkey-server")
	if err != nil {
		if bin, err = exec.LookPath("redis-server"); err != nil {
			t.Skip("no valkey-server or redis-server")
		}
	}
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	port := l.Addr().(*net.TCPAddr).Port
	l.Close()
	srv := exec.Command(bin, append([]string{"--port", strconv.Itoa(port), "--bind", "127.0.0.1", "--save", "", "--appendonly", "no", "--dir", dir}, args...)...)
	if err := srv.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = srv.Process.Kill(); _ = srv.Wait() })
	for i := 0; ; i++ {
		c, err := net.Dial("tcp", net.JoinHostPort("127.0.0.1", strconv.Itoa(port)))
		if err == nil {
			rc := newRespConn(c)
			t.Cleanup(func() { rc.Close() })
			return port, rc
		}
		if i > 100 {
			t.Fatal(err)
		}
		time.Sleep(50 * time.Millisecond)
	}
}

func kvUpload(t *testing.T, env *Env, data []byte) string {
	t.Helper()
	up := "up-" + strings.Repeat("cd", 16)
	if err := os.MkdirAll(env.Cfg.ArtifactDir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(env.Cfg.ArtifactDir, up), data, 0o600); err != nil {
		t.Fatal(err)
	}
	return up
}

// A compressed export loads as it is (told by its bytes), and a key keeps
// the moment it expires: one whose moment passed on the way is not written.
func TestKVCompressedExportKeepsTheMomentToExpire(t *testing.T) {
	env, rc := kvServer(t)
	kvRun(t, rc, "SET", "session:1", "a")
	kvRun(t, rc, "PEXPIRE", "session:1", 3_600_000)
	kvRun(t, rc, "SET", "keep", "b")
	out, err := call(t, env, kvExport, map[string]any{"domain": "kv.example.com", "db": -1, "compress": true})
	if err != nil {
		t.Fatal(err)
	}
	if p := out.(map[string]any)["path"].(string); !strings.HasSuffix(p, ".jsonl.gz") {
		t.Fatalf("a compressed export: %v", p)
	}
	var packed []byte
	for _, c := range env.Exec.(*executor.DryRun).Calls() {
		if c.Name == "setpriv" && strings.HasSuffix(c.String(), ".jsonl.gz.part") {
			packed = []byte(c.Stdin)
		}
	}
	if len(packed) < 2 || packed[0] != 0x1f || packed[1] != 0x8b {
		t.Fatal("the file is gzip")
	}
	kvRun(t, rc, "FLUSHALL")
	out, err = call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "upload": kvUpload(t, env, packed)})
	if err != nil {
		t.Fatal(err)
	}
	if r := out.(map[string]any); r["keys"] != int64(2) || r["format"] != "json" {
		t.Fatalf("import: %v", r)
	}
	if ttl := kvRun(t, rc, "PTTL", "session:1").Int; ttl < 3_500_000 || ttl > 3_600_000 {
		t.Fatalf("the time to live: %d", ttl)
	}

	past, future := time.Now().Add(-time.Minute).UnixMilli(), time.Now().Add(time.Hour).UnixMilli()
	file := fmt.Sprintf(`{"wspanel_kv_export":1}
{"db":0,"key":"gone","type":"string","ttl_ms":600000,"expire_at_ms":%d,"value":"x"}
{"db":0,"key":"later","type":"string","ttl_ms":5000,"expire_at_ms":%d,"value":"y"}
{"db":0,"key":"old-file","type":"string","ttl_ms":5000,"value":"z"}
{"db":0,"key":"bad-stream","type":"stream","ttl_ms":-1,"value":[{"id":"0-0","fields":[["a","b"]]}]}
`, past, future)
	out, err = call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "upload": kvUpload(t, env, []byte(file))})
	if r := out.(map[string]any); err != nil || r["keys"] != int64(2) || r["expired"] != int64(1) || r["errors"] != int64(1) ||
		!strings.HasPrefix(r["error_samples"].([]string)[0], "line 5: ") {
		t.Fatalf("expired on the way: %v %v", out, err)
	}
	if kvRun(t, rc, "EXISTS", "gone").Int != 0 || kvRun(t, rc, "PTTL", "later").Int < 3_500_000 {
		t.Fatal("the moment is kept, not the time left")
	}
	if ttl := kvRun(t, rc, "PTTL", "old-file").Int; ttl <= 0 || ttl > 5000 {
		t.Fatalf("a file without the moment keeps the time left: %d", ttl)
	}
	// a format asked for must be what the file is
	if _, err := call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "format": "rdb", "upload": kvUpload(t, env, []byte(file))}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("not a snapshot: %v", err)
	}
}

func TestKVMigrateFromAnotherServer(t *testing.T) {
	env, rc := kvServer(t)
	port, src := kvExtraServer(t, t.TempDir(), "--requirepass", "old-secret")
	kvRun(t, src, "AUTH", "old-secret")
	kvRun(t, src, "HSET", "user:1", "name", "Alice")
	kvRun(t, src, "SET", "cache:1", "x")
	kvRun(t, src, "PEXPIRE", "cache:1", 600000)
	kvRun(t, src, "SELECT", 3)
	kvRun(t, src, "RPUSH", "queue", "a", "b")
	kvRun(t, rc, "HSET", "user:1", "name", "Bob") // the target's own: kept in skip mode
	migrate := func(p map[string]any) (map[string]any, error) {
		base := map[string]any{"domain": "kv.example.com", "host": "127.0.0.1", "port": port, "password": "old-secret", "db": -1, "allow_local": true}
		for k, v := range p {
			base[k] = v
		}
		out, err := call(t, env, kvMigrate, base)
		if err != nil {
			return nil, err
		}
		return out.(map[string]any), nil
	}

	if _, err := migrate(map[string]any{"password": "wrong"}); code(err) != protocol.CodeConflict || !strings.Contains(err.Error(), "WRONGPASS") && !strings.Contains(err.Error(), "invalid password") {
		t.Fatalf("a wrong password: %v", err)
	}
	r, err := migrate(map[string]any{"mode": "skip"})
	if err != nil || r["keys"] != int64(2) || r["skipped"] != int64(1) || r["source"] != fmt.Sprintf("127.0.0.1:%d", port) {
		t.Fatalf("skip mode: %v %v", r, err)
	}
	if kvRun(t, rc, "HGET", "user:1", "name").text() != "Bob" || kvRun(t, rc, "PTTL", "cache:1").Int <= 0 {
		t.Fatal("kept, and the time to live comes along")
	}
	kvRun(t, rc, "SELECT", 3)
	if kvRun(t, rc, "LRANGE", "queue", 0, -1).Arr[1].text() != "b" {
		t.Fatal("each key into the same database")
	}
	if r, err = migrate(nil); err != nil || r["keys"] != int64(3) {
		t.Fatalf("replace: %v %v", r, err)
	}
	kvRun(t, rc, "SELECT", 0)
	if kvRun(t, rc, "HGET", "user:1", "name").text() != "Alice" {
		t.Fatal("replaced")
	}
	// one database only, by pattern
	kvRun(t, rc, "FLUSHALL")
	if r, err = migrate(map[string]any{"db": 0, "match": "user:*"}); err != nil || r["keys"] != int64(1) {
		t.Fatalf("db and pattern: %v %v", r, err)
	}

	// a target smaller than the data throws keys out as they come: the result says so
	var seed [][][]byte
	for i := 0; i < 20000; i++ {
		seed = append(seed, cmd("SET", "blob:"+strconv.Itoa(i), strings.Repeat("x", 1024)))
	}
	kvRun(t, src, "SELECT", 0)
	if _, err := src.Pipeline(context.Background(), seed); err != nil {
		t.Fatal(err)
	}
	kvRun(t, rc, "CONFIG", "SET", "maxmemory-policy", "allkeys-lru")
	kvRun(t, rc, "CONFIG", "SET", "maxmemory", "4mb")
	if r, err = migrate(map[string]any{"db": 0, "match": "blob:*"}); err != nil || r["evicted"].(int64) == 0 || r["maxmemory"] != int64(4<<20) {
		t.Fatalf("evictions are reported: %v %v", r, err)
	}
	kvRun(t, rc, "CONFIG", "SET", "maxmemory", "0")

	ownPort := strings.TrimPrefix(kvAddr(env, siteState{}), "127.0.0.1:")
	own, _ := strconv.Atoi(ownPort)
	if _, err := migrate(map[string]any{"port": own}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("the site's own server is not a source: %v", err)
	}
	for _, host := range []string{"127.0.0.1", "localhost", "10.0.0.5", "192.168.1.10", "169.254.169.254", "::1", "0.0.0.0"} {
		if _, err := migrate(map[string]any{"host": host, "allow_local": false}); code(err) != protocol.CodeForbidden {
			t.Fatalf("%s: a local or private address only when the panel allows it: %v", host, err)
		}
	}
	if _, err := migrate(map[string]any{"host": "bad host;"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("a host name: %v", err)
	}
	if _, err := migrate(map[string]any{"host": "", "from": "kv.example.com"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("not from itself: %v", err)
	}
	if _, err := migrate(map[string]any{"host": "127.0.0.1", "port": 1}); code(err) != protocol.CodeConflict {
		t.Fatalf("nothing listens: %v", err)
	}
}

func TestKVMigrateFromAnotherSite(t *testing.T) {
	env, rc := kvServer(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "old.example.com", "framework": "laravel", "php_version": "8.3"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, valkeySet, map[string]any{"domain": "old.example.com", "enabled": true, "maxmemory_mb": 64}); err != nil {
		t.Fatal(err)
	}
	auth, _ := os.ReadFile(filepath.Join(env.Cfg.SiteConfigDir, "valkey-auth/web_old_example_com.conf"))
	port, src := kvExtraServer(t, t.TempDir(), "--requirepass", strings.TrimSpace(strings.TrimPrefix(string(auth), "requirepass ")))
	kvRun(t, src, "AUTH", strings.TrimSpace(strings.TrimPrefix(string(auth), "requirepass ")))
	kvRun(t, src, "SADD", "tags", "a", "b", "c")
	target := kvAddr(env, siteState{})
	old := kvAddr
	kvAddr = func(env *Env, st siteState) string {
		if st.Domain == "old.example.com" {
			return fmt.Sprintf("127.0.0.1:%d", port)
		}
		return target
	}
	t.Cleanup(func() { kvAddr = old })
	out, err := call(t, env, kvMigrate, map[string]any{"domain": "kv.example.com", "from": "old.example.com", "db": -1})
	if err != nil || out.(map[string]any)["keys"] != int64(1) || out.(map[string]any)["source"] != "old.example.com" {
		t.Fatalf("from a site: %v %v", out, err)
	}
	if kvRun(t, rc, "SCARD", "tags").Int != 3 {
		t.Fatal("the set came over")
	}
	if _, err := call(t, env, kvMigrate, map[string]any{"domain": "kv.example.com", "from": "nope.example.com", "db": -1}); err == nil {
		t.Fatal("an unknown site")
	}
}

// An RDB snapshot (another server's dump.rdb) is read by a throwaway server
// as the site user and copied key by key; one no installed server reads is refused.
func TestKVImportRDBSnapshot(t *testing.T) {
	env, rc := kvServer(t)
	srcDir, err := os.MkdirTemp("/tmp", "kvrdb")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(srcDir) })
	_, src := kvExtraServer(t, srcDir)
	kvRun(t, src, "SET", "page:1", "<html>")
	kvRun(t, src, "PEXPIRE", "page:1", 600000)
	kvRun(t, src, "ZADD", "board", 1, "a")
	kvRun(t, src, "SELECT", 5)
	kvRun(t, src, "SET", "five", "5")
	kvRun(t, src, "SAVE")
	snapshot, err := os.ReadFile(filepath.Join(srcDir, "dump.rdb"))
	if err != nil {
		t.Fatal(err)
	}

	bin, _ := exec.LookPath("valkey-server")
	if bin == "" {
		bin, _ = exec.LookPath("redis-server")
	}
	env.Cfg.ValkeyServerBin, env.Cfg.RedisServerBin = bin, filepath.Join(t.TempDir(), "none")
	oldDir, oldWrite, oldSpawn, oldUID, oldPeer := kvTempDir, kvWriteAs, kvSpawn, kvSiteUID, kvPeerUID
	t.Cleanup(func() {
		kvTempDir, kvWriteAs, kvSpawn, kvSiteUID, kvPeerUID = oldDir, oldWrite, oldSpawn, oldUID, oldPeer
	})
	var tmp string
	kvTempDir = func(context.Context, *Env, siteLayout) (string, func(), error) {
		d, err := os.MkdirTemp("/tmp", "kvimp") // a unix socket's path is short
		tmp = d
		return d, func() { os.RemoveAll(d) }, err
	}
	kvWriteAs = func(_ context.Context, _ *Env, _ string, r io.Reader, path string) error {
		f, err := os.Create(path)
		if err != nil {
			return err
		}
		defer f.Close()
		_, err = io.Copy(f, r)
		return err
	}
	var spawned []string
	kvSpawn = func(ctx context.Context, _ *Env, user string, out io.Writer, bin string, args ...string) error {
		spawned = append(spawned, user+" "+bin+" "+strings.Join(args, " "))
		c := exec.CommandContext(ctx, bin, args...)
		c.Stdout, c.Stderr = out, out
		return c.Run()
	}
	kvSiteUID = func(string) (int, bool) { return 1500, true }
	kvPeerUID = func(net.Conn) (uint32, error) { return 1500, nil }

	kvRun(t, rc, "SET", "page:1", "mine")
	out, err := call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "mode": "skip", "upload": kvUpload(t, env, snapshot)})
	if err != nil {
		t.Fatal(err)
	}
	if r := out.(map[string]any); r["format"] != "rdb" || r["keys"] != int64(2) || r["skipped"] != int64(1) {
		t.Fatalf("rdb: %v", r)
	}
	if len(spawned) != 1 || !strings.HasPrefix(spawned[0], "web_kv_example_com ") || !strings.Contains(spawned[0], "--port 0") || !strings.Contains(spawned[0], `--save  `) {
		t.Fatalf("a throwaway server as the site user, saving nothing, on no port: %v", spawned)
	}
	if fsx.Exists(tmp) {
		t.Error("the throwaway server's directory goes")
	}
	kvRun(t, rc, "SELECT", 5)
	if kvRun(t, rc, "GET", "five").text() != "5" {
		t.Fatal("each key into its database")
	}

	// a snapshot of a version no installed server reads
	bad := append([]byte("REDIS0099"), bytes.Repeat([]byte{0}, 64)...)
	_, err = call(t, env, kvImport, map[string]any{"domain": "kv.example.com", "db": -1, "upload": kvUpload(t, env, bad)})
	if code(err) != protocol.CodeInvalidParams || !strings.Contains(err.Error(), "the snapshot cannot be read: Valkey: ") {
		t.Fatalf("unreadable: %v", err)
	}
}

// A server announcing an absurd length (another server, in a migration)
// is refused, not trusted with arithmetic that could wrap around.
func TestRespRefusesHugeLengths(t *testing.T) {
	for _, reply := range []string{"$9223372036854775807\r\n", "*9223372036854775807\r\n", "*4611686018427387904\r\n", "$33554431\r\n"} {
		a, b := net.Pipe()
		go func() { _, _ = b.Write([]byte(reply)); b.Close() }()
		budget := respMaxReply
		if _, err := newRespConn(a).read(&budget, 0); err != errReplyTooLarge {
			t.Errorf("%q: %v", reply, err)
		}
		a.Close()
	}
}

func TestKVPublicIP(t *testing.T) {
	for ip, want := range map[string]bool{
		"203.0.114.7": true, "8.8.8.8": true, "2a00:1450:4001::1": true,
		"127.0.0.1": false, "10.1.2.3": false, "172.16.0.1": false, "192.168.0.1": false, "169.254.169.254": false,
		"100.64.0.1": false, "0.1.2.3": false, "198.18.0.1": false, "240.0.0.1": false, "255.255.255.255": false,
		"::1": false, "fe80::1": false, "fd00::1": false, "::ffff:127.0.0.1": false, "::ffff:10.0.0.1": false,
		"64:ff9b::a00:1": false, "2002:a00:1::1": false, "2001:db8::1": false, "224.0.0.1": false,
	} {
		if got := kvPublicIP(net.ParseIP(ip)); got != want {
			t.Errorf("%s: %v, want %v", ip, got, want)
		}
	}
}

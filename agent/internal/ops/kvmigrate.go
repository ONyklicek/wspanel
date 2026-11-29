package ops

import (
	"bufio"
	"context"
	"crypto/rand"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Moving data into a site's server from elsewhere: a key at a time, read
// by type and written by type (the export's own format, streamed from one
// connection to the other), so it goes between Valkey and Redis of any
// version alike, which DUMP/RESTORE and an RDB file do not:
//   - kv.migrate: from another site on this server, or from another server
//     (the old host, a managed Redis) by address and password;
//   - kv.import of an RDB snapshot: a throwaway server, run as the site user
//     on the file, is the source (the site's own binary, or the other one
//     installed when that one cannot read the file's version).

type kvExportStats struct {
	Keys    int64            `json:"keys"`
	Skipped int64            `json:"skipped"`
	Types   map[string]int64 `json:"skipped_types"`
}

// kvExportHeader: the first line of an export.
func kvExportHeader(ctx context.Context, rc *respConn, server, domain, match, typ string) map[string]any {
	version := ""
	if v, err := kvDo(ctx, rc, "INFO", "server"); err == nil {
		s := kvParseInfo(string(v.Str))["server"]
		version = s["valkey_version"]
		if version == "" {
			version = s["redis_version"]
		}
	}
	return map[string]any{"wspanel_kv_export": 1, "server": server, "version": version, "domain": domain,
		"created": time.Now().UTC().Format(time.RFC3339), "match": match, "type": typ}
}

// kvWriteExport writes the header and every key of the databases.
func kvWriteExport(ctx context.Context, rc *respConn, out io.Writer, header map[string]any, dbs []int, match, typ string) (kvExportStats, error) {
	stats := kvExportStats{Types: map[string]int64{}}
	w := bufio.NewWriterSize(out, 1<<20)
	enc := json.NewEncoder(w)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(header); err != nil {
		return stats, err
	}
	for _, db := range dbs {
		if _, err := kvDo(ctx, rc, "SELECT", db); err != nil {
			return stats, err
		}
		err := kvEachBatch(ctx, rc, match, typ, func(batch [][]byte) error {
			return kvExportBatch(ctx, rc, enc, db, batch, &stats.Keys, &stats.Skipped, stats.Types)
		})
		if err != nil {
			return stats, err
		}
	}
	return stats, w.Flush()
}

// kvCopy streams the keys of src's databases into dst: an export read by
// the import as it is written, a batch at a time on either side.
func kvCopy(ctx context.Context, src, dst *respConn, header map[string]any, dbs []int, match, typ string, intoDB int, skip bool, stats *kvImportStats) (kvExportStats, error) {
	pr, pw := io.Pipe()
	var es kvExportStats
	produced := make(chan error, 1)
	go func() {
		var err error
		es, err = kvWriteExport(ctx, src, pw, header, dbs, match, typ)
		pw.CloseWithError(err)
		produced <- err
	}()
	err := kvImportJSON(ctx, dst, bufio.NewReaderSize(pr, 1<<20), intoDB, skip, stats)
	_ = pr.CloseWithError(errors.New("copy stopped")) // the reading side failed: the writer stops too
	if perr := <-produced; perr != nil && !strings.Contains(perr.Error(), "copy stopped") {
		return es, perr
	}
	return es, err
}

// --- kv.migrate ---

func kvMigrate(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain   string `json:"domain"`
		From     string `json:"from"`     // another site on this server
		Host     string `json:"host"`     // or another server
		Port     int    `json:"port"`     // 6379 when not given
		TLS      bool   `json:"tls"`      //
		Insecure bool   `json:"insecure"` // TLS without checking the certificate
		User     string `json:"user"`     // ACL user (none: the default user)
		Password string `json:"password"` //
		// AllowLocal: a loopback, private or link-local address (this server's
		// other services, the LAN); the panel allows it only to the administrator.
		AllowLocal bool   `json:"allow_local"`
		DB         int    `json:"db"` // -1: every database, each key into the same one
		Match      string `json:"match"`
		Type       string `json:"type"`
		Mode       string `json:"mode"` // replace (default) or skip existing keys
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
	if (p.From == "") == (p.Host == "") {
		return nil, protocol.Invalid("from or host: one of them")
	}
	if p.DB < -1 || p.DB >= kvDatabases {
		return nil, protocol.Invalid(fmt.Sprintf("db: 0-%d, or -1", kvDatabases-1))
	}
	if err := kvCheckFilter(p.Match, p.Type); err != nil {
		return nil, err
	}
	dst, st, _, err := kvOpen(ctx, env, p.Domain, 0)
	if err != nil {
		return nil, err
	}
	defer dst.Close()

	var src *respConn
	source := p.From
	server := ""
	if p.From != "" {
		if p.From == p.Domain {
			return nil, protocol.Invalid("from: another site than this one")
		}
		var sst siteState
		if src, sst, _, err = kvOpen(ctx, env, p.From, 0); err != nil {
			return nil, err
		}
		server = sst.Valkey.server()
	} else {
		if p.Port == 0 {
			p.Port = 6379
		}
		ip, err := kvResolveRemote(ctx, env, st, p.Host, p.Port, p.AllowLocal)
		if err != nil {
			return nil, err
		}
		if src, err = kvDialRemote(ctx, p.Host, ip, p.Port, p.TLS, p.Insecure, p.User, p.Password); err != nil {
			return nil, err
		}
		source = net.JoinHostPort(p.Host, strconv.Itoa(p.Port))
	}
	defer src.Close()
	dbs, err := kvDatabasesOf(ctx, src, p.DB)
	if err != nil {
		return nil, err
	}
	stats := &kvImportStats{Samples: []string{}, ByKey: true}
	out := map[string]any{}
	var es kvExportStats
	err = kvCountEvictions(ctx, dst, out, stats, func() error {
		var err error
		es, err = kvCopy(ctx, src, dst, kvExportHeader(ctx, src, server, p.From, p.Match, p.Type), dbs, p.Match, p.Type, -1, p.Mode == "skip", stats)
		return err
	})
	if err != nil {
		return nil, err
	}
	for k, v := range stats.out() {
		out[k] = v
	}
	out["domain"], out["source"], out["skipped_types"] = p.Domain, source, es.Types
	out["unreadable"] = es.Skipped // keys of a type the export does not know
	return out, nil
}

var kvHostRe = regexp.MustCompile(`^[A-Za-z0-9]([A-Za-z0-9-]{0,62})(\.[A-Za-z0-9]([A-Za-z0-9-]{0,62}))*\.?$`)

// kvResolveRemote: the address to dial, resolved once (the connection goes
// to this IP, so a second answer of the name cannot point elsewhere). Not the
// site's own server (a copy onto itself would replace each key by itself as
// it reads them); a local or private address only when allowed.
func kvResolveRemote(ctx context.Context, env *Env, st siteState, host string, port int, allowLocal bool) (net.IP, error) {
	if !kvHostRe.MatchString(host) && net.ParseIP(host) == nil {
		return nil, protocol.Invalid("host: a host name or an IP address")
	}
	if port < 1 || port > 65535 {
		return nil, protocol.Invalid("port: 1-65535")
	}
	ip := net.ParseIP(host)
	if ip == nil {
		rctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		ips, err := net.DefaultResolver.LookupIP(rctx, "ip", host)
		cancel()
		if err != nil || len(ips) == 0 {
			return nil, protocol.Conflict("cannot reach " + net.JoinHostPort(host, strconv.Itoa(port)) + ": the name does not resolve")
		}
		ip = ips[0]
	}
	if ip.IsLoopback() && strings.HasSuffix(kvAddr(env, st), ":"+strconv.Itoa(port)) {
		return nil, protocol.Invalid("host: that is this site's own server")
	}
	if !allowLocal && !kvPublicIP(ip) {
		return nil, protocol.Forbidden("host: a local or private address, which only the administrator may use")
	}
	return ip, nil
}

// kvSpecialNets: address ranges that are not another server on the
// internet (shared NAT, benchmarking, documentation, reserved, NAT64, 6to4
// and Teredo, which carry an IPv4 address of any kind inside).
var kvSpecialNets = func() []*net.IPNet {
	var nets []*net.IPNet
	for _, cidr := range []string{"0.0.0.0/8", "100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "198.18.0.0/15", "198.51.100.0/24",
		"203.0.113.0/24", "240.0.0.0/4", "64:ff9b::/96", "64:ff9b:1::/48", "2001::/32", "2001:db8::/32", "2002::/16", "100::/64"} {
		_, n, _ := net.ParseCIDR(cidr)
		nets = append(nets, n)
	}
	return nets
}()

// kvPublicIP: a global unicast address outside every special range (an
// IPv4-mapped IPv6 address judged as the IPv4 it is).
func kvPublicIP(ip net.IP) bool {
	if v4 := ip.To4(); v4 != nil {
		ip = v4
	}
	if !ip.IsGlobalUnicast() || ip.IsPrivate() {
		return false
	}
	for _, n := range kvSpecialNets {
		if n.Contains(ip) {
			return false
		}
	}
	return true
}

// kvDialRemote connects to another server and signs in.
func kvDialRemote(ctx context.Context, host string, ip net.IP, port int, useTLS, insecure bool, user, password string) (*respConn, error) {
	addr := net.JoinHostPort(host, strconv.Itoa(port))
	d := net.Dialer{Timeout: 10 * time.Second}
	c, err := d.DialContext(ctx, "tcp", net.JoinHostPort(ip.String(), strconv.Itoa(port)))
	if err != nil {
		return nil, protocol.Conflict("cannot reach " + addr + ": " + kvNetError(err))
	}
	if useTLS {
		tc := tls.Client(c, &tls.Config{ServerName: host, InsecureSkipVerify: insecure, MinVersion: tls.VersionTLS12}) //nolint:gosec // asked for: a self-signed old server
		hctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		err := tc.HandshakeContext(hctx)
		cancel()
		if err != nil {
			c.Close()
			return nil, protocol.Conflict("TLS with " + addr + ": " + err.Error())
		}
		c = tc
	}
	rc := newRespConn(c)
	var cmds [][][]byte
	switch {
	case user != "":
		cmds = append(cmds, cmd("AUTH", user, password))
	case password != "":
		cmds = append(cmds, cmd("AUTH", password))
	}
	cmds = append(cmds, cmd("PING"))
	tctx, cancel := context.WithTimeout(ctx, 15*time.Second)
	out, err := rc.Pipeline(tctx, cmds)
	cancel()
	if err != nil {
		rc.Close()
		return nil, protocol.Conflict(addr + " does not answer as a Redis or Valkey server: " + kvNetError(err))
	}
	for _, v := range out {
		if v.isError() {
			rc.Close()
			return nil, protocol.Conflict(addr + ": " + string(v.Str))
		}
	}
	return rc, nil
}

func kvNetError(err error) string {
	var sys *os.SyscallError
	if errors.As(err, &sys) && sys.Err != nil {
		return sys.Err.Error() // "connection refused", not "dial tcp …: connect: connection refused"
	}
	var op *net.OpError
	if errors.As(err, &op) && op.Err != nil {
		return op.Err.Error()
	}
	return err.Error()
}

// --- an RDB snapshot ---

// kvImportRDB loads the snapshot into a throwaway server and copies from
// it. inHome: the snapshot as a file in the site's home, read where it is;
// otherwise r is written into the throwaway server's own directory.
func kvImportRDB(ctx context.Context, env *Env, st siteState, l siteLayout, r io.Reader, inHome string, dst *respConn, intoDB int, skip bool, stats *kvImportStats) (kvExportStats, error) {
	stats.ByKey = true // the snapshot has no lines to point at
	dir, cleanup, err := kvTempDir(ctx, env, l)
	if err != nil {
		return kvExportStats{}, err
	}
	defer cleanup()
	fileDir, file := filepath.Dir(inHome), filepath.Base(inHome)
	if inHome == "" {
		fileDir, file = dir, "dump.rdb"
		if err := kvWriteAs(ctx, env, l.User, r, filepath.Join(dir, file)); err != nil {
			return kvExportStats{}, err
		}
	}
	src, stop, err := kvRDBServer(ctx, env, st, l, dir, fileDir, file)
	if err != nil {
		return kvExportStats{}, err
	}
	defer stop()
	dbs, err := kvDatabasesOf(ctx, src, -1)
	if err != nil {
		return kvExportStats{}, err
	}
	return kvCopy(ctx, src, dst, map[string]any{"wspanel_kv_export": 1}, dbs, "", "", intoDB, skip, stats)
}

// kvTempDir: a directory of the site user's for the throwaway server (in
// the home: the snapshot may be large; tests make their own).
var kvTempDir = func(ctx context.Context, env *Env, l siteLayout) (string, func(), error) {
	b := make([]byte, 8)
	_, _ = rand.Read(b)
	dir := filepath.Join(l.Home, kvExportDir, ".import-"+hex.EncodeToString(b))
	for _, d := range []string{filepath.Dir(dir), dir} {
		if err := asUser(ctx, env, l.User, "/usr/bin/install", "-d", "-m", "0700", d); err != nil {
			return "", func() {}, err
		}
	}
	return dir, func() { _ = asUser(context.WithoutCancel(ctx), env, l.User, "/usr/bin/rm", "-rf", "--", dir) }, nil
}

// kvWriteAs writes r into a file as the user.
var kvWriteAs = func(ctx context.Context, env *Env, user string, r io.Reader, path string) error {
	_, err := env.Exec.RunIO(ctx, r, io.Discard, "setpriv", append(userCreds(user), "/usr/bin/tee", path)...)
	return err
}

// kvSpawn runs a server as the user until ctx ends; it dies with the agent.
var kvSpawn = func(ctx context.Context, env *Env, user string, out io.Writer, bin string, args ...string) error {
	_, err := env.Exec.RunIO(ctx, nil, out, "setpriv", append(append(append([]string{"--pdeathsig=KILL"}, userCreds(user)...), bin), args...)...)
	return err
}

// kvRDBServer starts a server on the snapshot, reachable only on a socket
// in dir, saving nothing: the site's own binary first, then the other one
// when that one is installed and the first cannot read the file.
func kvRDBServer(ctx context.Context, env *Env, st siteState, l siteLayout, dir, fileDir, file string) (*respConn, func(), error) {
	own := st.Valkey.server()
	other := kvRedis
	if own == kvRedis {
		other = kvValkey
	}
	var refusals []string
	for i, server := range []string{own, other} {
		bin := kvServerBin(env, server)
		if !fsx.Exists(bin) {
			continue
		}
		sock := filepath.Join(dir, "s"+strconv.Itoa(i)+".sock")
		args := []string{"--port", "0", "--unixsocket", sock, "--unixsocketperm", "700", "--dir", fileDir, "--dbfilename", file,
			"--save", "", "--appendonly", "no", "--databases", strconv.Itoa(kvDatabases), "--maxmemory", "0"}
		if server == kvRedis {
			for _, m := range redisModules(env) {
				args = append(args, "--loadmodule", m)
			}
		}
		rc, stop, err := kvRDBStart(ctx, env, l, bin, sock, args)
		if err == nil {
			return rc, stop, nil
		}
		if ctx.Err() != nil {
			return nil, nil, ctx.Err()
		}
		refusals = append(refusals, kvLabel(server)+": "+err.Error())
	}
	if len(refusals) == 0 {
		return nil, nil, protocol.Conflict("no Valkey or Redis server is installed to read the snapshot")
	}
	return nil, nil, protocol.Invalid("the snapshot cannot be read: " + strings.Join(refusals, "; "))
}

func kvRDBStart(ctx context.Context, env *Env, l siteLayout, bin, sock string, args []string) (*respConn, func(), error) {
	sctx, cancel := context.WithCancel(ctx)
	log := &executor.LimitedBuffer{Max: 64 << 10}
	exited := make(chan error, 1)
	go func() { exited <- kvSpawn(sctx, env, l.User, log, bin, args...) }()
	fail := func(err error) (*respConn, func(), error) {
		cancel()
		<-exited
		return nil, nil, err
	}
	for {
		select {
		case <-exited:
			cancel()
			return nil, nil, errors.New(kvServerLog(log.String()))
		case <-ctx.Done():
			return fail(ctx.Err())
		case <-time.After(100 * time.Millisecond):
		}
		c, err := kvDialUnix(ctx, sock, l.User)
		if err != nil {
			if errors.Is(err, errNotSiteServer) {
				return fail(err)
			}
			continue // not up yet
		}
		rc := newRespConn(c)
		v, err := rc.Do(ctx, cmd("PING"))
		if err == nil && v.isError() && strings.HasPrefix(string(v.Str), "LOADING") {
			rc.Close()
			continue
		}
		if err != nil || v.isError() {
			rc.Close()
			if err == nil {
				err = v.err()
			}
			return fail(err)
		}
		return rc, func() { rc.Close(); cancel(); <-exited }, nil
	}
}

var errNotSiteServer = errors.New("the socket is not the site user's own server")

// kvDialUnix: a server on a socket in the site user's directory, run by that user.
func kvDialUnix(ctx context.Context, sock, user string) (net.Conn, error) {
	d := net.Dialer{Timeout: 5 * time.Second}
	c, err := d.DialContext(ctx, "unix", sock)
	if err != nil {
		return nil, err
	}
	want, ok := kvSiteUID(user)
	got, perr := kvPeerUID(c)
	if !ok || perr != nil || int(got) != want {
		c.Close()
		return nil, errNotSiteServer
	}
	return c, nil
}

// kvServerLog: why the server stopped, from its log (the last lines that say).
func kvServerLog(log string) string {
	var lines []string
	for _, line := range strings.Split(log, "\n") {
		line = strings.TrimSpace(line)
		if line == "" {
			continue
		}
		if _, rest, ok := strings.Cut(line, " # "); ok { // "1:M 28 Nov 2026 21:10:28.123 # Can't handle RDB format version 12"
			line = rest
		} else if _, rest, ok := strings.Cut(line, " * "); ok {
			line = rest
		}
		lines = append(lines, line)
	}
	if len(lines) > 3 {
		lines = lines[len(lines)-3:]
	}
	if len(lines) == 0 {
		return "the server stopped"
	}
	msg := strings.Join(lines, " ")
	if len(msg) > 400 {
		msg = msg[:400]
	}
	return msg
}

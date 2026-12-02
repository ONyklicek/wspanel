package ops

import (
	"bytes"
	"context"
	_ "embed"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Moving sites in from another hosting server over SSH (Server → Přenos
// webů → Z jiného serveru): cPanel/WHM, Plesk, DirectAdmin, HestiaCP,
// ISPConfig, or a server without a panel.
//
// This server signs in with a key of its own (its public half goes into the
// other server's authorized_keys); the other server's host key is shown to
// the operator and pinned at the first contact, and every later connection
// checks it. A probe (importprobe.sh, run there) lists the sites: their
// documents, aliases, the database each one's configuration names, the
// account's cron jobs. Then each site's files come with rsync into a new
// release of the site created here, its databases are dumped there and
// restored here (MariaDB as an account limited to that database, PostgreSQL
// likewise), a WordPress gets its new database in wp-config.php, Redis keys
// come as a snapshot. Again any time: only the changes travel.
//
// Nothing the other server says is trusted for this one: names and paths are
// checked against fixed patterns before they reach a command, files belong
// to the site's user without setuid bits or special files, dumps run as a
// database-limited account.

//go:embed files/importprobe.sh
var importProbeScript string

type sshSource struct {
	Host string `json:"host"`
	Port int    `json:"port"`
	User string `json:"user"`
	// as: the account rsync sends as there (root signs in, runuser drops to it).
	as string
}

// senderPrefix: what runs rsync there as the account (nothing when this
// server signs in as the account itself, or the files are root's).
func (s sshSource) senderPrefix() string {
	if s.User != "root" || s.as == "" || s.as == "root" {
		return ""
	}
	return "runuser -u " + s.as + " -- "
}

var (
	importUserRe   = regexp.MustCompile(`^[a-z_][a-z0-9_.-]{0,31}$`)
	importPathRe   = regexp.MustCompile(`^/[A-Za-z0-9._@+/-]{0,250}$`)
	importDBNameRe = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}$`)
	importMethods  = []string{"root", "debian", "plesk", "directadmin", "app"}
)

// importLocal: the source is this server itself (a panel installed beside
// the web server that served the sites until now, install.sh --takeover):
// the same commands run here, without SSH.
const importLocal = "local"

func (s sshSource) local() bool { return s.Host == importLocal }

func (s *sshSource) check() error {
	if s.Host == importLocal {
		s.Port, s.User = 22, "root"
		return nil
	}
	h, err := mirrorAddr("host", s.Host)
	if err != nil {
		return err
	}
	s.Host = h
	if s.Port == 0 {
		s.Port = 22
	}
	if s.Port < 1 || s.Port > 65535 {
		return protocol.Invalid("port: 1-65535")
	}
	if s.User == "" {
		s.User = "root"
	}
	if !importUserRe.MatchString(s.User) {
		return protocol.Invalid("user: a system user name")
	}
	return nil
}

func importDir(env *Env) string { return filepath.Join(env.Cfg.StateDir, "import") }

func importKey(env *Env) string { return filepath.Join(importDir(env), "id_ed25519") }

func importKnownHosts(env *Env) string { return filepath.Join(importDir(env), "known_hosts") }

// importHostPattern: the host as known_hosts names it.
func (s sshSource) hostPattern() string {
	if s.Port == 22 {
		return s.Host
	}
	return "[" + s.Host + "]:" + strconv.Itoa(s.Port)
}

// sshArgs: the options every connection to the source uses (this server's
// key only, the pinned host key only, no agent or forwarding).
func (s sshSource) sshArgs(env *Env) []string {
	return []string{"-i", importKey(env), "-p", strconv.Itoa(s.Port),
		"-o", "BatchMode=yes", "-o", "IdentitiesOnly=yes", "-o", "StrictHostKeyChecking=yes",
		"-o", "UserKnownHostsFile=" + importKnownHosts(env), "-o", "GlobalKnownHostsFile=/dev/null",
		"-o", "ForwardAgent=no", "-o", "ForwardX11=no", "-o", "ClearAllForwardings=yes",
		"-o", "ConnectTimeout=15", "-o", "ServerAliveInterval=30", "-o", "LogLevel=ERROR"}
}

func (s sshSource) login() string { return s.User + "@" + s.Host }

// trusted: the other server's host key is confirmed (this server needs none).
func (s sshSource) trusted(env *Env) bool { return s.local() || len(knownHost(env, s)) > 0 }

// command: what runs a shell command there, over SSH or (this server) here.
func (s sshSource) command(env *Env, cmd string) (string, []string) {
	if s.local() {
		return "import-shell", []string{"-c", cmd}
	}
	return "ssh", append(s.sshArgs(env), s.login(), cmd)
}

// ensureImportKey makes this server's key once.
func ensureImportKey(ctx context.Context, env *Env) (string, error) {
	if !fsx.Exists(importKey(env)) {
		if err := env.FS.MkdirAll(importDir(env), 0o700, fsx.Root); err != nil {
			return "", err
		}
		name, _ := os.Hostname()
		if _, err := env.Exec.Run(ctx, "ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-C", "wspanel-import@"+name, "-f", importKey(env)); err != nil {
			return "", err
		}
	}
	b, err := os.ReadFile(importKey(env) + ".pub")
	return strings.TrimSpace(string(b)), err
}

func importKeyOp(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	pub, err := ensureImportKey(ctx, env)
	if err != nil {
		return nil, err
	}
	return map[string]any{"public_key": pub}, nil
}

// hostKeys: the source's host keys as ssh-keyscan reads them, and the
// SHA256 fingerprint of each (what the operator compares).
func hostKeys(ctx context.Context, env *Env, s sshSource) (lines []string, fps []string, err error) {
	// lines[i] has the fingerprint fps[i] ("" when it could not be read).
	var out strings.Builder
	sctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	if _, err := env.Exec.RunIO(sctx, nil, &out, "ssh-keyscan", "-T", "10", "-p", strconv.Itoa(s.Port), "-t", "ed25519,ecdsa,rsa", s.Host); err != nil && out.Len() == 0 {
		return nil, nil, protocol.Conflict(fmt.Sprintf("%s:%d does not answer SSH", s.Host, s.Port))
	}
	for _, l := range strings.Split(out.String(), "\n") {
		if l = strings.TrimSpace(l); l == "" || strings.HasPrefix(l, "#") {
			continue
		}
		var fp strings.Builder
		sum := ""
		if _, err := env.Exec.RunIO(ctx, strings.NewReader(l+"\n"), &fp, "ssh-keygen", "-l", "-f", "-"); err == nil {
			if f := strings.Fields(fp.String()); len(f) >= 2 {
				sum = f[1]
			}
		}
		lines = append(lines, l)
		fps = append(fps, sum)
	}
	if len(lines) == 0 {
		return nil, nil, protocol.Conflict(fmt.Sprintf("%s:%d sent no host key", s.Host, s.Port))
	}
	return lines, fps, nil
}

// knownHost: the pinned keys of the source ("" none yet).
func knownHost(env *Env, s sshSource) []string {
	b, _ := os.ReadFile(importKnownHosts(env))
	var out []string
	for _, l := range strings.Split(string(b), "\n") {
		if f := strings.Fields(l); len(f) >= 3 && f[0] == s.hostPattern() {
			out = append(out, l)
		}
	}
	return out
}

// importProbe (import.probe): the other server, its host key first. Until
// the operator confirms the fingerprint (trust), nothing is sent to it.
func importProbe(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		sshSource
		Trust string `json:"trust"` // the fingerprint the operator confirmed
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := p.sshSource.check(); err != nil {
		return nil, err
	}
	s := p.sshSource
	pub := ""
	if !s.local() {
		var err error
		if pub, err = ensureImportKey(ctx, env); err != nil {
			return nil, err
		}
	}
	if !s.trusted(env) {
		lines, fps, err := hostKeys(ctx, env, s)
		if err != nil {
			return nil, err
		}
		if p.Trust == "" || !slices.Contains(fps, p.Trust) {
			return map[string]any{"trusted": false, "fingerprints": slices.DeleteFunc(slices.Clone(fps), func(f string) bool { return f == "" }), "public_key": pub}, nil
		}
		var b strings.Builder
		if old, err := os.ReadFile(importKnownHosts(env)); err == nil {
			b.Write(old)
		}
		// Only the key the operator confirmed, not whatever else the
		// scan returned (a scan is not authenticated).
		for i, l := range lines {
			f := strings.Fields(l)
			if len(f) >= 3 && fps[i] == p.Trust {
				fmt.Fprintf(&b, "%s %s %s\n", s.hostPattern(), f[1], f[2])
			}
		}
		if err := env.FS.WriteFile(importKnownHosts(env), []byte(b.String()), 0o600, fsx.Root); err != nil {
			return nil, err
		}
	}
	out, err := runProbe(ctx, env, s, "list")
	if err != nil {
		return nil, err
	}
	res := parseProbe(out)
	res["trusted"] = true
	res["public_key"] = pub
	return res, nil
}

// importProbeSite (import.probe_site): one site of a server without a
// panel, by its domain and the folder of its documents.
func importProbeSite(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		sshSource
		Domain string `json:"domain"`
		Path   string `json:"path"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := p.sshSource.check(); err != nil {
		return nil, err
	}
	if err := validate.Domain(p.Domain); err != nil {
		return nil, err
	}
	if !importPathRe.MatchString(p.Path) || strings.Contains(p.Path, "..") {
		return nil, protocol.Invalid("path: an absolute path")
	}
	out, err := runProbe(ctx, env, p.sshSource, "site", p.Domain, p.Path)
	if err != nil {
		return nil, err
	}
	return parseProbe(out), nil
}

// runProbe runs the probe there (bash on stdin; its arguments are checked
// words, quoted for the remote shell).
func runProbe(ctx context.Context, env *Env, s sshSource, args ...string) (string, error) {
	if !s.trusted(env) {
		return "", protocol.Conflict("the server's host key is not confirmed yet")
	}
	remote := "bash -s --"
	for _, a := range args {
		remote += " " + shellQuote(a)
	}
	var out strings.Builder
	pctx, cancel := context.WithTimeout(ctx, 3*time.Minute)
	defer cancel()
	name, args := s.command(env, remote)
	res, err := env.Exec.RunIO(pctx, strings.NewReader(importProbeScript), &limitWriter{w: &out, left: 8 << 20}, name, args...)
	if err != nil {
		msg := strings.TrimSpace(res.Stderr)
		if strings.Contains(msg, "Permission denied") || strings.Contains(err.Error(), "Permission denied") {
			return "", protocol.Conflict(fmt.Sprintf("%s does not let this server in: add its key to %s's authorized_keys", s.Host, s.User))
		}
		if strings.Contains(msg, "REMOTE HOST IDENTIFICATION HAS CHANGED") || strings.Contains(msg, "Host key verification failed") {
			return "", protocol.Conflict(s.Host + "'s host key is not the one confirmed: refused (forget the server and confirm its new key, if it really changed)")
		}
		return "", fmt.Errorf("the probe on %s: %v %s", s.Host, err, tail(msg, 300))
	}
	return out.String(), nil
}

func shellQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }

type importSite struct {
	Account   string     `json:"account"`
	Domain    string     `json:"domain"`
	Path      string     `json:"path"`
	PHP       string     `json:"php,omitempty"`
	Framework string     `json:"framework"`           // php | laravel
	Project   string     `json:"project,omitempty"`   // laravel: the project's root
	Config    string     `json:"config,omitempty"`    // the file naming its database
	Aliases   []string   `json:"aliases"`             // other names it answers on
	Databases []importDB `json:"databases"`           // from its configuration
	Mail      int        `json:"mailboxes,omitempty"` // mailboxes of its domain there
}

type importDB struct {
	Engine string `json:"engine"`
	Name   string `json:"name"`
}

// parseProbe reads the probe's lines; whatever does not fit the patterns is
// left out.
func parseProbe(out string) map[string]any {
	res := map[string]any{"panel": "none", "dump": "", "postgresql": false, "rsync": false}
	sites := map[string]*importSite{}
	order := []string{}
	crons := []map[string]string{}
	redis := 0
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(strings.TrimRight(line, "\r"), "\t")
		switch {
		case f[0] == "PANEL" && len(f) == 2 && slices.Contains([]string{"cpanel", "plesk", "directadmin", "hestia", "ispconfig", "none"}, f[1]):
			res["panel"] = f[1]
		case f[0] == "DUMP" && len(f) == 2 && slices.Contains(importMethods, f[1]):
			res["dump"] = f[1]
		case f[0] == "PG" && len(f) == 2:
			res["postgresql"] = f[1] == "1"
		case f[0] == "RSYNC" && len(f) == 2:
			res["rsync"] = f[1] == "1"
		case f[0] == "REDIS" && len(f) == 2:
			if n, err := strconv.Atoi(f[1]); err == nil && n > 0 && n < 65536 {
				redis = n
			}
		case f[0] == "SITE" && len(f) == 5:
			dom := strings.ToLower(f[2])
			if validate.Domain(dom) != nil || !importPathRe.MatchString(f[3]) || strings.Contains(f[3], "..") || sites[dom] != nil {
				continue
			}
			php := ""
			if regexp.MustCompile(`^[5-9]\.[0-9]{1,2}$`).MatchString(f[4]) {
				php = f[4]
			}
			acct := f[1]
			if !importUserRe.MatchString(acct) {
				acct = ""
			}
			sites[dom] = &importSite{Account: acct, Domain: dom, Path: f[3], PHP: php, Framework: "php", Aliases: []string{}, Databases: []importDB{}}
			order = append(order, dom)
		case f[0] == "ALIAS" && len(f) == 3:
			if s := sites[strings.ToLower(f[1])]; s != nil && validate.Domain(strings.ToLower(f[2])) == nil && !slices.Contains(s.Aliases, strings.ToLower(f[2])) && strings.ToLower(f[2]) != s.Domain {
				s.Aliases = append(s.Aliases, strings.ToLower(f[2]))
			}
		case f[0] == "DB" && len(f) == 5:
			s := sites[strings.ToLower(f[1])]
			if s == nil || (f[2] != "mariadb" && f[2] != "postgresql") || !importDBNameRe.MatchString(f[3]) || !importPathRe.MatchString(f[4]) {
				continue
			}
			if !slices.Contains(s.Databases, importDB{Engine: f[2], Name: f[3]}) {
				s.Databases = append(s.Databases, importDB{Engine: f[2], Name: f[3]})
			}
			if s.Config == "" {
				s.Config = f[4]
			}
		case f[0] == "FW" && len(f) == 4:
			if s := sites[strings.ToLower(f[1])]; s != nil && f[2] == "laravel" && importPathRe.MatchString(f[3]) && !strings.Contains(f[3], "..") {
				s.Framework, s.Project = "laravel", f[3]
			}
		case f[0] == "MAIL" && len(f) == 3:
			if s := sites[strings.ToLower(f[1])]; s != nil {
				s.Mail, _ = strconv.Atoi(f[2])
			}
		case f[0] == "CRON" && len(f) == 3:
			b, err := base64.StdEncoding.DecodeString(f[2])
			if err == nil && importUserRe.MatchString(f[1]) && len(b) < 1024 && !bytes.ContainsAny(b, "\x00\n") {
				crons = append(crons, map[string]string{"account": f[1], "line": string(b)})
			}
		}
	}
	list := []importSite{}
	for _, d := range order {
		list = append(list, *sites[d])
	}
	res["sites"] = list
	res["crons"] = crons
	res["redis_port"] = redis
	return res
}

// ---------------------------------------------------------------- the data

type importPullParams struct {
	sshSource
	Domain  string `json:"domain"`
	Path    string `json:"path"`     // the documents (docroot) or, for Laravel, the project
	Layout  string `json:"layout"`   // docroot | laravel
	EnvFile bool   `json:"env_file"` // laravel: the project's .env into shared/ (the first copy)
	// Account: the site's owner there; signed in as root, the sender runs
	// as it, so a link in its tree reaches only what the account may read.
	Account string `json:"account"`
}

// importPullFiles (import.pull_files, async): the site's files into a new
// release here, then that release goes live. Unchanged files are hard
// links to the release before (only changes travel and take space).
func importPullFiles(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p importPullParams
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := p.sshSource.check(); err != nil {
		return nil, err
	}
	if !importPathRe.MatchString(p.Path) || strings.Contains(p.Path, "..") || p.Path == "/" {
		return nil, protocol.Invalid("path: an absolute path")
	}
	if p.Layout != "docroot" && p.Layout != "laravel" {
		return nil, protocol.Invalid("layout: docroot | laravel")
	}
	if p.Account != "" && !importUserRe.MatchString(p.Account) {
		return nil, protocol.Invalid("account: a system user name")
	}
	s := p.sshSource
	s.as = p.Account
	if !p.sshSource.trusted(env) {
		return nil, protocol.Conflict("the server's host key is not confirmed yet")
	}
	if s.local() {
		acct, err := localImportAccount(env, p.Path, p.Account)
		if err != nil {
			return nil, err
		}
		s.as = acct
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if (p.Layout == "laravel") != (l.Framework == "laravel") {
		return nil, protocol.Conflict("the site's framework does not match the files")
	}
	group := siteGroupName(st, l)
	previous, _ := currentRelease(l)
	rel := time.Now().UTC().Format("20060102T150405Z")
	relDir := filepath.Join(l.Home, "releases", rel)
	dest, linkDest := filepath.Join(relDir, "public"), ""
	if previous != "" {
		linkDest = filepath.Join(l.Home, "releases", previous, "public")
	}
	excludes := []string{}
	if p.Layout == "laravel" {
		dest = relDir
		if previous != "" {
			linkDest = filepath.Join(l.Home, "releases", previous)
		}
		excludes = []string{"--exclude=/.env", "--exclude=/storage/", "--exclude=/node_modules/", "--exclude=/.git/"}
	}
	if err := asUser(ctx, env, l.User, "/usr/bin/install", "-d", "-m", "0750", "--", dest); err != nil {
		return nil, err
	}
	drop := func() { _ = asUser(context.WithoutCancel(ctx), env, l.User, "/usr/bin/rm", "-rf", "--", relDir) }
	stats, err := importRsync(ctx, env, s, l, group, strings.TrimSuffix(p.Path, "/")+"/", dest+"/", linkDest, excludes)
	if err != nil {
		drop()
		return nil, err
	}
	if p.Layout == "laravel" {
		shared := filepath.Join(l.Home, "shared")
		if _, err := importRsync(ctx, env, s, l, group, strings.TrimSuffix(p.Path, "/")+"/storage/", filepath.Join(shared, "storage")+"/", "", nil); err != nil {
			drop()
			return nil, fmt.Errorf("storage/: %w", err)
		}
		if p.EnvFile {
			if _, err := importRsync(ctx, env, s, l, group, strings.TrimSuffix(p.Path, "/")+"/.env", filepath.Join(shared, ".env"), "", nil); err != nil {
				drop()
				return nil, fmt.Errorf(".env: %w", err)
			}
		}
		// The copy is the source's storage/ as it was (--delete): what Laravel
		// and the web tier's grant need of it is made again where it was missing.
		if err := ensureShared(ctx, env, l); err != nil {
			drop()
			return nil, err
		}
	}
	var logBuf strings.Builder
	d := &deployment{env: env, l: l, release: rel, log: &logBuf, cfg: deployConfig{Keep: 3}}
	if p.Layout == "laravel" {
		if err := d.linkShared(ctx); err != nil {
			drop()
			return nil, err
		}
	}
	if err := withMutate(env, func() error {
		if l.Mode == "classic" {
			if err := grantWebAccess(ctx, env, l, rel); err != nil {
				return err
			}
		}
		return d.switchTo(ctx, rel)
	}); err != nil {
		drop()
		return nil, err
	}
	d.prune(ctx)
	stats["domain"], stats["release"] = p.Domain, rel
	return stats, nil
}

// importRsync pulls with rsync over SSH as the site's user (rsyncrelay.go):
// the files are the user's own, without setuid/setgid bits or special
// files, and nothing outside what the user may write is touched.
func importRsync(ctx context.Context, env *Env, s sshSource, l siteLayout, group, from, to, linkDest string, extra []string) (map[string]any, error) {
	args := []string{"-rlptH", "--delete", "--stats", "--timeout=600", "--no-specials", "--chmod=ug-s", "--exclude=*.sock"}
	if linkDest != "" && fsx.Exists(linkDest) {
		args = append(args, "--link-dest="+linkDest)
	}
	args = append(args, extra...)
	res, out, err := runUserRsync(ctx, env, l.User, args, from, to, sshRelay(env, s))
	if err != nil && res.ExitCode != 24 {
		msg := tail(strings.TrimSpace(res.Stderr+"\n"+out), 400)
		if strings.Contains(msg, "rsync: command not found") || strings.Contains(msg, "rsync: not found") {
			return nil, protocol.Conflict("the other server has no rsync: install it there (apt install rsync / dnf install rsync)")
		}
		return nil, fmt.Errorf("copying %s: %v: %s", from, err, msg)
	}
	return parseRsyncStats(out), nil
}

// sshRelay: the relay's connection, root's SSH to the other server running
// the checked rsync sender (every word matched rsyncSafeArgRe or the
// sender's option patterns, so joining them for the remote shell is safe).
func sshRelay(env *Env, s sshSource) relayDial {
	return func(ctx context.Context, remote []string) (io.ReadWriteCloser, error) {
		for _, a := range remote {
			if !rsyncSafeArgRe.MatchString(a) {
				return nil, fmt.Errorf("unsafe word %q", a)
			}
		}
		inR, inW, err := os.Pipe()
		if err != nil {
			return nil, err
		}
		outR, outW, err := os.Pipe()
		if err != nil {
			inR.Close()
			inW.Close()
			return nil, err
		}
		go func() {
			name, args := s.command(env, s.senderPrefix()+strings.Join(remote, " "))
			_, _ = env.Exec.RunIO(ctx, inR, outW, name, args...)
			inR.Close()
			outW.Close()
		}()
		return &pipeConn{r: outR, w: inW}, nil
	}
}

// pipeConn joins a process's stdout (read) and stdin (written).
type pipeConn struct{ r, w *os.File }

func (p *pipeConn) Read(b []byte) (int, error)  { return p.r.Read(b) }
func (p *pipeConn) Write(b []byte) (int, error) { return p.w.Write(b) }
func (p *pipeConn) CloseWrite() error           { return p.w.Close() }
func (p *pipeConn) Close() error                { p.w.Close(); return p.r.Close() }

// importSystemDBs are never sent, whatever a site's configuration names.
var importSystemDBs = []string{"mysql", "information_schema", "performance_schema", "sys", "postgres", "template0", "template1"}

// importDumpCommand: the command that dumps a database there. "app" signs
// in with the site's own credentials (its configuration there), so the
// other server's own grants decide what it may read; the root methods are
// for a database of the account's (its prefix), when those fail.
func importDumpCommand(engine, method, name, config string) (string, error) {
	if !importDBNameRe.MatchString(name) || slices.Contains(importSystemDBs, strings.ToLower(name)) {
		return "", protocol.Invalid("remote: a database name")
	}
	app := func() (string, error) {
		if !importPathRe.MatchString(config) || strings.Contains(config, "..") {
			return "", protocol.Invalid("config: the file naming the database")
		}
		return `f=` + shellQuote(config) + `; ` + importAppCredentials + `; `, nil
	}
	if engine == "postgresql" {
		if method == "app" {
			pre, err := app()
			if err != nil {
				return "", err
			}
			return pre + `PGPASSWORD="$p" pg_dump -h "${h:-127.0.0.1}" -U "$u" --format=custom --no-owner --no-privileges ` + shellQuote(name), nil
		}
		return "runuser -u postgres -- pg_dump --format=custom --no-owner --no-privileges " + shellQuote(name), nil
	}
	dump := `"$(command -v mysqldump || command -v mariadb-dump)"`
	opts := " --single-transaction --routines --triggers --events --hex-blob --default-character-set=utf8mb4 "
	switch method {
	case "root":
		return dump + opts + shellQuote(name), nil
	case "debian":
		return dump + " --defaults-file=/etc/mysql/debian.cnf" + opts + shellQuote(name), nil
	case "directadmin":
		return dump + " --defaults-extra-file=/usr/local/directadmin/conf/my.cnf" + opts + shellQuote(name), nil
	case "plesk":
		return `MYSQL_PWD="$(cat /etc/psa/.psa.shadow)" ` + dump + " -uadmin" + opts + shellQuote(name), nil
	case "app":
		pre, err := app()
		if err != nil {
			return "", err
		}
		return pre + `MYSQL_PWD="$p" ` + dump + ` -u"$u" -h"${h:-localhost}"` + opts + shellQuote(name), nil
	}
	return "", protocol.Invalid("method: " + strings.Join(importMethods, " | "))
}

// importAppCredentials reads $u $p $h from a WordPress wp-config.php or an
// .env, there.
const importAppCredentials = `case "$f" in *wp-config.php) ` +
	`u=$(sed -n "s/.*define( *['\"]DB_USER['\"] *, *['\"]\([^'\"]*\)['\"].*/\1/p" "$f" | head -1); ` +
	`p=$(sed -n "s/.*define( *['\"]DB_PASSWORD['\"] *, *['\"]\([^'\"]*\)['\"].*/\1/p" "$f" | head -1); ` +
	`h=$(sed -n "s/.*define( *['\"]DB_HOST['\"] *, *['\"]\([^'\"]*\)['\"].*/\1/p" "$f" | head -1);; ` +
	`*) u=$(sed -n 's/^DB_USERNAME=["'"'"']\{0,1\}\([^"'"'"']*\).*/\1/p' "$f" | head -1); ` +
	`p=$(sed -n 's/^DB_PASSWORD=["'"'"']\{0,1\}\([^"'"'"']*\).*/\1/p' "$f" | head -1); ` +
	`h=$(sed -n 's/^DB_HOST=["'"'"']\{0,1\}\([^"'"'"']*\).*/\1/p' "$f" | head -1);; esac`

// importPullDB (import.pull_db, async): a database there into the site's
// database here (the panel made it; its credentials are in the site's env).
func importPullDB(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		sshSource
		Engine string `json:"engine"`
		Method string `json:"method"`
		Remote string `json:"remote"` // its name there
		Name   string `json:"name"`   // the database here
		Config string `json:"config"` // the site's configuration there (its credentials)
		// Account: the site's owner there. Its credentials are read (and
		// the dump run) as it; a root method may dump only a database named
		// with its prefix (<account>_) that no other account's prefix claims.
		Account string `json:"account"`
		// Accounts: every account the probe found there.
		Accounts []string `json:"accounts"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := p.sshSource.check(); err != nil {
		return nil, err
	}
	if p.Engine != "mariadb" && p.Engine != "postgresql" {
		return nil, protocol.Invalid("engine: mariadb or postgresql")
	}
	if err := (dbParams{Engine: p.Engine, Name: p.Name}).validateOnly(env); err != nil {
		return nil, err
	}
	if !p.sshSource.trusted(env) {
		return nil, protocol.Conflict("the server's host key is not confirmed yet")
	}
	if p.sshSource.local() && p.Remote == p.Name {
		return nil, protocol.Invalid("remote: the database itself")
	}
	e, err := dbFor(env, p.Engine, p.Name)
	if err != nil {
		return nil, err
	}
	// The site's own credentials first: the other server decides what they
	// may read. Root only for a database of the account's own.
	var tries []string
	if p.Config != "" {
		tries = append(tries, "app")
	}
	if p.Account != "" && !importUserRe.MatchString(p.Account) {
		return nil, protocol.Invalid("account: a system user name")
	}
	if p.Method != "app" && importRootMayDump(p.Account, p.Accounts, p.Remote) {
		tries = append(tries, p.Method)
	}
	if len(tries) == 0 {
		return nil, protocol.Conflict(fmt.Sprintf("%s: neither the site's configuration names credentials for it nor does its name carry the account's prefix", p.Remote))
	}
	var last error
	s := p.sshSource
	s.as = p.Account
	for _, m := range tries {
		n, err := importDumpOnce(ctx, env, s, e, p.Engine, m, p.Remote, p.Name, p.Config)
		if err == nil {
			return map[string]any{"remote": p.Remote, "name": p.Name, "bytes": n, "method": m}, nil
		}
		last = err
	}
	return nil, last
}

// importRootMayDump: root dumps only a database named with the account's
// prefix, which no other account there claims too (jan_ is also the start
// of jan_x's databases).
func importRootMayDump(account string, accounts []string, db string) bool {
	if account == "" || account == "root" || !importUserRe.MatchString(account) || !strings.HasPrefix(db, account+"_") {
		return false
	}
	for _, a := range accounts {
		if a != account && strings.HasPrefix(a, account+"_") && strings.HasPrefix(db, a+"_") {
			return false
		}
	}
	return true
}

// importDumpOnce streams one dump there into the database here. With the
// site's own credentials it runs as the account there: the configuration
// (and anything it links to) is read with the account's rights only.
func importDumpOnce(ctx context.Context, env *Env, s sshSource, e dbEngine, engine, method, remote, name, config string) (int64, error) {
	cmd, err := importDumpCommand(engine, method, remote, config)
	if err != nil {
		return 0, err
	}
	if method == "app" && s.senderPrefix() != "" {
		cmd = s.senderPrefix() + "bash -c " + shellQuote(cmd)
	}
	pr, pw := io.Pipe()
	var stderr strings.Builder
	go func() {
		name, args := s.command(env, cmd)
		res, err := env.Exec.RunIO(ctx, nil, pw, name, args...)
		stderr.WriteString(res.Stderr)
		pw.CloseWithError(err)
	}()
	cr := &countingReader{r: pr}
	tailBuf := &tailBuffer{n: 256}
	var rerr error
	if engine == "mariadb" {
		rerr = restoreUntrusted(ctx, env, name, io.TeeReader(cr, tailBuf))
	} else {
		rerr = e.restore(ctx, env, name, cr)
	}
	_ = pr.Close()
	if rerr != nil {
		return 0, fmt.Errorf("the database %s there (%s): %v %s", remote, method, rerr, tail(strings.TrimSpace(stderr.String()), 300))
	}
	if engine == "mariadb" && !bytes.Contains(tailBuf.b, []byte("-- Dump completed")) {
		return 0, fmt.Errorf("the dump of %s (%s) came cut short: %s", remote, method, tail(strings.TrimSpace(stderr.String()), 300))
	}
	return cr.n, nil
}

// importFixConfig (import.fix_config): a WordPress's wp-config.php gets the
// site's database here (its credentials are in the site's env).
func importFixConfig(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p transferDomain
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	_, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	rel, err := currentRelease(l)
	if err != nil {
		return nil, err
	}
	cfgPath := filepath.Join(l.Home, "releases", rel, "public", "wp-config.php")
	cfg, err := readSiteFile(ctx, env, l, cfgPath)
	if err != nil || cfg == "" {
		return map[string]any{"wp_config": false}, nil
	}
	dbEnv, err := readSiteFile(ctx, env, l, filepath.Join(l.Home, "shared", ".env"))
	if err != nil {
		return nil, err
	}
	next := rewriteWPConfigDB(cfg, dotenvValues(dbEnv))
	if next != cfg {
		if err := writeSiteFile(ctx, env, l, cfgPath, next); err != nil {
			return nil, err
		}
	}
	return map[string]any{"wp_config": next != cfg}, nil
}

// importPullKV (import.pull_kv, async): the Redis/Valkey there, key by
// key and by type (any version to any version, which a snapshot is not:
// Redis 8's RDB is beyond Valkey 8), through an SSH channel to its port,
// with the password its configuration has there.
func importPullKV(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		sshSource
		Domain    string `json:"domain"`
		RedisPort int    `json:"redis_port"`
		Replace   bool   `json:"replace"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := p.sshSource.check(); err != nil {
		return nil, err
	}
	if p.RedisPort < 1 || p.RedisPort > 65535 {
		return nil, protocol.Invalid("redis_port: 1-65535")
	}
	if !p.sshSource.trusted(env) {
		return nil, protocol.Conflict("the server's host key is not confirmed yet")
	}
	if p.sshSource.local() && localKVPortTaken(env, p.RedisPort) {
		return nil, protocol.Invalid("redis_port: a site's own Valkey here")
	}
	dst, st, err := kvOpenWaiting(ctx, env, p.Domain)
	if err != nil {
		return nil, err
	}
	defer dst.Close()
	var pwOut strings.Builder
	pwName, pwArgs := p.sshSource.command(env, `sed -n 's/^requirepass[[:space:]]\{1,\}//p' /etc/redis/redis.conf /etc/redis.conf /etc/valkey/valkey.conf 2>/dev/null | head -1 | tr -d '"'`)
	if _, err := env.Exec.RunIO(ctx, nil, &limitWriter{w: &pwOut, left: 4096}, pwName, pwArgs...); err != nil {
		return nil, fmt.Errorf("reading the Redis configuration on %s: %w", p.Host, err)
	}
	pw := strings.TrimSpace(pwOut.String())
	src, stop, err := sshRedis(ctx, env, p.sshSource, p.RedisPort, pw)
	if err != nil {
		return nil, err
	}
	defer stop()
	dbs, err := kvDatabasesOf(ctx, src, -1)
	if err != nil {
		return nil, err
	}
	if p.Replace {
		if _, err := kvDo(ctx, dst, "FLUSHALL"); err != nil {
			return nil, err
		}
	}
	var stats kvImportStats
	header := kvExportHeader(ctx, src, st.Valkey.server(), p.Domain, "", "")
	es, err := kvCopy(ctx, src, dst, header, dbs, "", "", -1, false, &stats)
	if err != nil {
		return nil, fmt.Errorf("the Redis keys from %s: %w", p.Host, err)
	}
	return map[string]any{"domain": p.Domain, "keys": stats.Keys, "skipped": es.Skipped, "skipped_types": es.Types}, nil
}

// sshRedis: a connection to the Redis on the other server's loopback,
// through ssh's standard input and output (-W), authenticated.
func sshRedis(ctx context.Context, env *Env, s sshSource, port int, password string) (*respConn, func(), error) {
	if s.local() {
		var d net.Dialer
		c, err := d.DialContext(ctx, "tcp", "127.0.0.1:"+strconv.Itoa(port))
		if err != nil {
			return nil, nil, fmt.Errorf("the Redis on port %d does not answer: %w", port, err)
		}
		return authRedis(ctx, newRespConn(c), func() { c.Close() }, s, port, password)
	}
	inR, inW, err := os.Pipe()
	if err != nil {
		return nil, nil, err
	}
	outR, outW, err := os.Pipe()
	if err != nil {
		inR.Close()
		inW.Close()
		return nil, nil, err
	}
	sctx, cancel := context.WithCancel(ctx)
	go func() {
		_, _ = env.Exec.RunIO(sctx, inR, outW, "ssh", append(s.sshArgs(env), "-W", "127.0.0.1:"+strconv.Itoa(port), s.login())...)
		inR.Close()
		outW.Close()
	}()
	local, far := net.Pipe()
	go func() { _, _ = io.Copy(inW, far); inW.Close() }()
	go func() { _, _ = io.Copy(far, outR); far.Close() }()
	stop := func() { local.Close(); cancel(); outR.Close() }
	return authRedis(ctx, newRespConn(local), stop, s, port, password)
}

// authRedis signs in (when the configuration has a password) and pings.
func authRedis(ctx context.Context, rc *respConn, stop func(), s sshSource, port int, password string) (*respConn, func(), error) {
	cmds := [][][]byte{}
	if password != "" {
		cmds = append(cmds, cmd("AUTH", password))
	}
	cmds = append(cmds, cmd("PING"))
	tctx, tcancel := context.WithTimeout(ctx, 20*time.Second)
	out, err := rc.Pipeline(tctx, cmds)
	tcancel()
	if err == nil {
		for _, v := range out {
			if v.isError() {
				err = v.err()
			}
		}
	}
	if err != nil {
		stop()
		return nil, nil, fmt.Errorf("the Redis on %s:%d does not answer: %w", s.Host, port, err)
	}
	return rc, stop, nil
}

// importForget (import.forget): the server's pinned host key goes.
func importForget(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p sshSource
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := p.check(); err != nil {
		return nil, err
	}
	b, _ := os.ReadFile(importKnownHosts(env))
	var keep []string
	for _, l := range strings.Split(string(b), "\n") {
		if f := strings.Fields(l); len(f) >= 3 && f[0] != p.hostPattern() {
			keep = append(keep, l)
		}
	}
	if err := env.FS.WriteFile(importKnownHosts(env), []byte(strings.Join(keep, "\n")+"\n"), 0o600, fsx.Root); err != nil {
		return nil, err
	}
	return map[string]any{"forgotten": p.Host}, nil
}

var _ = errors.New

// localImportRoots: where sites of this server's own web server live.
var localImportRoots = []string{"/home/", "/var/www/", "/srv/", "/opt/"}

// localImportAccount: on this server the files are read as their owner
// (the account the probe named, or the folder's owner), never as root or a
// user of the panel, and never from the panel's own places.
func localImportAccount(env *Env, path, account string) (string, error) {
	real, err := filepath.EvalSymlinks(path)
	if err != nil {
		return "", protocol.NotFound("no such folder: " + path)
	}
	real = filepath.Clean(real)
	inside := func(dir string) bool {
		return dir != "" && (real == dir || strings.HasPrefix(real, strings.TrimSuffix(dir, "/")+"/"))
	}
	if inside(env.Cfg.SitesRoot) || inside("/srv/panel") || inside(env.Cfg.StateDir) {
		return "", protocol.Invalid("path: one of the panel's own folders")
	}
	if !slices.ContainsFunc(localImportRoots, func(r string) bool { return strings.HasPrefix(real+"/", r) && real+"/" != r }) {
		return "", protocol.Invalid("path: a site's folder under " + strings.Join(localImportRoots, ", "))
	}
	if account == "" {
		fi, err := os.Stat(real)
		if err != nil {
			return "", err
		}
		uid, ok := fileOwnerUID(fi)
		if !ok {
			return "", protocol.Conflict("the folder's owner is unknown")
		}
		u, err := user.LookupId(strconv.Itoa(uid))
		if err != nil {
			return "", protocol.Conflict(fmt.Sprintf("%s belongs to uid %d, which has no account", path, uid))
		}
		account = u.Username
	}
	if !importUserRe.MatchString(account) {
		return "", protocol.Invalid("account: a system user name")
	}
	u, err := user.Lookup(account)
	if err != nil {
		return "", protocol.NotFound("no account " + account + " on this server")
	}
	if u.Uid == "0" {
		return "", protocol.Conflict(path + " belongs to root: give the site's files to its own account (chown -R) and probe again")
	}
	if strings.HasPrefix(account, "panel") || (env.Cfg.SitesRoot != "" && strings.HasPrefix(filepath.Clean(u.HomeDir)+"/", strings.TrimSuffix(env.Cfg.SitesRoot, "/")+"/")) {
		return "", protocol.Conflict(account + " is one of the panel's own accounts")
	}
	return account, nil
}

// localKVPortTaken: the port is a site's own Valkey here, not the Redis the
// sites used before.
func localKVPortTaken(env *Env, port int) bool {
	for _, st := range knownSiteStates(env.Cfg) {
		if st.ValkeyPort == port || (st.Valkey != nil && st.Valkey.Port == port) {
			return true
		}
	}
	return false
}

func fileOwnerUID(fi os.FileInfo) (int, bool) {
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, false
	}
	return int(st.Uid), true
}

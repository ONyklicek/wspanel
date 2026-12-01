package ops

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// The target's side of a transfer: what it asks the source for, and the
// data it pulls into a site its own panel created (transfer.go).

type transferDomain struct {
	Domain string `json:"domain"`
}

// transferHelloOp (transfer.hello): the source, as it answers now.
func transferHelloOp(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	var out map[string]any
	if err := transferCall(ctx, env, "hello", map[string]any{}, &out); err != nil {
		return nil, err
	}
	return out, nil
}

// transferSites (transfer.sites): the source's sites.
func transferSites(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	var out struct {
		Sites []transferSite `json:"sites"`
	}
	if err := transferCall(ctx, env, "sites", map[string]any{}, &out); err != nil {
		return nil, err
	}
	if out.Sites == nil {
		out.Sites = []transferSite{}
	}
	return out, nil
}

// transferExportOp (transfer.export): the source panel's description of a site.
func transferExportOp(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p transferDomain
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validate.Domain(p.Domain); err != nil {
		return nil, err
	}
	var out json.RawMessage
	if err := transferCall(ctx, env, "export", p, &out); err != nil {
		return nil, err
	}
	return out, nil
}

// transferPullFiles (transfer.pull_files, async): the site's home from the
// source, into the site of the same domain here. Run again, it sends only
// what changed (and removes what the source removed). Left out: what each
// server keeps for itself (the SSH keys the panel writes, network disks,
// temporary files and logs, the key-value and search servers' data, which
// come their own way), and the env file unless asked for (the first copy;
// afterwards the target's own services have written theirs into it).
func transferPullFiles(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string `json:"domain"`
		EnvFile bool   `json:"env_file"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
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
	var sites struct {
		Sites []transferSite `json:"sites"`
	}
	if err := transferCall(ctx, env, "sites", map[string]any{}, &sites); err != nil {
		return nil, err
	}
	var src *transferSite
	for i := range sites.Sites {
		if sites.Sites[i].Domain == p.Domain {
			src = &sites.Sites[i]
		}
	}
	if src == nil {
		return nil, protocol.NotFound("the source server has no site " + p.Domain)
	}
	if src.User != l.User {
		return nil, protocol.Conflict(fmt.Sprintf("the site's user differs (%s there, %s here)", src.User, l.User))
	}
	args := transferRsyncArgs(env.Cfg, p.Domain, l.Home, l.User, siteGroupName(st, l), p.EnvFile)
	var out strings.Builder
	res, err := env.Exec.RunIO(ctx, nil, &limitWriter{w: &out, left: 1 << 20}, "rsync", args...)
	// 24: files that vanished on the source meanwhile (a cache, a session).
	if err != nil && res.ExitCode != 24 {
		return nil, fmt.Errorf("copying the files: %v: %s", err, tail(out.String(), 400))
	}
	if l.Mode == "classic" {
		if release, rerr := currentRelease(l); rerr == nil {
			if err := grantWebAccess(ctx, env, l, release); err != nil {
				return nil, fmt.Errorf("the web server's access to the copied files: %w", err)
			}
		}
	}
	stats := parseRsyncStats(out.String())
	stats["domain"] = p.Domain
	return stats, nil
}

func transferRsyncArgs(cfg config.Config, domain, home, user, dstGroup string, envFile bool) []string {
	// Received as root, so nothing of the source's word about owners,
	// ACLs or special files is taken: everything belongs to the site's user
	// and group, without setuid/setgid bits, devices or special files (and
	// the web tier's access is granted here afterwards, for this server's
	// users).
	args := []string{"-rlptH", "--delete", "--partial", "--stats", "--timeout=600", "--no-devices", "--no-specials", "--chmod=ug-s",
		"--exclude=/.ssh/", "--exclude=/mounts/", "--exclude=/tmp/", "--exclude=/logs/",
		"--exclude=/valkey/", "--exclude=/meilisearch/", "--exclude=*.sock", "--exclude=/.wspanel-restore-*"}
	if !envFile {
		args = append(args, "--exclude=/shared/.env")
	}
	if unixNameRe.MatchString(user) && unixNameRe.MatchString(dstGroup) {
		args = append(args, "--owner", "--group", "--chown="+user+":"+dstGroup)
	}
	return append(args, "-e", cfg.AgentBinary+" -transfer-pipe", "source:sites/"+domain+"/", strings.TrimSuffix(home, "/")+"/")
}

var unixNameRe = regexp.MustCompile(`^[a-z_][a-z0-9_-]{0,31}$`)

// parseRsyncStats: the numbers of --stats the panel shows.
func parseRsyncStats(out string) map[string]any {
	stats := map[string]any{}
	for _, line := range strings.Split(out, "\n") {
		k, v, ok := strings.Cut(line, ": ")
		if !ok {
			continue
		}
		v = strings.Fields(strings.ReplaceAll(v, ",", ""))[0]
		var n int64
		if _, err := fmt.Sscan(v, &n); err != nil {
			continue
		}
		switch strings.TrimSpace(k) {
		case "Number of files":
			stats["files"] = n
		case "Number of regular files transferred":
			stats["transferred"] = n
		case "Total file size":
			stats["bytes"] = n
		case "Total transferred file size":
			stats["bytes_transferred"] = n
		}
	}
	return stats
}

// transferPullDB (transfer.pull_db, async): a database from the source into
// the database of the same name here (the panel created it), its owner's
// password made the source's (the hash, never the password).
func transferPullDB(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Engine string `json:"engine"`
		Name   string `json:"name"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Engine != "mariadb" && p.Engine != "postgresql" {
		return nil, protocol.Invalid("engine: mariadb or postgresql")
	}
	if err := (dbParams{Engine: p.Engine, Name: p.Name}).validateOnly(env); err != nil {
		return nil, err
	}
	e, err := dbFor(env, p.Engine, p.Name)
	if err != nil {
		return nil, err
	}
	var ans struct {
		Auth dbAuth `json:"auth"`
	}
	r, done, err := transferStream(ctx, env, "dump", p, &ans)
	if err != nil {
		return nil, err
	}
	defer done()
	if err := setOwnerHash(ctx, env, e, p.Name, ans.Auth); err != nil {
		return nil, err
	}
	cr := &countingReader{r: r}
	if p.Engine == "mariadb" {
		// A cut stream ends the client's input early without an error: the
		// dump's last line says it is whole.
		tail := &tailBuffer{n: 256}
		if err := e.restore(ctx, env, p.Name, io.TeeReader(cr, tail)); err != nil {
			return nil, err
		}
		if !bytes.Contains(tail.b, []byte("-- Dump completed")) {
			return nil, errors.New("the database's dump came cut short: transfer it again")
		}
	} else if err := e.restore(ctx, env, p.Name, cr); err != nil {
		return nil, err
	}
	return map[string]any{"engine": p.Engine, "name": p.Name, "bytes": cr.n}, nil
}

// setOwnerHash gives the database's owner here the source's password hash.
func setOwnerHash(ctx context.Context, env *Env, e dbEngine, name string, a dbAuth) error {
	switch db := e.(type) {
	case mariadb:
		if a.Plugin != "mysql_native_password" || !mariadbNativeHashRe.MatchString(a.Hash) {
			return errors.New("the source sent no usable password hash for " + name)
		}
		q := fmt.Sprintf("ALTER USER '%s'@'localhost' IDENTIFIED BY PASSWORD '%s';", name, a.Hash)
		for i, h := range db.netHosts(env) {
			if i == 0 {
				q += fmt.Sprintf(" ALTER USER '%s'@'%s' IDENTIFIED BY PASSWORD '%s';", name, h, a.Hash)
				continue
			}
			q += fmt.Sprintf(" ALTER USER IF EXISTS '%s'@'%s' IDENTIFIED BY PASSWORD '%s';", name, h, a.Hash)
		}
		_, err := db.sql(ctx, env, q)
		return err
	case postgres:
		if !pgScramRe.MatchString(a.Hash) {
			return errors.New("the source sent no usable password hash for " + name)
		}
		_, err := db.psql(ctx, env, "postgres", fmt.Sprintf(`ALTER ROLE "%s" PASSWORD '%s'`, name, a.Hash))
		return err
	}
	return errors.New("the database's server is not transferred")
}

type countingReader struct {
	r io.Reader
	n int64
}

func (c *countingReader) Read(b []byte) (int, error) {
	n, err := c.r.Read(b)
	c.n += int64(n)
	return n, err
}

// tailBuffer keeps the last n bytes written to it.
type tailBuffer struct {
	n int
	b []byte
}

func (t *tailBuffer) Write(p []byte) (int, error) {
	t.b = append(t.b, p...)
	if len(t.b) > t.n {
		t.b = append([]byte(nil), t.b[len(t.b)-t.n:]...)
	}
	return len(p), nil
}

// transferPullKV (transfer.pull_kv, async): the site's Valkey/Redis keys
// from the source; replace empties the site's server here first (the last
// sync: keys the source removed go too).
func transferPullKV(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string `json:"domain"`
		Replace bool   `json:"replace"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	// The site's server may have been switched on a moment ago (the step
	// before): it gets a while to start answering.
	var rc *respConn
	var err error
	for i := 0; ; i++ {
		if rc, _, _, err = kvOpen(ctx, env, p.Domain, 0); err == nil || i >= 30 || env.Cfg.DryRun {
			break
		}
		select {
		case <-ctx.Done():
			return nil, ctx.Err()
		case <-time.After(time.Second):
		}
	}
	if err != nil {
		return nil, err
	}
	defer rc.Close()
	r, done, err := transferStream(ctx, env, "kv", transferDomain{Domain: p.Domain}, nil)
	if err != nil {
		return nil, err
	}
	defer done()
	if p.Replace {
		if _, err := kvDo(ctx, rc, "FLUSHALL"); err != nil {
			return nil, err
		}
	}
	var stats kvImportStats
	if err := kvImportJSON(ctx, rc, bufio.NewReaderSize(r, 1<<20), -1, false, &stats); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "keys": stats.Keys, "expired": stats.Expired, "errors": stats.Errors}, nil
}

// transferSourceControl (transfer.source_control): the site on the source
// for the final switch: its maintenance page, and passing its requests on
// to this server (which hands over its local CA, so the source can check
// the certificate this server shows until it has a public one).
func transferSourceControl(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		Action string `json:"action"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validate.Domain(p.Domain); err != nil {
		return nil, err
	}
	params := map[string]any{"domain": p.Domain, "action": p.Action}
	switch p.Action {
	case "maintenance_on", "maintenance_off", "unmove":
	case "move":
		ca, err := os.ReadFile(filepath.Join(env.Cfg.ProxyStorage, "pki", "authorities", "local", "root.crt"))
		if err != nil {
			return nil, protocol.Conflict("this server's local CA is not there yet: give the site its internal certificate first")
		}
		params["ca"] = string(ca)
	default:
		return nil, protocol.Invalid("action: maintenance_on | maintenance_off | move | unmove")
	}
	var out map[string]any
	if err := transferCall(ctx, env, "control", params, &out); err != nil {
		return nil, err
	}
	return out, nil
}

// RunTransferPipe is the transport rsync runs on the target (-e "panel-agent
// -transfer-pipe"): it dials the source and relays rsync's stdin/stdout over
// the link. args: [host, rsync, --server, …] as rsync passes them.
func RunTransferPipe(cfgPath string, args []string) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	if len(args) < 2 {
		return errors.New("usage: panel-agent -transfer-pipe <host> rsync --server …")
	}
	env := &Env{Cfg: cfg, Exec: &executor.DryRun{}, FS: &fsx.FS{DryRun: cfg.DryRun}}
	ctx, cancel := context.WithTimeout(context.Background(), 24*time.Hour)
	defer cancel()
	conn, err := transferDial(ctx, env)
	if err != nil {
		return err
	}
	defer conn.Close()
	br, err := peerSend(conn, "rsync", map[string]any{"args": args[1:]}, nil)
	if err != nil {
		return transferRefused(err)
	}
	go func() {
		_, _ = io.Copy(conn, os.Stdin)
		_ = conn.CloseWrite()
	}()
	_, err = io.Copy(os.Stdout, br)
	return err
}

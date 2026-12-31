package ops

import (
	"bufio"
	"context"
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
	"slices"
	"strings"
	"time"

	"wspanel/agent/internal/validate"
)

// The source's side of the transfer link: what a paired target may ask
// for. Everything here reads (files, dumps, keys, the panel's export of a
// site's settings), except the site's own edge switches the target uses
// for the final switch (maintenance, passing requests on).

func serveTransfer(ctx context.Context, env *Env, conn *tls.Conn, logf func(string, ...any)) {
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(30 * time.Second))
	if err := conn.HandshakeContext(ctx); err != nil {
		return
	}
	br := bufio.NewReader(io.LimitReader(conn, peerMaxRequest))
	line, err := br.ReadBytes('\n')
	if err != nil {
		return
	}
	var req peerRequest
	if json.Unmarshal(line, &req) != nil {
		peerReply(conn, nil, errors.New("bad request"))
		return
	}
	if req.Op == "join" {
		out, err := transferJoin(ctx, env, conn, req.Params)
		peerReply(conn, out, err)
		if err != nil {
			logf("transfer: pairing refused from %s: %v", conn.RemoteAddr(), err)
		} else {
			logf("transfer: paired with %s", conn.RemoteAddr())
		}
		return
	}
	peer := transferPeerOf(env, conn.ConnectionState())
	if peer == nil {
		peerReply(conn, nil, errors.New("not a paired server"))
		return
	}
	_ = conn.SetDeadline(time.Time{})
	switch req.Op {
	case "hello":
		peerReply(conn, transferHello(env), nil)
	case "leave":
		_, err := transferRevoke(ctx, env, json.RawMessage(fmt.Sprintf(`{"node_id":%q}`, peer.NodeID)))
		peerReply(conn, map[string]any{}, err)
	case "sites":
		peerReply(conn, map[string]any{"sites": transferSiteList(env)}, nil)
	case "export":
		out, err := transferExport(ctx, env, req.Params)
		if err == nil {
			err = transferNoteSite(env, peer.NodeID, req.Params)
		}
		peerReply(conn, out, err)
	case "dump":
		transferDump(ctx, env, conn, req.Params)
	case "kv":
		transferKV(ctx, env, conn, req.Params)
	case "rsync":
		transferRsync(ctx, env, conn, req.Params, logf)
	case "control":
		out, err := transferControl(ctx, env, *peer, req.Params)
		peerReply(conn, out, err)
		if err == nil {
			logf("transfer: %s asked for %s", peer.Address, string(req.Params))
		}
	default:
		peerReply(conn, nil, fmt.Errorf("unknown request %q", req.Op))
	}
}

// transferJoin: a target pairs with the code's secret (the only request
// without a certificate).
func transferJoin(_ context.Context, env *Env, conn *tls.Conn, raw json.RawMessage) (any, error) {
	var p struct {
		Secret   string `json:"secret"`
		CSR      string `json:"csr"`
		NodeID   string `json:"node_id"`
		Name     string `json:"name"`
		PanelURL string `json:"panel_url"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		return nil, err
	}
	secret, err := hex.DecodeString(p.Secret)
	if err != nil {
		return nil, errors.New("bad secret")
	}
	if !strings.HasPrefix(p.NodeID, "node-") || len(p.NodeID) > 40 {
		return nil, errors.New("bad node id")
	}
	remote, _, _ := net.SplitHostPort(conn.RemoteAddr().String())
	var out map[string]any
	_, err = updateTransfer(env, func(st *transferState) error {
		if !st.offerOpen() {
			return errors.New("this server offers no transfer now (or the code expired)")
		}
		if !pairingSecretOK(&mirrorState{Pairing: &mirrorPairing{TokenHash: st.Offer.TokenHash, Expires: st.Offer.Expires}}, secret) {
			return errors.New("the transfer code is wrong")
		}
		if p.NodeID == st.NodeID {
			return errors.New("a server cannot transfer to itself")
		}
		// The port is open for the offered address only; a host name was
		// resolved by the firewall, an IP must match.
		if ip := net.ParseIP(st.Offer.Allow); ip != nil && !ip.Equal(net.ParseIP(remote)) {
			return fmt.Errorf("the code is for %s, not for %s", st.Offer.Allow, remote)
		}
		cert, err := signTransferCSR(env, []byte(p.CSR), p.NodeID)
		if err != nil {
			return err
		}
		ca, err := os.ReadFile(transferFile(env, "ca.crt"))
		if err != nil {
			return err
		}
		name := p.Name
		if len(name) > 100 {
			name = name[:100]
		}
		st.Targets = slices.DeleteFunc(st.Targets, func(t transferPeerInfo) bool { return t.NodeID == p.NodeID })
		st.Targets = append(st.Targets, transferPeerInfo{NodeID: p.NodeID, Name: name, Address: st.Offer.Allow, Since: time.Now().UTC(), PanelURL: safePanelURL(p.PanelURL)})
		st.Offer = nil // once
		own, _ := os.Hostname()
		out = map[string]any{"ca": string(ca), "cert": string(cert), "node_id": st.NodeID, "name": own, "panel_url": panelURL(env)}
		return nil
	})
	return out, err
}

var panelURLRe = regexp.MustCompile(`^https?://[A-Za-z0-9.:\[\]-]{1,255}(/[A-Za-z0-9._~/-]*)?$`)

func safePanelURL(u string) string {
	if panelURLRe.MatchString(u) {
		return u
	}
	return ""
}

// transferHello: what the source runs, for the target's check of what it
// needs before a site comes over.
func transferHello(env *Env) map[string]any {
	name, _ := os.Hostname()
	st := loadTransfer(env)
	return map[string]any{
		"node_id": st.NodeID, "name": name, "version": Version, "panel_url": panelURL(env), "time": time.Now().UTC(),
		"db_engines": env.Cfg.DBEngines, "php": env.Cfg.PHPVersions, "python": pythonMinors(env.Cfg),
		"valkey": valkeyInstalled(env), "redis": !env.Cfg.DryRun && redisInstalled(env), "mail": mailHostingOn(env),
		"rabbitmq": rabbitInstalled(env), "meilisearch": meiliInstalled(env), "opensearch": opensearchInstalled(env), "typesense": typesenseInstalled(env),
	}
}

type transferSite struct {
	Domain        string   `json:"domain"`
	Framework     string   `json:"framework"`
	Mode          string   `json:"mode"`
	PHPVersion    string   `json:"php_version,omitempty"`
	NodeVersion   string   `json:"node_version,omitempty"`
	PythonVersion string   `json:"python_version,omitempty"`
	User          string   `json:"user"`
	Group         string   `json:"group"`
	Disabled      bool     `json:"disabled,omitempty"`
	Valkey        string   `json:"valkey,omitempty"` // valkey | redis
	RabbitMQ      bool     `json:"rabbitmq,omitempty"`
	Meilisearch   bool     `json:"meilisearch,omitempty"`
	OpenSearch    bool     `json:"opensearch,omitempty"`
	Typesense     bool     `json:"typesense,omitempty"`
	MovedTo       string   `json:"moved_to,omitempty"`
	Maintenance   bool     `json:"maintenance,omitempty"`
	Extensions    []string `json:"php_extensions,omitempty"`
}

func transferSiteList(env *Env) []transferSite {
	out := []transferSite{}
	for _, st := range allSiteStates(env.Cfg) {
		l, err := layout(env.Cfg, st)
		if err != nil {
			continue
		}
		s := transferSite{Domain: st.Domain, Framework: st.Framework, Mode: st.Mode, PHPVersion: st.PHPVersion, NodeVersion: st.NodeVersion,
			PythonVersion: st.PythonVersion, User: l.User, Group: siteGroupName(st, l), Disabled: st.Disabled,
			RabbitMQ: st.RabbitMQ != nil, Meilisearch: st.Meilisearch != nil, OpenSearch: st.OpenSearch != nil, Typesense: st.Typesense != nil,
			Maintenance: st.Maintenance != "", Extensions: st.PHPExtensions}
		if st.Valkey != nil {
			s.Valkey = st.Valkey.server()
		}
		if st.MovedTo != nil {
			s.MovedTo = st.MovedTo.Address
		}
		out = append(out, s)
	}
	slices.SortFunc(out, func(a, b transferSite) int { return strings.Compare(a.Domain, b.Domain) })
	return out
}

// siteGroupName: the group the site's files belong to (the client's group,
// or the site user's own).
func siteGroupName(st siteState, l siteLayout) string {
	if st.Group != "" {
		return st.Group
	}
	return l.User
}

// transferExport: the source's panel describes the site (its settings, its
// client and package, databases, cron jobs, workers) for the target's panel.
func transferExport(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		return nil, err
	}
	st, _, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	var out strings.Builder
	actx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	full := []string{"--reuid=panel", "--regid=panel", "--init-groups", "--reset-env", "--", "/usr/bin/php", "/srv/panel/current/artisan", "panel:transfer-export", p.Domain}
	if _, err := env.Exec.RunIO(actx, nil, &limitWriter{w: &out, left: 8 << 20}, "setpriv", full...); err != nil {
		return nil, fmt.Errorf("the source's panel could not describe %s: %w", p.Domain, err)
	}
	var doc json.RawMessage
	if err := json.Unmarshal([]byte(out.String()), &doc); err != nil {
		return nil, errors.New("the source's panel answered with no description of the site (is it the same WSPanel version?)")
	}
	// What only the agent keeps: the hash of the site's protected area.
	agent := map[string]any{}
	if st.Edge != nil && st.Edge.AuthHash != "" {
		agent["auth_bcrypt"] = st.Edge.AuthHash
	}
	return map[string]any{"panel": doc, "agent": agent}, nil
}

type limitWriter struct {
	w    io.Writer
	left int
}

func (l *limitWriter) Write(b []byte) (int, error) {
	if len(b) > l.left {
		return 0, errors.New("too much output")
	}
	l.left -= len(b)
	return l.w.Write(b)
}

// transferDump: a database's dump, with its owner's password hash in the
// answer (the target gives the owner the same password without knowing it).
func transferDump(ctx context.Context, env *Env, conn net.Conn, raw json.RawMessage) {
	var p struct {
		Engine string `json:"engine"`
		Name   string `json:"name"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		peerReply(conn, nil, err)
		return
	}
	if p.Engine != "mariadb" && p.Engine != "postgresql" {
		peerReply(conn, nil, fmt.Errorf("databases of %s are not transferred (MariaDB and PostgreSQL are)", p.Engine))
		return
	}
	if err := (dbParams{Engine: p.Engine, Name: p.Name}).validateOnly(env); err != nil {
		peerReply(conn, nil, err)
		return
	}
	e, err := dbFor(env, p.Engine, p.Name)
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	auth, err := dbOwnerHash(ctx, env, e, p.Name)
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	peerReply(conn, map[string]any{"ext": e.ext(), "auth": auth}, nil)
	if err := e.dump(ctx, env, p.Name, conn); err != nil {
		_ = conn.Close() // the target sees a cut stream and fails
	}
}

// dbAuth: a database owner's password as the server keeps it.
type dbAuth struct {
	Plugin string `json:"plugin,omitempty"` // MariaDB: mysql_native_password
	Hash   string `json:"hash"`
}

var (
	mariadbNativeHashRe = regexp.MustCompile(`^\*[0-9A-F]{40}$`)
	pgScramRe           = regexp.MustCompile(`^SCRAM-SHA-256\$[0-9]{1,7}:[A-Za-z0-9+/=]{1,100}\$[A-Za-z0-9+/=]{1,100}:[A-Za-z0-9+/=]{1,100}$`)
)

// dbOwnerHash reads the owner's password hash (the name is a validated
// database name, so it is safe between quotes).
func dbOwnerHash(ctx context.Context, env *Env, e dbEngine, name string) (dbAuth, error) {
	switch db := e.(type) {
	case mariadb:
		out, err := db.sql(ctx, env, fmt.Sprintf("SELECT JSON_VALUE(Priv, '$.plugin'), JSON_VALUE(Priv, '$.authentication_string') FROM mysql.global_priv WHERE User = '%s' AND Host = 'localhost'", name))
		if err != nil {
			return dbAuth{}, err
		}
		f := strings.Fields(out)
		if len(f) != 2 {
			return dbAuth{}, fmt.Errorf("the database's owner %s was not found", name)
		}
		a := dbAuth{Plugin: f[0], Hash: f[1]}
		if a.Plugin != "mysql_native_password" || !mariadbNativeHashRe.MatchString(a.Hash) {
			return dbAuth{}, fmt.Errorf("the owner of %s signs in with %s, which a transfer does not carry", name, a.Plugin)
		}
		return a, nil
	case postgres:
		out, err := db.psql(ctx, env, "postgres", fmt.Sprintf("SELECT rolpassword FROM pg_authid WHERE rolname = '%s'", name))
		if err != nil {
			return dbAuth{}, err
		}
		a := dbAuth{Hash: strings.TrimSpace(out)}
		if !pgScramRe.MatchString(a.Hash) {
			return dbAuth{}, fmt.Errorf("the owner of %s has no SCRAM password, which a transfer needs", name)
		}
		return a, nil
	}
	return dbAuth{}, errors.New("the database's server is not transferred")
}

// transferKV: the site's Valkey/Redis keys as an export stream.
func transferKV(ctx context.Context, env *Env, conn net.Conn, raw json.RawMessage) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		peerReply(conn, nil, err)
		return
	}
	rc, st, _, err := kvOpen(ctx, env, p.Domain, 0)
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	defer rc.Close()
	dbs, err := kvDatabasesOf(ctx, rc, -1)
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	header := kvExportHeader(ctx, rc, st.Valkey.server(), p.Domain, "", "")
	peerReply(conn, map[string]any{"databases": dbs}, nil)
	if _, err := kvWriteExport(ctx, rc, conn, header, dbs, "", ""); err != nil {
		_ = conn.Close()
	}
}

// transferRsync: rsync as a sender, below one site's home only.
func transferRsync(ctx context.Context, env *Env, conn net.Conn, raw json.RawMessage, logf func(string, ...any)) {
	var p struct {
		Args []string `json:"args"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		peerReply(conn, nil, err)
		return
	}
	args, err := rsyncServerArgs(env.Cfg, p.Args)
	if err != nil {
		peerReply(conn, nil, err)
		return
	}
	if !transferRsyncPathOK(env, args[len(args)-1]) {
		peerReply(conn, nil, errors.New("rsync: only a site's home is sent"))
		return
	}
	peerReply(conn, map[string]any{}, nil)
	ctx, cancel := context.WithTimeout(ctx, 12*time.Hour)
	defer cancel()
	pr, pw, err := os.Pipe()
	if err != nil {
		logf("transfer: rsync: %v", err)
		return
	}
	go func() {
		_, _ = io.Copy(pw, conn)
		pw.Close()
	}()
	_, err = rsyncConfined(ctx, env, pr, conn, moduleRoot(env.Cfg, args[len(args)-1]), args...)
	pr.Close()
	conn.Close()
	if err != nil {
		logf("transfer: rsync: %v", err)
	}
}

// transferRsyncPathOK: the path is a site's home (or below it), or a mail
// domain's folder.
func transferRsyncPathOK(env *Env, target string) bool {
	clean := filepath.Clean(target)
	for _, root := range []string{env.Cfg.SitesRoot, env.Cfg.VmailRoot} {
		if root == "" {
			continue
		}
		rel, err := filepath.Rel(root, clean)
		if err != nil || rel == "." || strings.HasPrefix(rel, "..") {
			continue
		}
		first, _, _ := strings.Cut(rel, string(filepath.Separator))
		if validate.Domain(first) != nil {
			continue
		}
		if root == env.Cfg.SitesRoot {
			if _, _, err := loadSite(env, first); err != nil {
				continue
			}
		}
		return true
	}
	return false
}

// transferNoteSite: the target took this site (only such a site may it switch).
func transferNoteSite(env *Env, nodeID string, raw json.RawMessage) error {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		return err
	}
	_, err := updateTransfer(env, func(st *transferState) error {
		if t := st.target(nodeID); t != nil && !slices.Contains(t.Sites, p.Domain) {
			t.Sites = append(t.Sites, p.Domain)
		}
		return nil
	})
	return err
}

// transferControl: the site's edge for the final switch: the maintenance
// page on or off, and passing the site's requests on to the target.
// A site moves to the target that asks, at the address its pairing was
// offered for: the target cannot point the site anywhere else.
func transferControl(ctx context.Context, env *Env, peer transferPeerInfo, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		Action string `json:"action"` // maintenance_on | maintenance_off | move | unmove
		CA     string `json:"ca"`     // move: the target's local CA (PEM)
	}
	if err := json.Unmarshal(raw, &p); err != nil {
		return nil, err
	}
	if err := validate.Domain(p.Domain); err != nil {
		return nil, err
	}
	if !slices.Contains(peer.Sites, p.Domain) {
		return nil, fmt.Errorf("%s is not a site this server took over", p.Domain)
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	var out map[string]any
	err = withMutate(env, func() error {
		st, _, err := loadSite(env, p.Domain)
		if err != nil {
			return err
		}
		if st.MovedTo != nil && st.MovedTo.Address != peer.Address {
			return fmt.Errorf("%s has moved to another server (%s)", p.Domain, st.MovedTo.Address)
		}
		caFile := transferCAFile(env, p.Domain)
		switch p.Action {
		case "maintenance_on":
			if st.Maintenance == "" {
				st.Maintenance = randomToken(24)
			}
		case "maintenance_off":
			st.Maintenance = ""
		case "move":
			to := peer.Address
			if !strings.Contains(p.CA, "BEGIN CERTIFICATE") || len(p.CA) > 64<<10 {
				return errors.New("ca: the target's local CA certificate (PEM)")
			}
			owner, err := lookupGroupOwner(env, env.Cfg.ProxyGroup)
			if err != nil {
				return err
			}
			if err := env.FS.MkdirAll(env.Cfg.ProxyCertDir, 0o750, owner); err != nil {
				return err
			}
			if err := env.FS.WriteFile(caFile, []byte(p.CA), 0o640, owner); err != nil {
				return err
			}
			st.MovedTo = &siteMove{Address: to, Since: time.Now().UTC()}
			st.Maintenance = "" // the target answers from now on
		case "unmove":
			st.MovedTo = nil
			_ = os.Remove(caFile)
		default:
			return fmt.Errorf("unknown action %q", p.Action)
		}
		l, err := layout(env.Cfg, st)
		if err != nil {
			return err
		}
		var rb undo
		if err := writeEdge(ctx, env, l, &rb); err != nil {
			rb.run()
			return err
		}
		if err := saveSiteState(env, st); err != nil {
			return err
		}
		out = map[string]any{"domain": p.Domain, "maintenance": st.Maintenance != "", "moved_to": ""}
		if st.MovedTo != nil {
			out["moved_to"] = st.MovedTo.Address
		}
		return nil
	})
	return out, err
}

func transferCAFile(env *Env, domain string) string {
	return filepath.Join(env.Cfg.ProxyCertDir, "transfer-"+domain+".ca.pem")
}

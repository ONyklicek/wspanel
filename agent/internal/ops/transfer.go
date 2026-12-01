package ops

import (
	"context"
	"crypto/ecdsa"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Moving sites from one WSPanel server to another (Server → Přenos webů).
//
// The server the sites leave (the source) offers a transfer: it makes its
// own certificate authority, opens its transfer port for the new server's
// address only and shows a one-time code (WSPT1-<fingerprint>-<secret>).
// The new server (the target) dials it, trusts only the certificate with the
// code's fingerprint, and sends the secret with its certificate request; the
// source signs it. From then on every request is mutual TLS, and the source
// answers only the paired targets.
//
// The target's panel creates each site with its own actions (its users,
// ports and configuration are the target's) from the settings the source's
// panel exports, and pulls the data through the link: the site's files
// (rsync), its databases (a dump, the owner's password hash kept, so the
// application's configuration stays valid), its Valkey/Redis keys. A final
// switch puts up the maintenance page on the source, syncs a last time, and
// makes the source pass the site's requests on to the target until DNS
// points there.
//
// Nothing of the agent's whitelist is reachable through the link: only the
// requests in transferpeer.go, and the source only sends (rsync as a sender,
// dumps, exports), it never takes a write.

const (
	transferDefaultPort = 7444
	transferCodePrefix  = "WSPT1"
	transferOfferTTL    = 24 * time.Hour
)

type transferPeerInfo struct {
	NodeID  string    `json:"node_id"`
	Name    string    `json:"name,omitempty"` // its host name, as it told
	Address string    `json:"address"`
	Port    int       `json:"port,omitempty"`
	Since   time.Time `json:"since"`
	// PanelURL: the other side's panel (shown to the operator).
	PanelURL string `json:"panel_url,omitempty"`
	// Sites: the sites this target took (asked the source panel to
	// describe); it may switch only those.
	Sites []string `json:"sites,omitempty"`
}

type transferOffer struct {
	TokenHash string    `json:"token_hash"`
	Expires   time.Time `json:"expires"`
	// Allow: the target's address; the port is open for it alone.
	Allow string `json:"allow"`
}

type transferState struct {
	NodeID string `json:"node_id"`
	// The source's side: the port it listens on while it offers or has
	// targets, the open offer, the targets that paired.
	Port    int                `json:"port,omitempty"`
	Offer   *transferOffer     `json:"offer,omitempty"`
	Targets []transferPeerInfo `json:"targets,omitempty"`
	// The target's side: the source it pulls from.
	Source *transferPeerInfo `json:"source,omitempty"`
}

var transferMu sync.Mutex

func transferDir(env *Env) string { return filepath.Join(env.Cfg.StateDir, "transfer") }

func transferFile(env *Env, name string) string { return filepath.Join(transferDir(env), name) }

func writeTransferFile(env *Env, name string, data []byte) error {
	if err := env.FS.MkdirAll(transferDir(env), 0o700, fsx.Root); err != nil {
		return err
	}
	return env.FS.WriteFile(transferFile(env, name), data, 0o600, fsx.Root)
}

func loadTransfer(env *Env) transferState {
	var st transferState
	if b, err := os.ReadFile(transferFile(env, "state.json")); err == nil {
		_ = json.Unmarshal(b, &st)
	}
	return st
}

// updateTransfer changes the state under the lock and saves it.
func updateTransfer(env *Env, fn func(st *transferState) error) (transferState, error) {
	transferMu.Lock()
	defer transferMu.Unlock()
	st := loadTransfer(env)
	if st.NodeID == "" {
		st.NodeID = newNodeID()
	}
	if err := fn(&st); err != nil {
		return st, err
	}
	b, _ := json.MarshalIndent(st, "", "  ")
	return st, writeTransferFile(env, "state.json", b)
}

func (st transferState) offerOpen() bool {
	return st.Offer != nil && time.Now().Before(st.Offer.Expires)
}

func (st transferState) target(nodeID string) *transferPeerInfo {
	for i := range st.Targets {
		if st.Targets[i].NodeID == nodeID {
			return &st.Targets[i]
		}
	}
	return nil
}

// ---------------------------------------------------------------- certificates

// ensureTransferCA: the source's own CA and its server certificate (made
// once; the mirror's CA is a different one).
func ensureTransferCA(env *Env, nodeID string) error {
	if fsx.Exists(transferFile(env, "ca.key")) && fsx.Exists(transferFile(env, "node.crt")) {
		return nil
	}
	caKey, caKeyPEM, err := newECKey()
	if err != nil {
		return err
	}
	now := time.Now()
	tpl := &x509.Certificate{
		SerialNumber:          serial(),
		Subject:               pkix.Name{CommonName: "WSPanel transfer CA " + nodeID},
		NotBefore:             now.Add(-time.Hour),
		NotAfter:              now.AddDate(0, 0, mirrorCertDays),
		IsCA:                  true,
		BasicConstraintsValid: true,
		MaxPathLenZero:        true,
		KeyUsage:              x509.KeyUsageCertSign | x509.KeyUsageCRLSign,
	}
	caDER, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &caKey.PublicKey, caKey)
	if err != nil {
		return err
	}
	ca, _ := x509.ParseCertificate(caDER)
	nodeKey, nodeKeyPEM, err := newECKey()
	if err != nil {
		return err
	}
	nodePEM, err := signNodeCert(ca, caKey, nodeID, &nodeKey.PublicKey, nil)
	if err != nil {
		return err
	}
	for name, data := range map[string][]byte{
		"ca.crt": pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: caDER}), "ca.key": caKeyPEM,
		"node.crt": nodePEM, "node.key": nodeKeyPEM,
	} {
		if err := writeTransferFile(env, name, data); err != nil {
			return err
		}
	}
	return nil
}

func loadTransferCA(env *Env) (*x509.Certificate, *ecdsa.PrivateKey, error) {
	certPEM, err := os.ReadFile(transferFile(env, "ca.crt"))
	if err != nil {
		return nil, nil, err
	}
	keyPEM, err := os.ReadFile(transferFile(env, "ca.key"))
	if err != nil {
		return nil, nil, err
	}
	cb, _ := pem.Decode(certPEM)
	kb, _ := pem.Decode(keyPEM)
	if cb == nil || kb == nil {
		return nil, nil, errors.New("the transfer CA is damaged")
	}
	ca, err := x509.ParseCertificate(cb.Bytes)
	if err != nil {
		return nil, nil, err
	}
	key, err := x509.ParseECPrivateKey(kb.Bytes)
	return ca, key, err
}

// signTransferCSR: the source signs a target's request for the node id the
// target chose (its key never leaves it).
func signTransferCSR(env *Env, csrPEM []byte, nodeID string) ([]byte, error) {
	blk, _ := pem.Decode(csrPEM)
	if blk == nil || blk.Type != "CERTIFICATE REQUEST" {
		return nil, errors.New("not a certificate request")
	}
	csr, err := x509.ParseCertificateRequest(blk.Bytes)
	if err != nil {
		return nil, err
	}
	if err := csr.CheckSignature(); err != nil {
		return nil, err
	}
	if csr.Subject.CommonName != nodeID {
		return nil, errors.New("the request is for another node")
	}
	ca, key, err := loadTransferCA(env)
	if err != nil {
		return nil, err
	}
	return signNodeCert(ca, key, nodeID, csr.PublicKey, nil)
}

func newTransferCode(env *Env) (code, hash string, err error) {
	b, err := os.ReadFile(transferFile(env, "node.crt"))
	if err != nil {
		return "", "", err
	}
	blk, _ := pem.Decode(b)
	if blk == nil {
		return "", "", errors.New("the transfer certificate is damaged")
	}
	secret := make([]byte, 15)
	if _, err := rand.Read(secret); err != nil {
		return "", "", err
	}
	return transferCodePrefix + "-" + b32.EncodeToString(certFingerprint(blk.Bytes)) + "-" + b32.EncodeToString(secret), secretHash(secret), nil
}

func parseTransferCode(code string) (fp, secret []byte, err error) {
	parts := strings.Split(strings.ToUpper(strings.TrimSpace(code)), "-")
	if len(parts) != 3 || parts[0] != transferCodePrefix {
		return nil, nil, protocol.Invalid("code: not a transfer code (WSPT1-…)")
	}
	if fp, err = b32.DecodeString(parts[1]); err != nil || len(fp) != 20 {
		return nil, nil, protocol.Invalid("code: its fingerprint is damaged")
	}
	if secret, err = b32.DecodeString(parts[2]); err != nil || len(secret) != 15 {
		return nil, nil, protocol.Invalid("code: its secret is damaged")
	}
	return fp, secret, nil
}

// transferServerTLS: the source's listener. The client certificate is
// optional at the TLS level (pairing comes without one) and checked per
// request (transferPeerOf).
func transferServerTLS(env *Env) (*tls.Config, error) {
	cert, err := tls.LoadX509KeyPair(transferFile(env, "node.crt"), transferFile(env, "node.key"))
	if err != nil {
		return nil, fmt.Errorf("the transfer certificate: %w", err)
	}
	caPEM, err := os.ReadFile(transferFile(env, "ca.crt"))
	if err != nil {
		return nil, err
	}
	pool := x509.NewCertPool()
	if !pool.AppendCertsFromPEM(caPEM) {
		return nil, errors.New("the transfer CA is damaged")
	}
	return &tls.Config{Certificates: []tls.Certificate{cert}, MinVersion: tls.VersionTLS13, ClientCAs: pool, ClientAuth: tls.VerifyClientCertIfGiven}, nil
}

// transferClientTLS: the target's side, trusting the source's CA and only
// its node name.
func transferClientTLS(env *Env, sourceID string) (*tls.Config, error) {
	cert, err := tls.LoadX509KeyPair(transferFile(env, "client.crt"), transferFile(env, "client.key"))
	if err != nil {
		return nil, fmt.Errorf("the transfer certificate: %w", err)
	}
	caPEM, err := os.ReadFile(transferFile(env, "source-ca.crt"))
	if err != nil {
		return nil, err
	}
	pool := x509.NewCertPool()
	if !pool.AppendCertsFromPEM(caPEM) {
		return nil, errors.New("the source's CA is damaged")
	}
	return &tls.Config{Certificates: []tls.Certificate{cert}, MinVersion: tls.VersionTLS13, RootCAs: pool, ServerName: sourceID}, nil
}

// transferPeerOf: the paired target a connection's certificate belongs to.
func transferPeerOf(env *Env, cs tls.ConnectionState) *transferPeerInfo {
	if len(cs.VerifiedChains) == 0 || len(cs.PeerCertificates) == 0 {
		return nil
	}
	st := loadTransfer(env)
	return st.target(cs.PeerCertificates[0].Subject.CommonName)
}

// ---------------------------------------------------------------- firewall

// transferFirewall opens (or closes) the transfer port for one address.
func transferFirewall(ctx context.Context, env *Env, peer string, port int, open bool) error {
	ips := []string{peer}
	if net.ParseIP(peer) == nil {
		lctx, cancel := context.WithTimeout(ctx, 5*time.Second)
		addrs, err := net.DefaultResolver.LookupHost(lctx, peer)
		cancel()
		if err != nil || len(addrs) == 0 {
			if !open {
				return nil
			}
			return protocol.Invalid("allow: " + peer + " does not resolve: give the new server's IP address")
		}
		ips = addrs
	}
	for _, ip := range ips {
		args := []string{"allow", "from", ip, "to", "any", "port", strconv.Itoa(port), "proto", "tcp", "comment", "wspanel transfer"}
		if !open {
			args = append([]string{"delete"}, args...)
		}
		if _, err := env.Exec.Run(ctx, "ufw", args...); err != nil && open {
			return err
		}
	}
	return nil
}

// ---------------------------------------------------------------- the source's ops

// transferOfferOp (transfer.offer): a code for the new server, and the port
// open for its address only.
func transferOfferOp(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Allow string `json:"allow"` // the target's IP address or host name
		Port  int    `json:"port"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	allow, err := mirrorAddr("allow", p.Allow)
	if err != nil {
		return nil, err
	}
	if p.Port == 0 {
		p.Port = transferDefaultPort
	}
	if p.Port < 1024 || p.Port > 65535 {
		return nil, protocol.Invalid("port: 1024-65535")
	}
	var code string
	st, err := updateTransfer(env, func(st *transferState) error {
		if err := ensureTransferCA(env, st.NodeID); err != nil {
			return err
		}
		if st.Port != 0 && st.Port != p.Port && len(st.Targets) > 0 {
			return protocol.Conflict(fmt.Sprintf("the transfer already listens on %d for a paired server", st.Port))
		}
		c, hash, err := newTransferCode(env)
		if err != nil {
			return err
		}
		code = c
		st.Port = p.Port
		st.Offer = &transferOffer{TokenHash: hash, Expires: time.Now().Add(transferOfferTTL).UTC(), Allow: allow}
		return nil
	})
	if err != nil {
		return nil, err
	}
	if err := transferFirewall(ctx, env, allow, st.Port, true); err != nil {
		return nil, err
	}
	transferListen.ensure(env)
	return map[string]any{"code": code, "port": st.Port, "allow": allow, "expires": st.Offer.Expires}, nil
}

// transferRevoke (transfer.revoke): the open offer, a paired target, or
// everything (node_id "") goes; the port closes for whom it was open.
func transferRevoke(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		NodeID string `json:"node_id"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	var close []string
	st, err := updateTransfer(env, func(st *transferState) error {
		if p.NodeID == "" && st.Offer != nil {
			close = append(close, st.Offer.Allow)
			st.Offer = nil
		}
		keep := st.Targets[:0]
		for _, t := range st.Targets {
			if p.NodeID == "" || t.NodeID == p.NodeID {
				close = append(close, t.Address)
				continue
			}
			keep = append(keep, t)
		}
		st.Targets = keep
		return nil
	})
	if err != nil {
		return nil, err
	}
	for _, a := range slices.Compact(close) {
		if !transferStillAllowed(st, a) {
			_ = transferFirewall(ctx, env, a, st.Port, false)
		}
	}
	transferListen.ensure(env)
	return transferStatusOf(env, st), nil
}

// transferStillAllowed: another offer or target keeps the address open.
func transferStillAllowed(st transferState, addr string) bool {
	if st.Offer != nil && st.Offer.Allow == addr {
		return true
	}
	for _, t := range st.Targets {
		if t.Address == addr {
			return true
		}
	}
	return false
}

func transferStatusOf(env *Env, st transferState) map[string]any {
	out := map[string]any{"node_id": st.NodeID, "port": st.Port, "targets": st.Targets, "listening": transferListen.port() != 0}
	if st.offerOpen() {
		out["offer"] = map[string]any{"allow": st.Offer.Allow, "expires": st.Offer.Expires}
	}
	if st.Targets == nil {
		out["targets"] = []transferPeerInfo{}
	}
	if st.Source != nil {
		out["source"] = st.Source
	}
	moved := []map[string]any{}
	for _, s := range allSiteStates(env.Cfg) {
		if s.MovedTo != nil {
			moved = append(moved, map[string]any{"domain": s.Domain, "address": s.MovedTo.Address, "since": s.MovedTo.Since})
		}
	}
	out["moved"] = moved
	return out
}

func transferStatus(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	return transferStatusOf(env, loadTransfer(env)), nil
}

// ---------------------------------------------------------------- the target's ops

// transferConnect (transfer.connect): the target pairs with the source by
// its address and code.
func transferConnect(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Address string `json:"address"`
		Port    int    `json:"port"`
		Code    string `json:"code"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	addr, err := mirrorAddr("address", p.Address)
	if err != nil {
		return nil, err
	}
	if p.Port == 0 {
		p.Port = transferDefaultPort
	}
	if p.Port < 1 || p.Port > 65535 {
		return nil, protocol.Invalid("port: 1-65535")
	}
	fp, secret, err := parseTransferCode(p.Code)
	if err != nil {
		return nil, err
	}
	st := loadTransfer(env)
	if st.Source != nil {
		return nil, protocol.Conflict("this server is already connected to " + st.Source.Address + ": disconnect it first")
	}
	nodeID := st.NodeID
	if nodeID == "" {
		st, err = updateTransfer(env, func(*transferState) error { return nil })
		if err != nil {
			return nil, err
		}
		nodeID = st.NodeID
	}
	key, keyPEM, err := newECKey()
	if err != nil {
		return nil, err
	}
	der, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{Subject: pkix.Name{CommonName: nodeID}}, key)
	if err != nil {
		return nil, err
	}
	csr := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE REQUEST", Bytes: der})
	d := &tls.Dialer{NetDialer: &net.Dialer{Timeout: peerDialTimeout}, Config: pinnedTLS(fp)}
	c, err := d.DialContext(ctx, "tcp", net.JoinHostPort(addr, strconv.Itoa(p.Port)))
	if err != nil {
		return nil, protocol.Conflict(fmt.Sprintf("cannot reach %s:%d: %v (is the transfer offered there, and its port open for this server?)", addr, p.Port, err))
	}
	defer c.Close()
	name, _ := os.Hostname()
	var ans struct {
		CA       string `json:"ca"`
		Cert     string `json:"cert"`
		NodeID   string `json:"node_id"`
		Name     string `json:"name"`
		PanelURL string `json:"panel_url"`
	}
	if err := peerRoundTrip(c, "join", map[string]any{"secret": hex.EncodeToString(secret), "csr": string(csr), "node_id": nodeID, "name": name, "panel_url": panelURL(env)}, &ans); err != nil {
		return nil, protocol.Conflict(err.Error())
	}
	if !strings.HasPrefix(ans.NodeID, "node-") {
		return nil, errors.New("the source answered without its node id")
	}
	for n, b := range map[string][]byte{"client.key": keyPEM, "client.crt": []byte(ans.Cert), "source-ca.crt": []byte(ans.CA)} {
		if err := writeTransferFile(env, n, b); err != nil {
			return nil, err
		}
	}
	st, err = updateTransfer(env, func(st *transferState) error {
		st.Source = &transferPeerInfo{NodeID: ans.NodeID, Name: ans.Name, Address: addr, Port: p.Port, Since: time.Now().UTC(), PanelURL: ans.PanelURL}
		return nil
	})
	if err != nil {
		return nil, err
	}
	return transferStatusOf(env, st), nil
}

// transferDisconnect (transfer.disconnect): the target forgets its source
// (and tells it, when it answers, so its port closes for this server).
func transferDisconnect(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if loadTransfer(env).Source != nil {
		cctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		_ = transferCall(cctx, env, "leave", map[string]any{}, nil)
		cancel()
	}
	st, err := updateTransfer(env, func(st *transferState) error {
		st.Source = nil
		return nil
	})
	if err != nil {
		return nil, err
	}
	for _, f := range []string{"client.key", "client.crt", "source-ca.crt"} {
		_ = os.Remove(transferFile(env, f))
	}
	return transferStatusOf(env, st), nil
}

// ---------------------------------------------------------------- the target's dialing

func transferDial(ctx context.Context, env *Env) (*tls.Conn, error) {
	st := loadTransfer(env)
	if st.Source == nil {
		return nil, protocol.Conflict("this server is not connected to a source server (Server → Přenos webů)")
	}
	cfg, err := transferClientTLS(env, st.Source.NodeID)
	if err != nil {
		return nil, err
	}
	d := &tls.Dialer{NetDialer: &net.Dialer{Timeout: peerDialTimeout, KeepAlive: 15 * time.Second}, Config: cfg}
	c, err := d.DialContext(ctx, "tcp", net.JoinHostPort(st.Source.Address, strconv.Itoa(st.Source.Port)))
	if err != nil {
		return nil, protocol.Conflict(fmt.Sprintf("the source server %s does not answer: %v", st.Source.Address, err))
	}
	return c.(*tls.Conn), nil
}

func transferCall(ctx context.Context, env *Env, op string, params any, out any) error {
	conn, err := transferDial(ctx, env)
	if err != nil {
		return err
	}
	defer conn.Close()
	stop := context.AfterFunc(ctx, func() { conn.Close() })
	defer stop()
	if err := peerRoundTrip(conn, op, params, out); err != nil {
		return transferRefused(err)
	}
	return nil
}

// transferStream: a request whose answer is followed by a stream; the
// caller reads the stream and calls done.
func transferStream(ctx context.Context, env *Env, op string, params any, out any) (io.Reader, func(), error) {
	conn, err := transferDial(ctx, env)
	if err != nil {
		return nil, nil, err
	}
	stop := context.AfterFunc(ctx, func() { conn.Close() })
	br, err := peerSend(conn, op, params, out)
	if err != nil {
		stop()
		conn.Close()
		return nil, nil, transferRefused(err)
	}
	return br, func() { stop(); conn.Close() }, nil
}

// transferRefused: the source's own words, as a conflict the panel shows.
func transferRefused(err error) error {
	msg := err.Error()
	if _, rest, ok := strings.Cut(msg, ": "); ok && strings.HasPrefix(msg, "the peer refused") {
		return protocol.Conflict("the source server: " + rest)
	}
	return err
}

// ---------------------------------------------------------------- the listener

type transferListener struct {
	mu    sync.Mutex
	ln    net.Listener
	at    int
	ctx   context.Context
	logf  func(string, ...any)
	ready bool
}

var transferListen transferListener

func (t *transferListener) port() int {
	t.mu.Lock()
	defer t.mu.Unlock()
	return t.at
}

// ensure binds the port while there is an offer or a paired target.
func (t *transferListener) ensure(env *Env) {
	t.mu.Lock()
	defer t.mu.Unlock()
	if !t.ready || env.Cfg.DryRun {
		return
	}
	st := loadTransfer(env)
	want := 0
	if (st.offerOpen() || len(st.Targets) > 0) && fsx.Exists(transferFile(env, "node.crt")) {
		want = st.Port
	}
	if want == t.at && (want == 0 || t.ln != nil) {
		return
	}
	if t.ln != nil {
		t.ln.Close()
		t.ln, t.at = nil, 0
	}
	if want == 0 {
		return
	}
	cfg, err := transferServerTLS(env)
	if err != nil {
		t.logf("transfer: %v", err)
		return
	}
	ln, err := tls.Listen("tcp", ":"+strconv.Itoa(want), cfg)
	if err != nil {
		t.logf("transfer: listening on %d: %v", want, err)
		return
	}
	t.ln, t.at = ln, want
	t.logf("transfer: listening on %d", want)
	ctx, logf := t.ctx, t.logf
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go serveTransfer(ctx, env, c.(*tls.Conn), logf)
		}
	}()
}

// TransferRun keeps the listener up while it is needed and closes the port
// of an offer nobody took in time. Started by the agent.
func TransferRun(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	transferListen.mu.Lock()
	transferListen.ctx, transferListen.logf, transferListen.ready = ctx, logf, true
	transferListen.mu.Unlock()
	tick := time.NewTicker(time.Minute)
	defer tick.Stop()
	for {
		transferExpire(ctx, env)
		transferListen.ensure(env)
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// transferExpire: an offer past its time goes, and its port closes.
func transferExpire(ctx context.Context, env *Env) {
	st := loadTransfer(env)
	if st.Offer == nil || st.offerOpen() {
		return
	}
	allow := st.Offer.Allow
	st, err := updateTransfer(env, func(st *transferState) error {
		if st.Offer != nil && !st.offerOpen() {
			st.Offer = nil
		}
		return nil
	})
	if err == nil && !transferStillAllowed(st, allow) {
		_ = transferFirewall(ctx, env, allow, st.Port, false)
	}
}

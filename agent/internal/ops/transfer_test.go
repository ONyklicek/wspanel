package ops

import (
	"bufio"
	"context"
	"crypto/tls"
	"encoding/json"
	"net"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// transferServe runs the source's listener for a test (TransferRun does it
// in the agent, which a dry run skips).
func transferServe(t *testing.T, env *Env) int {
	t.Helper()
	cfg, err := transferServerTLS(env)
	if err != nil {
		t.Fatal(err)
	}
	ln, err := tls.Listen("tcp", "127.0.0.1:0", cfg)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { ln.Close() })
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go serveTransfer(context.Background(), env, c.(*tls.Conn), t.Logf)
		}
	}()
	return ln.Addr().(*net.TCPAddr).Port
}

// transferOffered: a source with an offer for 127.0.0.1 and its listener.
func transferOffered(t *testing.T) (*Env, *executor.DryRun, string, int) {
	t.Helper()
	src, dr := testEnv(t)
	out, err := call(t, src, transferOfferOp, map[string]any{"allow": "127.0.0.1"})
	if err != nil {
		t.Fatal(err)
	}
	code := out.(map[string]any)["code"].(string)
	return src, dr, code, transferServe(t, src)
}

func TestTransferPairsByCodeOnceAndAnswersOnlyThePairedServer(t *testing.T) {
	src, srcDr, code, port := transferOffered(t)
	if !ranLike(srcDr, "ufw allow from 127.0.0.1 to any port 7444 proto tcp comment wspanel transfer") {
		t.Fatalf("the port is not opened for the target alone: %v", srcDr.Calls())
	}
	if _, err := call(t, src, siteCreate, map[string]string{"domain": "moving.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}

	tgt, _ := testEnv(t)
	if _, err := call(t, tgt, transferConnect, map[string]any{"address": "127.0.0.1", "port": port, "code": "WSPT1-AAAA-BBBB"}); err == nil {
		t.Fatal("a damaged code was taken")
	}
	// The right fingerprint with a wrong secret.
	fp, _, _ := parseTransferCode(code)
	wrong := transferCodePrefix + "-" + b32.EncodeToString(fp) + "-" + b32.EncodeToString(make([]byte, 15))
	if _, err := call(t, tgt, transferConnect, map[string]any{"address": "127.0.0.1", "port": port, "code": wrong}); err == nil || !strings.Contains(err.Error(), "wrong") {
		t.Fatalf("a wrong secret: %v", err)
	}
	if _, err := call(t, tgt, transferConnect, map[string]any{"address": "127.0.0.1", "port": port, "code": code}); err != nil {
		t.Fatal(err)
	}
	if s := loadTransfer(src); len(s.Targets) != 1 || s.Offer != nil || s.Targets[0].Address != "127.0.0.1" {
		t.Fatalf("the source's state after pairing: %+v", s)
	}
	out, err := call(t, tgt, transferSites, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(out)
	if !strings.Contains(string(b), `"domain":"moving.example.com"`) || !strings.Contains(string(b), `"user":"web_moving_example_com"`) {
		t.Fatalf("the source's sites: %s", b)
	}

	// The code works once.
	other, _ := testEnv(t)
	if _, err := call(t, other, transferConnect, map[string]any{"address": "127.0.0.1", "port": port, "code": code}); err == nil || !strings.Contains(err.Error(), "offers no transfer") {
		t.Fatalf("a used code: %v", err)
	}

	// A connection without the paired certificate gets nothing.
	c, err := tls.Dial("tcp", "127.0.0.1:"+strconv.Itoa(port), pinnedTLS(fp))
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close()
	if err := peerRoundTrip(c, "sites", map[string]any{}, nil); err == nil || !strings.Contains(err.Error(), "not a paired server") {
		t.Fatalf("an unpaired connection: %v", err)
	}

	// Revoking the target closes its port and its access.
	if _, err := call(t, src, transferRevoke, map[string]any{"node_id": loadTransfer(src).Targets[0].NodeID}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(srcDr, "ufw delete allow from 127.0.0.1 to any port 7444") {
		t.Fatal("the port stays open after the revoke")
	}
	if _, err := call(t, tgt, transferSites, map[string]any{}); err == nil {
		t.Fatal("a revoked target still gets answers")
	}
}

func TestTransferCodeIsForTheOfferedAddressOnly(t *testing.T) {
	src, _ := testEnv(t)
	out, err := call(t, src, transferOfferOp, map[string]any{"allow": "192.0.2.10"})
	if err != nil {
		t.Fatal(err)
	}
	port := transferServe(t, src)
	tgt, _ := testEnv(t)
	_, err = call(t, tgt, transferConnect, map[string]any{"address": "127.0.0.1", "port": port, "code": out.(map[string]any)["code"]})
	if err == nil || !strings.Contains(err.Error(), "the code is for 192.0.2.10") {
		t.Fatalf("pairing from another address: %v", err)
	}
}

func TestTransferRsyncSendsOnlyASitesHome(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "a.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	root := env.Cfg.SitesRoot
	for path, ok := range map[string]bool{
		root + "/a.example.com/":             true,
		root + "/a.example.com/shared":       true,
		root + "/b.example.com/":             false, // no such site
		root + "/":                           false,
		root + "/a.example.com/../b.example": false,
		filepath.Dir(root) + "/etc":          false,
		root + "/.trash/a.example.com":       false,
	} {
		if got := transferRsyncPathOK(env, path); got != ok {
			t.Errorf("%s: %v, want %v", path, got, ok)
		}
	}
	args := transferRsyncArgs(env.Cfg, "a.example.com", root+"/a.example.com", "web_a_example_com", "wsc_9", false)
	joined := strings.Join(args, " ")
	if strings.Contains(joined, "-a ") || strings.Contains(joined, "-aH") {
		t.Errorf("-a keeps the source's owners and devices: %s", joined)
	}
	if strings.Contains(joined, "A ") || strings.Contains(joined, "--acls") {
		t.Errorf("the source's ACLs name its own users: %s", joined)
	}
	for _, want := range []string{"--chown=web_a_example_com:wsc_9", "--no-devices", "--no-specials", "--chmod=ug-s", "--exclude=/shared/.env", "--exclude=/.ssh/", "--exclude=/mounts/", "--delete", "source:sites/a.example.com/ " + root + "/a.example.com/"} {
		if !strings.Contains(joined, want) {
			t.Errorf("rsync without %q: %s", want, joined)
		}
	}
	if strings.Contains(strings.Join(transferRsyncArgs(env.Cfg, "a.example.com", root+"/a.example.com", "x", "x", true), " "), ".env") {
		t.Error("the first copy leaves the env file out")
	}
}

func TestAMovedSitePassesItsRequestsOnCheckingTheNewServer(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "m.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	peer := transferPeerInfo{NodeID: "node-1", Address: "2001:db8::7", Sites: []string{"m.example.com"}}
	// A site the target did not take is not its to switch.
	raw0, _ := json.Marshal(map[string]string{"domain": "m.example.com", "action": "maintenance_on"})
	if _, err := transferControl(context.Background(), env, transferPeerInfo{NodeID: "node-2", Address: "192.0.2.9"}, raw0); err == nil {
		t.Fatal("a target switched a site it did not take")
	}
	ctl := func(action, ca string) {
		t.Helper()
		raw, _ := json.Marshal(map[string]string{"domain": "m.example.com", "action": action, "ca": ca})
		if _, err := transferControl(context.Background(), env, peer, raw); err != nil {
			t.Fatal(err)
		}
	}
	edge := func() string {
		b, _ := os.ReadFile(filepath.Join(env.Cfg.ProxySitesDir, "m.example.com.caddy"))
		return string(b)
	}
	ctl("maintenance_on", "")
	if !strings.Contains(edge(), "Probíhá krátká údržba") {
		t.Fatal("no maintenance page")
	}
	ctl("move", "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n")
	e := edge()
	for _, want := range []string{"reverse_proxy https://[2001:db8::7]:443", "tls_server_name m.example.com", "tls_trust_pool file " + transferCAFile(env, "m.example.com") + " /etc/ssl/certs/ca-certificates.crt"} {
		if !strings.Contains(e, want) {
			t.Fatalf("the moved site's edge lacks %q:\n%s", want, e)
		}
	}
	if strings.Contains(e, "údržba") || strings.Contains(e, "insecure") {
		t.Fatalf("a moved site keeps its maintenance page, or skips the check:\n%s", e)
	}
	if _, err := os.Stat(transferCAFile(env, "m.example.com")); err != nil {
		t.Fatal("the new server's CA is not kept for the edge")
	}
	other := transferPeerInfo{NodeID: "node-2", Address: "192.0.2.9", Sites: []string{"m.example.com"}}
	rawU, _ := json.Marshal(map[string]string{"domain": "m.example.com", "action": "unmove"})
	if _, err := transferControl(context.Background(), env, other, rawU); err == nil {
		t.Fatal("another target took over a site moved elsewhere")
	}
	ctl("unmove", "")
	if strings.Contains(edge(), "reverse_proxy https://") {
		t.Fatal("still passed on after unmove")
	}
	raw, _ := json.Marshal(map[string]string{"domain": "m.example.com", "action": "move", "ca": "not a certificate"})
	if _, err := transferControl(context.Background(), env, peer, raw); err == nil {
		t.Fatal("a move without the new server's CA")
	}
}

func TestTransferredDatabaseOwnersKeepTheirPasswordHash(t *testing.T) {
	env, dr := testEnv(t)
	const native = "*0123456789ABCDEF0123456789ABCDEF01234567"
	if err := setOwnerHash(context.Background(), env, mariadb{}, "c1_shop", dbAuth{Plugin: "mysql_native_password", Hash: native}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "ALTER USER 'c1_shop'@'localhost' IDENTIFIED BY PASSWORD '"+native+"'") {
		var stdins []string
		for _, c := range dr.Calls() {
			stdins = append(stdins, c.Stdin)
		}
		if !strings.Contains(strings.Join(stdins, "\n"), "ALTER USER 'c1_shop'@'localhost' IDENTIFIED BY PASSWORD '"+native+"'") {
			t.Fatalf("no ALTER USER with the hash: %v", stdins)
		}
	}
	for _, a := range []dbAuth{
		{Plugin: "ed25519", Hash: native},
		{Plugin: "mysql_native_password", Hash: "*01'; DROP USER root; --"},
	} {
		if err := setOwnerHash(context.Background(), env, mariadb{}, "c1_shop", a); err == nil {
			t.Errorf("%+v was taken", a)
		}
	}
	scram := "SCRAM-SHA-256$4096:c2FsdA==$c3RvcmVk:c2VydmVy"
	if err := setOwnerHash(context.Background(), env, postgres{}, "c1_shop", dbAuth{Hash: scram}); err != nil {
		t.Fatal(err)
	}
	if err := setOwnerHash(context.Background(), env, postgres{}, "c1_shop", dbAuth{Hash: "md5abc"}); err == nil {
		t.Fatal("an md5 hash was taken")
	}

	// The source reads the hash and refuses what it cannot carry.
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if strings.Contains(c.Stdin, "mysql.global_priv") {
			return executor.Result{Stdout: "mysql_native_password\t" + native + "\n"}, nil
		}
		return executor.Result{}, nil
	}
	a, err := dbOwnerHash(context.Background(), env, mariadb{}, "c1_shop")
	if err != nil || a.Hash != native {
		t.Fatalf("hash %+v, %v", a, err)
	}
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		return executor.Result{Stdout: "ed25519\tabc\n"}, nil
	}
	if _, err := dbOwnerHash(context.Background(), env, mariadb{}, "c1_shop"); err == nil {
		t.Fatal("an ed25519 owner was sent on")
	}
}

func TestRsyncStatsAreRead(t *testing.T) {
	s := parseRsyncStats("Number of files: 1,234 (reg: 1,000, dir: 234)\nNumber of regular files transferred: 12\nTotal file size: 5,000,000 bytes\nTotal transferred file size: 40,000 bytes\n")
	if s["files"] != int64(1234) || s["transferred"] != int64(12) || s["bytes"] != int64(5000000) || s["bytes_transferred"] != int64(40000) {
		t.Fatalf("%v", s)
	}
	_ = bufio.NewReader
}

// A transferred protected area takes a bcrypt hash and nothing else (it is
// written into the edge's Caddyfile).
func TestATransferredPasswordHashIsABcryptHashOnly(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "h.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	good := "$2a$14$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0"
	if _, err := call(t, env, siteEdge, map[string]any{"domain": "h.example.com", "auth_path": "/admin", "auth_user": "boss", "auth_bcrypt": good}); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(filepath.Join(env.Cfg.ProxySitesDir, "h.example.com.caddy"))
	if !strings.Contains(string(b), "boss "+good) {
		t.Fatalf("the hash is not in the edge:\n%s", b)
	}
	for _, bad := range []string{good + "\n}\nimport /etc/passwd", "plain-password", "$2a$14$short"} {
		if _, err := call(t, env, siteEdge, map[string]any{"domain": "h.example.com", "auth_path": "/admin", "auth_user": "other", "auth_bcrypt": bad}); err == nil {
			t.Errorf("%q was taken", bad)
		}
	}
}

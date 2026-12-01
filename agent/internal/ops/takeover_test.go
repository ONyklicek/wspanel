package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"os/user"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

func takeoverEnv(t *testing.T, st string) (*Env, *executor.DryRun) {
	t.Helper()
	env, dr := testEnv(t)
	env.Cfg.ProxyConfig = filepath.Join(t.TempDir(), "panel-proxy", "Caddyfile")
	if err := os.MkdirAll(filepath.Dir(env.Cfg.ProxyConfig), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(env.Cfg.StateDir, 0o700); err != nil {
		t.Fatal(err)
	}
	if st != "" {
		if err := os.WriteFile(takeoverFile(env), []byte(st), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return env, dr
}

const takeoverPending = `{"state":"pending","http_port":8080,"https_port":8444,"services":["apache2.service","nginx.service"],"panel_tls":true}`

func readFile(t *testing.T, p string) string {
	t.Helper()
	b, err := os.ReadFile(p)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func TestTakeoverSwitchesTheEdgeOntoTheWebPortsAndBack(t *testing.T) {
	env, dr := takeoverEnv(t, takeoverPending)
	if _, err := call(t, env, takeoverSwitch, map[string]any{}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"systemctl stop apache2.service", "systemctl stop nginx.service", "systemctl reload panel-proxy.service",
		"systemctl disable apache2.service", "systemctl mask apache2.service", "systemctl mask nginx.service"} {
		if !ranLike(dr, want) {
			t.Errorf("%q did not run", want)
		}
	}
	if p := readFile(t, takeoverPortsFile(env)); strings.Contains(p, "http_port") {
		t.Errorf("the edge stays aside: %s", p)
	}
	if p := readFile(t, takeoverPanelTLSFile(env)); strings.Contains(p, "tls internal") {
		t.Errorf("the panel keeps its internal certificate: %s", p)
	}
	st, _ := loadTakeover(env)
	if st == nil || st.State != "switched" || st.SwitchedAt == "" {
		t.Fatalf("state: %+v", st)
	}
	if _, err := call(t, env, takeoverSwitch, map[string]any{}); code(err) != "conflict" {
		t.Errorf("a second switch: %v", err)
	}

	if _, err := call(t, env, takeoverRollback, map[string]any{}); err != nil {
		t.Fatal(err)
	}
	if p := readFile(t, takeoverPortsFile(env)); !strings.Contains(p, "http_port 8080\nhttps_port 8444") {
		t.Errorf("the edge is not aside again: %s", p)
	}
	if p := readFile(t, takeoverPanelTLSFile(env)); !strings.Contains(p, "tls internal") {
		t.Errorf("the panel's certificate: %s", p)
	}
	for _, want := range []string{"systemctl unmask apache2.service", "systemctl enable nginx.service", "systemctl start apache2.service"} {
		if !ranLike(dr, want) {
			t.Errorf("%q did not run", want)
		}
	}
	if st, _ := loadTakeover(env); st.State != "pending" {
		t.Errorf("state: %+v", st)
	}

	if _, err := call(t, env, takeoverFinish, map[string]any{}); code(err) != "conflict" {
		t.Errorf("finished before the switch: %v", err)
	}
	_, _ = call(t, env, takeoverSwitch, map[string]any{})
	if _, err := call(t, env, takeoverFinish, map[string]any{}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "ufw delete allow 8444/tcp") {
		t.Error("the checking port stays open")
	}
	out, _ := call(t, env, takeoverStatus, map[string]any{})
	if out.(map[string]any)["state"] != "none" {
		t.Errorf("status after finish: %v", out)
	}
}

func TestATakeoverThatCannotReloadTheEdgePutsTheOldServerBack(t *testing.T) {
	env, dr := takeoverEnv(t, takeoverPending)
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "systemctl" && len(c.Args) == 2 && c.Args[0] == "reload" && strings.Contains(readFile(t, takeoverPortsFile(env)), "on 80 and 443") {
			return executor.Result{Stderr: "address in use"}, errors.New("exit 1")
		}
		return executor.Result{}, nil
	}
	if _, err := call(t, env, takeoverSwitch, map[string]any{}); err == nil {
		t.Fatal("switched")
	}
	if !ranLike(dr, "systemctl start apache2.service") || !ranLike(dr, "systemctl start nginx.service") {
		t.Error("the old web servers were not started again")
	}
	if ranLike(dr, "systemctl mask") {
		t.Error("masked although the switch failed")
	}
	if p := readFile(t, takeoverPortsFile(env)); !strings.Contains(p, "https_port 8444") {
		t.Errorf("the edge is not aside: %s", p)
	}
	if st, _ := loadTakeover(env); st.State != "pending" {
		t.Errorf("state: %+v", st)
	}
}

func TestTakeoverStateIsChecked(t *testing.T) {
	for _, bad := range []string{
		`{"state":"pending","http_port":8080,"https_port":8444,"services":["apache2.service; reboot"]}`,
		`{"state":"pending","http_port":8080,"https_port":8444,"services":["/etc/x"]}`,
		`{"state":"maybe","http_port":8080,"https_port":8444}`,
		`{"state":"pending","http_port":0,"https_port":8444}`,
	} {
		env, _ := takeoverEnv(t, bad)
		if _, err := call(t, env, takeoverSwitch, map[string]any{}); err == nil {
			t.Errorf("%s was taken", bad)
		}
	}
	env, _ := takeoverEnv(t, "")
	out, err := call(t, env, takeoverStatus, map[string]any{})
	if err != nil || out.(map[string]any)["state"] != "none" {
		t.Errorf("no takeover: %v %v", out, err)
	}
	if _, err := call(t, env, takeoverStopOld, map[string]any{}); code(err) != "conflict" {
		t.Errorf("stop without a takeover: %v", err)
	}
}

func TestALocalImportRunsHereWithoutSSHAndAsTheFilesOwner(t *testing.T) {
	env, dr := testEnv(t)
	s := sshSource{Host: importLocal}
	if err := s.check(); err != nil || s.User != "root" {
		t.Fatalf("%+v %v", s, err)
	}
	if !s.trusted(env) {
		t.Error("this server needs no host key")
	}
	s.as = "jan"
	name, args := s.command(env, s.senderPrefix()+"rsync --server --sender . /home/jan/www/")
	if name != "import-shell" || strings.Join(args, " ") != "-c runuser -u jan -- rsync --server --sender . /home/jan/www/" {
		t.Errorf("%s %v", name, args)
	}
	raw, _ := json.Marshal(map[string]any{"host": "local"})
	out, err := importProbe(context.Background(), env, raw)
	if err != nil || out.(map[string]any)["trusted"] != true {
		t.Fatalf("%v %v", out, err)
	}
	if ranLike(dr, "ssh-keyscan") || ranLike(dr, "ssh ") {
		t.Error("SSH for this server itself")
	}
	if !ranLike(dr, "import-shell -c bash -s -- 'list'") {
		t.Errorf("the probe did not run here: %v", callLines(dr))
	}
}

func TestALocalImportReadsNeitherAsRootNorFromThePanel(t *testing.T) {
	env, _ := testEnv(t)
	root, _ := filepath.EvalSymlinks(t.TempDir())
	old := localImportRoots
	localImportRoots = []string{root + "/"}
	t.Cleanup(func() { localImportRoots = old })
	site := filepath.Join(root, "blog")
	if err := os.MkdirAll(site, 0o755); err != nil {
		t.Fatal(err)
	}
	me, _ := uidOfCurrent()
	acct, err := localImportAccount(env, site, "")
	if me == "root" {
		if code(err) != "conflict" {
			t.Errorf("root's files: %q %v", acct, err)
		}
	} else if err != nil || acct != me {
		t.Errorf("the owner: %q %v", acct, err)
	}
	if _, err := localImportAccount(env, site, "root"); code(err) != "conflict" {
		t.Errorf("as root: %v", err)
	}
	for _, p := range []string{"/etc", env.Cfg.SitesRoot, "/"} {
		_ = os.MkdirAll(p, 0o755)
		if _, err := localImportAccount(env, p, ""); err == nil {
			t.Errorf("%s was taken", p)
		}
	}
	// A link from an allowed place into the panel's own.
	if err := os.MkdirAll(env.Cfg.SitesRoot, 0o755); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(root, "sneaky")
	if err := os.Symlink(env.Cfg.SitesRoot, link); err != nil {
		t.Fatal(err)
	}
	if _, err := localImportAccount(env, link, ""); err == nil {
		t.Error("a link into the panel's sites was followed")
	}
}

func uidOfCurrent() (string, error) {
	u, err := user.Current()
	if err != nil {
		return "", err
	}
	return u.Username, nil
}

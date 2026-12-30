package ops

import (
	"errors"
	"fmt"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

const sshTestKeyFP = "SHA256:FjeHr8sYcsBiS5quMW9NPUeKgW3t+iYHtxYuSPQEA0U"

func TestSSHLoginsAreReadFromWhatSshdItselfWrote(t *testing.T) {
	env, dr := testEnv(t)
	out, err := call(t, env, sysSSHLogins, map[string]any{"since": 0})
	if err != nil || len(dr.Calls()) != 0 || out.(map[string]any)["now"].(int64) < time.Now().Add(-time.Minute).UnixMicro() {
		t.Fatalf("the first question only learns the time: %v %v", out, err)
	}
	since := time.Now().Add(-time.Minute).UnixMicro()
	line := func(after int64, msg string) string {
		return fmt.Sprintf(`{"__REALTIME_TIMESTAMP":"%d","MESSAGE":%q}`, since+after, msg)
	}
	dr.Responder = func(executor.Call) (executor.Result, error) {
		return executor.Result{Stdout: strings.Join([]string{
			line(0, "Accepted password for old from 192.0.2.1 port 1 ssh2"), // told the last time
			line(5, "Accepted publickey for root from 2001:db8::1 port 51241 ssh2: ED25519 "+sshTestKeyFP),
			line(3, "Accepted password for administrator from 192.0.2.7 port 2222 ssh2"),
			line(6, "Accepted nonsense"),
			`{"__REALTIME_TIMESTAMP":"1","MESSAGE":[1,2]}`, "",
		}, "\n")}, nil
	}
	out, err = call(t, env, sysSSHLogins, map[string]any{"since": since})
	if err != nil {
		t.Fatal(err)
	}
	got := out.(map[string]any)["logins"].([]sshLogin)
	if len(got) != 2 || got[0].User != "administrator" || got[0].Method != "password" || got[0].Address != "192.0.2.7" ||
		got[1].User != "root" || got[1].Address != "2001:db8::1" || got[1].Key != sshTestKeyFP || got[1].At != since+5 {
		t.Fatalf("%+v", got)
	}
	args := strings.Join(dr.Calls()[0].Args, " ") + " "
	if !strings.HasPrefix(args, "_UID=0 _COMM=sshd _COMM=sshd-session --since @") {
		t.Errorf("anyone can log under sshd's name: %s", args)
	}

	// A site that signs in all the time does not push the server's out.
	dr.Responder = nil
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "s.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	siteUser := ""
	for u := range siteAccounts(env) {
		siteUser = u
	}
	dr.Responder = func(executor.Call) (executor.Result, error) {
		many := []string{line(1, "Accepted password for root from 192.0.2.9 port 1 ssh2")}
		for i := range sshLoginsMost + 3 {
			many = append(many, line(int64(i+2), "Accepted password for "+siteUser+" from 192.0.2.1 port 1 ssh2"))
		}
		return executor.Result{Stdout: strings.Join(many, "\n") + "\n"}, nil
	}
	out, err = call(t, env, sysSSHLogins, map[string]any{"since": since})
	if err != nil {
		t.Fatal(err)
	}
	got = out.(map[string]any)["logins"].([]sshLogin)
	if len(got) != sshLoginsMost+1 || got[0].User != "root" || got[1].Site == "" || out.(map[string]any)["dropped"] != 0 {
		t.Errorf("%d logins, the first %+v", len(got), got[0])
	}

	// journalctl ends with 1 when nothing matched; a real failure says why.
	for stderr, fails := range map[string]bool{"": false, "Failed to open journal": true} {
		dr.Responder = func(executor.Call) (executor.Result, error) {
			return executor.Result{ExitCode: 1, Stderr: stderr}, errors.New("exit status 1")
		}
		if _, err := call(t, env, sysSSHLogins, map[string]any{"since": since}); (err != nil) != fails {
			t.Errorf("%q: %v", stderr, err)
		}
	}
}

func TestOnlyTheListedSSHConnectionIsEnded(t *testing.T) {
	env, dr := testEnv(t)
	show := map[string]string{
		"12": "Id=12\nName=root\nRemoteHost=192.0.2.7\nService=sshd\nLeader=400\nClass=user\nState=active\nTTY=pts/0\nTimestampMonotonic=5\n",
		"13": "Id=13\nName=root\nRemoteHost=\nService=systemd-user\nLeader=401\nClass=manager\nState=active\n",
		"14": "Id=14\nName=root\nRemoteHost=192.0.2.8\nService=sshd\nLeader=402\nClass=user\nState=closing\n",
		"15": "Id=15\nName=x\nService=login\nLeader=403\nClass=user\nState=active\nTTY=tty1\n",
	}
	ended := ""
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch c.Args[0] {
		case "list-sessions":
			return executor.Result{Stdout: "12 0 root - 400 user pts/0 no -\n13 0 root - 401 manager - no -\n14 0 root\n15 0 x\n16 0 gone\n"}, nil
		case "terminate-session":
			ended += c.Args[1] + " "
			return executor.Result{}, nil
		}
		if s, ok := show[c.Args[1]]; ok {
			return executor.Result{Stdout: s}, nil
		}
		return executor.Result{ExitCode: 1}, errors.New("no such session")
	}
	out, err := call(t, env, sysSSHSessions, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	got := out.(map[string]any)["sessions"].([]sshSession)
	if len(got) != 1 || got[0].ID != "12" || got[0].Leader != 400 || got[0].Address != "192.0.2.7" || got[0].TTY != "pts/0" {
		t.Fatalf("%+v", got)
	}
	for _, bad := range []struct {
		params map[string]any
		want   string
	}{
		{map[string]any{"id": "12", "leader": 399}, protocol.CodeConflict}, // the number was given to another
		{map[string]any{"id": "13", "leader": 401}, protocol.CodeConflict}, // not a connection
		{map[string]any{"id": "15", "leader": 403}, protocol.CodeConflict}, // the server's own console
		{map[string]any{"id": "16", "leader": 1}, protocol.CodeConflict},
		{map[string]any{"id": "--all", "leader": 1}, protocol.CodeInvalidParams},
	} {
		if _, err := call(t, env, sysSSHEnd, bad.params); code(err) != bad.want {
			t.Errorf("%v: %v", bad.params, err)
		}
	}
	if ended != "" {
		t.Fatalf("ended %q", ended)
	}
	if _, err := call(t, env, sysSSHEnd, map[string]any{"id": "12", "leader": 400}); err != nil || ended != "12 " {
		t.Errorf("%v %q", err, ended)
	}
}

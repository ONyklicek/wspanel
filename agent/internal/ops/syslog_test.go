package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/protocol"
)

func TestServerLogsComeFromAFixedSetOfSources(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, sysLog, map[string]any{"source": "mail", "since": "24h", "priority": "warning"}); err != nil {
		t.Fatal(err)
	}
	c := dr.Calls()[len(dr.Calls())-1]
	args := strings.Join(c.Args, " ")
	if c.Name != "journalctl" || !strings.Contains(args, "--unit postfix@-.service") || !strings.Contains(args, "--unit dovecot.service") ||
		!strings.Contains(args, "--since -1day") || !strings.Contains(args, "--priority warning") {
		t.Errorf("journalctl %s", args)
	}
	for _, bad := range []map[string]any{
		{"source": "/etc/shadow"},
		{"source": "mail", "since": "1y"},
		{"source": "mail", "priority": "debug"},
		{"source": "mail", "filter": "a\nb"},
	} {
		if _, err := call(t, env, sysLog, bad); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%v: %v", bad, err)
		}
	}
}

// Debian's fail2ban writes to its own file: the journal has nothing of it.
func TestFail2banIsReadFromItsOwnFile(t *testing.T) {
	env, _ := testEnv(t)
	old := fail2banFile
	fail2banFile = filepath.Join(t.TempDir(), "fail2ban.log")
	t.Cleanup(func() { fail2banFile = old })
	at := func(ago time.Duration) string {
		return time.Now().Add(-ago).Format("2006-01-02 15:04:05") + ",123 fail2ban.actions [1]: "
	}
	for name, b := range map[string]string{
		fail2banFile + ".1": at(30*time.Hour) + "NOTICE  [sshd] Ban 198.51.100.1\n" + at(5*time.Hour) + "NOTICE  [sshd] Ban 198.51.100.2\n",
		fail2banFile:        at(20*time.Minute) + "ERROR   Failed\n  the rest of it\n" + at(time.Minute) + "NOTICE  [sshd] Ban 203.0.113.9\n",
	} {
		if err := os.WriteFile(name, []byte(b), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	for _, c := range []struct {
		params map[string]any
		want   []string
	}{
		{map[string]any{"since": "15m"}, []string{"203.0.113.9"}},
		{map[string]any{"since": "24h"}, []string{"198.51.100.2", "Failed", "the rest of it", "203.0.113.9"}},
		{map[string]any{"since": "24h", "priority": "err"}, []string{"Failed", "the rest of it"}},
		{map[string]any{"since": "7d", "filter": "ban 198"}, []string{"198.51.100.1", "198.51.100.2"}},
		{map[string]any{"since": "7d", "lines": 1}, []string{"203.0.113.9"}},
	} {
		c.params["source"] = "security"
		out, err := call(t, env, sysLog, c.params)
		if err != nil {
			t.Fatal(err)
		}
		lines := out.(map[string]any)["lines"].([]string)
		if len(lines) != len(c.want) {
			t.Errorf("%v: %q", c.params, lines)
			continue
		}
		for i, w := range c.want {
			if !strings.Contains(lines[i], w) {
				t.Errorf("%v: line %d is %q", c.params, i, lines[i])
			}
		}
	}
}

package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestAccountHashes(t *testing.T) {
	good := "$y$j9T$abcdefghij$ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefg"
	got := accountHashes("root:$6$x$secretsecret:1::\nweb_a:"+good+":1::\nweb_b:!"+good+":1::\nweb_c:!:1::\nweb_d::1::\n",
		map[string]bool{"web_a": true, "web_b": true, "web_c": true, "web_d": true})
	want := map[string]string{"web_a": good, "web_b": "!", "web_c": "!", "web_d": "!"}
	if len(got) != len(want) {
		t.Fatalf("%v", got)
	}
	for k, v := range want {
		if got[k] != v {
			t.Errorf("%s: %q, want %q", k, got[k], v)
		}
	}
}

func TestAnAccessTakenAwayOnThePrimaryIsTakenAwayHere(t *testing.T) {
	const old, now = "$6$salt$oldoldoldoldold", "$6$salt$newnewnewnewnew"
	oldLogin, oldGroups := accountLogin, supplementaryGroups
	t.Cleanup(func() { accountLogin, supplementaryGroups = oldLogin, oldGroups })

	for name, c := range map[string]struct {
		hereHash, hereKeys string
		there              sysUser
		grant              bool
		calls              []string // in what ran
		not                []string
		keys               string // the key file afterwards ("" = none)
	}{
		"off": {old, "K1\n", sysUser{Shell: "/usr/sbin/nologin", Hash: "!"}, false,
			[]string{"--shell /usr/sbin/nologin web_a", "usermod --lock web_a"}, nil, ""},
		"another password": {old, "K1\n", sysUser{Shell: "/bin/bash", Access: "shell", Hash: now, Keys: "K1\n"}, false,
			[]string{"chpasswd --encrypted"}, []string{"--lock", "--shell"}, "K1\n"},
		"one key fewer": {"!", "K1\nK2\n", sysUser{Shell: "/bin/bash", Access: "shell", Hash: "!", Keys: "K1\n"}, false,
			nil, []string{"usermod", "chpasswd"}, "K1\n"},
		"a standby opens nothing": {"!", "", sysUser{Shell: "/bin/bash", Access: "shell", Hash: now, Keys: "K1\n"}, false,
			nil, []string{"usermod", "chpasswd"}, ""},
		"a promotion does": {"!", "", sysUser{Shell: "/bin/bash", Access: "shell", Hash: now}, true,
			[]string{"chpasswd --encrypted"}, nil, ""},
		"an older primary says nothing": {old, "K1\n", sysUser{Shell: "/usr/sbin/nologin"}, false,
			nil, []string{"usermod", "chpasswd"}, "K1\n"},
	} {
		env, dr := testEnv(t)
		accountLogin = func(string) (string, string) { return "/bin/bash", c.hereHash }
		supplementaryGroups = func(string) []string { return []string{"wsd_1", env.Cfg.SSHGroup} }
		file := filepath.Join(env.Cfg.AuthorizedKeysDir, "web_a")
		if c.hereKeys != "" {
			if err := os.MkdirAll(env.Cfg.AuthorizedKeysDir, 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(file, []byte(c.hereKeys), 0o644); err != nil {
				t.Fatal(err)
			}
		}
		c.there.Name = "web_a"
		if err := settleAccess(t.Context(), env, c.there, c.grant); err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		var ran strings.Builder
		for _, call := range dr.Calls() {
			ran.WriteString(call.String() + "\n")
			if strings.Contains(call.String(), "$6$") {
				t.Errorf("%s: a hash in the arguments: %s", name, call)
			}
		}
		for _, w := range c.calls {
			if !strings.Contains(ran.String(), w) {
				t.Errorf("%s: %q did not run:\n%s", name, w, ran.String())
			}
		}
		for _, w := range c.not {
			if strings.Contains(ran.String(), w) {
				t.Errorf("%s: %q ran:\n%s", name, w, ran.String())
			}
		}
		if b, _ := os.ReadFile(file); string(b) != c.keys {
			t.Errorf("%s: keys %q, want %q", name, b, c.keys)
		}
	}
}

// What rsync 3.4 and 3.5 really ask the other side for, one line per kind of copy here.
func TestTheOptionsOfOurOwnCopiesPass(t *testing.T) {
	env, _ := testEnv(t)
	for name, opts := range map[string]string{
		"a mirror's copy":          "-lHogDtpAre.iLsfxCIvu --timeout=300",
		"an old primary's return":  "-blHogDtpAre.iLsfxCIvu --timeout=300 --backup-dir /var/backups/x/sites",
		"a listing of the module":  "-de.LsfxCIvu --list-only",
		"an import and a transfer": "-lHtpre.iLsfxCIvu --timeout=600",
	} {
		args := append(append([]string{"rsync", "--server", "--sender"}, strings.Fields(opts)...), ".", "sites/")
		if _, err := rsyncServerArgs(env.Cfg, args); err != nil {
			t.Errorf("%s: %v", name, err)
		}
	}
}

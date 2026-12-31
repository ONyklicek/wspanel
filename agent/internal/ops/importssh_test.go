package ops

import (
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

func TestTheProbeIsReadAndWhatDoesNotFitIsLeftOut(t *testing.T) {
	cron := base64.StdEncoding.EncodeToString([]byte("*/5 * * * * php /home/jan/public_html/cron.php"))
	out := strings.Join([]string{
		"PANEL\tcpanel",
		"SITE\tjan\tshop.example.com\t/home/jan/public_html\t8.1",
		"SITE\tjan\tbad domain\t/home/jan/x\t",
		"SITE\tjan\tevil.example.com\t/home/jan/$(reboot)\t",
		"SITE\tjan\tdots.example.com\t/home/jan/../../etc\t",
		"ALIAS\tshop.example.com\twww.shop.example.com",
		"ALIAS\tshop.example.com\tnot a domain",
		"DB\tshop.example.com\tmariadb\tjan_wp1\t/home/jan/public_html/wp-config.php",
		"DB\tshop.example.com\tmariadb\tx'; drop\t/home/jan/public_html/wp-config.php",
		"DB\tshop.example.com\toracle\tjan_x\t/home/jan/public_html/.env",
		"MAIL\tshop.example.com\t3",
		"CRON\tjan\t" + cron,
		"CRON\troot; rm\t" + cron,
		"DUMP\troot",
		"PG\t1",
		"RSYNC\t1",
		"REDIS\t6379",
		"PANEL\tsomething-else",
	}, "\n")
	res := parseProbe(out)
	b, _ := json.Marshal(res)
	s := string(b)
	for _, want := range []string{`"panel":"cpanel"`, `"dump":"root"`, `"rsync":true`, `"postgresql":true`, `"redis_port":6379`,
		`"domain":"shop.example.com","path":"/home/jan/public_html","php":"8.1"`, `"aliases":["www.shop.example.com"]`,
		`"databases":[{"engine":"mariadb","name":"jan_wp1"}]`, `"config":"/home/jan/public_html/wp-config.php"`, `"mailboxes":3`,
		`"line":"*/5 * * * * php /home/jan/public_html/cron.php"`} {
		if !strings.Contains(s, want) {
			t.Errorf("missing %s in %s", want, s)
		}
	}
	for _, bad := range []string{"evil.example.com", "dots.example.com", "bad domain", "drop", "oracle", "root; rm", "something-else"} {
		if strings.Contains(s, bad) {
			t.Errorf("%q came through: %s", bad, s)
		}
	}
}

func TestDumpCommandsQuoteOnlyCheckedNames(t *testing.T) {
	for method, want := range map[string]string{
		"root":        `mariadb-dump)" --single-transaction`,
		"debian":      "--defaults-file=/etc/mysql/debian.cnf",
		"directadmin": "--defaults-extra-file=/usr/local/directadmin/conf/my.cnf",
		"plesk":       `MYSQL_PWD="$(cat /etc/psa/.psa.shadow)"`,
	} {
		c, err := importDumpCommand("mariadb", method, "jan_wp1", "")
		if err != nil || !strings.Contains(c, want) || !strings.HasSuffix(c, " 'jan_wp1'") {
			t.Errorf("%s: %q %v", method, c, err)
		}
	}
	if c, err := importDumpCommand("mariadb", "app", "jan_wp1", "/home/jan/public_html/wp-config.php"); err != nil || !strings.Contains(c, "f='/home/jan/public_html/wp-config.php'") {
		t.Errorf("app: %q %v", c, err)
	}
	if c, _ := importDumpCommand("postgresql", "root", "shop", ""); c != "runuser -u postgres -- pg_dump --format=custom --no-owner --no-privileges 'shop'" {
		t.Errorf("postgresql: %q", c)
	}
	if c, err := importDumpCommand("postgresql", "app", "shop", "/var/www/app/.env"); err != nil || !strings.Contains(c, `PGPASSWORD="$p" pg_dump -h`) {
		t.Errorf("postgresql app: %q %v", c, err)
	}
	for _, bad := range [][3]string{{"root", "x'; reboot; '", ""}, {"root", "-r/etc/x", ""}, {"nope", "db", ""}, {"app", "db", "relative/wp-config.php"}, {"app", "db", "/a/../etc/passwd"}, {"root", "mysql", ""}, {"root", "information_schema", ""}} {
		if _, err := importDumpCommand("mariadb", bad[0], bad[1], bad[2]); err == nil {
			t.Errorf("%v was taken", bad)
		}
	}
}

func TestTheOtherServerIsReachedOnlyWithItsConfirmedKey(t *testing.T) {
	env, dr := testEnv(t)
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch c.Name {
		case "ssh-keyscan":
			return executor.Result{Stdout: "old.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl\n"}, nil
		case "ssh-keygen":
			if len(c.Args) > 1 && c.Args[0] == "-l" {
				return executor.Result{Stdout: "256 SHA256:abcDEF123 old.example.com (ED25519)\n"}, nil
			}
			_ = os.WriteFile(importKey(env)+".pub", []byte("ssh-ed25519 AAAA wspanel-import@test\n"), 0o600)
			return executor.Result{}, nil
		case "ssh":
			return executor.Result{Stdout: "PANEL\tnone\nDUMP\tapp\nRSYNC\t1\n"}, nil
		}
		return executor.Result{}, nil
	}
	_ = os.MkdirAll(importDir(env), 0o700)
	out, err := call(t, env, importProbe, map[string]any{"host": "old.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	if out.(map[string]any)["trusted"] != false || ranLike(dr, "ssh ") {
		t.Fatalf("an unconfirmed server was signed in to: %v", out)
	}
	if _, err := call(t, env, importProbe, map[string]any{"host": "old.example.com", "trust": "SHA256:other"}); err != nil {
		t.Fatal(err)
	}
	if len(knownHost(env, sshSource{Host: "old.example.com", Port: 22})) != 0 {
		t.Fatal("a wrong fingerprint was pinned")
	}
	out, err = call(t, env, importProbe, map[string]any{"host": "old.example.com", "trust": "SHA256:abcDEF123"})
	if err != nil || out.(map[string]any)["trusted"] != true {
		t.Fatalf("%v %v", out, err)
	}
	var sshCall string
	for _, c := range dr.Calls() {
		if c.Name == "ssh" {
			sshCall = c.String()
		}
	}
	for _, want := range []string{"StrictHostKeyChecking=yes", "BatchMode=yes", "IdentitiesOnly=yes", "UserKnownHostsFile=" + importKnownHosts(env), "root@old.example.com bash -s -- 'list'"} {
		if !strings.Contains(sshCall, want) {
			t.Errorf("ssh without %q: %s", want, sshCall)
		}
	}
	if _, err := call(t, env, importForget, map[string]any{"host": "old.example.com"}); err != nil {
		t.Fatal(err)
	}
	if len(knownHost(env, sshSource{Host: "old.example.com", Port: 22})) != 0 {
		t.Fatal("still pinned")
	}
}

func TestImportedFilesBelongToTheSiteAndNoOneElse(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "i.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_ = os.MkdirAll(importDir(env), 0o700)
	_ = os.WriteFile(importKnownHosts(env), []byte("old.example.com ssh-ed25519 AAAA\n"), 0o600)
	if _, err := call(t, env, importPullFiles, map[string]any{"host": "old.example.com", "domain": "i.example.com", "path": "/home/jan/public_html", "layout": "docroot"}); err != nil {
		t.Fatal(err)
	}
	var rs string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" && strings.Contains(c.String(), "/usr/bin/rsync") {
			rs = c.String()
		}
	}
	for _, want := range []string{"--reuid=web_i_example_com", "/usr/bin/rsync", "--chmod=ug-s", "-rsync-relay", "relay:/home/jan/public_html/"} {
		if !strings.Contains(rs, want) {
			t.Errorf("rsync without %q: %s", want, rs)
		}
	}
	if strings.Contains(rs, "--chown") || strings.Contains(rs, "StrictHostKeyChecking") {
		t.Errorf("the site user's rsync holds root's connection or sets owners: %s", rs)
	}
	if _, err := call(t, env, importPullFiles, map[string]any{"host": "old.example.com", "domain": "i.example.com", "path": "/home/../etc", "layout": "docroot"}); err == nil {
		t.Error("a path with .. was taken")
	}
	if _, err := call(t, env, importPullFiles, map[string]any{"host": "new.example.com", "domain": "i.example.com", "path": "/srv", "layout": "docroot"}); err == nil {
		t.Error("an unconfirmed server was copied from")
	}
}

func TestTheRelayRunsOnlyASenderOfThePathAsked(t *testing.T) {
	ok := []string{"relay", "rsync", "--server", "--sender", "-lHtpre.iLsfxCIvu", ".", "/home/jan/public_html/"}
	out, err := relayRemoteArgs(ok, "/home/jan/public_html/")
	if err != nil || strings.Join(out, " ") != "rsync --server --sender -lHtpre.iLsfxCIvu . /home/jan/public_html/" {
		t.Fatalf("%v %v", out, err)
	}
	for name, args := range map[string][]string{
		"another path":     {"relay", "rsync", "--server", "--sender", "-lHtpre.iLsfxCIvu", ".", "/etc/shadow"},
		"a receiver":       {"relay", "rsync", "--server", "-lHtpre.iLsfxCIvu", ".", "/home/jan/public_html/"},
		"following links":  {"relay", "rsync", "--server", "--sender", "-Lr", ".", "/home/jan/public_html/"},
		"arguments unseen": {"relay", "rsync", "--server", "--sender", "-s", ".", "/home/jan/public_html/"},
		"a shell word":     {"relay", "rsync", "--server", "--sender", "-r", ".", "/home/jan/public_html/;reboot"},
		"two paths":        {"relay", "rsync", "--server", "--sender", "-r", ".", "/home/jan/public_html/", "/etc"},
		"an option":        {"relay", "rsync", "--server", "--sender", "--remove-source-files", ".", "/home/jan/public_html/"},
		"not rsync":        {"relay", "sh", "--server", "--sender", "-r", ".", "/home/jan/public_html/"},
	} {
		if _, err := relayRemoteArgs(args, "/home/jan/public_html/"); err == nil {
			t.Errorf("%s was relayed", name)
		}
	}
}

func TestOnlyTheConfirmedHostKeyIsPinned(t *testing.T) {
	env, dr := testEnv(t)
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch c.Name {
		case "ssh-keyscan":
			return executor.Result{Stdout: "h ssh-ed25519 AAAAgood\nh ssh-rsa AAAAother\n"}, nil
		case "ssh-keygen":
			if strings.Contains(c.Stdin, "AAAAgood") {
				return executor.Result{Stdout: "256 SHA256:good h (ED25519)\n"}, nil
			}
			if strings.Contains(c.Stdin, "AAAAother") {
				return executor.Result{Stdout: "3072 SHA256:other h (RSA)\n"}, nil
			}
			_ = os.WriteFile(importKey(env)+".pub", []byte("ssh-ed25519 AAAA k\n"), 0o600)
		}
		return executor.Result{}, nil
	}
	_ = os.MkdirAll(importDir(env), 0o700)
	if _, err := call(t, env, importProbe, map[string]any{"host": "h.example.com", "trust": "SHA256:good"}); err != nil {
		t.Fatal(err)
	}
	pinned := strings.Join(knownHost(env, sshSource{Host: "h.example.com", Port: 22}), "\n")
	if !strings.Contains(pinned, "AAAAgood") || strings.Contains(pinned, "AAAAother") {
		t.Fatalf("pinned: %q", pinned)
	}
}

// A database a site's configuration names comes with the site's own
// credentials (the other server's grants decide); root only for one of the
// account's own (its prefix), never another account's.
func TestDatabasesThereAreDumpedWithTheSitesOwnCredentialsFirst(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb"}
	_ = os.MkdirAll(importDir(env), 0o700)
	_ = os.WriteFile(importKnownHosts(env), []byte("old.example.com ssh-ed25519 AAAA\n"), 0o600)
	failApp := true
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "ssh" && strings.Contains(c.String(), `MYSQL_PWD="$p"`) && failApp {
			return executor.Result{Stderr: "Access denied"}, errors.New("exit status 2")
		}
		return executor.Result{}, nil
	}
	dumps := func() []string {
		var out []string
		for _, c := range dr.Calls() {
			if c.Name == "ssh" {
				out = append(out, c.String())
			}
		}
		return out
	}
	// Another account's database, named in this site's wp-config.php: the
	// site's credentials do not reach it, and root does not try.
	if _, err := call(t, env, importPullDB, map[string]any{"host": "old.example.com", "engine": "mariadb", "method": "root", "remote": "eva_shop", "name": "c1_wp", "config": "/home/jan/public_html/wp-config.php", "account": "jan"}); err == nil {
		t.Fatal("another account's database came")
	}
	for _, d := range dumps() {
		if !strings.Contains(d, `MYSQL_PWD="$p"`) {
			t.Fatalf("dumped as root: %s", d)
		}
	}
	// The account's own: root after the site's credentials failed.
	_, _ = call(t, env, importPullDB, map[string]any{"host": "old.example.com", "engine": "mariadb", "method": "root", "remote": "jan_wp1", "name": "c1_wp", "config": "/home/jan/public_html/wp-config.php", "account": "jan"})
	last := dumps()[len(dumps())-1]
	if strings.Contains(last, `MYSQL_PWD="$p"`) || !strings.HasSuffix(last, "'jan_wp1'") {
		t.Fatalf("the account's own database not tried as root: %s", last)
	}
}

func TestTheSenderThereRunsAsTheAccount(t *testing.T) {
	s := sshSource{Host: "old.example.com", Port: 22, User: "root", as: "jan"}
	if s.senderPrefix() != "runuser -u jan -- " {
		t.Fatalf("%q", s.senderPrefix())
	}
	for _, other := range []sshSource{{User: "root", as: "root"}, {User: "root"}, {User: "jan", as: "jan"}} {
		if other.senderPrefix() != "" {
			t.Errorf("%+v: %q", other, other.senderPrefix())
		}
	}
}

func TestRootDumpsOnlyADatabaseNoOtherAccountClaims(t *testing.T) {
	accounts := []string{"jan", "jan_x", "eva"}
	for db, ok := range map[string]bool{"jan_wp1": true, "jan_x_shop": false, "eva_wp": false, "jan": false, "mysql": false} {
		if got := importRootMayDump("jan", accounts, db); got != ok {
			t.Errorf("%s: %v, want %v", db, got, ok)
		}
	}
	if importRootMayDump("", accounts, "jan_wp1") || importRootMayDump("root", accounts, "root_x") {
		t.Error("root dumps without an account")
	}
}

func TestTheSitesCredentialsAreReadAsTheAccountThere(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb"}
	_ = os.MkdirAll(importDir(env), 0o700)
	_ = os.WriteFile(importKnownHosts(env), []byte("old.example.com ssh-ed25519 AAAA\n"), 0o600)
	_, _ = call(t, env, importPullDB, map[string]any{"host": "old.example.com", "engine": "mariadb", "method": "root", "remote": "jan_wp1", "name": "c1_wp", "config": "/home/jan/public_html/wp-config.php", "account": "jan"})
	for _, c := range dr.Calls() {
		if c.Name == "ssh" && strings.Contains(c.String(), "wp-config.php") && !strings.Contains(c.String(), "runuser -u jan -- bash -c") {
			t.Fatalf("the site's configuration read as root: %s", c.String())
		}
	}
}

func TestAnImportedLaravelGetsItsStorageSkeletonBackAfterTheCopy(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "l.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_ = os.MkdirAll(importDir(env), 0o700)
	_ = os.WriteFile(importKnownHosts(env), []byte("old.example.com ssh-ed25519 AAAA\n"), 0o600)
	if _, err := call(t, env, importPullFiles, map[string]any{"host": "old.example.com", "domain": "l.example.com", "path": "/var/www/app", "layout": "laravel"}); err != nil {
		t.Fatal(err)
	}
	lines := callLines(dr)
	storage, skeleton := -1, -1
	for i, l := range lines {
		if strings.Contains(l, "/usr/bin/rsync") && strings.Contains(l, "relay:/var/www/app/storage/") {
			storage = i
		}
		if strings.Contains(l, "/usr/bin/install -d -m 0750") && strings.Contains(l, "/shared/storage/app/public") {
			skeleton = i
		}
	}
	if storage < 0 || skeleton < storage {
		t.Errorf("storage/ copied at %d, its skeleton made at %d:\n%s", storage, skeleton, strings.Join(lines, "\n"))
	}
}

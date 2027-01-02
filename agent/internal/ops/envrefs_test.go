package ops

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// envFiles plays the sites' env files: cat reads what tee wrote last.
func envFiles(dr *executor.DryRun, files map[string]string) {
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name != "setpriv" || len(c.Args) < 2 {
			return executor.Result{}, nil
		}
		last := c.Args[len(c.Args)-1]
		switch {
		case slices.Contains(c.Args, "/usr/bin/cat"):
			if s, ok := files[last]; ok {
				return executor.Result{Stdout: s}, nil
			}
			if b, err := os.ReadFile(last); err == nil {
				return executor.Result{Stdout: string(b)}, nil
			}
		case slices.Contains(c.Args, "/usr/bin/tee"):
			files[last] = c.Stdin
		case slices.Contains(c.Args, "/usr/bin/mv"):
			files[last] = files[c.Args[len(c.Args)-2]]
		}
		return executor.Result{}, nil
	}
}

func sharedEnvOf(env *Env, domain string) string {
	return filepath.Join(env.Cfg.SitesRoot, domain, "shared", ".env")
}

func refsInPlace(t *testing.T) {
	t.Helper()
	old := runAppRefresh
	runAppRefresh = func(f func()) { f() }
	t.Cleanup(func() { runAppRefresh = old })
}

const laravelEnv = "APP_NAME=Shop\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=shop\nDB_USERNAME=shop\nDB_PASSWORD=p1\nREDIS_HOST=127.0.0.1\nREDIS_PORT=7001\nREDIS_PASSWORD=\"a/b+c\"\n"

func TestAReferenceIsFilledAndFollowsItsSource(t *testing.T) {
	refsInPlace(t)
	env, dr := testEnv(t)
	l := deployedSite(t, env, "r.example.com", "laravel", map[string]string{"php_version": "8.4"})
	if _, err := call(t, env, workerCreate, map[string]any{"domain": "r.example.com", "worker": "queue"}); err != nil {
		t.Fatal(err)
	}
	file := sharedEnvOf(env, "r.example.com")
	files := map[string]string{file: laravelEnv}
	envFiles(dr, files)
	template := "redis://:${{ redis.password | url }}@${{redis.host}}:${{ redis.port }}/1"
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "vars": map[string]string{"QUEUE_URL": template, "CDN": "https://${{ site.domain }}/a", "PLAIN": "x"}}); err != nil {
		t.Fatal(err)
	}
	if v := parseDotenv(files[file]); v["QUEUE_URL"] != "redis://:a%2Fb%2Bc@127.0.0.1:7001/1" || v["CDN"] != "https://r.example.com/a" || v["PLAIN"] != "x" {
		t.Fatalf("filled: %s", files[file])
	}

	// The panel writes a new password the way valkey.set does.
	n := len(dr.Calls())
	if err := writeSiteFile(t.Context(), env, l, file, mergeEnvSection(files[file], []string{"REDIS_PASSWORD"}, map[string]string{"REDIS_PASSWORD": "new"}, "x")); err != nil {
		t.Fatal(err)
	}
	refreshAppConfig(t.Context(), env, l)
	if v := parseDotenv(files[file]); v["QUEUE_URL"] != "redis://:new@127.0.0.1:7001/1" {
		t.Errorf("does not follow: %v", v["QUEUE_URL"])
	}
	if log := callsAfter(dr, n); !strings.Contains(log, "--signal=SIGTERM wspanel-web_r_example_com-queue@r1.service") {
		t.Errorf("the worker finishes its job and starts again:\n%s", log)
	}
	// A write that changes no reference leaves the workers alone.
	n = len(dr.Calls())
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "vars": map[string]string{"PLAIN": "y"}}); err != nil {
		t.Fatal(err)
	}
	if log := callsAfter(dr, n); strings.Contains(log, "SIGTERM") {
		t.Errorf("restarted for nothing:\n%s", log)
	}

	// Edited by hand: told, and put back by the next write.
	files[file] = strings.Replace(files[file], "redis://:new@", "redis://:hand@", 1)
	view := func() (map[string]any, map[string]envRefView) {
		out, err := call(t, env, envVars, map[string]any{"domain": "r.example.com"})
		if err != nil {
			t.Fatal(err)
		}
		m := out.(map[string]any)
		return m, m["refs"].(map[string]envRefView)
	}
	m, refs := view()
	if m["vars"].(map[string]any)["QUEUE_URL"] != template || !refs["QUEUE_URL"].Drift || refs["CDN"].Drift || !slices.Contains(m["available"].([]string), "db.password") {
		t.Errorf("shown as written, drift told: %v %v", m["vars"], refs)
	}
	if _, err := rewriteEnvRefs(t.Context(), env, "r.example.com"); err != nil || parseDotenv(files[file])["QUEUE_URL"] != "redis://:new@127.0.0.1:7001/1" {
		t.Errorf("put back: %v %s", err, files[file])
	}
	// Its source gone: the last value stays, and it is said.
	files[file] = removeEnvKeys(files[file], []string{"REDIS_PASSWORD"})
	if _, refs = view(); !slices.Equal(refs["QUEUE_URL"].Missing, []string{"redis.password"}) {
		t.Errorf("missing: %+v", refs["QUEUE_URL"])
	}
	_, _ = rewriteEnvRefs(t.Context(), env, "r.example.com")
	if v := parseDotenv(files[file]); v["QUEUE_URL"] != "redis://:new@127.0.0.1:7001/1" {
		t.Errorf("the last value stays: %v", v)
	}

	// A plain value ends the reference, unset too.
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "vars": map[string]string{"QUEUE_URL": "sync"}, "unset": []string{"CDN"}}); err != nil {
		t.Fatal(err)
	}
	if st, _, _ := loadSite(env, "r.example.com"); len(st.EnvRefs) != 0 || parseDotenv(files[file])["QUEUE_URL"] != "sync" {
		t.Errorf("left: %v\n%s", st.EnvRefs, files[file])
	}
}

func TestBadReferencesAreRefused(t *testing.T) {
	env, dr := testEnv(t)
	deployedSite(t, env, "r.example.com", "laravel", map[string]string{"php_version": "8.4"})
	file := sharedEnvOf(env, "r.example.com")
	files := map[string]string{file: laravelEnv}
	envFiles(dr, files)
	for _, v := range []string{"${{ db.pasword }}", "${{ db }}", "${{ rabbitmq.password }}", "${{ db.password | base64 }}", "a ${{ db.password", "${{ shared.NONE }}"} {
		if _, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "vars": map[string]string{"X": v}}); code(err) != "invalid_params" {
			t.Errorf("%q: %v", v, err)
		}
	}
	// None of them in a circle: a reference is no source.
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "vars": map[string]string{"MEILISEARCH_URL": "${{ meilisearch.url }}"}}); code(err) != "invalid_params" {
		t.Errorf("itself: %v", err)
	}
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "vars": map[string]string{"MAIL_HOST": "${{ db.host }}"}}); code(err) != "invalid_params" {
		t.Errorf("the panel's key: %v", err)
	}
	if files[file] != laravelEnv {
		t.Errorf("nothing written: %s", files[file])
	}
	// A copy takes what this site has and names the rest.
	out, err := call(t, env, envVarsSet, map[string]any{"domain": "r.example.com", "skip_unresolved": true, "vars": map[string]string{"A": "${{ db.name }}", "B": "${{ rabbitmq.url }}"}})
	if err != nil || !slices.Equal(out.(map[string]any)["skipped"].([]string), []string{"B"}) || parseDotenv(files[file])["A"] != "shop" {
		t.Errorf("copy: %v %v %s", out, err, files[file])
	}
}

func TestConnectionURLsAreTakenApart(t *testing.T) {
	env, _ := testEnv(t)
	l := deployedSite(t, env, "s.example.com", "symfony", map[string]string{"php_version": "8.4"})
	for url, want := range map[string]map[string]string{
		"mysql://u:p@localhost/shop?unix_socket=/run/mysqld/mysqld.sock&charset=utf8mb4": {"db.user": "u", "db.password": "p", "db.host": "localhost", "db.name": "shop", "db.socket": "/run/mysqld/mysqld.sock"},
		"postgresql://u:p@%2Frun%2Fwspanel-db%2F3:5433/shop?serverVersion=17":            {"db.host": "/run/wspanel-db/3", "db.port": "5433", "db.name": "shop"},
	} {
		got := envSources(env, l, siteState{Domain: "s.example.com"}, map[string]string{"DATABASE_URL": url, "REDIS_URL": "redis://:s%2Fx@127.0.0.1:7002", "MAILER_DSN": "smtp://a%40b.cz:q@127.0.0.1:25"}, nil)
		want["redis.password"], want["redis.port"], want["mail.user"] = "s/x", "7002", "a@b.cz"
		for k, v := range want {
			if got[k] != v {
				t.Errorf("%s: %s = %q, want %q", url, k, got[k], v)
			}
		}
	}
}

func TestSharedValuesReachOnlyTheSitesTheyAreFor(t *testing.T) {
	refsInPlace(t)
	env, dr := testEnv(t)
	files := map[string]string{}
	for _, d := range []string{"a.example.com", "b.example.com", "c.example.com"} {
		deployedSite(t, env, d, "node", map[string]string{"mode": "node", "node_version": "22"})
		st, _, err := loadSite(env, d)
		if err != nil {
			t.Fatal(err)
		}
		if st.Group = "wsc_1"; d == "c.example.com" {
			st.Group = "wsc_2"
		}
		if err := saveSiteState(env, st); err != nil {
			t.Fatal(err)
		}
		files[sharedEnvOf(env, d)] = "X=1\n"
	}
	envFiles(dr, files)
	set := func(p map[string]any) error { _, err := call(t, env, envSharedSet, p); return err }
	use := func(d, v string) error {
		_, err := call(t, env, envVarsSet, map[string]any{"domain": d, "vars": map[string]string{"KEY": v}})
		return err
	}
	if err := set(map[string]any{"owner": "wsc_1", "name": "API", "value": "k1", "secret": true, "all": true}); err != nil {
		t.Fatal(err)
	}
	if err := set(map[string]any{"owner": "", "name": "SMTP", "value": "s1", "sites": []string{"c.example.com"}}); err != nil {
		t.Fatal(err)
	}
	if err := set(map[string]any{"owner": "wsc_1", "name": "X", "value": "1", "sites": []string{"c.example.com"}}); code(err) != "invalid_params" {
		t.Errorf("another client's site: %v", err)
	}
	if err := use("a.example.com", "${{ shared.API }}"); err != nil {
		t.Fatal(err)
	}
	for d, v := range map[string]string{"c.example.com": "${{ shared.API }}", "b.example.com": "${{ shared.SMTP }}"} {
		if err := use(d, v); code(err) != "invalid_params" {
			t.Errorf("%s must not read %s: %v", d, v, err)
		}
	}
	// A new value reaches the site that uses it; a secret never comes back.
	if err := set(map[string]any{"owner": "wsc_1", "name": "API", "value": "k2", "secret": true, "all": true}); err != nil || parseDotenv(files[sharedEnvOf(env, "a.example.com")])["KEY"] != "k2" {
		t.Errorf("new value: %v %v", err, files)
	}
	out, err := call(t, env, envSharedList, map[string]any{"owner": "wsc_1"})
	if err != nil {
		t.Fatal(err)
	}
	if v := out.(map[string]any)["values"].([]sharedView); len(v) != 1 || v[0].Value != nil || !slices.Equal(v[0].UsedBy, []string{"a.example.com"}) {
		t.Errorf("list: %+v", v)
	}
	if err := set(map[string]any{"owner": "wsc_1", "name": "API", "all": true}); code(err) != "invalid_params" {
		t.Errorf("a secret made public without a new value: %v", err)
	}
	// A client's value of the administrator's name says nothing of the
	// sites that use the administrator's, even one that is out of date.
	if err := use("c.example.com", "${{ shared.SMTP }}"); err != nil {
		t.Fatal(err)
	}
	files[sharedEnvOf(env, "c.example.com")] = "KEY=old\n"
	if out, err := call(t, env, envSharedSet, map[string]any{"owner": "wsc_1", "name": "SMTP", "value": "own", "all": true}); err != nil || len(out.(map[string]any)["sites"].([]string)) != 0 {
		t.Errorf("names another client's site: %v %v", out, err)
	}
	if _, err := call(t, env, envSharedRemove, map[string]any{"owner": "wsc_1", "name": "SMTP"}); err != nil {
		t.Fatal(err)
	}
	// Nor does it go along to another client.
	sa, _, _ := loadSite(env, "a.example.com")
	if err := leaveSharedEnv(env, sa); code(err) != "conflict" {
		t.Errorf("moved to another client with a value of this one: %v", err)
	}
	// In use: neither taken away nor removed.
	if err := set(map[string]any{"owner": "wsc_1", "name": "API", "secret": true, "sites": []string{"b.example.com"}}); code(err) != "conflict" {
		t.Errorf("withdrawn from its user: %v", err)
	}
	if _, err := call(t, env, envSharedRemove, map[string]any{"owner": "wsc_1", "name": "API"}); code(err) != "conflict" {
		t.Errorf("removed while used: %v", err)
	}
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "a.example.com", "unset": []string{"KEY"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, envSharedRemove, map[string]any{"owner": "wsc_1", "name": "API"}); err != nil {
		t.Fatal(err)
	}
	if err := forgetSharedEnv(env, "c.example.com", ""); err != nil {
		t.Fatal(err)
	}
	if all := loadSharedEnv(env); len(all) != 1 || len(all[0].Sites) != 0 {
		t.Errorf("a deleted site keeps its place: %+v", all)
	}
	if fi, err := os.Stat(sharedEnvPath(env)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("the file: %v %v", fi, err)
	}
}

func TestTheRepositoryBringsItsOwnEnvironment(t *testing.T) {
	env, dr := testEnv(t)
	l := deployedSite(t, env, "p.example.com", "laravel", map[string]string{"php_version": "8.4"})
	file := sharedEnvOf(env, "p.example.com")
	files := map[string]string{file: laravelEnv}
	envFiles(dr, files)
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "p.example.com", "vars": map[string]string{"MINE": "panel"}}); err != nil {
		t.Fatal(err)
	}
	var log strings.Builder
	d := &deployment{env: env, l: l, release: "r1", log: &log}
	repo := func(s string) error {
		if err := os.WriteFile(filepath.Join(d.dir(), repoEnvFile), []byte(s), 0o644); err != nil {
			t.Fatal(err)
		}
		return d.envFromRepo(t.Context())
	}
	if err := repo("# ours\nMINE=repo\nDB_PASSWORD=x\nFEATURE=\"on\"\nDSN=mysql://${{ db.user }}:${{ db.password | url }}@h\n"); err != nil {
		t.Fatal(err)
	}
	if v := parseDotenv(files[file]); v["MINE"] != "panel" || v["DB_PASSWORD"] != "p1" || v["FEATURE"] != "on" || v["DSN"] != "mysql://shop:p1@h" {
		t.Errorf("applied: %s", files[file])
	}
	if !strings.Contains(log.String(), "kept as set in the panel: DB_PASSWORD, MINE") {
		t.Errorf("log: %s", log.String())
	}
	before := files[file]
	for _, bad := range []string{"DSN=${{ rabbitmq.url }}\n", "DSN=${{ nonsense }}\n", "what is this\n"} {
		if err := repo(bad); err == nil {
			t.Errorf("%q must fail the deploy", bad)
		}
	}
	if st, _, _ := loadSite(env, "p.example.com"); files[file] != before || len(st.EnvRepoRefs) != 1 {
		t.Errorf("a refused file changes nothing: %v", st.EnvRepoRefs)
	}
	// Gone from the repository: no longer followed, the value stays.
	if err := repo("FEATURE=on\n"); err != nil {
		t.Fatal(err)
	}
	if st, _, _ := loadSite(env, "p.example.com"); len(st.EnvRepoRefs) != 0 || parseDotenv(files[file])["DSN"] == "" {
		t.Errorf("left: %v", st.EnvRepoRefs)
	}
	// What it left behind holds a password: not shown, until set again.
	shown := func() any {
		out, err := call(t, env, envVars, map[string]any{"domain": "p.example.com"})
		if err != nil {
			t.Fatal(err)
		}
		return out.(map[string]any)["vars"].(map[string]any)["DSN"]
	}
	if v, ok := shown().(map[string]bool); !ok || !v["set"] {
		t.Errorf("shown: %v", shown())
	}
	sp, _, _ := loadSite(env, "p.example.com")
	if sp.Group = "wsc_1"; code(leaveSharedEnv(env, sp)) != "conflict" {
		t.Error("goes to another client with what a reference left")
	}
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "p.example.com", "vars": map[string]string{"DSN": "plain"}}); err != nil || shown() != "plain" {
		t.Errorf("set again: %v %v", shown(), err)
	}
}

func TestTheServersAddressIsFollowed(t *testing.T) {
	refsInPlace(t)
	old := panelEnvFile
	panelEnvFile = filepath.Join(t.TempDir(), ".env")
	t.Cleanup(func() { panelEnvFile = old })
	if err := os.WriteFile(panelEnvFile, []byte("PANEL_PUBLIC_IPV4=192.0.2.1\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	env, dr := testEnv(t)
	deployedSite(t, env, "n.example.com", "node", map[string]string{"mode": "node", "node_version": "22"})
	file := sharedEnvOf(env, "n.example.com")
	files := map[string]string{file: ""}
	envFiles(dr, files)
	if _, err := call(t, env, envVarsSet, map[string]any{"domain": "n.example.com", "vars": map[string]string{"IP": "${{ server.address }}"}}); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(panelEnvFile, []byte("PANEL_PUBLIC_IPV4=192.0.2.9\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if p := rewriteServerRefs(t.Context(), env); len(p) > 0 || parseDotenv(files[file])["IP"] != "192.0.2.9" {
		t.Errorf("not followed: %v %s", p, files[file])
	}
}

func TestAFilledValueHasALimit(t *testing.T) {
	big := map[string]string{"db.name": strings.Repeat("x", maxEnvSource), "db.user": strings.Repeat("x", maxEnvSource+1)}
	if _, missing := resolveEnvTemplate("${{ db.user }}", big); len(missing) != 1 {
		t.Error("a source over the limit is none")
	}
	if out, missing := resolveEnvTemplate(strings.Repeat("${{db.name}}", 400), big); len(missing) != 1 || len(out) > maxEnvFilled {
		t.Errorf("filled %d bytes, missing %v", len(out), missing)
	}
}

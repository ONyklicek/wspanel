package ops

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestASiteRunsItsOwnTypesense(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "t.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "t.example.com")
	if _, err := call(t, env, siteTypesense, map[string]any{"domain": "t.example.com", "enabled": true, "maxmemory_mb": 64}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("too little memory accepted")
	}
	out, err := call(t, env, siteTypesense, map[string]any{"domain": "t.example.com", "enabled": true, "maxmemory_mb": 512})
	if err != nil {
		t.Fatal(err)
	}
	port := out.(map[string]any)["port"].(int)
	st, _, _ := loadSite(env, "t.example.com")
	if st.TypesensePeerPort == 0 || st.TypesensePeerPort == port || st.TypesensePort != port {
		t.Fatalf("ports: %+v", st.Typesense)
	}
	unit := read2(t, filepath.Join(env.Cfg.SystemdDir, typesenseUnitName(l.User)))
	for _, want := range []string{"User=" + l.User, "--api-address 127.0.0.1", "--peering-address 127.0.0.1", "--data-dir " + l.Home + "/typesense",
		"MemoryMax=512M", "EnvironmentFile=" + typesenseKeyFile(env, l.User), "SocketBindDeny=any",
		"SocketBindAllow=tcp:" + itoa(port), "SocketBindAllow=tcp:" + itoa(st.TypesensePeerPort)} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q", want)
		}
	}
	guard, _ := siteGuardRules(env)
	for _, p := range []int{port, st.TypesensePeerPort} {
		if !strings.Contains(guard, itoa(p)) {
			t.Errorf("port %d is open to every user of the server:\n%s", p, guard)
		}
	}
	key := readTypesenseKey(env, l.User)
	if fi, _ := os.Stat(typesenseKeyFile(env, l.User)); fi.Mode().Perm() != 0o600 || len(key) < 32 {
		t.Fatal("the API key is root's")
	}
	if strings.Contains(unit, key) {
		t.Fatal("the key in the unit")
	}
	var envFile string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" && strings.Contains(c.String(), "tee") {
			envFile = c.Stdin
		}
	}
	if !strings.Contains(envFile, `SCOUT_DRIVER="typesense"`) || !strings.Contains(envFile, `TYPESENSE_PORT="`+itoa(port)+`"`) || !strings.Contains(envFile, `TYPESENSE_API_KEY="`+key+`"`) {
		t.Fatalf(".env:\n%s", envFile)
	}
	// Again: the same ports and key.
	if _, err := call(t, env, siteTypesense, map[string]any{"domain": "t.example.com", "enabled": true, "maxmemory_mb": 1024}); err != nil {
		t.Fatal(err)
	}
	if st2, _, _ := loadSite(env, "t.example.com"); st2.TypesensePort != port || st2.TypesensePeerPort != st.TypesensePeerPort || readTypesenseKey(env, l.User) != key {
		t.Fatal("a second switch-on changed the ports or the key")
	}
	if _, err := call(t, env, typesenseUninstall, map[string]any{}); code(err) != "conflict" {
		t.Fatal("uninstalled while a site uses it")
	}
	if _, err := call(t, env, siteTypesense, map[string]any{"domain": "t.example.com", "enabled": false, "wipe": true}); err != nil {
		t.Fatal(err)
	}
	if fsxExists(filepath.Join(env.Cfg.SystemdDir, typesenseUnitName(l.User))) || fsxExists(typesenseKeyFile(env, l.User)) {
		t.Fatal("unit or key left behind")
	}
	if !ranLike(dr, "rm -rf -- "+l.Home+"/typesense") {
		t.Error("the collections were not wiped")
	}
	if _, err := call(t, env, typesenseUninstall, map[string]any{}); err != nil {
		t.Fatal(err)
	}
}

func TestPgvectorIsSwitchedOnPerDatabaseAsTheSuperuser(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = []string{"postgresql"}
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "setpriv" && strings.Contains(c.Stdin, "extversion") {
			return executor.Result{Stdout: "0.8.0\n"}, nil
		}
		return executor.Result{}, nil
	}
	out, err := call(t, env, dbPgvector, map[string]any{"name": "shop", "enabled": true})
	if err != nil || out.(map[string]any)["version"] != "0.8.0" {
		t.Fatalf("%v %v", out, err)
	}
	var sql []string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" {
			sql = append(sql, c.String()+" <<< "+c.Stdin)
		}
	}
	if len(sql) == 0 || !strings.Contains(sql[0], "--reuid=postgres") || !strings.Contains(sql[0], "-d shop") ||
		!strings.Contains(sql[0], "SET search_path = pg_catalog, pg_temp;\nCREATE EXTENSION IF NOT EXISTS vector SCHEMA public") {
		t.Fatalf("%v", sql)
	}
	if _, err := call(t, env, dbPgvector, map[string]any{"name": "shop; drop", "enabled": true}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("a bad name was taken")
	}
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if strings.Contains(c.Stdin, "DROP EXTENSION") {
			return executor.Result{}, errorString("psql: ERROR: cannot drop extension vector because other objects depend on it")
		}
		return executor.Result{}, nil
	}
	if _, err := call(t, env, dbPgvector, map[string]any{"name": "shop", "enabled": false}); code(err) != "conflict" {
		t.Fatalf("dropped while used: %v", err)
	}
}

type errorString string

func (e errorString) Error() string { return string(e) }

func TestARestoreLeavesOutOnlyThePgvectorExtensionsOwnEntries(t *testing.T) {
	for line, own := range map[string]bool{
		"2; 3079 16386 EXTENSION - vector":                  true,
		"4199; 0 0 COMMENT - EXTENSION vector":              true,
		"3; 3079 16390 EXTENSION - vectorize":               false,
		"215; 1259 16400 TABLE public items vecr":           false,
		"4200; 0 16400 TABLE DATA public items vecr":        false,
		"3; 3079 16391 EXTENSION - pg_trgm":                 false,
		";2; 3079 16386 EXTENSION - vector (commented out)": false,
	} {
		if pgVectorTOCRe.MatchString(line) != own {
			t.Errorf("%q: %v", line, !own)
		}
	}
}

func TestARestoreThatNeedsPgvectorWhereItIsNotSaysSo(t *testing.T) {
	for msg, missing := range map[string]bool{
		`pg_restore: error: could not execute query: ERROR:  extension "vector" is not available`:                         true,
		`ERROR:  could not open extension control file "/usr/share/postgresql/17/extension/vector.control": No such file`: true,
		`ERROR:  type "public.vector" does not exist`:                                                                     true,
		`ERROR:  relation "items" already exists`:                                                                         false,
	} {
		if pgVectorMissingRe.MatchString(msg) != missing {
			t.Errorf("%q: %v", msg, !missing)
		}
	}
}

func TestASitesSearchEngineIsControlledAsItsOwnService(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "ts.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, serviceRestart, map[string]string{"service": "site-search", "domain": "ts.example.com", "worker": "typesense"}); code(err) != "not_found" {
		t.Errorf("a site without Typesense: %v", err)
	}
	if err := os.WriteFile(filepath.Join(env.Cfg.SystemdDir, typesenseUnitName("web_ts_example_com")), []byte("[Unit]\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, serviceRestart, map[string]string{"service": "site-search", "domain": "ts.example.com", "worker": "typesense"}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "systemctl restart wspanel-web_ts_example_com-typesense.service") {
		t.Errorf("restart: %v", callLines(dr))
	}
	if _, err := call(t, env, serviceRestart, map[string]string{"service": "site-search", "domain": "ts.example.com", "worker": "valkey"}); code(err) != "invalid_params" {
		t.Errorf("not a search engine: %v", err)
	}
}

func TestARestoreWithoutPgvectorHereSaysToInstallIt(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DryRun = false
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "pg_restore" {
			return executor.Result{}, errorString(`pg_restore --clean: exit status 1: pg_restore: error: could not execute query: ERROR:  extension "vector" is not available`)
		}
		return executor.Result{}, nil
	}
	err := postgres{}.restore(context.Background(), env, "shop", strings.NewReader("PGDMP"))
	if code(err) != "conflict" || !strings.Contains(err.Error(), "pgvector") {
		t.Fatalf("%v", err)
	}
}

package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestSQLShapeTakesTheValuesOut(t *testing.T) {
	a := sqlShape("SELECT * FROM `orders` WHERE id IN (1, 2, 3) AND note = 'it''s'  AND total > 10.5")
	b := sqlShape("select * from `orders` where id in (7,8) and note = 'x' and total > 3")
	if a != "SELECT * FROM `orders` WHERE id IN (?+) AND note = ? AND total > ?" || !strings.EqualFold(a, b) {
		t.Fatalf("%q / %q", a, b)
	}
	if got := sqlShape("select * from t where a = $1 and b = $2"); got != "select * from t where a = ? and b = ?" {
		t.Fatal(got)
	}
	if got := sqlShape("select col2 from t2"); got != "select col2 from t2" {
		t.Fatalf("names with digits stay: %q", got)
	}
}

func TestPostgresSlowLinesOfOneDatabase(t *testing.T) {
	log := "2026-12-01 08:00:00.123 UTC [42] shop@shop LOG:  duration: 1520.250 ms  statement: SELECT *\n\tFROM orders\n\tWHERE id = 5\n" +
		"2026-12-01 08:00:01.000 UTC [43] blog@blog LOG:  duration: 900.000 ms  statement: SELECT 1\n" +
		"2026-12-01 08:00:02.000 UTC [44] shop@shop LOG:  duration: 600.5 ms  execute pdo_stmt_00000001: SELECT * FROM orders WHERE id = $1\n" +
		"2026-12-01 08:00:03.000 UTC [44] shop@shop DETAIL:  parameters: $1 = '9'\n" +
		"2026-12-01 08:00:04.000 UTC [45] shop@shop LOG:  checkpoint starting\n"
	qs := parsePostgresSlow(strings.NewReader(log), "shop")
	if len(qs) != 2 || qs[0].Text != "SELECT * FROM orders WHERE id = 5" || qs[0].Ms != 1520.25 || qs[0].At == 0 {
		t.Fatalf("%+v", qs)
	}
	g := groupSlowQueries(qs)
	if len(g) != 1 || g[0]["count"] != int64(2) || g[0]["max_ms"] != int64(1520) || g[0]["query"] != "SELECT * FROM orders WHERE id = ?" {
		t.Fatalf("one shape: %+v", g)
	}
}

func TestDBSlowlogSwitchesWithoutARestart(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb", "postgresql"}
	_ = os.MkdirAll(env.Cfg.StateDir, 0o700)
	env.Cfg.MariaDBConfDir = filepath.Join(t.TempDir(), "mariadb.conf.d")
	env.Cfg.PostgresConfDir = t.TempDir()
	_ = os.MkdirAll(filepath.Join(env.Cfg.PostgresConfDir, "17", "main", "conf.d"), 0o755)
	var stdin []string
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		stdin = append(stdin, c.Stdin)
		return executor.Result{}, nil
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "mariadb", "ms": 10}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("too low a threshold accepted")
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "mongodb", "ms": 500}); err == nil {
		t.Fatal("mongodb accepted")
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "mariadb", "ms": 500}); err != nil {
		t.Fatal(err)
	}
	if c := read2(t, filepath.Join(env.Cfg.MariaDBConfDir, "61-wspanel-slowlog.cnf")); !strings.Contains(c, "long_query_time = 0.500") || !strings.Contains(c, "log_output = TABLE") {
		t.Fatal(c)
	}
	if !strings.Contains(strings.Join(stdin, "\n"), "SET GLOBAL long_query_time = 0.500; SET GLOBAL slow_query_log = 1;") {
		t.Fatalf("applied at runtime: %v", stdin)
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "postgresql", "ms": 1000}); err != nil {
		t.Fatal(err)
	}
	if c := read2(t, filepath.Join(env.Cfg.PostgresConfDir, "17", "main", "conf.d", "61-wspanel-slowlog.conf")); !strings.Contains(c, "log_min_duration_statement = 1000") || !strings.Contains(c, "%u@%d") {
		t.Fatal(c)
	}
	if !strings.Contains(strings.Join(stdin, "\n"), "pg_reload_conf()") || ranLike(dr, "systemctl restart") {
		t.Fatal("reloaded, not restarted")
	}
	out, _ := call(t, env, dbSlowlogStatus, map[string]any{})
	if m := out.(map[string]int); m["mariadb"] != 500 || m["postgresql"] != 1000 {
		t.Fatalf("status: %v", m)
	}
	if _, err := call(t, env, dbSlowQueries, map[string]any{"engine": "mariadb", "name": "x'; DROP"}); err == nil {
		t.Fatal("an invalid name accepted")
	}
}

func TestADatabaseHasItsOwnSlowThreshold(t *testing.T) {
	env, dr := testEnv(t)
	env.Cfg.DBEngines = []string{"mariadb", "postgresql"}
	_ = os.MkdirAll(env.Cfg.StateDir, 0o700)
	env.Cfg.MariaDBConfDir = filepath.Join(t.TempDir(), "mariadb.conf.d")
	env.Cfg.PostgresConfDir = t.TempDir()
	var stdin []string
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		stdin = append(stdin, c.Stdin)
		return executor.Result{}, nil
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "mariadb", "ms": 1000}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "mariadb", "name": "shop", "ms": 200}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read2(t, filepath.Join(env.Cfg.MariaDBConfDir, "61-wspanel-slowlog.cnf")), "long_query_time = 0.200") {
		t.Fatal("MariaDB logs at the lowest threshold")
	}
	if s := loadDBServer(env)["mariadb"]; slowThreshold(s, "shop") != 200 || slowThreshold(s, "blog") != 1000 {
		t.Fatal("thresholds")
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "postgresql", "name": "shop", "ms": 300}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(stdin, "\n"), `ALTER DATABASE "shop" SET log_min_duration_statement = 300;`) {
		t.Fatalf("PostgreSQL per database: %v", stdin)
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "postgresql", "name": "shop", "ms": 0}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(stdin, "\n"), `ALTER DATABASE "shop" RESET log_min_duration_statement;`) {
		t.Fatal("reset")
	}
	if _, err := call(t, env, dbSlowlogSet, map[string]any{"engine": "mariadb", "name": `x"; DROP`, "ms": 200}); err == nil {
		t.Fatal("a bad name accepted")
	}
}

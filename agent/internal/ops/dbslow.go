package ops

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Slow SQL queries of the shared database servers, without a restart:
// MariaDB writes them into its mysql.slow_log table (log_output=TABLE),
// PostgreSQL into its log (log_min_duration_statement, the database named in
// each line's prefix). A database's queries are grouped by their shape
// (literals replaced), slowest in total first.

// postgresLogGlob: the packaged clusters' logs (Debian's main cluster).
var postgresLogGlob = "/var/log/postgresql/postgresql-*-main.log"

func dbSlowlogConfPath(env *Env, engine string) []string {
	switch engine {
	case "mariadb":
		return []string{filepath.Join(env.Cfg.MariaDBConfDir, "61-wspanel-slowlog.cnf")}
	case "postgresql":
		dirs, _ := filepath.Glob(filepath.Join(env.Cfg.PostgresConfDir, "*", "main", "conf.d"))
		out := make([]string, 0, len(dirs))
		for _, d := range dirs {
			out = append(out, filepath.Join(d, "61-wspanel-slowlog.conf"))
		}
		return out
	}
	return nil
}

func validSlowEngine(env *Env, engine string) error {
	if err := validate.OneOf("engine", engine, []string{"mariadb", "postgresql"}); err != nil {
		return err
	}
	if !containsStr(env.Cfg.DBEngines, engine) {
		return protocol.NotFound(engine + " is not installed on this server")
	}
	return nil
}

// dbSlowlogSet: the server's threshold (name empty: every database without
// its own), or one database's own (0 = back to the server's). Applied at once,
// and after a restart, without restarting the server.
func dbSlowlogSet(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Engine string `json:"engine"`
		Name   string `json:"name,omitempty"`
		Ms     int    `json:"ms"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validSlowEngine(env, p.Engine); err != nil {
		return nil, err
	}
	if p.Ms != 0 && (p.Ms < 50 || p.Ms > 60000) {
		return nil, protocol.Invalid("ms: 0 (off) or 50-60000")
	}
	if p.Name != "" {
		if err := validate.DBName("name", p.Name); err != nil {
			return nil, err
		}
		if _, ok := instanceOf(env, p.Engine, p.Name); ok {
			return nil, protocol.Invalid("slow queries: only databases of the shared server so far")
		}
	}
	st := loadDBServer(env)
	s := st[p.Engine]
	if p.Name == "" {
		s.SlowMs = p.Ms
	} else {
		if s.SlowDB == nil {
			s.SlowDB = map[string]int{}
		}
		if p.Ms == 0 {
			delete(s.SlowDB, p.Name)
		} else {
			s.SlowDB[p.Name] = p.Ms
		}
	}
	st[p.Engine] = s
	switch p.Engine {
	case "mariadb":
		// MariaDB has one threshold: the lowest any database wants; each
		// database's own is applied when its queries are read.
		low := s.SlowMs
		for _, ms := range s.SlowDB {
			if low == 0 || ms < low {
				low = ms
			}
		}
		conf := "# Managed by WSPanel agent: slow queries into mysql.slow_log (Diagnostics).\n[mariadb]\nslow_query_log = 0\n"
		sql := "SET GLOBAL slow_query_log = 0;"
		if low > 0 {
			sec := fmt.Sprintf("%.3f", float64(low)/1000)
			conf = "# Managed by WSPanel agent: slow queries into mysql.slow_log (Diagnostics).\n[mariadb]\nlog_output = TABLE\nslow_query_log = 1\nlong_query_time = " + sec + "\n"
			sql = "SET GLOBAL log_output = 'TABLE'; SET GLOBAL long_query_time = " + sec + "; SET GLOBAL slow_query_log = 1;"
		}
		for _, path := range dbSlowlogConfPath(env, "mariadb") {
			if _, err := writeIfChanged(env, path, conf); err != nil {
				return nil, err
			}
		}
		if _, err := (mariadb{}).sql(ctx, env, sql); err != nil {
			return nil, err
		}
		if low == 0 {
			_, _ = (mariadb{}).sql(ctx, env, "TRUNCATE TABLE mysql.slow_log;")
		}
	case "postgresql":
		if p.Name != "" {
			// A database's own setting (superuser only: the agent's peer login).
			q := `ALTER DATABASE "` + p.Name + `" RESET log_min_duration_statement;`
			if p.Ms > 0 {
				q = `ALTER DATABASE "` + p.Name + `" SET log_min_duration_statement = ` + strconv.Itoa(p.Ms) + `;`
			}
			if _, err := (postgres{}).psql(ctx, env, "postgres", q); err != nil {
				return nil, err
			}
			break
		}
		conf := "# Managed by WSPanel agent: slow statements into the log (Diagnostics).\nlog_line_prefix = '%m [%p] %q%u@%d '\n"
		if p.Ms > 0 {
			conf += "log_min_duration_statement = " + strconv.Itoa(p.Ms) + "\n"
		} else {
			conf += "log_min_duration_statement = -1\n"
		}
		for _, path := range dbSlowlogConfPath(env, "postgresql") {
			if _, err := writeIfChanged(env, path, conf); err != nil {
				return nil, err
			}
		}
		if _, err := (postgres{}).psql(ctx, env, "postgres", "SELECT pg_reload_conf();"); err != nil {
			return nil, err
		}
	}
	if err := saveDBServer(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"engine": p.Engine, "name": p.Name, "ms": p.Ms}, nil
}

// slowThreshold: the threshold a database's queries are listed by.
func slowThreshold(s dbServerState, name string) int {
	if ms, ok := s.SlowDB[name]; ok {
		return ms
	}
	return s.SlowMs
}

type slowQuery struct {
	Ms       float64
	Rows     int64
	At       int64 // unix time; 0 when unknown
	Text     string
	Database string
}

var (
	sqlStringRe = regexp.MustCompile(`'(?:[^'\\]|\\.|'')*'`)
	sqlNumberRe = regexp.MustCompile(`\b\d+(?:\.\d+)?\b`)
	sqlListRe   = regexp.MustCompile(`\(\s*\?(?:\s*,\s*\?)+\s*\)`)
	sqlParamRe  = regexp.MustCompile(`\$\d+`)
	sqlSpaceRe  = regexp.MustCompile(`\s+`)
)

// sqlShape: the query with its values taken out, so one statement run with
// different values counts as one.
func sqlShape(q string) string {
	q = sqlStringRe.ReplaceAllString(q, "?")
	q = sqlParamRe.ReplaceAllString(q, "?")
	q = sqlNumberRe.ReplaceAllString(q, "?")
	q = sqlListRe.ReplaceAllString(q, "(?+)")
	q = strings.TrimSpace(sqlSpaceRe.ReplaceAllString(q, " "))
	if len(q) > 2000 {
		q = q[:2000] + "…"
	}
	return q
}

func groupSlowQueries(qs []slowQuery) []map[string]any {
	type agg struct {
		count      int64
		total, max float64
		rows       int64
		last       int64
		example    string
	}
	by := map[string]*agg{}
	for _, q := range qs {
		shape := sqlShape(q.Text)
		a := by[shape]
		if a == nil {
			a = &agg{example: q.Text}
			by[shape] = a
		}
		a.count++
		a.total += q.Ms
		a.rows += q.Rows
		if q.Ms > a.max {
			a.max, a.example = q.Ms, q.Text
		}
		if q.At > a.last {
			a.last = q.At
		}
	}
	out := make([]map[string]any, 0, len(by))
	for shape, a := range by {
		ex := a.example
		if len(ex) > 4000 {
			ex = ex[:4000] + "…"
		}
		out = append(out, map[string]any{"query": shape, "example": ex, "count": a.count, "total_ms": int64(a.total),
			"avg_ms": int64(a.total / float64(a.count)), "max_ms": int64(a.max), "rows": a.rows, "last": a.last})
	}
	sort.Slice(out, func(i, j int) bool {
		x, y := out[i]["total_ms"].(int64), out[j]["total_ms"].(int64)
		return x > y || (x == y && out[i]["query"].(string) < out[j]["query"].(string))
	})
	if len(out) > 50 {
		out = out[:50]
	}
	return out
}

// mariadbSlowQueries: the database's rows of mysql.slow_log (newest 5000).
// The table is emptied once it holds more than 200 000 rows (CSV: no DELETE).
func mariadbSlowQueries(ctx context.Context, env *Env, db string) ([]slowQuery, error) {
	m := mariadb{}
	if n, err := m.sql(ctx, env, "SELECT COUNT(*) FROM mysql.slow_log;"); err == nil {
		if c, _ := strconv.Atoi(strings.TrimSpace(n)); c > 200000 {
			_, _ = m.sql(ctx, env, "TRUNCATE TABLE mysql.slow_log;")
		}
	}
	out, err := m.sql(ctx, env, "SELECT TIME_TO_SEC(query_time) + MICROSECOND(query_time) / 1000000, rows_examined, UNIX_TIMESTAMP(start_time), "+
		"REPLACE(REPLACE(REPLACE(CONVERT(sql_text USING utf8mb4), '\\n', ' '), '\\r', ' '), '\\t', ' ') FROM mysql.slow_log WHERE db = '"+db+"' ORDER BY start_time DESC LIMIT 5000;")
	if err != nil {
		return nil, err
	}
	var qs []slowQuery
	for _, line := range strings.Split(out, "\n") {
		f := strings.SplitN(line, "\t", 4)
		if len(f) != 4 {
			continue
		}
		sec, _ := strconv.ParseFloat(f[0], 64)
		rows, _ := strconv.ParseInt(f[1], 10, 64)
		at, _ := strconv.ParseFloat(f[2], 64)
		qs = append(qs, slowQuery{Ms: sec * 1000, Rows: rows, At: int64(at), Text: strings.ReplaceAll(f[3], `\n`, " "), Database: db})
	}
	return qs, nil
}

var pgDurationRe = regexp.MustCompile(`^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?:\.\d+)?) \S+ \[\d+\] (?:\S*@(\S*) )?LOG:\s+duration: ([\d.]+) ms\s+(?:statement|execute [^:]*): (.*)$`)

// parsePostgresSlow reads duration lines of the log (a statement continues on
// tab-indented lines) for one database.
func parsePostgresSlow(r io.Reader, db string) []slowQuery {
	var out []slowQuery
	var cur *slowQuery
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64<<10), 4<<20)
	for sc.Scan() {
		line := sc.Text()
		if m := pgDurationRe.FindStringSubmatch(line); m != nil {
			cur = nil
			if m[2] != db {
				continue
			}
			ms, _ := strconv.ParseFloat(m[3], 64)
			out = append(out, slowQuery{Ms: ms, Text: m[4], Database: db, At: pgTime(m[1])})
			cur = &out[len(out)-1]
			continue
		}
		if cur != nil && strings.HasPrefix(line, "\t") && len(cur.Text) < 8000 {
			cur.Text += " " + strings.TrimSpace(line)
			continue
		}
		cur = nil
	}
	return out
}

func pgTime(s string) int64 {
	if i := strings.IndexByte(s, '.'); i > 0 {
		s = s[:i]
	}
	t, err := time.ParseInLocation("2006-01-02 15:04:05", s, time.Local)
	if err != nil {
		return 0
	}
	return t.Unix()
}

func postgresSlowQueries(db string) ([]slowQuery, error) {
	logs, _ := filepath.Glob(postgresLogGlob)
	var out []slowQuery
	for _, path := range logs {
		f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
		if err != nil {
			continue
		}
		if fi, err := f.Stat(); err == nil && fi.Mode().IsRegular() {
			if fi.Size() > 16<<20 {
				_, _ = f.Seek(fi.Size()-16<<20, io.SeekStart)
			}
			out = append(out, parsePostgresSlow(f, db)...)
		}
		f.Close()
	}
	return out, nil
}

// dbSlowQueries: one database's slow queries, grouped by shape.
func dbSlowQueries(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Engine string `json:"engine"`
		Name   string `json:"name"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validSlowEngine(env, p.Engine); err != nil {
		return nil, err
	}
	if err := validate.DBName("name", p.Name); err != nil {
		return nil, err
	}
	if _, ok := instanceOf(env, p.Engine, p.Name); ok {
		return nil, protocol.Invalid("slow queries: only databases of the shared server so far")
	}
	ms := slowThreshold(loadDBServer(env)[p.Engine], p.Name)
	var qs []slowQuery
	var err error
	switch p.Engine {
	case "mariadb":
		qs, err = mariadbSlowQueries(ctx, env, p.Name)
	case "postgresql":
		qs, err = postgresSlowQueries(p.Name)
	}
	if err != nil {
		return nil, err
	}
	// MariaDB logs at the lowest threshold of all: this database's own decides what it sees.
	kept := []slowQuery{}
	for _, q := range qs {
		if ms > 0 && q.Ms >= float64(ms) {
			kept = append(kept, q)
		}
	}
	qs = kept
	_, own := loadDBServer(env)[p.Engine].SlowDB[p.Name]
	return map[string]any{"engine": p.Engine, "name": p.Name, "ms": ms, "own": own, "count": len(qs), "groups": groupSlowQueries(qs)}, nil
}

// dbSlowlogStatus: the threshold of each engine (0 = off).
func dbSlowlogStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	out := map[string]int{}
	st := loadDBServer(env)
	for _, e := range env.Cfg.DBEngines {
		if e == "mariadb" || e == "postgresql" {
			out[e] = st[e].SlowMs
		}
	}
	return out, nil
}

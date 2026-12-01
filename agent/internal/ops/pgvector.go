package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"path/filepath"
	"strings"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// pgvector: vector search in PostgreSQL (embeddings, similarity), Debian's
// package for the server's PostgreSQL (Server → Moduly). The extension is
// not "trusted": CREATE EXTENSION needs a superuser, which no site has, so
// the panel switches it on per database (the shared server's postgres, or a
// dedicated server's owner).

func pgvectorInstalled(env *Env) bool {
	if env.Cfg.DryRun {
		return true
	}
	v := installedPGVersion(env)
	return v != "" && fsx.Exists(filepath.Join("/usr/share/postgresql", v, "extension", "vector.control"))
}

func pgvectorInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if _, err := engineFor(env, "postgresql"); err != nil {
		return nil, protocol.Conflict("PostgreSQL is not installed (Databáze → Servery)")
	}
	out, err := runModuleScript(ctx, env, "pgvector-setup", "install")
	if err != nil {
		return nil, err
	}
	return map[string]any{"installed": true, "message": strings.TrimSpace(out.Stdout)}, nil
}

func pgvectorUninstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	using, err := pgvectorDatabases(ctx, env)
	if err != nil {
		return nil, err
	}
	if len(using) > 0 {
		return nil, protocol.Conflict("pgvector is used by the databases " + strings.Join(using, ", ") + ": switch it off there first")
	}
	if _, err := runModuleScript(ctx, env, "pgvector-setup", "--remove"); err != nil {
		return nil, err
	}
	return map[string]any{"installed": false}, nil
}

func pgvectorStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if _, err := engineFor(env, "postgresql"); err != nil {
		return map[string]any{"installed": false, "postgresql": false}, nil
	}
	if !pgvectorInstalled(env) {
		return map[string]any{"installed": false, "postgresql": true}, nil
	}
	using, _ := pgvectorDatabases(ctx, env)
	return map[string]any{"installed": true, "postgresql": true, "databases": using}, nil
}

// pgvectorDatabases: the databases (shared server and dedicated ones) that
// have the extension.
func pgvectorDatabases(ctx context.Context, env *Env) ([]string, error) {
	shared, err := engineFor(env, "postgresql")
	if err != nil {
		return nil, nil
	}
	var names []string
	list, err := shared.list(ctx, env)
	if err != nil {
		return nil, err
	}
	for _, d := range list {
		names = append(names, d.Name)
	}
	for _, i := range allDBInstances(env) {
		if i.Engine == "postgresql" {
			names = append(names, i.Databases...)
		}
	}
	using := []string{}
	for _, n := range names {
		if on, err := pgvectorOn(ctx, env, n); err == nil && on {
			using = append(using, n)
		}
	}
	return using, nil
}

func pgFor(env *Env, name string) (postgres, error) {
	e, err := dbFor(env, "postgresql", name)
	if err != nil {
		return postgres{}, err
	}
	pg, ok := e.(postgres)
	if !ok {
		return postgres{}, fmt.Errorf("%s is not a PostgreSQL database", name)
	}
	return pg, nil
}

// pgTenantSQL: SQL the superuser runs inside a site's database. The site
// owns its schema public and may put functions and operators there that an
// unqualified name would find, so the session searches the catalog only and
// every name is qualified.
func pgTenantSQL(q string) string {
	return "SET search_path = pg_catalog, pg_temp;\n" + q
}

func pgvectorOn(ctx context.Context, env *Env, name string) (bool, error) {
	pg, err := pgFor(env, name)
	if err != nil {
		return false, err
	}
	out, err := pg.psql(ctx, env, name, pgTenantSQL(`SELECT pg_catalog.count(*) FROM pg_catalog.pg_extension WHERE extname OPERATOR(pg_catalog.=) 'vector'`))
	return strings.TrimSpace(out) == "1", err
}

// pgvectorCreate makes the extension in the database's schema public. Its
// script runs as the superuser in a schema the site owns; PostgreSQL refuses
// to take over an object that is already there (CREATE without OR REPLACE,
// and OR REPLACE of a non-member since CVE-2022-2625), and every object it
// creates depends on its own new types, so nothing the site put there first
// is used by it.
func pgvectorCreate(ctx context.Context, env *Env, pg postgres, name string) error {
	_, err := pg.psql(ctx, env, name, pgTenantSQL(`CREATE EXTENSION IF NOT EXISTS vector SCHEMA public`))
	return err
}

// dbPgvector (db.pgvector): the extension in a database on or off. Off
// fails while a column or an index uses its types (nothing is dropped with it).
func dbPgvector(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name    string `json:"name"`
		Enabled bool   `json:"enabled"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validate.DBName("name", p.Name); err != nil {
		return nil, err
	}
	if p.Enabled && !pgvectorInstalled(env) {
		return nil, protocol.Conflict("pgvector is not installed (Server → Moduly)")
	}
	pg, err := pgFor(env, p.Name)
	if err != nil {
		return nil, err
	}
	if p.Enabled {
		err = pgvectorCreate(ctx, env, pg, p.Name)
	} else {
		_, err = pg.psql(ctx, env, p.Name, pgTenantSQL(`DROP EXTENSION IF EXISTS vector`))
	}
	if err != nil {
		if !p.Enabled && strings.Contains(err.Error(), "depend") {
			return nil, protocol.Conflict("tables of " + p.Name + " still use vector columns or indexes: drop them first")
		}
		return nil, err
	}
	version := ""
	if p.Enabled {
		out, _ := pg.psql(ctx, env, p.Name, pgTenantSQL(`SELECT extversion FROM pg_catalog.pg_extension WHERE extname OPERATOR(pg_catalog.=) 'vector'`))
		version = strings.TrimSpace(out)
	}
	return map[string]any{"name": p.Name, "enabled": p.Enabled, "version": version}, nil
}

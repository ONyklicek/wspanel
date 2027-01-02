package ops

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A backup nobody has ever restored is a hope. siteRestoreTest puts the
// site's newest one back beside the site: the files into a folder of their
// own in its home, unpacked by the site user as in a real restore, and each
// database into a temporary one on the same server. It says what was there
// and removes all of it; the site itself is not touched.

const (
	restoreTestDB     = "wspanel_restore_test" // reserved (validate.DBName)
	restoreTestFolder = ".wspanel-restore-test"
)

// One at a time: they share the name of the database, and the server has other work.
var restoreTesting sync.Mutex

// restoreTestMark says which engine holds the temporary database: what a
// test cut short left behind is removed by the next one, and a database of
// that name that is not ours never is.
func restoreTestMark(env *Env) string { return filepath.Join(env.Cfg.StateDir, "restore-test.json") }

func restoreTestRunning(env *Env) bool { return fsx.Exists(restoreTestMark(env)) }

type restoreTestDBResult struct {
	Engine string `json:"engine"`
	Name   string `json:"name"`
	Tables int    `json:"tables"`
}

type restoreTestResult struct {
	Backup    string                `json:"backup"`
	Created   time.Time             `json:"created"`
	Files     int                   `json:"files"`
	Size      int64                 `json:"size"`
	Databases []restoreTestDBResult `json:"databases"`
	Skipped   []string              `json:"skipped_databases"` // no longer the site's, or their engine is not on this server
	Seconds   int                   `json:"seconds"`
}

func siteRestoreTest(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		// The site's own databases, as the panel knows them: as in a restore,
		// what the archive says does not reach another one's server.
		Databases []dbRef `json:"databases"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validDBRefs(env, p.Databases); err != nil {
		return nil, err
	}
	_, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if !restoreTesting.TryLock() {
		return nil, protocol.Conflict("another restore test is running")
	}
	defer restoreTesting.Unlock()

	// The newest; not one made before a restore: those are not kept on purpose.
	all := slices.DeleteFunc(listSiteBackups(env, p.Domain), func(b backupInfo) bool { return strings.Contains(b.File, "-pre-restore") })
	if len(all) == 0 {
		return nil, protocol.NotFound("the site has no backup to test")
	}
	b := all[0]
	man, err := readManifest(b.Path)
	if err != nil {
		return nil, fmt.Errorf("backup %s: %w", b.File, err)
	}
	if man.Domain != p.Domain {
		return nil, protocol.Invalid("the backup belongs to another site")
	}
	if err := removeRestoreTest(ctx, env); err != nil {
		return nil, fmt.Errorf("removing what the previous test left failed: %w", err)
	}
	start := time.Now()
	// Unpacked it takes more than the archive; how much is not known.
	res, err := inBackupRoom(ctx, env, l.Home, 3*b.Size, func(ctx context.Context) (restoreTestResult, error) {
		return tryRestore(ctx, env, l, b, man, p.Databases)
	})
	if err != nil {
		return nil, fmt.Errorf("backup %s: %w", b.File, err)
	}
	res.Backup, res.Created, res.Seconds = b.File, b.Created, int(time.Since(start).Seconds())
	return res, nil
}

func tryRestore(ctx context.Context, env *Env, l siteLayout, b backupInfo, man siteManifest, own []dbRef) (restoreTestResult, error) {
	res := restoreTestResult{Databases: []restoreTestDBResult{}, Skipped: []string{}}
	want := map[string]manifestDB{}
	for _, d := range man.Databases {
		e, err := engineFor(env, d.Engine)
		if err != nil || !slices.Contains(own, dbRef{Engine: d.Engine, Name: d.Name}) {
			res.Skipped = append(res.Skipped, d.Name)
			continue
		}
		if (dbParams{Engine: d.Engine, Name: d.Name}).validateOnly(env) != nil || d.File != "db/"+d.Engine+"-"+d.Name+e.ext() {
			return res, errors.New("its list of databases is damaged")
		}
		want[d.File] = d
	}

	staging := filepath.Join(l.Home, restoreTestFolder)
	cleanup := func() error {
		return asUser(context.WithoutCancel(ctx), env, l.User, "/usr/bin/rm", "-rf", "--", staging)
	}
	if err := cleanup(); err != nil {
		return res, err
	}
	defer cleanup() //nolint:errcheck // the next test tries again

	f, err := os.Open(b.Path)
	if err != nil {
		return res, err
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return res, err
	}
	tr := tar.NewReader(gz)
	files := false
	for !files {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return res, fmt.Errorf("broken backup: %w", err)
		}
		if d, ok := want[hdr.Name]; ok && hdr.Typeflag == tar.TypeReg {
			delete(want, hdr.Name)
			tables, err := tryDatabase(ctx, env, d, tr, hdr.Size)
			if err != nil {
				return res, fmt.Errorf("restore of database %s failed: %w", d.Name, err)
			}
			res.Databases = append(res.Databases, restoreTestDBResult{Engine: d.Engine, Name: d.Name, Tables: tables})
		} else if strings.HasPrefix(hdr.Name, "files/") {
			files = true
			u, err := streamToUnpacker(ctx, env, l, restoreTestFolder, tr, hdr)
			if err != nil {
				return res, fmt.Errorf("unpacking the files failed: %w", err)
			}
			if u.size != u.sent {
				return res, fmt.Errorf("the files unpacked to %d bytes, the backup holds %d", u.size, u.sent)
			}
			res.Files, res.Size = u.files, u.size
		}
	}
	// To the very end: the archive's own checksum is there.
	if _, err := io.Copy(io.Discard, gz); err != nil {
		return res, fmt.Errorf("broken backup: %w", err)
	}
	if res.Files == 0 {
		return res, errors.New("the backup holds no files")
	}
	for _, d := range want {
		return res, fmt.Errorf("database %s is missing in the backup", d.Name)
	}
	return res, cleanup()
}

// tryDatabase restores one dump into the temporary database, on the server
// the real one is on (its version, its extensions).
func tryDatabase(ctx context.Context, env *Env, d manifestDB, dump io.Reader, size int64) (tables int, err error) {
	e, err := dbFor(env, d.Engine, d.Name)
	if err != nil {
		return 0, err
	}
	if have, err := e.list(ctx, env); err != nil {
		return 0, err
	} else if slices.ContainsFunc(have, func(i dbInfo) bool { return i.Name == restoreTestDB }) {
		return 0, protocol.Conflict("database " + restoreTestDB + " already exists")
	}
	if !env.Cfg.DryRun {
		for _, dir := range databaseFolders[d.Engine] {
			if fsx.Exists(dir) {
				if err := checkRoom(dir, 6*size); err != nil { // the dump is compressed
					return 0, err
				}
			}
		}
	}
	tmp, err := os.CreateTemp(filepath.Dir(siteBackupsDir(env, "x")), ".restore-test-*")
	if err != nil {
		return 0, err
	}
	defer os.Remove(tmp.Name())
	_, err = io.Copy(tmp, dump)
	if cerr := tmp.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return 0, err
	}
	mark, _ := json.Marshal(dbRef{Engine: d.Engine, Name: d.Name})
	if err := env.FS.WriteFile(restoreTestMark(env), mark, 0o600, fsx.Root); err != nil {
		return 0, err
	}
	defer func() {
		if derr := removeRestoreTest(context.WithoutCancel(ctx), env); err == nil {
			err = derr
		}
	}()
	if err := e.create(ctx, env, restoreTestDB, newPassword()); err != nil {
		return 0, err
	}
	if err := restoreDump(ctx, env, e, restoreTestDB, tmp.Name()); err != nil {
		return 0, err
	}
	return countTables(ctx, env, e, restoreTestDB)
}

var databaseFolders = map[string][]string{
	"mariadb": {"/var/lib/mysql"}, "postgresql": {"/var/lib/postgresql"}, "mongodb": {"/var/lib/mongodb"},
}

// removeRestoreTest drops the temporary database of a test, when there is one.
func removeRestoreTest(ctx context.Context, env *Env) error {
	b, err := os.ReadFile(restoreTestMark(env))
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	var of dbRef // the database that was being tried: it says which server
	if json.Unmarshal(b, &of) == nil {
		if e, err := dbFor(env, of.Engine, of.Name); err == nil {
			if err := e.drop(ctx, env, restoreTestDB); err != nil {
				return err
			}
		}
	}
	return os.Remove(restoreTestMark(env))
}

func countTables(ctx context.Context, env *Env, e dbEngine, name string) (int, error) {
	var out string
	var err error
	switch e := e.(type) {
	case mariadb:
		out, err = e.sql(ctx, env, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '"+name+"'")
	case postgres:
		// As the superuser in a database made from the site's dump: nothing in
		// it may stand in for what is called here (its own search_path, a
		// function or an operator of the same name).
		out, err = e.psql(ctx, env, name, "SET search_path = pg_catalog, pg_temp; SELECT pg_catalog.count(*) FROM pg_catalog.pg_tables "+
			"WHERE schemaname OPERATOR(pg_catalog.<>) 'pg_catalog'::pg_catalog.name AND schemaname OPERATOR(pg_catalog.<>) 'information_schema'::pg_catalog.name")
	case mongo:
		out, err = e.eval(ctx, env, fmt.Sprintf("print(admin.getSiblingDB(%q).getCollectionNames().length);", name))
	}
	if err != nil {
		return 0, err
	}
	// The last line: psql may say "SET" first.
	lines := strings.Split(strings.TrimSpace(out), "\n")
	n, err := strconv.Atoi(strings.TrimSpace(lines[len(lines)-1]))
	if err != nil {
		return 0, fmt.Errorf("counting the tables: %q", out)
	}
	return n, nil
}

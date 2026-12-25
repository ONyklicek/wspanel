package ops

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"time"

	"wspanel/agent/internal/fsx"
)

// The sites' dedicated database servers across a promotion. The primary's
// state brings their list, their units and their accounts, the dumps their
// data; the servers themselves are set up here from those. (The sites'
// configuration names their sockets: data in the shared server would be
// data no site reads.)

// instanceUsersRe: the accounts of a dedicated server in the state archive.
var instanceUsersRe = regexp.MustCompile(`^db/instance-(\d+)-users\.sql$`)

func instanceUsersName(id int) string { return "db/instance-" + strconv.Itoa(id) + "-users.sql" }

// dumpInstanceUsers: the server's accounts with the hashes of their passwords.
func dumpInstanceUsers(ctx context.Context, env *Env, i dbInstance, w io.Writer) error {
	var err error
	switch e := i.engine(env).(type) {
	case mariadb:
		_, err = env.Exec.RunIO(ctx, nil, w, "mariadb-dump", e.args("--system=users", "--insert-ignore")...)
	case postgres:
		_, err = env.Exec.RunIO(ctx, nil, w, "setpriv", e.as("/usr/bin/pg_dumpall", "--roles-only")...)
	}
	return err
}

// rebuildInstances sets the dedicated servers up on this node and fills them
// from the dumps. usersDir holds the accounts of the primary's servers; one
// without them there is not the primary's any more (or the primary is of a
// version that does not send them). replicas: those promoted in place, they
// need nothing more. Returns the databases (engine/name) it
// took care of.
func rebuildInstances(ctx context.Context, env *Env, usersDir string, dedicated []string, replicas map[int]bool, rep *RestoreReport) map[string]bool {
	done := map[string]bool{}
	for _, i := range allDBInstances(env) {
		users := filepath.Join(usersDir, filepath.Base(instanceUsersName(i.ID)))
		if !fsx.Exists(users) {
			if slices.ContainsFunc(i.Databases, func(n string) bool { return slices.Contains(dedicated, i.Engine+"/"+n) }) {
				rep.problem("the dedicated %s server of %s: the primary did not send its accounts (an older version?), its databases go to the shared server", i.Engine, i.Domain)
				continue
			}
			// From an earlier time as the primary; deleted there since.
			_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", i.unit())
			p := dbInstancePath(env, i.ID)
			if err := os.Rename(p, p+".stale"); err != nil {
				rep.problem("the list of dedicated database servers: %v", err)
			}
			continue
		}
		for _, n := range i.Databases {
			done[i.Engine+"/"+n] = true
		}
		if replicas[i.ID] {
			continue
		}
		if err := rebuildInstance(ctx, env, i, users); err != nil {
			rep.problem("the dedicated %s server of %s: %v (its data are in the mirror's dumps)", i.Engine, i.Domain, err)
			continue
		}
		rep.ok("the dedicated %s server of %s (%d databases)", i.Engine, i.Domain, len(i.Databases))
	}
	return done
}

func rebuildInstance(ctx context.Context, env *Env, i dbInstance, users string) error {
	_, l, err := loadSite(env, i.Domain)
	if err != nil {
		return err
	}
	// The dumps first: without them nothing of what is here is touched.
	e := i.engine(env)
	for _, n := range i.Databases {
		if f := filepath.Join(dumpsDir(env), i.Engine+"--"+n+e.ext()); !fsx.Exists(f) {
			return fmt.Errorf("no copy of its database %s", n)
		}
	}
	if err := freshInstance(ctx, env, &i, l.User, ".before-promotion"); err != nil {
		return err
	}
	f, err := os.Open(users)
	if err != nil {
		return err
	}
	defer f.Close()
	// (Accounts the new server has already are reported and left as they are.)
	if m, ok := e.(mariadb); ok {
		_, err = env.Exec.RunIO(ctx, f, nil, "mariadb", m.args("--force")...)
		if err != nil {
			mirrorRuntime.event("warning", "účty vyhrazené MariaDB webu %s: %v", i.Domain, err)
		}
	} else if _, err := env.Exec.RunIO(ctx, f, nil, "setpriv", e.(postgres).as("/usr/bin/psql", "-X", "-q", "-d", "postgres")...); err != nil {
		return fmt.Errorf("its accounts: %w", err)
	}
	for _, n := range i.Databases {
		if err := createInstanceDatabase(ctx, env, e, n); err != nil {
			return fmt.Errorf("database %s: %w", n, err)
		}
		if err := restoreDump(ctx, env, e, n, filepath.Join(dumpsDir(env), i.Engine+"--"+n+e.ext())); err != nil {
			return fmt.Errorf("database %s: %w", n, err)
		}
	}
	return saveDBInstance(env, i)
}

// freshInstance: the server set up again, empty and running. What this node
// had of it (it was the primary before, or its replica) is kept aside under
// the given suffix, the last one only.
func freshInstance(ctx context.Context, env *Env, i *dbInstance, siteUser, suffix string) error {
	if err := stopInstance(ctx, env, *i); err != nil {
		return err
	}
	if fsx.Exists(i.home(env)) {
		old := i.home(env) + suffix
		if err := os.RemoveAll(old); err != nil {
			return err
		}
		if err := os.Rename(i.home(env), old); err != nil {
			return err
		}
	}
	if i.Engine == "postgresql" {
		if i.PGVersion = installedPGVersion(env); i.PGVersion == "" {
			return errors.New("no PostgreSQL server binaries found in /usr/lib/postgresql")
		}
		if err := os.RemoveAll(i.pgConfDir(env)); err != nil { // pg_createcluster refuses an existing one
			return err
		}
	}
	if _, err := user.Lookup(i.user()); err != nil && !env.Cfg.DryRun {
		if err := addInstanceUser(ctx, env, *i); err != nil {
			return err
		}
	}
	return setUpDBInstance(ctx, env, *i, siteUser)
}

// stopInstance: the old server is down for certain before its folder is
// moved. One that hangs is killed after a minute (sites wait for this
// takeover, and its data are only kept aside).
func stopInstance(ctx context.Context, env *Env, i dbInstance) error {
	_, _ = env.Exec.Run(ctx, "systemctl", "disable", i.unit())
	down := func() bool {
		if env.Cfg.DryRun {
			return true
		}
		st, err := unitStates(ctx, env, []string{i.unit()})
		return err == nil && len(st) == 1 && (st[0].Active == "inactive" || st[0].Active == "failed")
	}
	sctx, cancel := context.WithTimeout(ctx, instanceStopTimeout)
	_, _ = env.Exec.Run(sctx, "systemctl", "stop", i.unit())
	cancel()
	if down() {
		return nil
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "kill", "--signal=KILL", i.unit())
	for range 20 {
		if down() {
			return nil
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(500 * time.Millisecond):
		}
	}
	return errors.New("the old server here does not stop")
}

const instanceStopTimeout = time.Minute

// createInstanceDatabase: the empty database of an owner that exists already.
func createInstanceDatabase(ctx context.Context, env *Env, e dbEngine, name string) error {
	if m, ok := e.(mariadb); ok {
		out, err := m.sql(ctx, env, fmt.Sprintf("CREATE DATABASE IF NOT EXISTS `%[1]s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; SELECT count(*) FROM mysql.user WHERE user = '%[1]s'", name))
		if err == nil && !env.Cfg.DryRun && (out == "" || out[0] == '0') {
			return errors.New("its account did not come over")
		}
		return err
	}
	p := e.(postgres)
	if _, err := p.psql(ctx, env, "postgres", fmt.Sprintf(`CREATE DATABASE "%[1]s" OWNER "%[1]s" ENCODING 'UTF8' TEMPLATE template0`, name)); err != nil {
		return err
	}
	_, err := p.psql(ctx, env, "postgres", fmt.Sprintf(`REVOKE CONNECT ON DATABASE "%s" FROM PUBLIC`, name))
	return err
}

package ops

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"

	"wspanel/agent/internal/fsx"
)

// The PHP sites written before siteConn reach the shared MariaDB over TCP
// (127.0.0.1:3306). SharedDBOverSocketOnStart moves them to its socket once,
// when the agent starts after the upgrade: a Laravel or plain PHP site's
// DB_HOST and DB_SOCKET, a Symfony site's DATABASE_URL, a WordPress's
// DB_HOST. Only what still points where the panel pointed it, and only when
// the login is sure to work over the socket: its 'localhost' account exists
// with the same password as the '127.0.0.1' one (an account made by hand
// for TCP alone stays on TCP).

// SharedDBOverSocketOnStart: see above. Each site under the agent's lock,
// like an op; done once (a marker in the state directory), so a site moved
// back by hand stays where it was put.
func SharedDBOverSocketOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	sock := env.Cfg.MariaDBSocket
	if env.Cfg.DryRun || sock == "" || !slices.Contains(env.Cfg.DBEngines, "mariadb") || !fsx.Exists(sock) {
		return
	}
	marker := filepath.Join(env.Cfg.StateDir, "migrations", "db-socket")
	if fsx.Exists(marker) {
		return
	}
	done := true
	for _, st := range allSiteStates(env.Cfg) {
		if !phpFramework(st.Framework) {
			continue
		}
		_, l, err := loadSite(env, st.Domain)
		if err != nil {
			continue
		}
		_ = withMutate(env, func() error {
			moved, err := moveSiteDBToSocket(ctx, env, l)
			switch {
			case err != nil:
				done = false
				logf("database of %s over the socket: %v", l.Domain, err)
			case len(moved) > 0:
				logf("%s reaches its database over the socket (%s)", l.Domain, strings.Join(moved, ", "))
			}
			return err
		})
	}
	if done {
		_ = os.MkdirAll(filepath.Dir(marker), 0o700)
		_ = os.WriteFile(marker, []byte("PHP sites reach the shared MariaDB over its socket\n"), 0o600)
	}
}

var (
	wpDBHostRe = regexp.MustCompile(`define\(\s*['"]DB_HOST['"]\s*,\s*['"]127\.0\.0\.1(:3306)?['"]\s*\)`)
	wpDBUserRe = regexp.MustCompile(`define\(\s*['"]DB_USER['"]\s*,\s*['"]([A-Za-z0-9_]+)['"]\s*\)`)
	dbUserRe   = regexp.MustCompile(`^[A-Za-z0-9_]{1,80}$`)
)

// moveSiteDBToSocket rewrites one site; it returns the files it changed.
func moveSiteDBToSocket(ctx context.Context, env *Env, l siteLayout) ([]string, error) {
	sock := env.Cfg.MariaDBSocket
	var moved []string
	if path := envFilePath(l); path != "" {
		content, err := readSiteFile(ctx, env, l, path)
		if err != nil {
			return nil, err
		}
		v := parseDotenv(content)
		var keys []string
		values := map[string]string{}
		switch {
		case l.Framework == "symfony":
			if u, user, ok := databaseURLOverSocket(v["DATABASE_URL"], sock); ok && socketLoginWorks(ctx, env, user) {
				keys, values["DATABASE_URL"] = []string{"DATABASE_URL"}, u
			}
		case (v["DB_CONNECTION"] == "mariadb" || v["DB_CONNECTION"] == "mysql") && v["DB_HOST"] == "127.0.0.1" &&
			(v["DB_PORT"] == "" || v["DB_PORT"] == "3306") && v["DB_SOCKET"] == "" && socketLoginWorks(ctx, env, v["DB_USERNAME"]):
			keys = []string{"DB_HOST", "DB_SOCKET"}
			values = map[string]string{"DB_HOST": "localhost", "DB_SOCKET": sock}
		}
		if len(keys) > 0 {
			if err := writeSiteFile(ctx, env, l, path, mergeEnv(content, keys, values)); err != nil {
				return nil, err
			}
			moved = append(moved, filepath.Base(path))
			refreshAppConfig(ctx, env, l)
		}
	}
	// A WordPress keeps its credentials in wp-config.php: beside the
	// docroot (one-click install) or in it (an imported site).
	if l.Framework == "php" {
		for _, path := range []string{filepath.Join(l.Home, "current", "wp-config.php"), filepath.Join(l.Home, "current", "public", "wp-config.php")} {
			content, err := readSiteFile(ctx, env, l, path)
			if err != nil {
				return moved, err
			}
			user := wpDBUserRe.FindStringSubmatch(content)
			if !wpDBHostRe.MatchString(content) || user == nil || !socketLoginWorks(ctx, env, user[1]) {
				continue
			}
			next := wpDBHostRe.ReplaceAllLiteralString(content, "define('DB_HOST', 'localhost:"+sock+"')")
			if err := writeSiteFile(ctx, env, l, path, next); err != nil {
				return moved, err
			}
			moved = append(moved, "wp-config.php")
		}
	}
	return moved, nil
}

// databaseURLOverSocket: a mysql://…@127.0.0.1[:3306]/db URL pointed at the
// socket instead, as writeDBEnv writes it; ok false when it points elsewhere.
func databaseURLOverSocket(raw, sock string) (u, user string, ok bool) {
	scheme, rest, found := strings.Cut(raw, "://")
	if !found || (scheme != "mysql" && scheme != "mariadb") || strings.Contains(rest, "unix_socket=") {
		return "", "", false
	}
	at := strings.LastIndex(rest, "@")
	if at < 0 {
		return "", "", false
	}
	creds, hostPath := rest[:at], rest[at+1:]
	var tail string
	switch {
	case strings.HasPrefix(hostPath, "127.0.0.1:3306/"):
		tail = strings.TrimPrefix(hostPath, "127.0.0.1:3306")
	case strings.HasPrefix(hostPath, "127.0.0.1/"):
		tail = strings.TrimPrefix(hostPath, "127.0.0.1")
	default:
		return "", "", false
	}
	user, _, _ = strings.Cut(creds, ":")
	sep := "?"
	if strings.Contains(tail, "?") {
		sep = "&"
	}
	return fmt.Sprintf("%s://%s@localhost%s%sunix_socket=%s", scheme, creds, tail, sep, sock), user, true
}

// socketLoginWorks: the account logs in over the socket with the password
// it uses over TCP ('localhost' and '127.0.0.1' share the password hash).
func socketLoginWorks(ctx context.Context, env *Env, user string) bool {
	if !dbUserRe.MatchString(user) {
		return false
	}
	out, err := (mariadb{}).sql(ctx, env, fmt.Sprintf("SELECT COUNT(*) = 2 AND COUNT(DISTINCT authentication_string) = 1 "+
		"FROM mysql.user WHERE User = '%s' AND Host IN ('localhost', '127.0.0.1');", user))
	return err == nil && strings.TrimSpace(out) == "1"
}

package ops

import (
	"context"
	"encoding/json"
	"regexp"
	"slices"
	"strings"
)

// runtime.inventory: every versioned runtime on the server in one cheap call
// (files and dpkg, no database connection), for the panel's end-of-life
// notices. PHP, Node and Python as minors or majors; Java as the majors of
// the installed JREs; the database and key-value servers as the package's
// upstream version (Debian's or the vendor's), or absent when not installed.

var (
	javaPkgRe     = regexp.MustCompile(`^openjdk-([0-9]+)-jre-headless$`)
	postgresPkgRe = regexp.MustCompile(`^postgresql-([0-9]+)$`)
	debUpstreamRe = regexp.MustCompile(`^(?:[0-9]+:)?([0-9]+(?:\.[0-9]+)*)`)
)

// debUpstream: "1:11.8.3-0+deb13u1" -> "11.8.3".
func debUpstream(v string) string {
	if m := debUpstreamRe.FindStringSubmatch(v); m != nil {
		return m[1]
	}
	return ""
}

func runtimeInventory(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	installed := map[string]string{} // package -> version
	res, err := env.Exec.Run(ctx, "dpkg-query", "-W", "-f", "${Package}\t${Version}\t${db:Status-Status}\n",
		"openjdk-*-jre-headless", "mariadb-server", "postgresql-[0-9]*", "mongodb-org-server", "valkey-server", "redis-server")
	if err == nil || res.Stdout != "" { // dpkg-query exits 1 when one of the patterns has no package
		for _, line := range strings.Split(res.Stdout, "\n") {
			f := strings.Split(strings.TrimSpace(line), "\t")
			if len(f) == 3 && f[2] == "installed" {
				installed[f[0]] = f[1]
			}
		}
	}
	java := []string{}
	postgres := ""
	for pkg, v := range installed {
		if m := javaPkgRe.FindStringSubmatch(pkg); m != nil {
			java = append(java, m[1])
		}
		if m := postgresPkgRe.FindStringSubmatch(pkg); m != nil && (postgres == "" || versionLess(postgres, debUpstream(v))) {
			postgres = debUpstream(v)
		}
	}
	slices.SortFunc(java, func(a, b string) int {
		if versionLess(a, b) {
			return -1
		}
		if versionLess(b, a) {
			return 1
		}
		return 0
	})
	out := map[string]any{
		"php":    nonNil(slices.Clone(env.Cfg.PHPVersions)),
		"node":   nonNil(nodeMajors(env.Cfg)),
		"python": nonNil(pythonMinors(env.Cfg)),
		"java":   java,
	}
	for key, pkg := range map[string]string{"mariadb": "mariadb-server", "mongodb": "mongodb-org-server", "valkey": "valkey-server", "redis": "redis-server"} {
		if v, ok := installed[pkg]; ok {
			out[key] = debUpstream(v)
		}
	}
	if postgres != "" {
		out["postgresql"] = postgres
	}
	return out, nil
}

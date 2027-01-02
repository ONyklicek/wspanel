package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strings"
	"sync"
	"unicode/utf8"

	"wspanel/agent/internal/protocol"
)

// References in a site's environment: a variable whose value is a template,
//
//	QUEUE_URL=redis://:${{ redis.password | url }}@${{ redis.host }}:${{ redis.port }}/1
//
// The template is kept in the site's state, the env file has the value made
// of it. What it refers to is read from the env file itself (the panel's own
// keys: the database, Redis, mail, search, RabbitMQ), so a reference says
// nothing the site's user cannot read anyway; site.*, server.* and shared.*
// (envshared.go) come from the agent.
//
// Every write of the env file goes through writeSiteFile, which fills the
// references in: whatever changes a password changes what is made of it.
// One that has no value any more keeps the last one (the app goes on), and
// env.vars says so.

var envRefRe = regexp.MustCompile(`\$\{\{\s*([a-z]+\.[A-Za-z][A-Za-z0-9_]*)\s*(\|\s*url\s*)?\}\}`)

func hasEnvRef(v string) bool { return strings.Contains(v, "${{") }

// checkEnvTemplate: every ${{ is a reference.
func checkEnvTemplate(v string) error {
	if rest := envRefRe.ReplaceAllString(v, ""); hasEnvRef(rest) {
		return fmt.Errorf("a reference is written ${{ db.password }} or ${{ db.password | url }}")
	}
	return nil
}

// envRefNames: what a template refers to, each once.
func envRefNames(v string) []string {
	var out []string
	for _, m := range envRefRe.FindAllStringSubmatch(v, -1) {
		if !slices.Contains(out, m[1]) {
			out = append(out, m[1])
		}
	}
	return out
}

// A source longer than maxEnvSource is none, and a filled value ends at
// maxEnvFilled: the env file is the site user's, a short template must not
// make the agent build gigabytes of it.
const (
	maxEnvSource = 8 << 10
	maxEnvFilled = 32 << 10
)

// resolveEnvTemplate fills a template; missing names what has no value (or
// does not fit).
func resolveEnvTemplate(v string, sources map[string]string) (out string, missing []string) {
	total := len(v)
	out = envRefRe.ReplaceAllStringFunc(v, func(ref string) string {
		m := envRefRe.FindStringSubmatch(ref)
		value, ok := sources[m[1]]
		if total += len(value); len(value) > maxEnvSource || total > maxEnvFilled {
			value, ok = "", false
		}
		if !ok && !slices.Contains(missing, m[1]) {
			missing = append(missing, m[1])
		}
		if m[2] != "" {
			value = strings.ReplaceAll(url.QueryEscape(value), "+", "%20")
		}
		return value
	})
	return out, missing
}

// envRefs: the site's templates. Those of .env.wspanel in its repository
// (envfilerepo.go) give way to what is set in Prostředí.
func (st siteState) envRefs() map[string]string {
	out := make(map[string]string, len(st.EnvRefs)+len(st.EnvRepoRefs))
	for k, v := range st.EnvRepoRefs {
		out[k] = v
	}
	for k, v := range st.EnvRefs {
		out[k] = v
	}
	return out
}

// activeEnvRefs leaves out the keys the panel has taken over since (a
// worker's QUEUE_CONNECTION): what it writes there is what applies.
func activeEnvRefs(env *Env, l siteLayout, st siteState, current map[string]string) map[string]string {
	refs := st.envRefs()
	if len(refs) == 0 {
		return refs
	}
	for k := range infraEnvKeys(env, l, st, current) {
		delete(refs, k)
	}
	return refs
}

var dsnRe = regexp.MustCompile(`^[a-z][a-z0-9+.-]*://(?:([^:@/]*)(?::([^@/]*))?@)?([^/?:]*)(?::(\d+))?(?:/([^?]*))?(?:\?(.*))?$`)

// parseDSN takes a connection URL apart (net/url refuses the socket
// directory of a dedicated PostgreSQL as a host).
func parseDSN(s string) (user, password, host, port, name string, query url.Values, ok bool) {
	m := dsnRe.FindStringSubmatch(s)
	if m == nil {
		return "", "", "", "", "", nil, false
	}
	un := func(v string) string {
		if d, err := url.PathUnescape(v); err == nil {
			return d
		}
		return v
	}
	query, _ = url.ParseQuery(m[6])
	return un(m[1]), un(m[2]), un(m[3]), m[4], un(m[5]), query, true
}

// envSources: what the site's references can say right now. A key that is a
// reference itself is no source (nothing refers in a circle).
func envSources(env *Env, l siteLayout, st siteState, current, refs map[string]string) map[string]string {
	out := map[string]string{
		"site.domain": l.Domain, "site.url": "https://" + l.Domain, "site.user": l.User, "site.home": l.Home,
	}
	get := func(k string) (string, bool) {
		if _, ref := refs[k]; ref {
			return "", false
		}
		v, ok := current[k]
		return v, ok
	}
	take := func(name, key string) {
		if v, ok := get(key); ok {
			out[name] = v
		}
	}

	if v, ok := get("DATABASE_URL"); ok && v != "" {
		if user, pw, host, port, name, query, ok := parseDSN(v); ok {
			out["db.url"], out["db.user"], out["db.password"], out["db.host"], out["db.port"], out["db.name"] = v, user, pw, host, port, name
			out["db.socket"] = query.Get("unix_socket")
		}
	}
	for name, key := range map[string]string{"db.host": "DB_HOST", "db.port": "DB_PORT", "db.socket": "DB_SOCKET", "db.name": "DB_DATABASE",
		"db.user": "DB_USERNAME", "db.password": "DB_PASSWORD", "mongodb.url": "MONGODB_URI", "mongodb.name": "MONGODB_DATABASE"} {
		take(name, key)
	}

	if v, ok := get("REDIS_URL"); ok && v != "" {
		if _, pw, host, port, _, _, ok := parseDSN(v); ok {
			out["redis.url"], out["redis.password"], out["redis.host"], out["redis.port"] = v, pw, host, port
		}
	}
	take("redis.host", "REDIS_HOST")
	take("redis.port", "REDIS_PORT")
	take("redis.password", "REDIS_PASSWORD")
	if _, ok := out["redis.url"]; !ok && out["redis.host"] != "" && out["redis.port"] != "" {
		out["redis.url"] = "redis://:" + url.QueryEscape(out["redis.password"]) + "@" + out["redis.host"] + ":" + out["redis.port"]
	}

	if v, ok := get("MAILER_DSN"); ok && v != "" {
		if user, pw, host, port, _, _, ok := parseDSN(v); ok {
			out["mail.url"], out["mail.user"], out["mail.password"], out["mail.host"], out["mail.port"] = v, user, pw, host, port
		}
	}
	for _, names := range []map[string]string{
		{"mail.host": "SMTP_HOST", "mail.port": "SMTP_PORT", "mail.user": "SMTP_USER", "mail.password": "SMTP_PASS"},
		{"mail.host": "MAIL_HOST", "mail.port": "MAIL_PORT", "mail.user": "MAIL_USERNAME", "mail.password": "MAIL_PASSWORD", "mail.from": "MAIL_FROM_ADDRESS"},
		{"meilisearch.url": "MEILISEARCH_URL", "meilisearch.key": "MEILISEARCH_API_KEY"},
		{"typesense.url": "TYPESENSE_URL", "typesense.host": "TYPESENSE_HOST", "typesense.port": "TYPESENSE_PORT", "typesense.key": "TYPESENSE_API_KEY"},
		{"opensearch.url": "OPENSEARCH_HOST", "opensearch.user": "OPENSEARCH_USERNAME", "opensearch.password": "OPENSEARCH_PASSWORD", "opensearch.prefix": "OPENSEARCH_INDEX_PREFIX"},
		{"rabbitmq.host": "RABBITMQ_HOST", "rabbitmq.port": "RABBITMQ_PORT", "rabbitmq.user": "RABBITMQ_USER", "rabbitmq.password": "RABBITMQ_PASSWORD",
			"rabbitmq.vhost": "RABBITMQ_VHOST", "rabbitmq.url": "RABBITMQ_DSN"},
	} {
		for name, key := range names {
			take(name, key)
		}
	}

	if h, err := os.Hostname(); err == nil {
		out["server.hostname"] = h
	}
	if ip := readEnvKeys(panelEnvFile, []string{"PANEL_PUBLIC_IPV4"})["PANEL_PUBLIC_IPV4"]; strings.Trim(ip, `"'`) != "" {
		out["server.address"] = strings.Trim(ip, `"'`)
	}
	for name, v := range sharedFor(loadSharedEnv(env), st) {
		out["shared."+name] = v.Value
	}
	return out
}

// fillEnvRefs puts the references' values into the env file's content.
// changed: one of them has another value than the content had.
func fillEnvRefs(env *Env, l siteLayout, st siteState, content string) (out string, changed bool) {
	current := parseDotenv(content)
	refs := activeEnvRefs(env, l, st, current)
	if len(refs) == 0 {
		return content, false
	}
	sources := envSources(env, l, st, current, refs)
	values := map[string]string{}
	keys := []string{}
	for k, template := range refs {
		v, missing := resolveEnvTemplate(template, sources)
		if old, ok := current[k]; len(missing) > 0 || (ok && old == v) {
			continue
		}
		values[k], keys = v, append(keys, k)
	}
	if len(keys) == 0 {
		return content, false
	}
	sort.Strings(keys)
	return mergeEnvSection(content, keys, values, "References (written by WSPanel)"), true
}

// envRefsMoved: sites whose references got other values than their processes
// started with; refreshAppConfig restarts their workers.
var envRefsMoved sync.Map

func envRefsKey(env *Env, l siteLayout) string { return env.Cfg.StateDir + "\x00" + l.Domain }

// withEnvRefs is writeSiteFile's: the env file as it should be written.
func withEnvRefs(ctx context.Context, env *Env, l siteLayout, path, content string) string {
	// From the disk, not l: a deploy carries the layout it began with.
	st, l, err := loadSite(env, l.Domain)
	if err != nil || len(st.envRefs()) == 0 {
		return content
	}
	out, _ := fillEnvRefs(env, l, st, content)
	// What the processes have is the file as it was, not the new content.
	if old, err := readSiteFile(ctx, env, l, path); err == nil {
		before, after := parseDotenv(old), parseDotenv(out)
		for k := range st.envRefs() {
			if before[k] != after[k] {
				envRefsMoved.Store(envRefsKey(env, l), true)
				break
			}
		}
	}
	return out
}

// rewriteEnvRefs brings the site's env file to its references' values;
// true when it changed.
func rewriteEnvRefs(ctx context.Context, env *Env, domain string) (bool, error) {
	st, l, err := loadSite(env, domain)
	if err != nil || len(st.envRefs()) == 0 {
		return false, err
	}
	path := envFilePath(l)
	if path == "" {
		return false, nil
	}
	content, err := readSiteFile(ctx, env, l, path)
	if err != nil {
		return false, err
	}
	if _, changed := fillEnvRefs(env, l, st, content); !changed {
		return false, nil
	}
	return true, writeSiteFile(ctx, env, l, path, content)
}

// rewriteAllEnvRefs: after a change more sites may refer to (the server's
// address, a shared value, a takeover). The apps are told one after another,
// by the returned function.
func rewriteAllEnvRefs(ctx context.Context, env *Env, of func(siteState) bool) (sites []string, problems []string, refresh func()) {
	var later []func()
	for _, st := range allSiteStates(env.Cfg) {
		if of != nil && !of(st) {
			continue
		}
		changed, err := rewriteEnvRefs(ctx, env, st.Domain)
		if err != nil {
			problems = append(problems, fmt.Sprintf("%s: %v", st.Domain, err))
			continue
		}
		if !changed {
			continue
		}
		sites = append(sites, st.Domain)
		if _, l, err := loadSite(env, st.Domain); err == nil {
			if f := appRefresh(ctx, env, l); f != nil {
				later = append(later, f)
			}
		}
	}
	return sites, problems, func() {
		if len(later) == 0 {
			return
		}
		runAppRefresh(func() {
			for _, f := range later {
				f()
			}
		})
	}
}

func refersTo(prefix string) func(siteState) bool {
	return func(st siteState) bool {
		for _, template := range st.envRefs() {
			if slices.ContainsFunc(envRefNames(template), func(n string) bool { return strings.HasPrefix(n, prefix) }) {
				return true
			}
		}
		return false
	}
}

// rewriteServerRefs: the server's name or address changed.
func rewriteServerRefs(ctx context.Context, env *Env) (problems []string) {
	_, problems, refresh := rewriteAllEnvRefs(ctx, env, refersTo("server."))
	refresh()
	return problems
}

// EnvRefsOnStart: the server may have been renamed by hand or restored from
// another one's backup while the agent did not run. Not on a mirror's
// standby: its sites are the primary's.
func EnvRefsOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if currentMirror(env).Role == roleStandby {
		return
	}
	_ = withMutate(env, func() error {
		for _, p := range rewriteServerRefs(ctx, env) {
			logf("references in the environment: %s", p)
		}
		return nil
	})
}

// envRefView is a reference as env.vars tells of it.
type envRefView struct {
	Uses    []string `json:"uses"`              // what it refers to
	Missing []string `json:"missing,omitempty"` // of that, what has no value now
	Drift   bool     `json:"drift,omitempty"`   // the env file has another value (edited by hand)
	Repo    bool     `json:"repo,omitempty"`    // from .env.wspanel in the repository
}

func envRefViews(st siteState, refs, sources, current map[string]string) map[string]envRefView {
	out := map[string]envRefView{}
	for k, template := range refs {
		v, missing := resolveEnvTemplate(template, sources)
		_, own := st.EnvRefs[k]
		out[k] = envRefView{Uses: envRefNames(template), Missing: missing, Drift: len(missing) == 0 && current[k] != v, Repo: !own}
	}
	return out
}

// checkEnvRef refuses a template that cannot be filled on this site.
func checkEnvRef(key, template string, sources map[string]string) error {
	if err := checkEnvTemplate(template); err != nil {
		return protocol.Invalid("vars: " + key + ": " + err.Error())
	}
	if slices.Contains(panelEnvKeys, key) {
		return protocol.Invalid("vars: " + key + " is the panel's (databases, Valkey, mail, workers)")
	}
	if _, missing := resolveEnvTemplate(template, sources); len(missing) > 0 {
		return protocol.Invalid("vars: " + key + ": " + missing[0] + " has no value on this site")
	}
	return nil
}

// envRefsGet (env.refs) gives the templates whole, for a copy of the site
// (staging, a move to another server).
func envRefsGet(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, _, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	return map[string]any{"refs": st.envRefs()}, nil
}

// ---------------------------------------------------------------- .env.wspanel

// repoEnvFile: variables and references a repository brings for its site on
// WSPanel, applied by each deploy.
const repoEnvFile = ".env.wspanel"

// parseRepoEnv reads .env.wspanel strictly: a deploy that took half of it
// would be worse than one that fails.
func parseRepoEnv(content string) (map[string]string, error) {
	if len(content) > 64<<10 || !utf8.ValidString(content) {
		return nil, fmt.Errorf("%s: text of at most 64 KiB", repoEnvFile)
	}
	out := map[string]string{}
	for i, line := range strings.Split(content, "\n") {
		t := strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(line), "export "))
		if t == "" || strings.HasPrefix(t, "#") {
			continue
		}
		k, _, ok := strings.Cut(t, "=")
		if k = strings.TrimSpace(k); !ok || !envKeyRe.MatchString(k) {
			return nil, fmt.Errorf("%s: line %d is not NAME=value", repoEnvFile, i+1)
		}
		v := parseDotenv(t)[k]
		if len(v) > 8192 || !envValueRe.MatchString(v) {
			return nil, fmt.Errorf("%s: %s must be one line of at most 8192 characters", repoEnvFile, k)
		}
		if err := checkEnvTemplate(v); err != nil {
			return nil, fmt.Errorf("%s: %s: %w", repoEnvFile, k, err)
		}
		out[k] = v
	}
	if len(out) > 200 {
		return nil, fmt.Errorf("%s: at most 200 variables", repoEnvFile)
	}
	return out, nil
}

// envFromRepo applies the release's .env.wspanel: its values into the
// shared env file, its references into the site's state (a reference gone
// from the file goes from there too, its last value stays). The panel's keys
// and those set in Prostředí are not replaced. A reference without a value
// fails the deploy before anything of it is used.
func (d *deployment) envFromRepo(ctx context.Context) error {
	l := d.l
	path := envFilePath(l)
	if path == "" {
		return nil
	}
	st, _, err := loadSite(d.env, l.Domain)
	if err != nil {
		return err
	}
	wanted := map[string]string{}
	rel := filepath.Join(d.dir(), repoEnvFile)
	if fi, err := os.Lstat(rel); err == nil && fi.Mode().IsRegular() {
		content, err := readSiteFile(ctx, d.env, l, rel)
		if err != nil {
			return err
		}
		if wanted, err = parseRepoEnv(content); err != nil {
			return err
		}
	}
	if len(wanted) == 0 && len(st.EnvRepoRefs) == 0 {
		_, err := rewriteEnvRefs(ctx, d.env, l.Domain)
		return err
	}
	return d.lock(func() error { return d.applyRepoEnv(ctx, path, wanted) })
}

func (d *deployment) applyRepoEnv(ctx context.Context, path string, wanted map[string]string) error {
	st, l, err := loadSite(d.env, d.l.Domain)
	if err != nil {
		return err
	}
	current, err := readSiteFile(ctx, d.env, l, path)
	if err != nil {
		return err
	}
	have := parseDotenv(current)
	managed := infraEnvKeys(d.env, l, st, have)
	for _, k := range st.EnvVars {
		managed[k] = true
	}
	refs, values := map[string]string{}, map[string]string{}
	var keys, kept []string
	for k, v := range wanted {
		switch {
		case managed[k]:
			kept = append(kept, k)
		case hasEnvRef(v):
			refs[k] = v
		default:
			values[k], keys = v, append(keys, k)
		}
	}
	prev := st
	// A reference gone from the file leaves its last value behind, which may
	// be a password: it is not shown as an ordinary variable.
	masked := slices.Clone(st.EnvMasked)
	for k := range st.EnvRepoRefs {
		masked = append(masked, k)
	}
	masked = slices.DeleteFunc(masked, func(k string) bool { _, again := wanted[k]; return again && !managed[k] })
	slices.Sort(masked)
	st.EnvMasked = slices.Compact(masked)
	st.EnvRepoRefs = refs
	sources := envSources(d.env, l, st, have, st.envRefs())
	for k, v := range refs {
		if slices.Contains(panelEnvKeys, k) {
			return fmt.Errorf("%s: %s is the panel's (databases, Valkey, mail, workers)", repoEnvFile, k)
		}
		if _, missing := resolveEnvTemplate(v, sources); len(missing) > 0 {
			return fmt.Errorf("%s: %s: %s has no value on this site", repoEnvFile, k, missing[0])
		}
	}
	if len(refs) == 0 {
		st.EnvRepoRefs = nil
	}
	if err := saveSiteState(d.env, st); err != nil {
		return err
	}
	sort.Strings(keys)
	sort.Strings(kept)
	d.logf("\n==> %s\n%d values and %d references taken into shared/%s", repoEnvFile, len(keys), len(refs), filepath.Base(path))
	if len(kept) > 0 {
		d.logf("; kept as set in the panel: %s", strings.Join(kept, ", "))
	}
	d.logf("\n")
	if len(keys) > 0 {
		current = mergeEnvSection(current, keys, values, "From "+repoEnvFile+" (written by WSPanel)")
	}
	if err := writeSiteFile(ctx, d.env, l, path, current); err != nil {
		_ = saveSiteState(d.env, prev)
		return err
	}
	return nil
}

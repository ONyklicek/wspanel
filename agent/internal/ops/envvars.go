package ops

import (
	"context"
	"encoding/json"
	"maps"
	"regexp"
	"slices"
	"sort"
	"strings"
	"unicode/utf8"

	"wspanel/agent/internal/protocol"
)

// A site's environment as Prostředí shows it: variables (values shown) and
// secrets (values never leave the agent), both in the site's shared env
// file, beside what the panel itself keeps there (databases, Valkey, mail).

// envVars: the keys of the env file, the values of those not asked to be
// kept secret, and the keys the panel owns.
func envVars(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string   `json:"domain"`
		Secrets []string `json:"secrets,omitempty"` // keys whose values stay here
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	path := envFilePath(l)
	if path == "" {
		return nil, protocol.NotFound(p.Domain + " has no env file")
	}
	content, err := readSiteFile(ctx, env, l, path)
	if err != nil {
		return nil, err
	}
	current := parseDotenv(content)
	infra := infraEnvKeys(env, l, st, current)
	refs := activeEnvRefs(env, l, st, current)
	sources := envSources(env, l, st, current, refs)
	// A reference shows as it was written: its value may hold a password.
	shown := maps.Clone(current)
	maps.Copy(shown, refs)
	vars := map[string]any{}
	for k, v := range shown {
		if infra[k] {
			continue // the panel's: named below, values not shown here
		}
		_, isRef := refs[k]
		if slices.Contains(p.Secrets, k) || (!isRef && slices.Contains(st.EnvMasked, k)) {
			vars[k] = map[string]bool{"set": v != ""}
			continue
		}
		vars[k] = v
	}
	managed := make([]string, 0, len(infra))
	for k := range infra {
		managed = append(managed, k)
	}
	sort.Strings(managed)
	return map[string]any{"vars": vars, "managed": managed, "panel_set": nonNil(st.EnvVars),
		"refs": envRefViews(st, refs, sources, current), "available": slices.Sorted(maps.Keys(sources))}, nil
}

// infraEnvKeys: what the panel owns for the servers it runs (not what the
// operator set in Prostředí).
func infraEnvKeys(env *Env, l siteLayout, st siteState, current map[string]string) map[string]bool {
	st.EnvVars = nil
	return panelManagedKeys(env, l, st, current)
}

var envValueRe = regexp.MustCompile("^[^\x00\r\n]*$")

// envVarsSet sets and removes variables and secrets (secrets is the same as
// vars, kept out of the audit log); the rest of the file stays.
func envVarsSet(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string            `json:"domain"`
		Vars    map[string]string `json:"vars,omitempty"`
		Secrets map[string]string `json:"secrets,omitempty"`
		Unset   []string          `json:"unset,omitempty"`
		// A copy of another site's references: those without a value here are
		// left out and named, not refused.
		SkipUnresolved bool `json:"skip_unresolved,omitempty"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if len(p.Vars)+len(p.Secrets)+len(p.Unset) == 0 || len(p.Vars)+len(p.Secrets)+len(p.Unset) > 200 {
		return nil, protocol.Invalid("vars: 1 to 200 changes")
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	path := envFilePath(l)
	if path == "" {
		return nil, protocol.NotFound(p.Domain + " has no env file")
	}
	content, err := readSiteFile(ctx, env, l, path)
	if err != nil {
		return nil, err
	}
	current := parseDotenv(content)
	infra := infraEnvKeys(env, l, st, current)
	values := map[string]string{}
	for _, m := range []map[string]string{p.Vars, p.Secrets} {
		for k, v := range m {
			values[k] = v
		}
	}
	check := func(k string) error {
		switch {
		case !envKeyRe.MatchString(k):
			return protocol.Invalid("vars: " + k + " is not a variable name (letters, digits, _)")
		case infra[k]:
			return protocol.Invalid("vars: " + k + " is the panel's (databases, Valkey, mail, workers)")
		}
		return nil
	}
	keys := make([]string, 0, len(values))
	for k, v := range values {
		if err := check(k); err != nil {
			return nil, err
		}
		if len(v) > 8192 || !utf8.ValidString(v) || !envValueRe.MatchString(v) {
			return nil, protocol.Invalid("vars: " + k + " must be one line of at most 8192 characters")
		}
		keys = append(keys, k)
	}
	// The references as they will be: none is a source of another.
	refs := map[string]string{}
	for k, v := range st.EnvRefs {
		if _, replaced := values[k]; !replaced && !slices.Contains(p.Unset, k) {
			refs[k] = v
		}
	}
	repoRefs := map[string]string{}
	for k, v := range st.EnvRepoRefs {
		if !slices.Contains(p.Unset, k) {
			repoRefs[k] = v
		}
	}
	for k, v := range values {
		if hasEnvRef(v) {
			refs[k] = v
		} else {
			delete(repoRefs, k) // a plain value replaces the repository's reference
		}
	}
	all := maps.Clone(repoRefs)
	maps.Copy(all, refs)
	sources := envSources(env, l, st, current, all)
	skipped := []string{}
	for _, k := range slices.Clone(keys) {
		if !hasEnvRef(values[k]) {
			continue
		}
		if err := checkEnvRef(k, values[k], sources); err != nil {
			if p.SkipUnresolved && checkEnvTemplate(values[k]) == nil {
				skipped = append(skipped, k)
				delete(refs, k)
				delete(values, k)
				keys = slices.DeleteFunc(keys, func(other string) bool { return other == k })
				continue
			}
			return nil, err
		}
		values[k], _ = resolveEnvTemplate(values[k], sources)
	}
	sort.Strings(skipped)
	for _, k := range p.Unset {
		if err := check(k); err != nil {
			return nil, err
		}
		if _, ok := values[k]; ok {
			return nil, protocol.Invalid("unset: " + k + " is also set")
		}
	}
	sort.Strings(keys)
	out := mergeEnvSection(content, keys, values, "Prostředí (set in WSPanel)")
	if len(p.Unset) > 0 {
		out = removeEnvKeys(out, p.Unset)
	}
	if len(out) > 64<<10 {
		return nil, protocol.Invalid("vars: the env file would exceed 64 KiB")
	}
	prev := st
	st.EnvMasked = slices.DeleteFunc(slices.Clone(st.EnvMasked), func(k string) bool {
		_, again := values[k]
		return again || slices.Contains(p.Unset, k)
	})
	// The state first: writing the file fills in the references it has.
	set := slices.DeleteFunc(append(slices.Clone(st.EnvVars), keys...), func(k string) bool { return slices.Contains(p.Unset, k) })
	slices.Sort(set)
	st.EnvVars, st.EnvRefs, st.EnvRepoRefs = slices.Compact(set), refs, repoRefs
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	if err := writeSiteFile(ctx, env, l, path, out); err != nil {
		_ = saveSiteState(env, prev)
		return nil, err
	}
	refreshAppConfig(ctx, env, l)
	return map[string]any{"set": keys, "unset": nonNil(p.Unset), "skipped": skipped}, nil
}

// removeEnvKeys drops the assignments of keys (and a marker left alone).
func removeEnvKeys(content string, keys []string) string {
	lines := []string{}
	for _, line := range strings.Split(strings.TrimRight(content, "\n"), "\n") {
		drop := false
		for _, k := range keys {
			if regexp.MustCompile(`^\s*(export\s+)?` + regexp.QuoteMeta(k) + `\s*=`).MatchString(line) {
				drop = true
			}
		}
		if !drop {
			lines = append(lines, line)
		}
	}
	return strings.Join(lines, "\n") + "\n"
}

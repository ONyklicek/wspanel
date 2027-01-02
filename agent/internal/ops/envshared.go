package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"unicode/utf8"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Shared values: one value for more sites, used as ${{ shared.NAME }}. The
// administrator's (Owner "") may go to any site, a client's (Owner = its
// group) only to its own ones, whatever list of sites the panel sends. Kept
// root-only; a secret one never goes back to the panel.

type sharedValue struct {
	Owner  string   `json:"owner"` // "" = the administrator, or the client's group (wsc_N)
	Name   string   `json:"name"`
	Value  string   `json:"value"`
	Secret bool     `json:"secret,omitempty"`
	All    bool     `json:"all,omitempty"` // every site (of the client)
	Sites  []string `json:"sites,omitempty"`
}

var sharedNameRe = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9_]{0,63}$`)

const maxSharedValues = 500

func sharedEnvPath(env *Env) string { return filepath.Join(env.Cfg.StateDir, "shared-env.json") }

func loadSharedEnv(env *Env) []sharedValue {
	all, _ := readSharedEnv(env)
	return all
}

// readSharedEnv: for a change, a file that cannot be read is an error (it
// would be written over).
func readSharedEnv(env *Env) ([]sharedValue, error) {
	b, err := os.ReadFile(sharedEnvPath(env))
	if os.IsNotExist(err) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var all []sharedValue
	if err := json.Unmarshal(b, &all); err != nil {
		return nil, fmt.Errorf("%s: %w", sharedEnvPath(env), err)
	}
	return all, nil
}

func saveSharedEnv(env *Env, all []sharedValue) error {
	b, err := json.MarshalIndent(all, "", "  ")
	if err != nil {
		return err
	}
	return env.FS.WriteFile(sharedEnvPath(env), b, 0o600, fsx.Root)
}

func (v sharedValue) allows(st siteState) bool {
	return (v.Owner == "" || v.Owner == st.Group) && (v.All || slices.Contains(v.Sites, st.Domain))
}

// sharedFor: the values a site may use, by name; its client's own goes
// before the administrator's of the same name.
func sharedFor(all []sharedValue, st siteState) map[string]sharedValue {
	out := map[string]sharedValue{}
	for _, v := range all {
		if !v.allows(st) {
			continue
		}
		if had, ok := out[v.Name]; !ok || had.Owner == "" {
			out[v.Name] = v
		}
	}
	return out
}

// sharedUsers: the sites with a reference to this very value.
func sharedUsers(env *Env, all []sharedValue, owner, name string) []string {
	out := []string{}
	for _, st := range allSiteStates(env.Cfg) {
		used := false
		for _, template := range st.envRefs() {
			used = used || slices.Contains(envRefNames(template), "shared."+name)
		}
		if v, ok := sharedFor(all, st)[name]; used && ok && v.Owner == owner {
			out = append(out, st.Domain)
		}
	}
	return out
}

func sharedIndex(all []sharedValue, owner, name string) int {
	return slices.IndexFunc(all, func(v sharedValue) bool { return v.Owner == owner && v.Name == name })
}

func checkSharedOwner(owner string) error {
	if owner == "" {
		return nil
	}
	return validate.ClientGroup("owner", owner)
}

type sharedView struct {
	Owner  string   `json:"owner"`
	Name   string   `json:"name"`
	Value  *string  `json:"value"` // null = secret
	Secret bool     `json:"secret"`
	All    bool     `json:"all"`
	Sites  []string `json:"sites"`
	UsedBy []string `json:"used_by"`
}

// envSharedList (env.shared_list): the values of one owner.
func envSharedList(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Owner string `json:"owner"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := checkSharedOwner(p.Owner); err != nil {
		return nil, err
	}
	all, err := readSharedEnv(env)
	if err != nil {
		return nil, err
	}
	out := []sharedView{}
	for _, v := range all {
		if v.Owner != p.Owner {
			continue
		}
		view := sharedView{Owner: v.Owner, Name: v.Name, Secret: v.Secret, All: v.All, Sites: nonNil(v.Sites), UsedBy: sharedUsers(env, all, v.Owner, v.Name)}
		if !v.Secret {
			view.Value = &v.Value
		}
		out = append(out, view)
	}
	slices.SortFunc(out, func(a, b sharedView) int { return strings.Compare(a.Name, b.Name) })
	return map[string]any{"values": out}, nil
}

// envSharedSet (env.shared_set) adds or changes a value; the sites that use
// it get it right away.
func envSharedSet(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Owner  string   `json:"owner"`
		Name   string   `json:"name"`
		Value  *string  `json:"value,omitempty"` // left out = stays
		Secret bool     `json:"secret,omitempty"`
		All    bool     `json:"all,omitempty"`
		Sites  []string `json:"sites,omitempty"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := checkSharedOwner(p.Owner); err != nil {
		return nil, err
	}
	if !sharedNameRe.MatchString(p.Name) {
		return nil, protocol.Invalid("name: letters, digits and _, starting with a letter, at most 64")
	}
	if p.Value != nil && (len(*p.Value) > 8192 || !utf8.ValidString(*p.Value) || !envValueRe.MatchString(*p.Value)) {
		return nil, protocol.Invalid("value: one line of at most 8192 characters")
	}
	if p.Value != nil && hasEnvRef(*p.Value) {
		return nil, protocol.Invalid("value: a shared value is not a reference itself")
	}
	all, err := readSharedEnv(env)
	if err != nil {
		return nil, err
	}
	next := sharedValue{Owner: p.Owner, Name: p.Name, Secret: p.Secret, All: p.All}
	if !p.All {
		for _, d := range p.Sites {
			if err := validate.Domain(d); err != nil {
				return nil, err
			}
			st, _, err := loadSite(env, d)
			if err != nil {
				return nil, err
			}
			if p.Owner != "" && st.Group != p.Owner {
				return nil, protocol.Invalid("sites: " + d + " is not this client's")
			}
			next.Sites = append(next.Sites, d)
		}
		slices.Sort(next.Sites)
		next.Sites = slices.Compact(next.Sites)
	}
	i := sharedIndex(all, p.Owner, p.Name)
	switch {
	case i < 0 && p.Value == nil:
		return nil, protocol.Invalid("value: required for a new value")
	case i < 0 && len(all) >= maxSharedValues:
		return nil, protocol.Conflict(fmt.Sprintf("at most %d shared values", maxSharedValues))
	case i >= 0 && p.Value == nil && all[i].Secret && !p.Secret:
		return nil, protocol.Invalid("value: a secret is shown only after a new value is set")
	case p.Value == nil:
		next.Value = all[i].Value
	default:
		next.Value = *p.Value
	}
	changed := slices.Clone(all)
	if i < 0 {
		changed = append(changed, next)
	} else {
		using := sharedUsers(env, all, p.Owner, p.Name)
		changed[i] = next
		still := sharedUsers(env, changed, p.Owner, p.Name)
		for _, d := range using {
			if !slices.Contains(still, d) {
				return nil, protocol.Conflict("shared." + p.Name + " is used by " + d)
			}
		}
	}
	if err := saveSharedEnv(env, changed); err != nil {
		return nil, err
	}
	// Only where this very value applies: the answer names the sites, and
	// another owner's value of the same name is not this one's to know of.
	sites, problems, refresh := rewriteAllEnvRefs(ctx, env, func(st siteState) bool {
		v, ok := sharedFor(changed, st)[p.Name]
		return ok && v.Owner == p.Owner
	})
	refresh()
	return map[string]any{"name": p.Name, "sites": nonNil(sites), "problems": nonNil(problems)}, nil
}

// envSharedRemove (env.shared_remove): only a value no site uses.
func envSharedRemove(_ context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Owner string `json:"owner"`
		Name  string `json:"name"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	all, err := readSharedEnv(env)
	if err != nil {
		return nil, err
	}
	i := sharedIndex(all, p.Owner, p.Name)
	if i < 0 {
		return nil, protocol.NotFound("shared value " + p.Name + " does not exist")
	}
	if using := sharedUsers(env, all, p.Owner, p.Name); len(using) > 0 {
		return nil, protocol.Conflict("shared." + p.Name + " is used by " + strings.Join(using, ", "))
	}
	return map[string]any{"name": p.Name, "removed": true}, saveSharedEnv(env, slices.Delete(slices.Clone(all), i, i+1))
}

// leaveSharedEnv: a site goes to another client. Refused while it refers to
// a value of the present one (its env file holds it); then the site leaves
// the lists of sites of that client's values.
func leaveSharedEnv(env *Env, st siteState) error {
	if st.Group == "" {
		return nil
	}
	// What a reference that is gone left in the env file may be such a value too.
	if len(st.EnvMasked) > 0 {
		return protocol.Conflict("env: " + strings.Join(st.EnvMasked, ", ") + " of " + st.Domain + " hold values of former references; set or remove them first")
	}
	all, err := readSharedEnv(env)
	if err != nil {
		return err
	}
	for _, template := range st.envRefs() {
		for _, n := range envRefNames(template) {
			name, shared := strings.CutPrefix(n, "shared.")
			if v, ok := sharedFor(all, st)[name]; shared && ok && v.Owner == st.Group {
				return protocol.Conflict("shared." + name + " is used by " + st.Domain)
			}
		}
	}
	changed := false
	for i := range all {
		if all[i].Owner == st.Group && slices.Contains(all[i].Sites, st.Domain) {
			all[i].Sites = slices.DeleteFunc(all[i].Sites, func(d string) bool { return d == st.Domain })
			changed = true
		}
	}
	if !changed {
		return nil
	}
	return saveSharedEnv(env, all)
}

// forgetSharedEnv drops what a deleted site or client had: another one of
// the same name must not find it.
func forgetSharedEnv(env *Env, domain, owner string) error {
	all, err := readSharedEnv(env)
	if err != nil || len(all) == 0 {
		return err
	}
	out := []sharedValue{}
	for _, v := range all {
		if owner != "" && v.Owner == owner {
			continue
		}
		v.Sites = slices.DeleteFunc(slices.Clone(v.Sites), func(d string) bool { return d == domain })
		out = append(out, v)
	}
	return saveSharedEnv(env, out)
}

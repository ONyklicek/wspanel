package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// OpenSearch: one single-node server on 127.0.0.1 (Server → Moduly; a JVM is
// too heavy for one per site), and per site a user of its own whose role
// reaches only the indexes named with its prefix ("<site user>."), through
// the security plugin. The administrator's password and every request's
// credentials go to curl on stdin, never on a command line.

const opensearchURL = "http://127.0.0.1:9200"

type opensearchConfig struct {
	Prefix string `json:"prefix"`
}

func opensearchPWFile(env *Env) string { return filepath.Join(env.Cfg.StateDir, "opensearch-admin.pw") }

func opensearchInstalled(env *Env) bool {
	return env.Cfg.DryRun || fsx.Exists("/usr/share/opensearch/bin/opensearch")
}

// opensearchPrefix ends with a dot, which no site user contains (a domain's
// dots become underscores): with "_" the prefix of example.com would also
// cover every index of example.com.au.
func opensearchPrefix(l siteLayout) string { return l.User + "." }

// osRequest calls the server's REST API as its administrator. The body goes
// through a root-only file (stdin carries the credentials).
func osRequest(ctx context.Context, env *Env, method, path string, body any) (string, error) {
	pw, err := os.ReadFile(opensearchPWFile(env))
	if err != nil && !env.Cfg.DryRun {
		return "", fmt.Errorf("the OpenSearch administrator's password is missing: %w", err)
	}
	args := []string{"-sS", "--max-time", "30", "-K", "-", "-X", method, "-H", "Content-Type: application/json", "-w", "\n%{http_code}"}
	if body != nil {
		b, _ := json.Marshal(body)
		f, err := os.CreateTemp(env.Cfg.StateDir, "opensearch-*.json")
		if err != nil {
			return "", err
		}
		defer os.Remove(f.Name())
		if _, err := f.Write(b); err != nil {
			f.Close()
			return "", err
		}
		f.Close()
		args = append(args, "--data-binary", "@"+f.Name())
	}
	args = append(args, opensearchURL+path)
	ctx, cancel := context.WithTimeout(ctx, 40*time.Second)
	defer cancel()
	var out strings.Builder
	cfg := "user = \"admin:" + strings.TrimSpace(string(pw)) + "\"\n"
	if _, err := env.Exec.RunIO(ctx, strings.NewReader(cfg), &out, "curl", args...); err != nil {
		return "", err
	}
	resp := out.String()
	i := strings.LastIndexByte(resp, '\n')
	if i < 0 {
		return resp, nil
	}
	status, text := resp[i+1:], resp[:i]
	if strings.HasPrefix(status, "4") || strings.HasPrefix(status, "5") {
		return text, fmt.Errorf("OpenSearch %s %s: HTTP %s: %s", method, path, status, tail(text, 300))
	}
	return text, nil
}

func opensearchInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		HeapMB int `json:"heap_mb"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.HeapMB < 512 || p.HeapMB > 31*1024 {
		return nil, protocol.Invalid("heap_mb: 512-31744")
	}
	if _, err := runModuleScript(ctx, env, "opensearch-setup", "install", opensearchPWFile(env), fmt.Sprint(p.HeapMB)); err != nil {
		return nil, err
	}
	return map[string]any{"installed": true, "heap_mb": p.HeapMB}, nil
}

func opensearchUninstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	var using []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.OpenSearch != nil {
			using = append(using, st.Domain)
		}
	}
	if len(using) > 0 {
		return nil, protocol.Conflict("OpenSearch is used by " + strings.Join(using, ", ") + ": switch it off there first")
	}
	if _, err := runModuleScript(ctx, env, "opensearch-setup", "--remove"); err != nil {
		return nil, err
	}
	_ = os.Remove(opensearchPWFile(env))
	return map[string]any{"installed": false}, nil
}

func opensearchStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if !opensearchInstalled(env) {
		return map[string]any{"installed": false}, nil
	}
	out := map[string]any{"installed": true}
	sites := 0
	for _, st := range allSiteStates(env.Cfg) {
		if st.OpenSearch != nil {
			sites++
		}
	}
	out["sites"] = sites
	if body, err := osRequest(ctx, env, "GET", "/", nil); err == nil {
		var info struct {
			Version struct {
				Number string `json:"number"`
			} `json:"version"`
		}
		if json.Unmarshal([]byte(body), &info) == nil {
			out["version"] = info.Version.Number
		}
	}
	if body, err := osRequest(ctx, env, "GET", "/_cluster/health", nil); err == nil {
		var h struct {
			Status string `json:"status"`
		}
		if json.Unmarshal([]byte(body), &h) == nil {
			out["health"] = h.Status
		}
	} else {
		out["health"] = "unreachable"
	}
	return out, nil
}

// siteOpenSearch (site.opensearch): the site's user and role on or off.
func siteOpenSearch(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain  string `json:"domain"`
		Enabled bool   `json:"enabled"`
		Wipe    bool   `json:"wipe"` // switching off: its indexes go too
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !opensearchInstalled(env) {
		return nil, protocol.Conflict("OpenSearch is not installed (Server → Moduly)")
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	user, role, prefix := l.User, "wspanel_"+l.User, opensearchPrefix(l)
	if !p.Enabled {
		_, _ = osRequest(ctx, env, "DELETE", "/_plugins/_security/api/rolesmapping/"+role, nil)
		_, _ = osRequest(ctx, env, "DELETE", "/_plugins/_security/api/roles/"+role, nil)
		_, _ = osRequest(ctx, env, "DELETE", "/_plugins/_security/api/internalusers/"+user, nil)
		if p.Wipe {
			if err := deleteSiteIndexes(ctx, env, prefix); err != nil {
				return nil, err
			}
		}
		st.OpenSearch = nil
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
		return map[string]any{"domain": p.Domain, "enabled": false}, nil
	}
	password := randomToken(28) + "Aa1-" // the plugin's password rules
	if _, err := osRequest(ctx, env, "PUT", "/_plugins/_security/api/internalusers/"+user, map[string]any{
		"password": password, "description": "WSPanel: " + l.Domain}); err != nil {
		return nil, err
	}
	if _, err := osRequest(ctx, env, "PUT", "/_plugins/_security/api/roles/"+role, map[string]any{
		"description": "WSPanel: the indexes of " + l.Domain,
		// Bulk, multi-get and multi-search, the server's version and health;
		// not cluster_monitor, whose cluster state names every site's indexes.
		"cluster_permissions": []string{"cluster_composite_ops", "cluster:monitor/main", "cluster:monitor/health"},
		"index_permissions": []map[string]any{{
			"index_patterns":  []string{prefix + "*"},
			"allowed_actions": []string{"indices_all"},
		}},
	}); err != nil {
		return nil, err
	}
	if _, err := osRequest(ctx, env, "PUT", "/_plugins/_security/api/rolesmapping/"+role, map[string]any{"users": []string{user}}); err != nil {
		return nil, err
	}
	if f := envFilePath(l); f != "" {
		old, err := readSiteFile(ctx, env, l, f)
		if err != nil {
			return nil, err
		}
		keys := []string{"OPENSEARCH_HOST", "OPENSEARCH_USERNAME", "OPENSEARCH_PASSWORD", "OPENSEARCH_INDEX_PREFIX"}
		values := map[string]string{"OPENSEARCH_HOST": opensearchURL, "OPENSEARCH_USERNAME": user, "OPENSEARCH_PASSWORD": password, "OPENSEARCH_INDEX_PREFIX": prefix}
		if l.Framework == "laravel" {
			keys = append(keys, "SCOUT_PREFIX") // Scout names every index with it
			values["SCOUT_PREFIX"] = prefix
		}
		if err := writeSiteFile(ctx, env, l, f, mergeEnvSection(old, keys, values, "OpenSearch (WSPanel)")); err != nil {
			return nil, err
		}
		refreshAppConfig(ctx, env, l)
	}
	st.OpenSearch = &opensearchConfig{Prefix: prefix}
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "enabled": true, "user": user, "prefix": prefix}, nil
}

// deleteSiteIndexes: each index of the prefix by its name (the server
// refuses wildcard deletes: action.destructive_requires_name).
func deleteSiteIndexes(ctx context.Context, env *Env, prefix string) error {
	for _, idx := range siteIndexes(ctx, env, prefix) {
		if _, err := osRequest(ctx, env, "DELETE", "/"+idx["name"].(string), nil); err != nil {
			return err
		}
	}
	return nil
}

func siteIndexes(ctx context.Context, env *Env, prefix string) []map[string]any {
	body, err := osRequest(ctx, env, "GET", "/_cat/indices/"+prefix+"*?format=json&bytes=b&h=index,docs.count,store.size,health", nil)
	if err != nil {
		return []map[string]any{}
	}
	var rows []map[string]string
	_ = json.Unmarshal([]byte(body), &rows)
	out := []map[string]any{}
	for _, r := range rows {
		if !strings.HasPrefix(r["index"], prefix) {
			continue
		}
		var docs, size int64
		fmt.Sscan(r["docs.count"], &docs)
		fmt.Sscan(r["store.size"], &size)
		out = append(out, map[string]any{"name": r["index"], "documents": docs, "bytes": size, "health": r["health"]})
	}
	return out
}

func siteOpenSearchStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if st.OpenSearch == nil {
		return map[string]any{"enabled": false, "indexes": []any{}}, nil
	}
	return map[string]any{"enabled": true, "prefix": opensearchPrefix(l), "indexes": siteIndexes(ctx, env, opensearchPrefix(l))}, nil
}

// removeSiteOpenSearch: a deleted site's user, role and indexes go with it.
func removeSiteOpenSearch(ctx context.Context, env *Env, l siteLayout) {
	if !opensearchInstalled(env) || !fsx.Exists(opensearchPWFile(env)) {
		return
	}
	role := "wspanel_" + l.User
	_, _ = osRequest(ctx, env, "DELETE", "/_plugins/_security/api/rolesmapping/"+role, nil)
	_, _ = osRequest(ctx, env, "DELETE", "/_plugins/_security/api/roles/"+role, nil)
	_, _ = osRequest(ctx, env, "DELETE", "/_plugins/_security/api/internalusers/"+l.User, nil)
	_ = deleteSiteIndexes(ctx, env, opensearchPrefix(l))
}

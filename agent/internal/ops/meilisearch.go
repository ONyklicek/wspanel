package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Meilisearch per site: the binary once on the server (Server → Moduly), and
// for each site that switches it on its own Meilisearch under the site's
// user: its data in the site's tree (its disk quota), a privileged port on
// 127.0.0.1 only it may bind, a master key of its own and a memory limit from
// its client's package. Its URL and key go into the site's env file.

const meiliBin = "/usr/local/bin/meilisearch"

type meiliConfig struct {
	Port        int `json:"port"`
	MaxMemoryMB int `json:"maxmemory_mb"`
}

func meiliInstalled(env *Env) bool { return env.Cfg.DryRun || fsx.Exists(meiliBin) }

func meiliUnitName(user string) string { return "wspanel-" + user + "-meilisearch.service" }

func meiliKeyFile(env *Env, user string) string {
	return filepath.Join(env.Cfg.SiteConfigDir, "meilisearch", user+".env")
}

func meiliInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	out, err := runModuleScript(ctx, env, "meilisearch-setup", "install")
	if err != nil {
		return nil, err
	}
	// A newer binary: every site's instance restarts on it.
	for _, st := range allSiteStates(env.Cfg) {
		if st.Meilisearch != nil {
			_, _ = env.Exec.Run(ctx, "systemctl", "try-restart", meiliUnitName(validate.SiteUser(st.Domain)))
		}
	}
	return map[string]any{"installed": true, "message": strings.TrimSpace(out.Stdout)}, nil
}

func meiliUninstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	var using []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.Meilisearch != nil {
			using = append(using, st.Domain)
		}
	}
	if len(using) > 0 {
		return nil, protocol.Conflict("Meilisearch is used by " + strings.Join(using, ", ") + ": switch it off there first")
	}
	if _, err := runModuleScript(ctx, env, "meilisearch-setup", "--remove"); err != nil {
		return nil, err
	}
	return map[string]any{"installed": false}, nil
}

func meiliStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if !meiliInstalled(env) {
		return map[string]any{"installed": false}, nil
	}
	version := ""
	if res, err := env.Exec.Run(ctx, "meilisearch", "--version"); err == nil {
		version = strings.TrimSpace(strings.TrimPrefix(res.Stdout, "meilisearch "))
	}
	sites := 0
	for _, st := range allSiteStates(env.Cfg) {
		if st.Meilisearch != nil {
			sites++
		}
	}
	return map[string]any{"installed": true, "version": version, "sites": sites}, nil
}

// meiliEnv: Laravel Scout's keys and the Symfony bundle's.
func meiliEnv(framework string, port int, key string) ([]string, map[string]string) {
	url := "http://127.0.0.1:" + strconv.Itoa(port)
	keys := []string{"MEILISEARCH_HOST", "MEILISEARCH_KEY", "MEILISEARCH_URL", "MEILISEARCH_API_KEY"}
	values := map[string]string{"MEILISEARCH_HOST": url, "MEILISEARCH_KEY": key, "MEILISEARCH_URL": url, "MEILISEARCH_API_KEY": key}
	if framework == "laravel" {
		keys = append([]string{"SCOUT_DRIVER"}, keys...)
		values["SCOUT_DRIVER"] = "meilisearch"
	}
	return keys, values
}

// siteMeilisearch (site.meilisearch): the site's own Meilisearch on or off.
func siteMeilisearch(ctx context.Context, env *Env, raw json.RawMessage) (_ any, err error) {
	var p struct {
		Domain      string `json:"domain"`
		Enabled     bool   `json:"enabled"`
		MaxMemoryMB int    `json:"maxmemory_mb"`
		Wipe        bool   `json:"wipe"` // switching off: its indexes go too
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Enabled && (p.MaxMemoryMB < 128 || p.MaxMemoryMB > 64*1024) {
		return nil, protocol.Invalid("maxmemory_mb: 128-65536")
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
	unit := meiliUnitName(l.User)
	unitFile := filepath.Join(env.Cfg.SystemdDir, unit)
	dataDir := filepath.Join(l.Home, "meilisearch")
	if !p.Enabled {
		_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", unit)
		_ = os.Remove(unitFile)
		_ = os.Remove(meiliKeyFile(env, l.User))
		_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
		if p.Wipe {
			_ = asUser(ctx, env, l.User, "/usr/bin/rm", "-rf", "--", dataDir)
		}
		st.Meilisearch = nil // st.MeiliPort stays reserved for the site
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
		return map[string]any{"domain": p.Domain, "enabled": false}, nil
	}
	if !meiliInstalled(env) {
		return nil, protocol.Conflict("Meilisearch is not installed (Server → Moduly)")
	}
	port := st.MeiliPort
	if port == 0 {
		if port, err = allocatePort(env); err != nil {
			return nil, err
		}
	}
	// The master key: in a root-only file systemd reads before dropping to the
	// site user; the site's app gets it through its env file.
	key := ""
	if b, err := os.ReadFile(meiliKeyFile(env, l.User)); err == nil {
		key = strings.TrimPrefix(strings.TrimSpace(string(b)), "MEILI_MASTER_KEY=")
	}
	if len(key) < 32 {
		key = randomToken(40)
	}
	if err := env.FS.MkdirAll(filepath.Dir(meiliKeyFile(env, l.User)), 0o700, fsx.Root); err != nil {
		return nil, err
	}
	if err := env.FS.WriteFile(meiliKeyFile(env, l.User), []byte("MEILI_MASTER_KEY="+key+"\n"), 0o600, fsx.Root); err != nil {
		return nil, err
	}
	if err := asUser(ctx, env, l.User, "/usr/bin/install", "-d", "-m", "0700", "--", dataDir); err != nil {
		return nil, err
	}
	var rollback undo
	defer func() {
		if err != nil {
			rollback.run()
		}
	}()
	data := unitData{
		Description: "WSPanel Meilisearch for " + l.Domain,
		User:        l.User,
		Home:        l.Home,
		WorkDir:     dataDir,
		ExecStart: fmt.Sprintf("%s --env production --no-analytics --http-addr 127.0.0.1:%d --db-path %s --dump-dir %s --snapshot-dir %s --max-indexing-memory %dMiB --max-indexing-threads 2",
			meiliBin, port, filepath.Join(dataDir, "data.ms"), filepath.Join(dataDir, "dumps"), filepath.Join(dataDir, "snapshots"), p.MaxMemoryMB*2/3),
		StopTimeout: 30,
		Extra: append([]string{
			"EnvironmentFile=" + meiliKeyFile(env, l.User),
			fmt.Sprintf("MemoryMax=%dM", p.MaxMemoryMB),
		}, portUnitExtra(port)...),
	}
	if err = installService(ctx, env, unitFile, data, &rollback); err != nil {
		return nil, err
	}
	if err = waitMeili(ctx, env, port); err != nil {
		return nil, err
	}
	if f := envFilePath(l); f != "" {
		old, err := readSiteFile(ctx, env, l, f)
		if err != nil {
			return nil, err
		}
		keys, values := meiliEnv(l.Framework, port, key)
		if err := writeSiteFile(ctx, env, l, f, mergeEnvSection(old, keys, values, "Meilisearch (WSPanel)")); err != nil {
			return nil, err
		}
		refreshAppConfig(ctx, env, l)
	}
	st.MeiliPort = port
	st.Meilisearch = &meiliConfig{Port: port, MaxMemoryMB: p.MaxMemoryMB}
	if err = saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "enabled": true, "host": "127.0.0.1", "port": port, "unit": unit}, nil
}

// waitMeili: the instance answers its health check (a fresh one takes a moment).
func waitMeili(ctx context.Context, env *Env, port int) error {
	if env.Cfg.DryRun {
		return nil
	}
	for i := 0; i < 60; i++ {
		if res, err := env.Exec.Run(ctx, "curl", "-fsS", "--max-time", "2", "http://127.0.0.1:"+strconv.Itoa(port)+"/health"); err == nil && strings.Contains(res.Stdout, "available") {
			return nil
		}
		time.Sleep(500 * time.Millisecond)
	}
	return fmt.Errorf("Meilisearch does not answer on 127.0.0.1:%d", port)
}

// siteMeiliStatus (site.meilisearch_status): its indexes and documents.
func siteMeiliStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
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
	if st.Meilisearch == nil {
		return map[string]any{"enabled": false}, nil
	}
	out := map[string]any{"enabled": true, "port": st.Meilisearch.Port, "maxmemory_mb": st.Meilisearch.MaxMemoryMB}
	b, err := os.ReadFile(meiliKeyFile(env, l.User))
	if err != nil {
		return out, nil
	}
	key := strings.TrimPrefix(strings.TrimSpace(string(b)), "MEILI_MASTER_KEY=")
	// The key goes in a header read from stdin, never on the command line.
	var resp strings.Builder
	if _, err := env.Exec.RunIO(ctx, strings.NewReader("Authorization: Bearer "+key+"\n"), &resp, "curl", "-fsS", "--max-time", "5", "-H", "@-",
		"http://127.0.0.1:"+strconv.Itoa(st.Meilisearch.Port)+"/stats"); err == nil {
		var stats struct {
			DatabaseSize int64 `json:"databaseSize"`
			Indexes      map[string]struct {
				NumberOfDocuments int64 `json:"numberOfDocuments"`
				IsIndexing        bool  `json:"isIndexing"`
			} `json:"indexes"`
		}
		if json.Unmarshal([]byte(resp.String()), &stats) == nil {
			out["database_size"] = stats.DatabaseSize
			idx := []map[string]any{}
			for name, i := range stats.Indexes {
				idx = append(idx, map[string]any{"name": name, "documents": i.NumberOfDocuments, "indexing": i.IsIndexing})
			}
			out["indexes"] = idx
		}
	}
	return out, nil
}

// removeSiteMeilisearch: a deleted site's instance goes with it (its data in
// the site's tree goes with the tree).
func removeSiteMeilisearch(ctx context.Context, env *Env, l siteLayout) {
	unitFile := filepath.Join(env.Cfg.SystemdDir, meiliUnitName(l.User))
	if !fsx.Exists(unitFile) {
		return
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", meiliUnitName(l.User))
	_ = os.Remove(unitFile)
	_ = os.Remove(meiliKeyFile(env, l.User))
}

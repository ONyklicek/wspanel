package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Typesense per site, like Meilisearch: the binary once on the server
// (Server → Moduly), and for each site that switches it on its own
// Typesense under the site's user, its data in the site's tree, on
// 127.0.0.1 and two privileged ports only it may bind (the API and the
// peering one a single node still opens), an API key of its own (a root-only
// environment file, never on a command line) and memory from its client's
// package. Its address and key go into the site's env file.

const typesenseBin = "/usr/local/bin/typesense-server"

type typesenseConfig struct {
	Port        int `json:"port"`
	PeerPort    int `json:"peer_port"`
	MaxMemoryMB int `json:"maxmemory_mb"`
}

func typesenseInstalled(env *Env) bool { return env.Cfg.DryRun || fsx.Exists(typesenseBin) }

func typesenseUnitName(user string) string { return "wspanel-" + user + "-typesense.service" }

func typesenseKeyFile(env *Env, user string) string {
	return filepath.Join(env.Cfg.SiteConfigDir, "typesense", user+".env")
}

func typesenseUsers(env *Env) []string {
	var using []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.Typesense != nil {
			using = append(using, st.Domain)
		}
	}
	return using
}

func typesenseInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	out, err := runModuleScript(ctx, env, "typesense-setup", "install")
	if err != nil {
		return nil, err
	}
	// A newer binary: every site's instance restarts on it.
	for _, d := range typesenseUsers(env) {
		_, _ = env.Exec.Run(ctx, "systemctl", "try-restart", typesenseUnitName(validate.SiteUser(d)))
	}
	return map[string]any{"installed": true, "message": strings.TrimSpace(out.Stdout)}, nil
}

func typesenseUninstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if using := typesenseUsers(env); len(using) > 0 {
		return nil, protocol.Conflict("Typesense is used by " + strings.Join(using, ", ") + ": switch it off there first")
	}
	if _, err := runModuleScript(ctx, env, "typesense-setup", "--remove"); err != nil {
		return nil, err
	}
	return map[string]any{"installed": false}, nil
}

func typesenseStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if !typesenseInstalled(env) {
		return map[string]any{"installed": false}, nil
	}
	version := ""
	if res, err := env.Exec.Run(ctx, "typesense-server", "--version"); err == nil {
		version = strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(res.Stdout), "Typesense "))
	}
	return map[string]any{"installed": true, "version": version, "sites": len(typesenseUsers(env))}, nil
}

// typesenseEnv: Laravel Scout's keys (config/scout.php reads TYPESENSE_*)
// and a URL for everything else (the Symfony bundle).
func typesenseEnv(framework string, port int, key string) ([]string, map[string]string) {
	keys := []string{"TYPESENSE_HOST", "TYPESENSE_PORT", "TYPESENSE_PROTOCOL", "TYPESENSE_API_KEY", "TYPESENSE_URL"}
	values := map[string]string{"TYPESENSE_HOST": "127.0.0.1", "TYPESENSE_PORT": strconv.Itoa(port), "TYPESENSE_PROTOCOL": "http",
		"TYPESENSE_API_KEY": key, "TYPESENSE_URL": "http://127.0.0.1:" + strconv.Itoa(port)}
	if framework == "laravel" {
		keys = append([]string{"SCOUT_DRIVER"}, keys...)
		values["SCOUT_DRIVER"] = "typesense"
	}
	return keys, values
}

// twoPortUnitExtra: portUnitExtra for a service that binds two ports.
func twoPortUnitExtra(a, b int) []string {
	out := []string{}
	for _, l := range portUnitExtra(a) {
		if strings.HasPrefix(l, "SocketBindAllow=") {
			out = append(out, l, "SocketBindAllow=tcp:"+strconv.Itoa(b))
			continue
		}
		out = append(out, l)
	}
	return out
}

func readTypesenseKey(env *Env, user string) string {
	b, err := os.ReadFile(typesenseKeyFile(env, user))
	if err != nil {
		return ""
	}
	return strings.TrimPrefix(strings.TrimSpace(string(b)), "TYPESENSE_API_KEY=")
}

// siteTypesense (site.typesense): the site's own Typesense on or off.
func siteTypesense(ctx context.Context, env *Env, raw json.RawMessage) (_ any, err error) {
	var p struct {
		Domain      string `json:"domain"`
		Enabled     bool   `json:"enabled"`
		MaxMemoryMB int    `json:"maxmemory_mb"`
		Wipe        bool   `json:"wipe"` // switching off: its collections go too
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
	unit := typesenseUnitName(l.User)
	unitFile := filepath.Join(env.Cfg.SystemdDir, unit)
	dataDir := filepath.Join(l.Home, "typesense")
	if !p.Enabled {
		_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", unit)
		_ = os.Remove(unitFile)
		_ = os.Remove(typesenseKeyFile(env, l.User))
		_, _ = env.Exec.Run(ctx, "systemctl", "daemon-reload")
		if p.Wipe {
			_ = asUser(ctx, env, l.User, "/usr/bin/rm", "-rf", "--", dataDir)
		}
		st.Typesense = nil // the ports stay reserved for the site
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
		return map[string]any{"domain": p.Domain, "enabled": false}, nil
	}
	if !typesenseInstalled(env) {
		return nil, protocol.Conflict("Typesense is not installed (Server → Moduly)")
	}
	port, peer := st.TypesensePort, st.TypesensePeerPort
	if port == 0 {
		if port, err = allocatePort(env); err != nil {
			return nil, err
		}
		st.TypesensePort = port // reserved before the second one is picked
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
	}
	if peer == 0 || peer == port {
		if peer, err = allocatePort(env); err != nil {
			return nil, err
		}
	}
	key := readTypesenseKey(env, l.User)
	if len(key) < 32 {
		key = randomToken(40)
	}
	if err := env.FS.MkdirAll(filepath.Dir(typesenseKeyFile(env, l.User)), 0o700, fsx.Root); err != nil {
		return nil, err
	}
	if err := env.FS.WriteFile(typesenseKeyFile(env, l.User), []byte("TYPESENSE_API_KEY="+key+"\n"), 0o600, fsx.Root); err != nil {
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
		Description: "WSPanel Typesense for " + l.Domain,
		User:        l.User,
		Home:        l.Home,
		WorkDir:     dataDir,
		ExecStart: fmt.Sprintf("%s --data-dir %s --api-address 127.0.0.1 --api-port %d --peering-address 127.0.0.1 --peering-port %d --enable-cors=false --log-dir %s",
			typesenseBin, dataDir, port, peer, dataDir),
		StopTimeout: 30,
		Extra: append([]string{
			"EnvironmentFile=" + typesenseKeyFile(env, l.User),
			fmt.Sprintf("MemoryMax=%dM", p.MaxMemoryMB),
		}, twoPortUnitExtra(port, peer)...),
	}
	if err = installService(ctx, env, unitFile, data, &rollback); err != nil {
		return nil, err
	}
	if err = waitTypesense(ctx, env, port); err != nil {
		return nil, err
	}
	if f := envFilePath(l); f != "" {
		old, err := readSiteFile(ctx, env, l, f)
		if err != nil {
			return nil, err
		}
		keys, values := typesenseEnv(l.Framework, port, key)
		if err := writeSiteFile(ctx, env, l, f, mergeEnvSection(old, keys, values, "Typesense (WSPanel)")); err != nil {
			return nil, err
		}
		refreshAppConfig(ctx, env, l)
	}
	st.TypesensePort, st.TypesensePeerPort = port, peer
	st.Typesense = &typesenseConfig{Port: port, PeerPort: peer, MaxMemoryMB: p.MaxMemoryMB}
	if err = saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "enabled": true, "host": "127.0.0.1", "port": port, "unit": unit}, nil
}

// waitTypesense: the instance answers its health check (a fresh one takes a moment).
func waitTypesense(ctx context.Context, env *Env, port int) error {
	if env.Cfg.DryRun {
		return nil
	}
	for i := 0; i < 120; i++ {
		if res, err := env.Exec.Run(ctx, "curl", "-fsS", "--max-time", "2", "http://127.0.0.1:"+strconv.Itoa(port)+"/health"); err == nil && strings.Contains(res.Stdout, `"ok":true`) {
			return nil
		}
		time.Sleep(500 * time.Millisecond)
	}
	return fmt.Errorf("Typesense does not answer on 127.0.0.1:%d", port)
}

// siteTypesenseStatus (site.typesense_status): its collections and documents.
func siteTypesenseStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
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
	if st.Typesense == nil {
		return map[string]any{"enabled": false}, nil
	}
	out := map[string]any{"enabled": true, "port": st.Typesense.Port, "maxmemory_mb": st.Typesense.MaxMemoryMB}
	key := readTypesenseKey(env, l.User)
	if key == "" {
		return out, nil
	}
	// The key goes in a header read from stdin, never on the command line.
	var resp strings.Builder
	if _, err := env.Exec.RunIO(ctx, strings.NewReader("X-TYPESENSE-API-KEY: "+key+"\n"), &resp, "curl", "-fsS", "--max-time", "5", "-H", "@-",
		"http://127.0.0.1:"+strconv.Itoa(st.Typesense.Port)+"/collections"); err == nil {
		var cols []struct {
			Name         string `json:"name"`
			NumDocuments int64  `json:"num_documents"`
		}
		if json.Unmarshal([]byte(resp.String()), &cols) == nil {
			list := []map[string]any{}
			for _, c := range cols {
				list = append(list, map[string]any{"name": c.Name, "documents": c.NumDocuments})
			}
			slices.SortFunc(list, func(a, b map[string]any) int { return strings.Compare(a["name"].(string), b["name"].(string)) })
			out["collections"] = list
		}
	}
	return out, nil
}

// removeSiteTypesense: a deleted site's instance goes with it (its data in
// the site's tree goes with the tree).
func removeSiteTypesense(ctx context.Context, env *Env, l siteLayout) {
	unitFile := filepath.Join(env.Cfg.SystemdDir, typesenseUnitName(l.User))
	if !fsx.Exists(unitFile) {
		return
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", typesenseUnitName(l.User))
	_ = os.Remove(unitFile)
	_ = os.Remove(typesenseKeyFile(env, l.User))
}

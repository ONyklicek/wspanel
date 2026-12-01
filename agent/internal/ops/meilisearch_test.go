package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/protocol"
)

func TestASiteRunsItsOwnMeilisearch(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "m.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "m.example.com")
	if _, err := call(t, env, siteMeilisearch, map[string]any{"domain": "m.example.com", "enabled": true, "maxmemory_mb": 64}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("too little memory accepted")
	}
	out, err := call(t, env, siteMeilisearch, map[string]any{"domain": "m.example.com", "enabled": true, "maxmemory_mb": 512})
	if err != nil {
		t.Fatal(err)
	}
	port := out.(map[string]any)["port"].(int)
	unit := read2(t, filepath.Join(env.Cfg.SystemdDir, "wspanel-"+l.User+"-meilisearch.service"))
	for _, want := range []string{"User=" + l.User, "--http-addr 127.0.0.1:", "--db-path " + l.Home + "/meilisearch/data.ms", "--no-analytics", "MemoryMax=512M",
		"EnvironmentFile=" + meiliKeyFile(env, l.User), "SocketBindDeny=any"} {
		if !strings.Contains(unit, want) {
			t.Errorf("unit lacks %q", want)
		}
	}
	key, _ := os.ReadFile(meiliKeyFile(env, l.User))
	if fi, _ := os.Stat(meiliKeyFile(env, l.User)); fi.Mode().Perm() != 0o600 || !strings.HasPrefix(string(key), "MEILI_MASTER_KEY=") {
		t.Fatal("the master key is root's")
	}
	if strings.Contains(unit, strings.TrimSpace(strings.TrimPrefix(string(key), "MEILI_MASTER_KEY="))) {
		t.Fatal("the key in the unit")
	}
	var envFile string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" && strings.Contains(c.String(), "tee") {
			envFile = c.Stdin
		}
	}
	if !strings.Contains(envFile, `SCOUT_DRIVER="meilisearch"`) || !strings.Contains(envFile, `MEILISEARCH_HOST="http://127.0.0.1:`) {
		t.Fatalf(".env:\n%s", envFile)
	}
	if st, _, _ := loadSite(env, "m.example.com"); st.MeiliPort != port {
		t.Fatal("port kept for the site")
	}
	if _, err := call(t, env, siteMeilisearch, map[string]any{"domain": "m.example.com", "enabled": false}); err != nil {
		t.Fatal(err)
	}
	if fsxExists(filepath.Join(env.Cfg.SystemdDir, "wspanel-"+l.User+"-meilisearch.service")) {
		t.Fatal("unit left behind")
	}
	if _, err := call(t, env, meiliUninstall, map[string]any{}); err != nil {
		t.Fatal(err)
	}
}

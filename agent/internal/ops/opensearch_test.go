package ops

import (
	"os"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/validate"
)

func TestASiteGetsAnOpenSearchUserForItsPrefixOnly(t *testing.T) {
	env, dr := testEnv(t)
	_ = os.MkdirAll(env.Cfg.StateDir, 0o700)
	_ = os.WriteFile(opensearchPWFile(env), []byte("Adm1n-Secret!"), 0o600)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "o.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "o.example.com")
	var bodies []string
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "curl" {
			for i, a := range c.Args {
				if a == "--data-binary" {
					b, _ := os.ReadFile(strings.TrimPrefix(c.Args[i+1], "@"))
					bodies = append(bodies, string(b))
				}
			}
			return executor.Result{Stdout: "{}\n200"}, nil
		}
		return executor.Result{}, nil
	}
	if _, err := call(t, env, siteOpenSearch, map[string]any{"domain": "o.example.com", "enabled": true}); err != nil {
		t.Fatal(err)
	}
	all := strings.Join(bodies, "\n")
	if !strings.Contains(all, `"index_patterns":["`+l.User+`.*"]`) || !strings.Contains(all, `"users":["`+l.User+`"]`) {
		t.Fatalf("role and mapping:\n%s", all)
	}
	for _, c := range dr.Calls() {
		if c.Name == "curl" && strings.Contains(c.String(), "Adm1n-Secret") {
			t.Fatal("the administrator's password on the command line")
		}
		if c.Name == "curl" && !strings.Contains(c.Stdin, `user = "admin:Adm1n-Secret!"`) {
			t.Fatalf("credentials not on stdin: %q", c.Stdin)
		}
	}
	var envFile string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" && strings.Contains(c.String(), "tee") {
			envFile = c.Stdin
		}
	}
	if !strings.Contains(envFile, `OPENSEARCH_INDEX_PREFIX="`+l.User+`."`) || !strings.Contains(envFile, `SCOUT_PREFIX="`+l.User+`."`) {
		t.Fatalf(".env:\n%s", envFile)
	}
	if _, err := call(t, env, siteOpenSearch, map[string]any{"domain": "o.example.com", "enabled": false, "wipe": true}); err != nil {
		t.Fatal(err)
	}
	deleted := false
	for _, c := range dr.Calls() {
		deleted = deleted || (c.Name == "curl" && strings.Contains(c.String(), "-X DELETE") && strings.HasSuffix(c.String(), "/_plugins/_security/api/internalusers/"+l.User))
	}
	if !deleted {
		t.Fatal("user kept")
	}
}

// One site's prefix never covers another site's indexes (example.com and
// example.com.au, my-shop.cz and my-shop.cz.eu).
func TestOpenSearchPrefixesDoNotOverlap(t *testing.T) {
	domains := []string{"example.com", "example.com.au", "my-shop.cz", "my-shop.cz.eu", "a.b", "a.b.c"}
	for _, a := range domains {
		for _, b := range domains {
			pa := opensearchPrefix(siteLayout{User: validate.SiteUser(a)})
			pb := opensearchPrefix(siteLayout{User: validate.SiteUser(b)})
			if a != b && strings.HasPrefix(pb, pa) {
				t.Fatalf("%s's prefix %q covers %s's %q", a, pa, b, pb)
			}
		}
	}
}

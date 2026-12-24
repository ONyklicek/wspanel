package ops

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// keptEnv plays the site's env file: what tee writes is what cat reads.
// onBranch is what git says the clone is on.
func keptEnv(next func(executor.Call) (executor.Result, error), content, onBranch *string) func(executor.Call) (executor.Result, error) {
	return func(c executor.Call) (executor.Result, error) {
		j := strings.Join(c.Args, " ")
		if c.Name == "setpriv" {
			switch {
			case strings.HasSuffix(j, "/shared/.env") && strings.Contains(j, "/usr/bin/cat "):
				return executor.Result{Stdout: *content}, nil
			case strings.HasSuffix(j, "/shared/..env.wspanel-tmp") && strings.Contains(j, "/usr/bin/tee "):
				*content = c.Stdin
			case strings.Contains(j, " symbolic-ref "):
				return executor.Result{Stdout: *onBranch}, nil
			}
		}
		return next(c)
	}
}

func TestVersionOf(t *testing.T) {
	sha := "0123456789abcdef0123456789abcdef01234567"
	for _, c := range []struct{ ref, commit, want string }{
		{"v1.4.0", sha, "v1.4.0"},
		{"", sha, "0123456"},
		{"main", sha, "0123456"},
		{sha, sha, "0123456"},
		{"0123456789", sha, "0123456"},
		{"v1.4.0", "", "v1.4.0"},
		{"", "", "20261224T100000Z"},
	} {
		if got := versionOf(c.ref, "main", c.commit, "20261224T100000Z"); got != c.want {
			t.Errorf("versionOf(%q, %q) = %q, want %q", c.ref, c.commit, got, c.want)
		}
	}
}

func TestDeployWritesTheVersionAndPutsItBack(t *testing.T) {
	env := deployEnv(t, "laravel")
	config := func(on bool) {
		t.Helper()
		if _, err := call(t, env, deployConfigure, map[string]any{"domain": "app.example.com", "repo": "git@github.com:acme/app.git", "branch": "main", "auto_rollback": true, "keep": 5, "app_version": on}); err != nil {
			t.Fatal(err)
		}
	}
	dr := env.Exec.(*executor.DryRun)
	content, onBranch := "APP_KEY=base64:x\nAPP_NAME=Shop\n", ""
	dr.Responder = keptEnv(fakeRepo([]string{"artisan"}, ""), &content, &onBranch)
	recordRenewals(t)
	deploy := func(ref string) (deployRecord, error) {
		t.Helper()
		out, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com", "ref": ref})
		if err != nil {
			return deployRecord{}, err
		}
		return out.(deployRecord), nil
	}
	version := func() string { return parseDotenv(content)[appVersionKey] }

	// Off: the file is left alone, the history knows the version all the same.
	rec, err := deploy("v1.3.0")
	if err != nil || rec.Version != "v1.3.0" || strings.Contains(content, appVersionKey) {
		t.Fatalf("off: %+v %v\n%s", rec, err, content)
	}

	config(true)
	if _, err := deploy("v1.4.0"); err != nil || version() != "v1.4.0" || parseDotenv(content)["APP_NAME"] != "Shop" {
		t.Fatalf("tag: %v\n%s", err, content)
	}

	// A build that fails, and a release that does not answer, leave the
	// version of the one in service.
	dr.Responder = keptEnv(fakeRepo([]string{"artisan"}, "artisan optimize"), &content, &onBranch)
	if _, err := deploy("v1.5.0"); err == nil || version() != "v1.4.0" {
		t.Fatalf("failed deploy: %v\n%s", err, content)
	}
	dr.Responder = keptEnv(fakeRepo([]string{"artisan"}, ""), &content, &onBranch)
	prev := tryClassic
	tryClassic = func(context.Context, *deployment) (bool, string) { return false, "HTTP 500" }
	_, l, _ := loadSite(env, "app.example.com")
	if rec, err := deploy("v1.5.0"); err != nil || rec.Status != "rolled_back" || version() != "v1.4.0" {
		t.Fatalf("rolled back: %+v %v\n%s", rec, err, content)
	}
	tryClassic = prev

	// A branch that is not the configured one: the commit.
	onBranch = "feature/x\n"
	if _, err := deploy("feature/x"); err != nil || version() != "0123456" {
		t.Fatalf("branch: %v\n%s", err, content)
	}
	onBranch = ""

	// Going back to a release brings its version, also from the time the
	// switch was off (the record had no version before 1.30).
	old := "20261101T100000Z"
	if err := os.MkdirAll(filepath.Join(l.Home, "releases", old), 0o755); err != nil {
		t.Fatal(err)
	}
	saveRecord(env, "app.example.com", deployRecord{ID: old, Status: "success", Ref: "v1.0.0"})
	if _, err := call(t, env, deployRollback, map[string]string{"domain": "app.example.com", "release": old}); err != nil || version() != "v1.0.0" {
		t.Fatalf("rollback: %v\n%s", err, content)
	}

	// The panel's while on; taken out when turned off.
	st, l, _ := loadSite(env, "app.example.com")
	if !panelManagedKeys(env, l, st, nil)[appVersionKey] {
		t.Error("a build's own APP_VERSION would win")
	}
	config(false)
	if strings.Contains(content, appVersionKey) || parseDotenv(content)["APP_NAME"] != "Shop" {
		t.Errorf("off again:\n%s", content)
	}
}

package ops

import (
	"bytes"
	"compress/gzip"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

// fakeRepo makes "git clone" in the dry-run executor create a release with
// the given files, and lets a step fail on demand.
func fakeRepo(files []string, failStep string) func(executor.Call) (executor.Result, error) {
	return func(c executor.Call) (executor.Result, error) {
		joined := strings.Join(c.Args, " ")
		if c.Name == "systemd-run" && strings.Contains(joined, "/usr/bin/git clone") {
			dir := c.Args[len(c.Args)-1]
			for _, f := range files {
				p := filepath.Join(dir, f)
				_ = os.MkdirAll(filepath.Dir(p), 0o755)
				_ = os.WriteFile(p, []byte("{}"), 0o644)
			}
		}
		if failStep != "" && c.Name == "systemd-run" && strings.Contains(joined, failStep) {
			return executor.Result{ExitCode: 1}, errors.New("exit status 1")
		}
		if c.Name == "setpriv" && strings.Contains(joined, "rev-parse") {
			return executor.Result{Stdout: "0123456789abcdef0123456789abcdef01234567\n"}, nil
		}
		return frankenVersion(c)
	}
}

func deployEnv(t *testing.T, framework string) *Env {
	env, _ := testEnv(t)
	env.Cfg.DeployLogDir = filepath.Join(t.TempDir(), "deploys")
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "app.example.com", "framework": framework, "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, deployConfigure, map[string]any{"domain": "app.example.com", "repo": "git@github.com:acme/app.git", "branch": "main",
		"migrate": true, "assets": true, "auto_rollback": true, "keep": 5}); err != nil {
		t.Fatal(err)
	}
	return env
}

func TestDeployConfigValidation(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "app.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	bad := []map[string]any{
		{"repo": "https://user:token@github.com/acme/app.git", "branch": "main"},
		{"repo": "--upload-pack=touch /tmp/x", "branch": "main"},
		{"repo": "file:///etc", "branch": "main"},
		{"repo": "https://github.com/acme/../../x", "branch": "main"},
		{"repo": "git@github.com:acme/app.git", "branch": "-b"},
		{"repo": "git@github.com:acme/app.git", "branch": "main; id"},
		{"repo": "git@github.com:acme/app.git", "branch": "main", "keep": 1},
	}
	for _, b := range bad {
		b["domain"] = "app.example.com"
		if _, ok := b["keep"]; !ok {
			b["keep"] = 5
		}
		if _, err := call(t, env, deployConfigure, b); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%v: %v", b, err)
		}
	}
	for _, ok := range []string{"https://github.com/acme/app.git", "git@gitlab.com:group/sub/app.git", "ssh://git@git.example.com:2222/app.git"} {
		if _, err := call(t, env, deployConfigure, map[string]any{"domain": "app.example.com", "repo": ok, "branch": "release/1.2", "keep": 5}); err != nil {
			t.Errorf("%s: %v", ok, err)
		}
	}

	// No repository: artifacts from CI only; a git deploy and the remote check refuse.
	if _, err := call(t, env, deployConfigure, map[string]any{"domain": "app.example.com", "repo": "", "branch": "main", "keep": 5}); err != nil {
		t.Fatalf("CI-only config: %v", err)
	}
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); code(err) != protocol.CodeInvalidParams || !strings.Contains(err.Error(), "only artifacts from CI") {
		t.Errorf("git deploy without a repository: %v", err)
	}
	if _, err := call(t, env, deployRemoteRef, map[string]string{"domain": "app.example.com", "kind": "branch"}); code(err) != protocol.CodeInvalidParams {
		t.Errorf("remote ref without a repository: %v", err)
	}
}

func TestDeployLaravelPipeline(t *testing.T) {
	env := deployEnv(t, "laravel")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"composer.json", "package.json", "package-lock.json", "artisan"}, "")
	before := len(dr.Calls())
	renewed := recordRenewals(t)
	out, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	rec := out.(deployRecord)
	if rec.Status != "success" || rec.Commit == "" {
		t.Fatalf("record: %+v", rec)
	}
	var steps []string
	for _, c := range dr.Calls()[before:] {
		joined := strings.Join(c.Args, " ")
		if c.Name == "systemd-run" {
			// Every build step: site user, sandbox, no root.
			for _, want := range []string{"--uid=web_app_example_com", "ProtectSystem=strict", "NoNewPrivileges=yes", "CapabilityBoundingSet=", "ReadWritePaths=" + env.Cfg.SitesRoot + "/app.example.com"} {
				if !strings.Contains(joined, want) {
					t.Errorf("step without %q: %s", want, joined)
				}
			}
			cmd := joined[strings.Index(joined, " -- ")+4:]
			steps = append(steps, strings.Fields(cmd)[1])
		}
		if c.Name == "git" || c.Name == "composer" || c.Name == "npm" {
			t.Errorf("build tool run directly by the agent: %s", c)
		}
	}
	want := []string{"clone", "/usr/bin/composer", "ci", "run", "artisan", "artisan", "artisan"}
	if strings.Join(steps, " ") != strings.Join(want, " ") {
		t.Errorf("steps %v, want %v", steps, want)
	}
	var switched, reloaded bool
	for _, c := range dr.Calls()[before:] {
		j := strings.Join(c.Args, " ")
		if c.Name == "setpriv" && strings.Contains(j, "/usr/bin/mv -T -f -- ") && strings.HasSuffix(j, "/current") {
			switched = true
		}
		if c.String() == "systemctl reload php8.4-fpm.service" {
			reloaded = true
		}
	}
	// The site's own processes start afresh; the FPM all sites share is left alone.
	if !switched || reloaded || len(*renewed) != 1 || (*renewed)[0] != rec.ID {
		t.Errorf("switched=%v reloaded=%v renewed=%v", switched, reloaded, *renewed)
	}
	h, _ := call(t, env, deployHistory, map[string]string{"domain": "app.example.com"})
	if d := h.(map[string]any)["deploys"].([]deployRecord); len(d) != 1 || d[0].Status != "success" {
		t.Errorf("history: %+v", d)
	}
	logOut, err := call(t, env, deployLog, map[string]any{"domain": "app.example.com", "id": rec.ID, "offset": 0})
	if err != nil || !strings.Contains(logOut.(map[string]any)["content"].(string), "==> Composer") {
		t.Errorf("log: %v %v", logOut, err)
	}
}

func TestDeployFailureKeepsCurrent(t *testing.T) {
	env := deployEnv(t, "laravel")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"composer.json", "artisan"}, "/usr/bin/composer")
	before := len(dr.Calls())
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); err == nil {
		t.Fatal("want failure")
	}
	var removed bool
	for _, c := range dr.Calls()[before:] {
		j := strings.Join(c.Args, " ")
		if c.Name == "setpriv" && strings.Contains(j, "/usr/bin/mv -T") {
			t.Fatal("current must not be switched after a failed build")
		}
		if c.Name == "setpriv" && strings.Contains(j, "/usr/bin/rm -rf -- "+env.Cfg.SitesRoot+"/app.example.com/releases/2") {
			removed = true
		}
		if strings.Contains(j, "artisan migrate") {
			t.Fatal("steps after the failure must not run")
		}
	}
	if !removed {
		t.Error("failed release not cleaned up")
	}
	if h := loadHistory(env, "app.example.com"); h[len(h)-1].Status != "failed" {
		t.Errorf("history: %+v", h)
	}
}

func TestDeploySymfonySteps(t *testing.T) {
	env := deployEnv(t, "symfony")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"composer.json", "importmap.php", "config/packages/doctrine_migrations.yaml"}, "")
	before := len(dr.Calls())
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); err != nil {
		t.Fatal(err)
	}
	var cmds []string
	for _, c := range dr.Calls()[before:] {
		if c.Name == "systemd-run" {
			j := strings.Join(c.Args, " ")
			cmds = append(cmds, j[strings.Index(j, " -- ")+4:])
		}
	}
	all := strings.Join(cmds, "\n")
	for _, want := range []string{"bin/console doctrine:migrations:migrate --no-interaction", "bin/console asset-map:compile", "bin/console cache:warmup"} {
		if !strings.Contains(all, want) {
			t.Errorf("missing %q in\n%s", want, all)
		}
	}
	if strings.Contains(all, "artisan") {
		t.Error("artisan on a Symfony site")
	}
}

func TestOneDeployAtATime(t *testing.T) {
	env := deployEnv(t, "php")
	if !beginDeploy("app.example.com") {
		t.Fatal("first begin")
	}
	defer endDeploy("app.example.com")
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); code(err) != protocol.CodeConflict {
		t.Errorf("concurrent deploy: %v", err)
	}
	if _, err := call(t, env, siteDelete, map[string]string{"domain": "app.example.com", "confirm": "app.example.com"}); code(err) != protocol.CodeConflict {
		t.Errorf("delete during deploy: %v", err)
	}
	if _, err := call(t, env, siteSetVersion, map[string]string{"domain": "app.example.com", "version": "8.3"}); code(err) != protocol.CodeConflict {
		t.Errorf("version switch during deploy: %v", err)
	}
	if _, err := call(t, env, deployRollback, map[string]string{"domain": "app.example.com"}); code(err) != protocol.CodeConflict {
		t.Errorf("rollback during deploy: %v", err)
	}
}

func TestDeleteRemovesDeployHistory(t *testing.T) {
	env := deployEnv(t, "php")
	env.Exec.(*executor.DryRun).Responder = fakeRepo(nil, "")
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, siteDelete, map[string]string{"domain": "app.example.com", "confirm": "app.example.com"}); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(historyPath(env, "app.example.com")); !os.IsNotExist(err) {
		t.Error("deploy history kept after delete")
	}
	if logs, _ := filepath.Glob(filepath.Join(env.Cfg.DeployLogDir, "app.example.com-*.log")); len(logs) != 0 {
		t.Errorf("deploy logs kept: %v", logs)
	}
	if deployInProgress("app.example.com") {
		t.Error("claim leaked")
	}
}

func TestListReleasesOrder(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "r.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "r.example.com")
	for _, r := range []string{"20261107T120000Z", "20261106T090000Z"} {
		_ = os.MkdirAll(filepath.Join(l.Home, "releases", r), 0o755)
	}
	if got := listReleases(l); !slices.Equal(got, []string{"initial", "20261106T090000Z", "20261107T120000Z"}) {
		t.Errorf("order: %v", got)
	}
}

func TestEnvSet(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "e.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, envSet, map[string]string{"domain": "e.example.com", "content": "A=1\x00"}); code(err) != protocol.CodeInvalidParams {
		t.Error("NUL accepted")
	}
	before := len(dr.Calls())
	if _, err := call(t, env, envSet, map[string]string{"domain": "e.example.com", "content": "APP_KEY=base64:x"}); err != nil {
		t.Fatal(err)
	}
	var written string
	for _, c := range dr.Calls()[before:] {
		if c.Name == "setpriv" && c.Args[0] == "--reuid=web_e_example_com" && strings.Contains(strings.Join(c.Args, " "), "/usr/bin/tee") {
			written = c.Stdin
		}
	}
	if written != "APP_KEY=base64:x\n" {
		t.Errorf("written %q", written)
	}
}

func TestDeleteKeepsOtherSitesDeployLogs(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.DeployLogDir = t.TempDir()
	for _, f := range []string{"a.com-20261107T100000Z.log", "a.com-x.com-20261107T100000Z.log"} {
		if err := os.WriteFile(filepath.Join(env.Cfg.DeployLogDir, f), nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	removeDeployLogs(env, "a.com")
	if _, err := os.Stat(filepath.Join(env.Cfg.DeployLogDir, "a.com-20261107T100000Z.log")); !os.IsNotExist(err) {
		t.Error("own log kept")
	}
	if _, err := os.Stat(filepath.Join(env.Cfg.DeployLogDir, "a.com-x.com-20261107T100000Z.log")); err != nil {
		t.Error("deleting a.com removed a log of a.com-x.com")
	}
}

func TestOpcacheProduction(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "o.example.com", "framework": "laravel", "php_version": "8.3"}); err != nil {
		t.Fatal(err)
	}
	pool := filepath.Join(strings.ReplaceAll(env.Cfg.FPMPoolDir, "{version}", "8.3"), "web_o_example_com.conf")
	if strings.Contains(read(t, pool), "validate_timestamps") {
		t.Fatal("default must keep revalidation")
	}
	before := len(dr.Calls())
	if _, err := call(t, env, siteOpcache, map[string]any{"domain": "o.example.com", "production": true}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(read(t, pool), "php_admin_flag[opcache.validate_timestamps] = off") {
		t.Fatal("production flag missing")
	}
	var validated bool
	for _, c := range dr.Calls()[before:] {
		if c.String() == "php-fpm8.3 -t" {
			validated = true
		}
	}
	if !validated {
		t.Error("pool not validated before reload")
	}
	// Survives a PHP version switch.
	if _, err := call(t, env, siteSetVersion, map[string]string{"domain": "o.example.com", "version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	pool84 := filepath.Join(strings.ReplaceAll(env.Cfg.FPMPoolDir, "{version}", "8.4"), "web_o_example_com.conf")
	if !strings.Contains(read(t, pool84), "validate_timestamps] = off") {
		t.Error("flag lost on version switch")
	}
	if _, err := call(t, env, siteSwitchMode, map[string]string{"domain": "o.example.com", "mode": "worker", "framework": "laravel"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, siteOpcache, map[string]any{"domain": "o.example.com", "production": false}); code(err) != protocol.CodeInvalidParams {
		t.Errorf("worker site: %v", err)
	}
}

func TestDeployTagAndCommit(t *testing.T) {
	env := deployEnv(t, "laravel")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"artisan"}, "")
	out, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com", "ref": "v1.2.3"})
	if err != nil {
		t.Fatal(err)
	}
	if rec := out.(deployRecord); rec.Ref != "v1.2.3" || rec.Source != "git" {
		t.Fatalf("record: %+v", rec)
	}
	clonedTag := false
	for _, c := range dr.Calls() {
		if c.Name == "systemd-run" && strings.Contains(strings.Join(c.Args, " "), "clone --depth=1 --single-branch --branch v1.2.3 --") {
			clonedTag = true
		}
	}
	if !clonedTag {
		t.Error("tag not cloned")
	}
	before := len(dr.Calls())
	sha := "0123456789abcdef0123456789abcdef01234567"
	_, _ = call(t, env, deployRun, map[string]string{"domain": "app.example.com", "ref": sha})
	fetched := false
	for _, c := range dr.Calls()[before:] {
		if strings.Contains(strings.Join(c.Args, " "), "fetch --depth=1 origin "+sha) {
			fetched = true
		}
	}
	if !fetched {
		t.Error("commit not fetched")
	}
	for _, bad := range []string{"--upload-pack=x", "a..b", "-x", "v1 2"} {
		if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com", "ref": bad}); code(err) != protocol.CodeInvalidParams {
			t.Errorf("ref %q: %v", bad, err)
		}
	}
}

func TestDeployArtifactSkipsTheBuild(t *testing.T) {
	env := deployEnv(t, "laravel")
	env.Cfg.ArtifactDir = t.TempDir()
	var gz bytes.Buffer
	zw := gzip.NewWriter(&gz)
	_, _ = zw.Write([]byte("tar-bytes"))
	_ = zw.Close()
	if err := os.WriteFile(filepath.Join(env.Cfg.ArtifactDir, "build-1.tar.gz"), gz.Bytes(), 0o600); err != nil {
		t.Fatal(err)
	}
	dr := env.Exec.(*executor.DryRun)
	before := len(dr.Calls())
	out, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com", "artifact": "build-1.tar.gz", "commit": "abc1234"})
	if err != nil {
		t.Fatal(err)
	}
	if rec := out.(deployRecord); rec.Source != "artifact" || rec.Commit != "abc1234" {
		t.Fatalf("record: %+v", rec)
	}
	for _, c := range dr.Calls()[before:] {
		j := strings.Join(c.Args, " ")
		cmd := j
		if i := strings.Index(j, " -- "); i >= 0 {
			cmd = j[i+4:]
		}
		if strings.Contains(cmd, "git clone") || strings.Contains(cmd, "/usr/bin/composer") || strings.Contains(cmd, "/npm ") {
			t.Errorf("artifact deploy must not fetch or build: %s", j)
		}
		if c.Name == "setpriv" && strings.Contains(j, "/usr/bin/tar") {
			if c.Args[0] != "--reuid=web_app_example_com" || c.Stdin != "tar-bytes" {
				t.Errorf("tar must run as the site user reading stdin: %v", c)
			}
		}
	}
	if _, err := os.Stat(filepath.Join(env.Cfg.ArtifactDir, "build-1.tar.gz")); !os.IsNotExist(err) {
		t.Error("artifact not removed after the deploy")
	}
	if err := os.Symlink("/etc/passwd", filepath.Join(env.Cfg.ArtifactDir, "evil.tar.gz")); err != nil {
		t.Fatal(err)
	}
	if out, _ := call(t, env, deployRun, map[string]string{"domain": "app.example.com", "artifact": "evil.tar.gz"}); out != nil && out.(deployRecord).Status == "success" {
		t.Error("a symlinked artifact must be refused")
	}
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com", "artifact": "../x.tar.gz"}); code(err) != protocol.CodeInvalidParams {
		t.Errorf("path in artifact name: %v", err)
	}
}

func TestCapReader(t *testing.T) {
	c := &capReader{r: strings.NewReader("0123456789"), left: 5}
	b, err := io.ReadAll(c)
	if err == nil || !c.exceeded || len(b) > 6 {
		t.Fatalf("read %q, err %v, exceeded %v", b, err, c.exceeded)
	}
	c = &capReader{r: strings.NewReader("01234"), left: 5}
	if b, err := io.ReadAll(c); err != nil || string(b) != "01234" || c.exceeded {
		t.Fatalf("exact size: %q %v", b, err)
	}
}

func TestPlaceholderDir(t *testing.T) {
	root := t.TempDir()
	mk := func(rel string, files ...string) string {
		dir := filepath.Join(root, rel)
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
		for _, f := range files {
			if err := os.WriteFile(filepath.Join(dir, f), []byte("*\n"), 0o644); err != nil {
				t.Fatal(err)
			}
		}
		return dir
	}
	if !placeholderDir(mk("a", ".gitignore")) || !placeholderDir(mk("empty")) {
		t.Error("a folder with only .gitignore (or nothing) is a placeholder")
	}
	if placeholderDir(mk("b", ".gitignore", "logo.png")) {
		t.Error("a folder with real files is not")
	}
	if err := os.Symlink(filepath.Join(root, "a"), filepath.Join(root, "link")); err != nil {
		t.Fatal(err)
	}
	if placeholderDir(filepath.Join(root, "link")) || placeholderDir(filepath.Join(root, "missing")) {
		t.Error("a link or a missing path is not")
	}
}

// A file the repository keeps in storage/ (a logo in storage/app/public) went
// with the release's folder when shared/storage replaced it.
func TestDeployLaravelSeedsSharedStorageFromTheRepository(t *testing.T) {
	env := deployEnv(t, "laravel")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"composer.json", "artisan", "storage/app/public/logo/image.png"}, "")
	before := len(dr.Calls())
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); err != nil {
		t.Fatal(err)
	}
	shared := filepath.Join(env.Cfg.SitesRoot, "app.example.com", "shared", "storage")
	var copied, linked int
	for i, c := range dr.Calls()[before:] {
		j := strings.Join(c.Args, " ")
		if c.Name == "setpriv" && strings.Contains(j, "/usr/bin/cp -R --update=none -- ") && strings.HasSuffix(j, "/storage/. "+shared+"/") {
			copied = i + 1
		}
		if c.Name == "setpriv" && strings.Contains(j, "/usr/bin/ln -s -- "+shared+" ") {
			linked = i + 1
		}
	}
	if copied == 0 || linked == 0 || copied > linked {
		t.Fatalf("copied at %d, linked at %d: storage/ must be copied into shared/ (never overwriting) before the link", copied, linked)
	}
}

func TestDeployLaravelWithoutStorageInTheRepositoryCopiesNothing(t *testing.T) {
	env := deployEnv(t, "laravel")
	dr := env.Exec.(*executor.DryRun)
	dr.Responder = fakeRepo([]string{"composer.json", "artisan"}, "")
	before := len(dr.Calls())
	if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); err != nil {
		t.Fatal(err)
	}
	for _, c := range dr.Calls()[before:] {
		if strings.Contains(strings.Join(c.Args, " "), "/usr/bin/cp -R --update=none") {
			t.Fatalf("copied a storage/ the repository does not have: %s", c)
		}
	}
}

// A site without a package cache: every step gets an empty private folder,
// what earlier deploys left is deleted and Composer's credentials are not.
func TestDeployWithoutPackageCache(t *testing.T) {
	for _, off := range []bool{false, true} {
		env := deployEnv(t, "laravel")
		if _, err := call(t, env, deployConfigure, map[string]any{"domain": "app.example.com", "repo": "git@github.com:acme/app.git", "branch": "main",
			"assets": true, "keep": 5, "no_package_cache": off}); err != nil {
			t.Fatal(err)
		}
		dr := env.Exec.(*executor.DryRun)
		dr.Responder = fakeRepo([]string{"composer.json", "package.json", "package-lock.json", "artisan"}, "")
		before := len(dr.Calls())
		if _, err := call(t, env, deployRun, map[string]string{"domain": "app.example.com"}); err != nil {
			t.Fatal(err)
		}
		tmp := env.Cfg.SitesRoot + "/app.example.com/tmp"
		deleted := false
		for _, c := range dr.Calls()[before:] {
			a := strings.Join(c.Args, " ")
			if strings.Contains(a, "/usr/bin/rm -rf -- "+tmp) {
				deleted = true
				if !strings.HasSuffix(a, "-- "+tmp+"/composer/cache "+tmp+"/npm "+tmp+"/uv") {
					t.Errorf("deleted: %s", a)
				}
			}
			if c.Name != "systemd-run" {
				continue
			}
			if !strings.Contains(a, "--setenv=COMPOSER_HOME="+tmp+"/composer ") {
				t.Errorf("step without Composer's credentials: %s", a)
			}
			for _, v := range []string{"COMPOSER_CACHE_DIR=/var/tmp/composer", "npm_config_cache=/var/tmp/npm", "UV_CACHE_DIR=/var/tmp/uv"} {
				if strings.Contains(a, "--setenv="+v+" ") != off {
					t.Errorf("off=%v, %s: %s", off, v, a)
				}
			}
			if strings.Contains(a, "npm_config_cache="+tmp+"/npm ") == off {
				t.Errorf("off=%v: %s", off, a)
			}
		}
		if deleted != off {
			t.Errorf("off=%v: old cache deleted: %v", off, deleted)
		}
	}
}

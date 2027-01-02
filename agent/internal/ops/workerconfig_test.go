package ops

import (
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// deployedSite: a site with a deployed release "r1" and the workers' entries.
func deployedSite(t *testing.T, env *Env, domain, framework string, extra map[string]string) siteLayout {
	t.Helper()
	p := map[string]string{"domain": domain, "framework": framework}
	for k, v := range extra {
		p[k] = v
	}
	if _, err := call(t, env, siteCreate, p); err != nil {
		t.Fatal(err)
	}
	_, l, err := loadSite(env, domain)
	if err != nil {
		t.Fatal(err)
	}
	rel := filepath.Join(l.Home, "releases", "r1")
	if err := os.MkdirAll(filepath.Join(rel, "bin"), 0o755); err != nil {
		t.Fatal(err)
	}
	for _, f := range []string{"artisan", "bin/console"} {
		_ = os.WriteFile(filepath.Join(rel, f), nil, 0o644)
	}
	_ = os.Remove(filepath.Join(l.Home, "current"))
	if err := os.Symlink("releases/r1", filepath.Join(l.Home, "current")); err != nil {
		t.Fatal(err)
	}
	return l
}

func unitText(t *testing.T, env *Env, name string) string {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(env.Cfg.SystemdDir, name))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func callsAfter(dr *executor.DryRun, n int) string {
	var out []string
	for _, c := range dr.Calls()[n:] {
		out = append(out, c.String())
	}
	return strings.Join(out, "\n")
}

func TestQueueWorkerWithItsQueuesProcessesAndLimits(t *testing.T) {
	env, dr := testEnv(t)
	l := deployedSite(t, env, "q.example.com", "laravel", map[string]string{"php_version": "8.4"})
	out, err := call(t, env, workerCreate, map[string]any{"domain": "q.example.com", "worker": "queue", "queues": []string{"high", "default"}, "processes": 3, "memory_mb": 512, "timeout": 300})
	if err != nil {
		t.Fatal(err)
	}
	if out.(map[string]any)["started"] != true {
		t.Error("started")
	}
	for _, name := range []string{"queue", "queue_2", "queue_3"} {
		u := unitText(t, env, "wspanel-web_q_example_com-"+name+"@.service")
		for _, want := range []string{"--queue=high,default", "--memory=512 ", "--timeout=300", "--tries=3"} {
			if !strings.Contains(u, want) {
				t.Errorf("%s lacks %s:\n%s", name, want, u)
			}
		}
		if strings.Count(u, "--memory") != 1 {
			t.Errorf("a flag is replaced, not repeated:\n%s", u)
		}
	}
	if got := siteWorkerTypes(env, l.User); !slices.Equal(got, []string{"queue", "queue_2", "queue_3"}) {
		t.Fatalf("processes: %v", got)
	}

	// Fewer processes and the defaults again: the rest goes, the first is told to finish.
	n := len(dr.Calls())
	if _, err := call(t, env, workerSet, map[string]any{"domain": "q.example.com", "worker": "queue", "processes": 1}); err != nil {
		t.Fatal(err)
	}
	if got := siteWorkerTypes(env, l.User); !slices.Equal(got, []string{"queue"}) {
		t.Errorf("after one process: %v", got)
	}
	if u := unitText(t, env, "wspanel-web_q_example_com-queue@.service"); !strings.Contains(u, "--memory=256") || strings.Contains(u, "--queue=") {
		t.Errorf("defaults:\n%s", u)
	}
	log := callsAfter(dr, n)
	if !strings.Contains(log, "systemctl kill --kill-whom=main --signal=SIGTERM wspanel-web_q_example_com-queue@r1.service") || strings.Contains(log, "restart --no-block wspanel-web_q_example_com-queue@") {
		t.Errorf("a consumer finishes its job and comes back with the new settings:\n%s", log)
	}
	if st, _, _ := loadSite(env, "q.example.com"); st.Workers != nil {
		t.Errorf("defaults are not kept: %v", st.Workers)
	}
}

func TestTheWorkersOptionsArePerFramework(t *testing.T) {
	l := siteLayout{Framework: "symfony", Workers: map[string]workerOptions{"messenger": {Queues: []string{"high", "low"}, MemoryMB: 128, Timeout: 600, Processes: 2}}}
	spec, ok := workerSpecOf(l, "messenger_2")
	if got := strings.Join(spec.Args, " "); !ok || got != "bin/console messenger:consume high low --time-limit=600 --memory-limit=128M" {
		t.Errorf("messenger: %v %s", ok, got)
	}
	if _, ok := workerSpecOf(l, "messenger_3"); ok {
		t.Error("over the number of processes")
	}
	l = siteLayout{Framework: "django", Workers: map[string]workerOptions{"celery": {Queues: []string{"mail"}, MemoryMB: 200, Timeout: 90, Processes: 4}}}
	spec, _ = workerSpecOf(l, "celery")
	if got := strings.Join(spec.Args, " "); !strings.Contains(got, "--concurrency=4 --queues=mail --max-memory-per-child=204800 --time-limit=90") {
		t.Errorf("celery: %s", got)
	}
	if got := strings.Join(workerSpecs["django"]["celery"].Args, " "); !strings.Contains(got, "{concurrency}") {
		t.Errorf("the whitelist itself must not change: %s", got)
	}
}

func TestACustomWorkerRunsTheOperatorsCommandInTheSandbox(t *testing.T) {
	env, dr := testEnv(t)
	l := deployedSite(t, env, "c.example.com", "laravel", map[string]string{"php_version": "8.4"})
	cmd := `php artisan mqtt:listen --topic="a/%i" --host=$MQTT_HOST && echo \done`
	if _, err := call(t, env, workerCreate, map[string]any{"domain": "c.example.com", "worker": "custom_mqtt", "command": cmd, "processes": 2, "stop_timeout": 45}); err != nil {
		t.Fatal(err)
	}
	u := unitText(t, env, "wspanel-web_c_example_com-custom_mqtt@.service")
	for _, want := range []string{
		`ExecStart=/bin/bash -c "c=$$(echo \"$$WSPANEL_COMMAND\" | /usr/bin/base64 -d) && unset WSPANEL_COMMAND && exec /bin/bash -c \"$$c\""`,
		"EnvironmentFile=" + workerCommandFile(env, l.User, "custom_mqtt") + "\n",
		"User=web_c_example_com\n", "WorkingDirectory=" + l.Home + "/releases/%i\n", "TimeoutStopSec=45\n", "NoNewPrivileges=yes", "ProtectSystem=strict",
		denyFixedPorts, "CapabilityBoundingSet=\n", "Environment=PATH=" + l.ToolsPath + "\n",
	} {
		if !strings.Contains(u, want) {
			t.Errorf("missing %q in:\n%s", want, u)
		}
	}
	// The command itself is in no file another user reads, and bash gets it whole.
	if strings.Contains(u, "mqtt:listen") {
		t.Errorf("the command is in the unit:\n%s", u)
	}
	file := workerCommandFile(env, l.User, "custom_mqtt")
	if fi, err := os.Stat(file); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("the command's file: %v %v", fi, err)
	}
	b, _ := os.ReadFile(file)
	run := exec.Command("/bin/bash", "-c", strings.Replace(runWorkerCommand, "exec /bin/bash -c", "printf %s", 1))
	run.Env = []string{strings.TrimSpace(string(b)), "PATH=/usr/bin:/bin"}
	if got, err := run.Output(); err != nil || string(got) != cmd {
		t.Errorf("bash gets %q (%v)", got, err)
	}
	if got := siteWorkerTypes(env, l.User); !slices.Equal(got, []string{"custom_mqtt", "custom_mqtt_2"}) {
		t.Errorf("processes: %v", got)
	}

	// A deploy swaps it: whether two may run at once, only its author knows.
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "systemctl" && c.Args[0] == "list-units" && strings.Contains(c.String(), "custom_mqtt@") {
			return executor.Result{Stdout: "wspanel-web_c_example_com-custom_mqtt@r0.service loaded active running x\n"}, nil
		}
		return executor.Result{}, nil
	}
	n := len(dr.Calls())
	_, l, _ = loadSite(env, "c.example.com")
	rotateWorkers(t.Context(), env, l, func(string, ...any) {})
	log := callsAfter(dr, n)
	stop, start := strings.Index(log, "systemctl stop wspanel-web_c_example_com-custom_mqtt@r0.service"), strings.Index(log, "systemctl enable --now wspanel-web_c_example_com-custom_mqtt@r1.service")
	if stop < 0 || start < 0 || stop > start {
		t.Errorf("old stops, then new starts:\n%s", log)
	}
	dr.Responder = nil

	out, err := call(t, env, workerList, map[string]any{"domain": "c.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	if w := out.(map[string]any)["workers"].([]workerView); len(w) != 1 || w[0].Worker != "custom_mqtt" || w[0].Command != cmd || w[0].Processes != 2 {
		t.Errorf("list: %+v", w)
	}
	if _, err := call(t, env, workerDelete, map[string]any{"domain": "c.example.com", "worker": "custom_mqtt"}); err != nil {
		t.Fatal(err)
	}
	if got := siteWorkerTypes(env, l.User); len(got) != 0 {
		t.Errorf("left: %v", got)
	}
	if fileIn(filepath.Dir(file), filepath.Base(file)) {
		t.Error("the command stays behind")
	}
	if st, _, _ := loadSite(env, "c.example.com"); st.Workers != nil {
		t.Errorf("left in the state: %v", st.Workers)
	}
}

func TestACustomWorkerOnANodeSiteWaitsForTheFirstDeploy(t *testing.T) {
	env, _ := testEnv(t)
	bin := filepath.Join(env.Cfg.NodeDir, "v22.12.0", "installation", "bin")
	if err := os.MkdirAll(bin, 0o755); err != nil {
		t.Fatal(err)
	}
	_ = os.WriteFile(filepath.Join(bin, "node"), nil, 0o755)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "n.example.com", "framework": "nuxt", "mode": "node", "node_version": "22"}); err != nil {
		t.Fatal(err)
	}
	out, err := call(t, env, workerCreate, map[string]any{"domain": "n.example.com", "worker": "custom_jobs", "command": "node worker.js"})
	if err != nil {
		t.Fatal(err)
	}
	if out.(map[string]any)["started"] != false {
		t.Error("nothing is deployed yet")
	}
	if u := unitText(t, env, "wspanel-web_n_example_com-custom_jobs@.service"); !strings.Contains(u, "Environment=NODE_ENV=production\n") {
		t.Errorf("unit:\n%s", u)
	}
}

func TestBadWorkerSettingsAreRefused(t *testing.T) {
	env, _ := testEnv(t)
	deployedSite(t, env, "b.example.com", "laravel", map[string]string{"php_version": "8.4"})
	for _, bad := range []map[string]any{
		{"worker": "queue", "queues": []string{"a b"}},
		{"worker": "queue", "queues": []string{"--daemon"}},
		{"worker": "queue", "queues": []string{"a", "a"}},
		{"worker": "queue", "processes": 21},
		{"worker": "queue", "command": "id"},
		{"worker": "scheduler", "processes": 2},
		{"worker": "scheduler", "memory_mb": 64},
		{"worker": "custom_a"},
		{"worker": "custom_a", "command": "a\nExecStart=+/bin/sh"},
		{"worker": "custom_a", "command": "x", "stop_timeout": 3600},
		{"worker": "custom_a", "command": "x", "queues": []string{"q"}},
		{"worker": "custom_A", "command": "x"},
		{"worker": "custom_a-b", "command": "x"},
		{"worker": "custom_a_2", "command": "x"},
		{"worker": "queue_2"},
	} {
		bad["domain"] = "b.example.com"
		if _, err := call(t, env, workerCreate, bad); code(err) != "invalid_params" {
			t.Errorf("%v must be refused: %v", bad, err)
		}
	}
	if _, err := call(t, env, workerSet, map[string]any{"domain": "b.example.com", "worker": "queue", "processes": 2}); code(err) != "not_found" {
		t.Errorf("a worker the site does not have: %v", err)
	}
}

// A site whose user starts with this one's keeps its workers to itself.
func TestWorkersOfASimilarlyNamedSiteAreNotThisOnes(t *testing.T) {
	env, _ := testEnv(t)
	_ = os.MkdirAll(env.Cfg.SystemdDir, 0o755)
	for _, n := range []string{"wspanel-web_a_com-custom_x@.service", "wspanel-web_a_com-custom_x-queue@.service", "wspanel-web_a_com-cron-1.service",
		"wspanel-web_a_com-app.service", "wspanel-web_a_com-valkey.service", "wspanel-web_a_com-horizon.service", "wspanel-web_a_com-queue_1@.service"} {
		_ = os.WriteFile(filepath.Join(env.Cfg.SystemdDir, n), nil, 0o644)
	}
	if got := installedWorkers(env.Cfg, "web_a_com"); !slices.Equal(got, []string{"horizon", "custom_x"}) {
		t.Errorf("web_a_com: %v", got)
	}
	if got := installedWorkers(env.Cfg, "web_a_com-custom_x"); !slices.Equal(got, []string{"queue"}) {
		t.Errorf("web_a_com-custom_x: %v", got)
	}
}

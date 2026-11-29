package ops

import (
	"encoding/json"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

func TestRuntimeInventory(t *testing.T) {
	env, dr := testEnv(t)
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "dpkg-query" {
			return executor.Result{Stdout: "openjdk-25-jre-headless\t25.0.1+8-1\tinstalled\nopenjdk-21-jre-headless\t21.0.9+10-1\tinstalled\nopenjdk-17-jre-headless\t17.0.1\tconfig-files\n" +
				"mariadb-server\t1:11.8.3-0+deb13u1\tinstalled\npostgresql-17\t17.6-0+deb13u1\tinstalled\npostgresql-9\t9.6\tinstalled\nvalkey-server\t8.1.1+dfsg1-3\tinstalled\n"}, nil
		}
		return executor.Result{}, nil
	}
	out, err := call(t, env, runtimeInventory, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(out)
	got := string(b)
	for _, want := range []string{`"java":["21","25"]`, `"mariadb":"11.8.3"`, `"postgresql":"17.6"`, `"valkey":"8.1.1"`, `"php":["8.3","8.4"]`, `"node":["22","24"]`} {
		if !strings.Contains(got, want) {
			t.Errorf("missing %s in %s", want, got)
		}
	}
	if strings.Contains(got, "redis") || strings.Contains(got, "mongodb") || strings.Contains(got, `"17"]`) {
		t.Errorf("what is not installed is listed: %s", got)
	}
}

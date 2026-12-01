package ops

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestTrafficWindowCountsOnlyItsOwnMinutes(t *testing.T) {
	env, _ := testEnv(t)
	env.Cfg.AccessLogDir = t.TempDir()
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "w.example.com", "framework": "php", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	var b strings.Builder
	line := func(ts float64, uri string, status int, sec float64) {
		fmt.Fprintf(&b, `{"ts":%f,"request":{"uri":%q},"duration":%g,"status":%d}`+"\n", ts, uri, sec, status)
	}
	base := 1794100000.0
	line(base-100, "/", 200, 0.05) // before the window
	line(base+10, "/", 200, 0.05)
	line(base+20, "/report", 500, 2.5)
	line(base+30, "/app.css", 200, 0.001) // static
	line(base+700, "/", 200, 0.05)        // after it
	if err := os.WriteFile(filepath.Join(env.Cfg.AccessLogDir, "w.example.com.log"), []byte(b.String()), 0o644); err != nil {
		t.Fatal(err)
	}
	out, err := call(t, env, siteTrafficWindow, map[string]any{"domain": "w.example.com", "from": base, "to": base + 600})
	if err != nil {
		t.Fatal(err)
	}
	w := out.(windowStats)
	if w.Requests != 3 || w.S5xx != 1 || w.Pages != 2 || w.PagesMs != 2550 || w.Latency[latencyBucket(2500)] != 1 {
		t.Fatalf("%+v", w)
	}
	if _, err := call(t, env, siteTrafficWindow, map[string]any{"domain": "w.example.com", "from": base, "to": base}); err == nil {
		t.Fatal("an empty window accepted")
	}
}

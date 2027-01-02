package ops

import (
	"bytes"
	"compress/zlib"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"

	"wspanel/agent/internal/executor"
)

func TestDebianVersionsAreOrderedAsDpkgDoes(t *testing.T) {
	for _, c := range []struct {
		a, b string
		want int
	}{
		{"1.0-1", "1.0-1", 0}, {"1.0-1", "1.0-2", -1}, {"1.10-1", "1.9-1", 1}, {"1:0.1", "2.0", 1}, {"1.0~rc1-1", "1.0-1", -1},
		{"1.0-1+deb13u1", "1.0-1", 1}, {"3.5.1-1+deb13u1", "3.5.1-1+deb13u2", -1}, {"1.0a", "1.0", 1}, {"1.0+b", "1.0a", 1},
		{"0.9.007", "0.9.7", 0}, {"2.41-12", "2.41-12~deb12", 1}, {"1.2.3", "1.2", 1}, {"1.0-1", "1.0", 1}, {"a-b-1", "a-b-2", -1},
	} {
		sign := func(n int) int {
			switch {
			case n < 0:
				return -1
			case n > 0:
				return 1
			}
			return 0
		}
		if got := sign(compareDebian(c.a, c.b)); got != c.want {
			t.Errorf("%s ? %s: %d, want %d", c.a, c.b, got, c.want)
		}
		if got := sign(compareDebian(c.b, c.a)); got != -c.want {
			t.Errorf("%s ? %s: %d, want %d", c.b, c.a, got, -c.want)
		}
	}
}

func TestVulnerablePackagesAreFound(t *testing.T) {
	env, run := testEnv(t)
	list := "VERSION 1\n" +
		"CVE-2026-1000,,Hole in openssl, with a comma\nCVE-2026-1001,,Fixed long ago\nCVE-2026-1002,,Minor, no update\nCVE-2026-1003,,Used in attacks, no update\nCVE-2026-1004,,Of a package not here\n\n" +
		"openssl,0,SHRF,3.6.0-1,3.5.1-1+deb13u2\nopenssl,1,S   ,3.0.0-1,\nopenssl,2,SL  ,,\nsudo,3,SM  ,,\nnginx,4,SHRF,9,\n\nopenssl,openssl libssl3t64\n"
	kev, fail := `{"vulnerabilities":[{"cveID":"CVE-2026-1003"},{"cveID":"junk"}]}`, false
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/kev" {
			if fail {
				w.WriteHeader(http.StatusForbidden)
				return
			}
			_, _ = w.Write([]byte(kev))
			return
		}
		if r.URL.Path != "/trixie" {
			t.Errorf("asked for %s", r.URL.Path)
		}
		var b bytes.Buffer
		z := zlib.NewWriter(&b)
		_, _ = z.Write([]byte(list))
		_ = z.Close()
		_, _ = w.Write(b.Bytes())
	}))
	defer srv.Close()
	oldT, oldK, oldOS := trackerURL, kevURL, osRelease
	t.Cleanup(func() { trackerURL, kevURL, osRelease = oldT, oldK, oldOS })
	trackerURL = func(c string) string { return srv.URL + "/" + c }
	kevURL, osRelease = srv.URL+"/kev", filepath.Join(t.TempDir(), "os-release")
	version := "3.5.1-1+deb13u1"
	run.Responder = func(c executor.Call) (executor.Result, error) {
		return executor.Result{Stdout: "openssl\tii \topenssl\t" + version + "\nlibssl3t64\tii \topenssl\t" + version + "\nsudo\thi \tsudo\t1.9.16-3\nnginx\trc \tnginx\t1.0\n"}, nil
	}
	ask := func() vulnReport {
		t.Helper()
		out, err := call(t, env, sysVulnerabilities, map[string]any{})
		if err != nil {
			t.Fatal(err)
		}
		return out.(vulnReport)
	}

	_ = os.WriteFile(osRelease, []byte("ID=ubuntu\nVERSION_CODENAME=noble\n"), 0o600)
	if r := ask(); r.Supported {
		t.Error("only Debian's list is known")
	}
	_ = os.WriteFile(osRelease, []byte("ID=debian\nVERSION_CODENAME=trixie\n"), 0o600)
	r := ask()
	if len(r.Packages) != 2 || r.Unfixed != 1 || !r.KEV || r.Packages[0].Source != "sudo" || !r.Packages[0].Findings[0].Exploits || r.Packages[0].Findings[0].Fixed {
		t.Fatalf("%+v", r)
	}
	if p := r.Packages[1]; p.Source != "openssl" || len(p.Packages) != 2 || len(p.Findings) != 1 || p.Findings[0].ID != "CVE-2026-1000" || p.Findings[0].Urgency != "high" || !p.Findings[0].Remote || !p.Findings[0].Fixed || p.Findings[0].Summary != "Hole in openssl, with a comma" {
		t.Errorf("%+v", p)
	}

	// The update is in, and CISA does not answer: its last list is used.
	version, fail = "3.5.1-1+deb13u2", true
	if r := ask(); len(r.Packages) != 1 || r.Packages[0].Source != "sudo" || !r.KEV {
		t.Errorf("after the update: %+v", r)
	}
	list = "<html>"
	if _, err := call(t, env, sysVulnerabilities, map[string]any{}); err == nil {
		t.Error("a list of another format passes for no vulnerabilities")
	}
}

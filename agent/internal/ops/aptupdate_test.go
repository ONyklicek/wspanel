package ops

import (
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// aptFake fails apt-get update while it reads the WSPanel source, as apt does
// for a suite the repository has not published yet.
type aptFake struct {
	calls [][]string
	parts []string // the source parts each retry read
	fail  bool     // fail the retry too
}

func (f *aptFake) Run(ctx context.Context, name string, args ...string) (executor.Result, error) {
	return f.RunIO(ctx, nil, nil, name, args...)
}

func (f *aptFake) RunLog(ctx context.Context, _ io.Writer, name string, args ...string) (executor.Result, error) {
	return f.RunIO(ctx, nil, nil, name, args...)
}

func (f *aptFake) RunIO(_ context.Context, _ io.Reader, _ io.Writer, name string, args ...string) (executor.Result, error) {
	f.calls = append(f.calls, append([]string{name}, args...))
	for _, a := range args {
		if dir, ok := strings.CutPrefix(a, "Dir::Etc::SourceParts="); ok {
			entries, _ := os.ReadDir(dir)
			for _, e := range entries {
				f.parts = append(f.parts, e.Name())
			}
			if f.fail {
				return executor.Result{}, errors.New("exit status 100: sury down too")
			}
			return executor.Result{}, nil
		}
	}
	return executor.Result{}, errors.New("exit status 100: E: The repository 'https://onyklicek.github.io/wspanel/apt 1.20 Release' does not have a Release file.")
}

func aptSources(t *testing.T, names ...string) {
	t.Helper()
	dir := t.TempDir()
	for _, n := range names {
		if err := os.WriteFile(filepath.Join(dir, n), []byte("Types: deb\n"), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	old := aptSourcesDir
	aptSourcesDir = dir
	t.Cleanup(func() { aptSourcesDir = old })
}

func TestAptUpdateRetriesWithoutTheWSPanelRepository(t *testing.T) {
	aptSources(t, "wspanel.sources", "php.sources", "debian.sources")
	f := &aptFake{}
	env, _ := testEnv(t)
	env.Exec = f

	if err := aptUpdate(context.Background(), env); err != nil {
		t.Fatalf("aptUpdate: %v", err)
	}
	if len(f.calls) != 2 || !strings.Contains(strings.Join(f.calls[1], " "), "APT::Get::List-Cleanup=0") {
		t.Fatalf("calls: %v (want a retry that keeps the lists apt has)", f.calls)
	}
	if strings.Join(f.parts, ",") != "debian.sources,php.sources" {
		t.Errorf("the retry read %v, want every source but wspanel.sources", f.parts)
	}
	if _, err := os.Stat(filepath.Join(aptSourcesDir, "wspanel.sources")); err != nil {
		t.Errorf("the WSPanel source must stay where it is: %v", err)
	}
}

func TestAptUpdateFailsWhenTheRetryFailsToo(t *testing.T) {
	aptSources(t, "wspanel.sources", "php.sources")
	env, _ := testEnv(t)
	env.Exec = &aptFake{fail: true}

	err := aptUpdate(context.Background(), env)
	if err == nil || !strings.Contains(err.Error(), "without the WSPanel repository") {
		t.Fatalf("err = %v, want both failures", err)
	}
}

func TestAptUpdateWithoutAWSPanelSourceDoesNotRetry(t *testing.T) {
	aptSources(t, "php.sources")
	f := &aptFake{}
	env, _ := testEnv(t)
	env.Exec = f

	if err := aptUpdate(context.Background(), env); err == nil || len(f.calls) != 1 {
		t.Fatalf("err = %v, calls = %v: another source's failure is apt's answer", err, f.calls)
	}
}

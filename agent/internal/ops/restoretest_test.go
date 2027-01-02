package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestTheNewestBackupIsTriedBesideTheSite(t *testing.T) {
	env, dr, home := backupEnv(t)
	if _, err := call(t, env, siteRestoreTest, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}}); code(err) != protocol.CodeNotFound {
		t.Fatalf("without a backup: %v", err)
	}
	out, err := call(t, env, siteBackup, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}})
	if err != nil {
		t.Fatal(err)
	}
	info := out.(backupInfo)

	inner := dr.Responder
	var sql []string
	fail := ""
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "mariadb" {
			sql = append(sql, c.Stdin)
			if fail != "" && strings.Contains(c.Stdin, fail) {
				return executor.Result{}, os.ErrInvalid
			}
			if strings.Contains(c.Stdin, "COUNT(*)") {
				return executor.Result{Stdout: "12\n"}, nil
			}
		}
		return inner(c)
	}
	out, err = call(t, env, siteRestoreTest, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}})
	if err != nil {
		t.Fatal(err)
	}
	res := out.(restoreTestResult)
	if res.Backup != info.File || res.Files < 3 || res.Size == 0 || len(res.Databases) != 1 || res.Databases[0].Tables != 12 {
		t.Errorf("%+v", res)
	}
	all := strings.Join(sql, "\n")
	if !strings.Contains(all, "CREATE DATABASE `"+restoreTestDB+"`") || !strings.Contains(all, "DROP DATABASE IF EXISTS `"+restoreTestDB+"`") || strings.Contains(all, "DATABASE `app`") {
		t.Errorf("sql: %s", all)
	}
	gone := func() {
		t.Helper()
		if _, err := os.Stat(filepath.Join(home, restoreTestFolder)); !os.IsNotExist(err) {
			t.Error("the files stayed")
		}
		if restoreTestRunning(env) {
			t.Error("the mark stayed")
		}
		if left, _ := filepath.Glob(filepath.Join(env.Cfg.BackupDir, "sites", ".restore-test-*")); len(left) > 0 {
			t.Errorf("left: %v", left)
		}
	}
	gone()

	// The archive names a database that is not the site's: its server is not asked.
	sql = nil
	out, err = call(t, env, siteRestoreTest, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "other"}}})
	if err != nil || len(sql) != 0 || len(out.(restoreTestResult).Databases) != 0 || len(out.(restoreTestResult).Skipped) != 1 {
		t.Errorf("%v %+v %v", err, out, sql)
	}

	// A dump the server refuses.
	fail = "CREATE TABLE posts"
	if _, err := call(t, env, siteRestoreTest, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}}); err == nil || !strings.Contains(err.Error(), "restore of database app failed") {
		t.Errorf("a broken dump: %v", err)
	}
	gone()
	fail = ""

	// A damaged archive.
	b, _ := os.ReadFile(info.Path)
	if err := os.WriteFile(info.Path, b[:len(b)-6], 0o640); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, siteRestoreTest, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}}); err == nil {
		t.Error("a backup cut short passed")
	}
	gone()
}

func TestADatabaseThatIsNotOfATestIsNeverDropped(t *testing.T) {
	env, dr, _ := backupEnv(t)
	if _, err := call(t, env, siteBackup, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}}); err != nil {
		t.Fatal(err)
	}
	inner := dr.Responder
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "mariadb" {
			if strings.Contains(c.Stdin, "DROP") {
				t.Errorf("dropped: %s", c.Stdin)
			}
			return executor.Result{Stdout: restoreTestDB + "\t100\n"}, nil
		}
		return inner(c)
	}
	if _, err := call(t, env, siteRestoreTest, map[string]any{"domain": "app.example.com", "databases": []dbRef{{Engine: "mariadb", Name: "app"}}}); code(err) != protocol.CodeConflict {
		t.Errorf("%v", err)
	}
}

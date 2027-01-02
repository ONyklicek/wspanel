package audit

import (
	"encoding/json"
	"strings"
	"testing"
)

func TestRedact(t *testing.T) {
	out := string(Redact("env.set", json.RawMessage(`{"domain":"a.com","content":"DB_PASSWORD=hunter2\n"}`)))
	if strings.Contains(out, "hunter2") || !strings.Contains(out, `"domain":"a.com"`) || !strings.Contains(out, "<redacted 20 bytes sha256:") {
		t.Fatalf("env.set: %s", out)
	}
	if out := string(Redact("db.access", json.RawMessage(`{"token":"abc","name":"shop"}`))); strings.Contains(out, `"abc"`) {
		t.Fatalf("token kept: %s", out)
	}
	in := json.RawMessage(`{"domain":"a.com"}`)
	if string(Redact("site.create", in)) != string(in) {
		t.Fatal("non-sensitive params changed")
	}
}

func TestACustomWorkersCommandAndSharedValuesAreRedacted(t *testing.T) {
	for _, op := range []string{"worker.create", "worker.set"} {
		out := string(Redact(op, json.RawMessage(`{"domain":"a.cz","worker":"custom_x","command":"bin/run --topic=SECRET"}`)))
		if strings.Contains(out, "SECRET") || !strings.Contains(out, `"worker":"custom_x"`) {
			t.Fatalf("not redacted: %s", out)
		}
	}
	if out := string(Redact("env.shared_set", json.RawMessage(`{"name":"API","value":"SECRET"}`))); strings.Contains(out, "SECRET") {
		t.Fatalf("not redacted: %s", out)
	}
}

func TestSiteTLSKeyIsRedacted(t *testing.T) {
	out := string(Redact("site.tls", json.RawMessage(`{"domain":"a.cz","mode":"custom","cert":"-----BEGIN CERTIFICATE-----","key":"-----BEGIN PRIVATE KEY-----SECRET"}`)))
	if strings.Contains(out, "SECRET") || strings.Contains(out, "BEGIN") || !strings.Contains(out, `"domain":"a.cz"`) {
		t.Fatalf("not redacted: %s", out)
	}
}

func TestEditedFileContentIsRedacted(t *testing.T) {
	out := string(Redact("site.files", json.RawMessage(`{"domain":"a.cz","action":"write","path":"shared/.env","content":"DB_PASSWORD=SECRET"}`)))
	if strings.Contains(out, "SECRET") || !strings.Contains(out, `"path":"shared/.env"`) {
		t.Fatalf("not redacted: %s", out)
	}
}

func TestOffsiteSecretIsRedacted(t *testing.T) {
	out := string(Redact("offsite.set", json.RawMessage(`{"bucket":"b","access_key":"AK","secret_key":"very-secret"}`)))
	if strings.Contains(out, "very-secret") || !strings.Contains(out, `"bucket":"b"`) {
		t.Fatal(out)
	}
}

func TestGameSecretsAreRedacted(t *testing.T) {
	for op, params := range map[string]string{
		"game.files":                 `{"game":1,"action":"write","path":"data/server.properties","content":"rcon.password=HUNTER2"}`,
		"game.factorio_set_settings": `{"id":2,"values":{"max_players":8},"secrets":{"token":"HUNTER2","game_password":"HUNTER2"}}`,
		"game.sftp":                  `{"id":3,"enabled":true,"password_mode":"set","password":"HUNTER2"}`,
	} {
		if out := string(Redact(op, json.RawMessage(params))); strings.Contains(out, "HUNTER2") {
			t.Errorf("%s keeps a secret: %s", op, out)
		}
	}
}

func TestKVConsoleKeepsOnlyTheCommand(t *testing.T) {
	out := string(Redact("kv.exec", json.RawMessage(`{"domain":"a.cz","db":0,"line":"SET api:token s3cr3t-value"}`)))
	if strings.Contains(out, "s3cr3t") || strings.Contains(out, "api:token") || !strings.Contains(out, `"line":"SET <redacted 23 bytes sha256:`) {
		t.Fatalf("console line: %s", out)
	}
	for _, line := range []string{`SET\tapi:token\ts3cr3t`, `SET\napi:token s3cr3t`, `\"SET\" api:token s3cr3t`, `SET'api:token' s3cr3t`} {
		if out := string(Redact("kv.exec", json.RawMessage(`{"line":"`+line+`"}`))); strings.Contains(out, "s3cr3t") || strings.Contains(out, "api:token") {
			t.Fatalf("any separator: %s", out)
		}
	}
	if out := string(Redact("kv.exec", json.RawMessage(`{"line":"PING"}`))); out != `{"line":"PING"}` {
		t.Fatalf("a command without arguments stays: %s", out)
	}
	if out := string(Redact("kv.edit", json.RawMessage(`{"op":"srem","field":"tok-123"}`))); strings.Contains(out, "tok-123") {
		t.Fatalf("a member is the app's data: %s", out)
	}
}

func TestSecretsAreRedactedByNameAtAnyDepth(t *testing.T) {
	for op, params := range map[string]string{
		"site.edge":             `{"domain":"a.cz","auth_user":"jan","auth_password":"HUNTER2","auth_bcrypt":"HUNTER2"}`,
		"mail.mailbox.external": `{"domain":"a.cz","fetch":{"host":"imap.a.cz","password":"HUNTER2"},"relay":{"password":"HUNTER2"}}`,
		"some.list":             `{"domain":"a.cz","items":[{"name":"x","api_token":"HUNTER2"}]}`,
		"mirror.join":           `{"domain":"a.cz","code":"HUNTER2"}`,
		"mirror.restore":        `{"domain":"a.cz","recovery_key":"HUNTER2"}`,
	} {
		out := string(Redact(op, json.RawMessage(params)))
		if strings.Contains(out, "HUNTER2") || !strings.Contains(out, `"domain":"a.cz"`) {
			t.Errorf("%s: %s", op, out)
		}
	}
	// Switches and numbers stay readable.
	in := `{"redirects":[{"code":301,"from":"/a"}],"password_mode":"keep","token_required":true}`
	if out := string(Redact("site.edge", json.RawMessage(in))); out != in {
		t.Errorf("changed: %s", out)
	}
}

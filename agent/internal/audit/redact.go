package audit

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"strings"
)

// sensitive lists params that must never reach the audit log in clear: the
// whole env file (passwords, keys) and anything named like a secret.
var sensitive = map[string]map[string]bool{
	"env.set":                    {"content": true},
	"site.tls":                   {"key": true, "cert": true}, // private key; the chain is just bulky
	"site.files":                 {"content": true},           // edited files (.env, configs) may hold secrets
	"env.vars_set":               {"secrets": true},           // Prostředí's secrets
	"env.shared_set":             {"value": true},             // a value shared by more sites
	"worker.create":              {"command": true},           // a custom worker's command line may carry a token
	"worker.set":                 {"command": true},
	"game.files":                 {"content": true},                                           // a game's configs (server.properties holds RCON's password)
	"game.factorio_set_settings": {"secrets": true},                                           // the factorio.com token, the game password
	"game.set_options":           {"secrets": true},                                           // a native game's secret settings (a server token, the game password)
	"offsite.set":                {"secret_key": true, "signing_key": true},                   // storage credentials, backup signing key
	"mail.mailbox.password":      {"current_password": true},                                  // the mailbox's own, proving the change
	"kv.edit":                    {"value": true, "old": true, "fields": true, "field": true}, // the app's data (sessions, tokens, members)
	"*":                          {"key": true, "code": true},                                 // and what secretName says
}

// secretName tells a parameter that holds a secret by its name, at any depth.
func secretName(k string) bool {
	k = strings.ToLower(k)
	if strings.HasSuffix(k, "_mode") {
		return false
	}
	for _, part := range []string{"password", "passwd", "secret", "token", "bcrypt", "private_key", "recovery", "passphrase", "credential"} {
		if strings.Contains(k, part) {
			return true
		}
	}
	return false
}

func mark(v any) string {
	s := fmt.Sprint(v)
	sum := sha256.Sum256([]byte(s))
	return fmt.Sprintf("<redacted %d bytes sha256:%s>", len(s), hex.EncodeToString(sum[:])[:12])
}

// redactIn replaces the secrets in v, however deep they are.
func redactIn(op string, v any, top bool) (changed bool) {
	switch t := v.(type) {
	case map[string]any:
		for k, child := range t {
			named := sensitive["*"][k] || top && sensitive[op][k]
			switch child.(type) {
			case bool, nil, float64: // a switch or a number named like a secret is none
				named = named && top && sensitive[op][k]
			default:
				named = named || secretName(k)
			}
			if named {
				t[k] = mark(child)
				changed = true
			} else if redactIn(op, child, false) {
				changed = true
			}
		}
	case []any:
		for _, child := range t {
			if redactIn(op, child, false) {
				changed = true
			}
		}
	}
	return changed
}

// Redact replaces sensitive values with their length and a short hash, so
// the log still shows that (and roughly what) changed without the secret.
func Redact(op string, params json.RawMessage) json.RawMessage {
	if len(params) == 0 {
		return params
	}
	var m map[string]any
	if json.Unmarshal(params, &m) != nil {
		return json.RawMessage(`"<unparsable params>"`)
	}
	changed := false
	// A console line: the command stays (what was done), its arguments are
	// the app's data and may hold a token.
	if line, ok := m["line"].(string); ok && op == "kv.exec" {
		// The name is only the leading run of letters, digits and dots, so
		// a tab, a quote or any other separator the console's tokenizer
		// accepts cannot carry an argument into the log.
		trimmed := strings.TrimSpace(line)
		end := strings.IndexFunc(trimmed, func(r rune) bool {
			return !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '.' || r == '_' || r == '-')
		})
		if end >= 0 {
			name, args := trimmed[:end], trimmed[end:]
			sum := sha256.Sum256([]byte(args))
			m["line"] = fmt.Sprintf("%s <redacted %d bytes sha256:%s>", name, len(args), hex.EncodeToString(sum[:])[:12])
			changed = true
		}
	}
	if redactIn(op, m, true) {
		changed = true
	}
	if !changed {
		return params
	}
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false) // keep "<redacted …>" readable in the log
	_ = enc.Encode(m)
	return bytes.TrimSpace(buf.Bytes())
}

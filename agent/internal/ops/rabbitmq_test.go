package ops

import (
	"crypto/sha256"
	"encoding/base64"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

func TestASiteGetsItsOwnRabbitMQVirtualHost(t *testing.T) {
	env, dr := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "q.example.com", "framework": "symfony", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "q.example.com")
	var stdin []string
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "rabbitmqctl" {
			stdin = append(stdin, strings.Join(c.Args, " ")+" <<"+c.Stdin)
		}
		return executor.Result{}, nil
	}
	if _, err := call(t, env, siteRabbitMQ, map[string]any{"domain": "q.example.com", "enabled": true, "max_queues": -1}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("negative limit accepted")
	}
	out, err := call(t, env, siteRabbitMQ, map[string]any{"domain": "q.example.com", "enabled": true, "max_connections": 20, "max_queues": 50})
	if err != nil {
		t.Fatal(err)
	}
	if out.(map[string]any)["vhost"] != l.User {
		t.Fatal("vhost")
	}
	all := strings.Join(stdin, "\n")
	for _, want := range []string{"-q add_vhost " + l.User, "-q add_user " + l.User + " ", "-q set_permissions -p " + l.User + " " + l.User + " .* .* .*", `set_vhost_limits -p ` + l.User + ` {"max-connections":20,"max-queues":50}`} {
		if !strings.Contains(all, want) {
			t.Errorf("missing %q in\n%s", want, all)
		}
	}
	for _, c := range dr.Calls() {
		if c.Name == "rabbitmqctl" && strings.Contains(c.String(), "add_user") && (len(c.Args) != 5 || c.Args[4] != "--pre-hashed-password") {
			t.Fatalf("the password on the command line: %s", c.String())
		}
	}
	var envFile string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" && strings.Contains(c.String(), "tee") {
			envFile = c.Stdin
		}
	}
	if !strings.Contains(envFile, `RABBITMQ_VHOST="`+l.User) || !strings.Contains(envFile, `RABBITMQ_DSN="amqp://`+l.User+":") {
		t.Fatalf(".env:\n%s", envFile)
	}
	if _, err := call(t, env, siteRabbitMQ, map[string]any{"domain": "q.example.com", "enabled": false}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "delete_vhost "+l.User) {
		t.Fatal("vhost kept")
	}
}

func TestRabbitPasswordHashIsRabbitMQs(t *testing.T) {
	h := rabbitPasswordHash("secret")
	raw, err := base64.StdEncoding.DecodeString(h)
	if err != nil || len(raw) != 36 {
		t.Fatalf("%q", h)
	}
	sum := sha256.Sum256(append(append([]byte{}, raw[:4]...), "secret"...))
	if string(raw[4:]) != string(sum[:]) {
		t.Fatal("not salt || sha256(salt || password)")
	}
}

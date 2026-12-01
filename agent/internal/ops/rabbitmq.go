package ops

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"net/url"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// RabbitMQ: one broker on 127.0.0.1 (Server → Moduly), and per site a
// virtual host of its own with a user of its own that may use only that
// virtual host, with limits on its connections and queues: what hosting
// panels give an account. The site's credentials go straight into its env
// file and never leave the agent.

const rabbitHost, rabbitPort = "127.0.0.1", 5672

type rabbitConfig struct {
	MaxConnections int `json:"max_connections,omitempty"`
	MaxQueues      int `json:"max_queues,omitempty"`
}

func rabbitInstalled(env *Env) bool {
	return env.Cfg.DryRun || fsx.Exists("/usr/sbin/rabbitmqctl")
}

// rabbitName: the site's virtual host and user (its system user's name).
func rabbitName(l siteLayout) string { return l.User }

func rabbitctl(ctx context.Context, env *Env, stdin string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, 60*time.Second)
	defer cancel()
	var out strings.Builder
	_, err := env.Exec.RunIO(ctx, strings.NewReader(stdin), &out, "rabbitmqctl", append([]string{"-q"}, args...)...)
	return out.String(), err
}

// rabbitHas: whether a list (list_vhosts, list_users) names it.
func rabbitHas(ctx context.Context, env *Env, list, name string) bool {
	out, err := rabbitctl(ctx, env, "", list, "--no-table-headers")
	if err != nil {
		return false
	}
	for _, line := range strings.Split(out, "\n") {
		if f := strings.Fields(line); len(f) > 0 && f[0] == name {
			return true
		}
	}
	return false
}

// rabbitPasswordHash: RabbitMQ's default hash (rabbit_password_hashing_sha256):
// base64(salt || sha256(salt || password)) with a 4-byte salt.
func rabbitPasswordHash(password string) string {
	salt := make([]byte, 4)
	_, _ = rand.Read(salt)
	sum := sha256.Sum256(append(append([]byte{}, salt...), password...))
	return base64.StdEncoding.EncodeToString(append(salt, sum[:]...))
}

func rabbitInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if _, err := runModuleScript(ctx, env, "rabbitmq-setup", "install"); err != nil {
		return nil, err
	}
	return map[string]any{"installed": true}, nil
}

func rabbitUninstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	var using []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.RabbitMQ != nil {
			using = append(using, st.Domain)
		}
	}
	if len(using) > 0 {
		return nil, protocol.Conflict("RabbitMQ is used by " + strings.Join(using, ", ") + ": switch it off there first")
	}
	if _, err := runModuleScript(ctx, env, "rabbitmq-setup", "--remove"); err != nil {
		return nil, err
	}
	return map[string]any{"installed": false}, nil
}

// rabbitEnv: what the site's app reads, per framework. Symfony Messenger and
// any amqp:// client take the DSN; Laravel's RabbitMQ queue driver
// (vladimir-yuldashev/laravel-queue-rabbitmq) the RABBITMQ_* keys.
func rabbitEnv(name, password string) ([]string, map[string]string) {
	dsn := "amqp://" + url.UserPassword(name, password).String() + "@" + rabbitHost + ":" + strconv.Itoa(rabbitPort) + "/" + url.PathEscape(name)
	keys := []string{"RABBITMQ_HOST", "RABBITMQ_PORT", "RABBITMQ_USER", "RABBITMQ_PASSWORD", "RABBITMQ_VHOST", "RABBITMQ_DSN"}
	return keys, map[string]string{"RABBITMQ_HOST": rabbitHost, "RABBITMQ_PORT": strconv.Itoa(rabbitPort), "RABBITMQ_USER": name,
		"RABBITMQ_PASSWORD": password, "RABBITMQ_VHOST": name, "RABBITMQ_DSN": dsn}
}

// siteRabbitMQ (site.rabbitmq): the site's virtual host on or off.
func siteRabbitMQ(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain         string `json:"domain"`
		Enabled        bool   `json:"enabled"`
		MaxConnections int    `json:"max_connections"`
		MaxQueues      int    `json:"max_queues"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.MaxConnections < 0 || p.MaxConnections > 10000 || p.MaxQueues < 0 || p.MaxQueues > 100000 {
		return nil, protocol.Invalid("max_connections: 0-10000, max_queues: 0-100000")
	}
	if !rabbitInstalled(env) {
		return nil, protocol.Conflict("RabbitMQ is not installed (Server → Moduly)")
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	name := rabbitName(l)
	if !p.Enabled {
		_, _ = rabbitctl(ctx, env, "", "delete_user", name)
		_, _ = rabbitctl(ctx, env, "", "delete_vhost", name)
		st.RabbitMQ = nil
		if err := saveSiteState(env, st); err != nil {
			return nil, err
		}
		return map[string]any{"domain": p.Domain, "enabled": false}, nil
	}
	if !rabbitHas(ctx, env, "list_vhosts", name) {
		if _, err := rabbitctl(ctx, env, "", "add_vhost", name); err != nil {
			return nil, fmt.Errorf("creating the virtual host: %w", err)
		}
	}
	password := randomToken(32)
	// Only its salted hash goes on the command line (rabbitmqctl reads no
	// password from stdin); a 32-character random password is out of reach
	// of any guessing from it.
	if rabbitHas(ctx, env, "list_users", name) {
		if _, err := rabbitctl(ctx, env, "", "delete_user", name); err != nil {
			return nil, err
		}
	}
	if _, err := rabbitctl(ctx, env, "", "add_user", name, rabbitPasswordHash(password), "--pre-hashed-password"); err != nil {
		return nil, fmt.Errorf("setting the site's RabbitMQ user: %w", err)
	}
	if _, err := rabbitctl(ctx, env, "", "set_permissions", "-p", name, name, ".*", ".*", ".*"); err != nil {
		return nil, err
	}
	limits := map[string]int{}
	if p.MaxConnections > 0 {
		limits["max-connections"] = p.MaxConnections
	}
	if p.MaxQueues > 0 {
		limits["max-queues"] = p.MaxQueues
	}
	if len(limits) > 0 {
		b, _ := json.Marshal(limits)
		if _, err := rabbitctl(ctx, env, "", "set_vhost_limits", "-p", name, string(b)); err != nil {
			return nil, err
		}
	} else {
		_, _ = rabbitctl(ctx, env, "", "clear_vhost_limits", "-p", name)
	}
	if path := envFilePath(l); path != "" {
		keys, values := rabbitEnv(name, password)
		old, err := readSiteFile(ctx, env, l, path)
		if err != nil {
			return nil, err
		}
		if err := writeSiteFile(ctx, env, l, path, mergeEnvSection(old, keys, values, "RabbitMQ (WSPanel)")); err != nil {
			return nil, err
		}
		refreshAppConfig(ctx, env, l)
	}
	st.RabbitMQ = &rabbitConfig{MaxConnections: p.MaxConnections, MaxQueues: p.MaxQueues}
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "enabled": true, "vhost": name, "user": name, "host": rabbitHost, "port": rabbitPort}, nil
}

// siteRabbitStatus (site.rabbitmq_status): the site's queues.
func siteRabbitStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if st.RabbitMQ == nil {
		return map[string]any{"enabled": false, "queues": []any{}}, nil
	}
	out, err := rabbitctl(ctx, env, "", "list_queues", "-p", rabbitName(l), "--no-table-headers", "name", "messages", "messages_unacknowledged", "consumers", "memory")
	if err != nil {
		return nil, err
	}
	queues := []map[string]any{}
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		if len(f) != 5 {
			continue
		}
		n := func(s string) int64 { v, _ := strconv.ParseInt(s, 10, 64); return v }
		queues = append(queues, map[string]any{"name": f[0], "messages": n(f[1]), "unacked": n(f[2]), "consumers": n(f[3]), "memory": n(f[4])})
	}
	return map[string]any{"enabled": true, "vhost": rabbitName(l), "max_connections": st.RabbitMQ.MaxConnections, "max_queues": st.RabbitMQ.MaxQueues, "queues": queues}, nil
}

// removeSiteRabbitMQ: a deleted site's virtual host and user go with it.
func removeSiteRabbitMQ(ctx context.Context, env *Env, l siteLayout) {
	if !rabbitInstalled(env) || !rabbitHas(ctx, env, "list_vhosts", rabbitName(l)) {
		return
	}
	_, _ = rabbitctl(ctx, env, "", "delete_user", rabbitName(l))
	_, _ = rabbitctl(ctx, env, "", "delete_vhost", rabbitName(l))
}

// rabbitStatus (rabbitmq.status): installed, running, and how many sites use it.
func rabbitStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if !rabbitInstalled(env) {
		return map[string]any{"installed": false}, nil
	}
	sites := 0
	for _, st := range allSiteStates(env.Cfg) {
		if st.RabbitMQ != nil {
			sites++
		}
	}
	version := ""
	if out, err := rabbitctl(ctx, env, "", "version"); err == nil {
		version = strings.TrimSpace(out)
	}
	_, err := env.Exec.Run(ctx, "systemctl", "is-active", "--quiet", "rabbitmq-server.service")
	return map[string]any{"installed": true, "running": err == nil, "version": version, "sites": sites}, nil
}

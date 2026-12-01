package ops

import (
	"context"
	"encoding/json"
	"regexp"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// MSSQL: sites connect to a SQL Server elsewhere (Windows, Azure SQL) through
// the PHP drivers sqlsrv / pdo_sqlsrv on Microsoft's ODBC driver. The panel
// can check that this server reaches one and signs in.

var (
	mssqlHostRe = regexp.MustCompile(`^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$|^\[?[0-9A-Fa-f:.]{2,45}\]?$`)
	mssqlNameRe = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_.@\\-]{0,127}$`)
)

func mssqlTest(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Host     string `json:"host"`
		Port     int    `json:"port"`
		User     string `json:"user"`
		Password string `json:"password"`
		Database string `json:"database"`
		Encrypt  string `json:"encrypt"` // strict | yes | no
		Trust    bool   `json:"trust_certificate"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !mssqlHostRe.MatchString(p.Host) {
		return nil, protocol.Invalid("host: a host name or an IP address")
	}
	if p.Port == 0 {
		p.Port = 1433
	}
	if p.Port < 1 || p.Port > 65535 {
		return nil, protocol.Invalid("port: 1-65535")
	}
	if p.Database == "" {
		p.Database = "master"
	}
	if !mssqlNameRe.MatchString(p.User) || !mssqlNameRe.MatchString(p.Database) {
		return nil, protocol.Invalid("user and database: letters, digits and _ . @ \\ -")
	}
	if p.Password == "" || len(p.Password) > 128 || strings.ContainsAny(p.Password, "\r\n\x00") {
		return nil, protocol.Invalid("password: 1-128 characters on one line")
	}
	if err := validate.OneOf("encrypt", p.Encrypt, []string{"strict", "yes", "no"}); err != nil {
		return nil, err
	}
	args := []string{"test", strings.Trim(p.Host, "[]"), strconv.Itoa(p.Port), p.User, p.Database, p.Encrypt}
	if p.Trust {
		args = append(args, "trust")
	}
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	res, err := env.Exec.RunIO(ctx, strings.NewReader(p.Password+"\n"), nil, "mssql-odbc", args...)
	if err != nil {
		msg := strings.TrimSpace(res.Stdout + "\n" + res.Stderr)
		if msg == "" {
			msg = err.Error()
		}
		return map[string]any{"ok": false, "error": tail(msg, 1000)}, nil
	}
	return map[string]any{"ok": true, "version": strings.TrimSpace(strings.SplitN(strings.TrimSpace(res.Stdout), "\n", 2)[0])}, nil
}

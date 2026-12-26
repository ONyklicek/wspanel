---
description: "WSPanel's Go agent: packages, the socket protocol, asynchronous jobs, audit, configuration and running commands."
---

# Agent (Go)

`panel-agent` is WSPanel's only process with root privileges. The panel talks
to it over a Unix socket and may call only named operations from a fixed list.
The agent is written in Go 1.25 and uses **only the standard library**
(`agent/go.mod` has no dependencies).

## Packages

| Package | Role |
|---|---|
| `cmd/panel-agent` | the daemon, one-shot modes for timers and the installer, the binary allowlist (`binaries()`) |
| `cmd/wspanel` | CLI over the panel's REST API (not over the socket) |
| `cmd/dev-fake-s3` | a fake S3 for the e2e test, never installed |
| `internal/server` | socket, caller check, lock, asynchronous jobs, audit |
| `internal/protocol` | request and response format, error codes |
| `internal/ops` | every operation (`Registry()`), configuration templates, the mirror |
| `internal/executor` | running commands: `Real` and `DryRun` |
| `internal/fsx` | atomic file writes with exact mode and owner |
| `internal/validate` | validators for domains, database names, users and groups |
| `internal/config` | `agent.json`: defaults and strict loading |
| `internal/audit` | the audit log and redaction of secrets |
| `internal/peercred` | the caller's UID via `SO_PEERCRED` (Linux) |
| `internal/fileop` | the file manager as the site user (`-fileop`) |
| `internal/s3`, `internal/ftp` | clients for off-site backups |

## Socket protocol

The socket `/run/panel-agent.sock` has mode `0660 root:panel`. Each connection
carries **one request and one response**, each a single line of JSON (at most
1 MiB).

```json
{"op": "site.enable", "params": {"domain": "example.com"}}
```

The optional request field `actor` says who asked the panel for the operation. It
is for the audit log only: the panel claims it, and it grants nothing.

```json
{"ok": true, "output": {"domain": "example.com", "enabled": true, "changed": true}, "job_id": null}
```

```json
{"ok": false, "error": {"code": "conflict", "message": "a deploy of example.com is running"}, "job_id": null}
```

| Error code | Meaning |
|---|---|
| `bad_request` | the request cannot be read or is not valid JSON |
| `unknown_op` | the operation is not in the registry |
| `invalid_params` | an unknown key or an invalid parameter value |
| `conflict` | the operation cannot run now (a deploy is running, the node is a mirror standby…) |
| `not_found` | the site, database or other object does not exist |
| `forbidden` | the caller's UID is not in `allowed_users` |
| `op_failed` | any other failure while running |

### Timeouts and concurrency

| What | Limit |
|---|---|
| reading the request | 10 s |
| synchronous operation | 5 min |
| asynchronous job | 3 h |
| one external command (default) | 2 min |

Each connection gets its own goroutine. Operations marked `Mutating` run one at
a time under a single global lock. Long jobs (deployment, restore, creating a
game server) are registered as non-mutating and take the lock (`Env.Mutate`)
only for their short privileged steps. Concurrency on one site is guarded by
`claimSite()`: a deploy and deleting or switching the mode of a site exclude
each other.

### Asynchronous jobs

Operations in the `asyncOps` map (`internal/ops/ops.go`) answer at once:

```json
{"ok": true, "output": {"job_id": "3f9c0a1b2c3d4e5f", "status": "running"}, "job_id": "3f9c0a1b2c3d4e5f"}
```

`job.status` with the parameter `id` returns
`{id, op, status: running|done|failed, output, error, started, finished}`.
Jobs live only in the agent's memory, for 24 hours after they finish; restarting
the agent forgets them. The socket does not stream. The panel reads the progress
of long operations from log operations (`deploy.log`, `site.exec_output`).

### Audit

Every operation is written as a line of JSON to `/var/log/panel-agent/audit.log`
(0600, rotated monthly by logrotate, 24 kept):

```json
{"ts":"2026-11-29T10:14:03Z","op":"db.create","params":{"name":"shop","password":"<redacted 24 bytes sha256:9a1f0c2b7e44>"},"peer_uid":998,"ok":true,"duration_ms":412,"dry_run":false}
```

The keys `password`, `secret`, `token`, `key` and `private_key` are always
redacted, others per operation (`internal/audit/redact.go`). Asynchronous
operations are written when they finish. The panel reads the log with the
`audit.tail` operation.

## Configuration

`/etc/panel-agent/agent.json` (0600) is written by the installer. It is loaded
over `Defaults()` with `DisallowUnknownFields`: a misspelt key stops the agent
from starting. The placeholder `{version}` in paths is replaced by `ForVersion`
(PHP versions).

| Key | Default | Meaning |
|---|---|---|
| `socket` | `/run/panel-agent.sock` | socket path |
| `socket_group` | `panel` | socket group |
| `allowed_users` | `["panel"]` | who may call it (root always) |
| `audit_log` | `/var/log/panel-agent/audit.log` | the audit log |
| `state_dir` | `/var/lib/panel-agent` | site state, mirror, PKI |
| `sites_root` | `/srv/sites` | site homes |
| `php_versions`, `db_engines` | per installation | available PHP versions and database engines |
| `protected_ports` | `[22, 80, 443]` | ports the firewall never blocks |
| `dry_run` | `false` | commands are only logged |

The full list (about 120 keys) is the `Config` struct in
`internal/config/config.go`.

## Command-line modes

Without a mode flag, `panel-agent` runs as the daemon. Other modes are used by
systemd timers, the installer and the administrator:

| Flag | Called by |
|---|---|
| `-backup engine/name -keep N`, `-site-backup <domain>`, `-mail-fetch all` | backup and mail fetching timers |
| `-server-backup-manifest`, `-server-restore`, `-server-restore-data` | server restore (key in `WSPANEL_RECOVERY_KEY`) |
| `-recovery-key`, `-import-recovery-key` | the administrator, as root only |
| `-python-install`, `-php-pin`, `-tune-db` | the installer |
| `-mirror-promote [-mirror-force]`, `-mirror-status`, `-mirror-vip <address\|off> [-mirror-vip-interface <interface>]` | the administrator (through the running agent) |
| `-mirror-pipe`, `-mirror-boot-gate`, `-fileop`, `-mount-bind`, `-probe-bind` | internal, called by the agent or systemd |
| `-version` | anyone |

## Running commands

`executor.Executor` has three methods: `Run`, `RunIO` (stdin and stdout as
streams) and `RunLog` (output interleaved into a log). `executor.Real`:

- runs only a name from the allowlist, which maps logical names to absolute
  paths (`binaries()`, about 75 entries),
- never uses a shell, and runs in the directory `/` with a fixed environment,
- caps captured output at 32 MiB per stream.

```go
res, err := env.Exec.Run(ctx, "systemctl", "reload", "panel-proxy")
```

To run as a site user, the command is wrapped in `setpriv`
(`userCreds` in `internal/ops/client.go`).

## Files and templates

- `fsx.WriteFile` writes atomically (temporary file, `fsync`, mode, owner,
  `rename`); `fsx.Within` checks that a path has not escaped its root.
- Configurations are generated from `text/template` templates in
  `internal/ops/templates/*.tmpl` with `missingkey=error`.
- Caddy blocks are written by `writeCaddyBlock`: write, validate, reload. On
  failure, the registered `undo` restores the previous file.

## Dry run

With `dry_run: true` the agent needs neither Linux nor root, `executor.DryRun`
only records calls and `fsx` skips `chown`. Tests use the same executor:

```go
env, dry := testEnv(t)
_, err := call(t, env, siteEnable, map[string]any{"domain": "example.com"})
// dry.Calls() returns every call with its name, arguments and stdin
```

See [Testing](/en/developers/testing#agent).

## Where next

- [Agent operations](/en/developers/agent-operations): an overview of the areas
  and how to add an operation.
- [Mirror internals](/en/developers/mirror-internals): high availability.
- [Security model](/en/developers/security-model).

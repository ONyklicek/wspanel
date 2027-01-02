---
description: "An overview of agent operations by area, and how to add one from the handler to the panel."
---

# Agent operations

The operation registry (`Registry()` in `agent/internal/ops/ops.go`) is the
complete list of what the panel may do on the server. It has about 270 entries
of the form `{name, mutating, handler}`. Operations are named `area.action`
(`site.create`, `db.backup`).

::: info An internal interface
Agent operations are not a public API. The panel and the agent are always
released together, so an operation may be renamed or changed as long as the
panel changes in the same commit. The public interface for integrations is the
[REST API](/en/reference/api).
:::

## Areas

| Area | Count | What it covers | Files in `internal/ops/` |
|---|---|---|---|
| `site.*` | 42 | creating and deleting a site, mode and version, PHP, edge and TLS, files, backup and restore, commands, limits, mounts, import, traffic | `site.go`, `siteops.go`, `backend.go`, `edge.go`, `files.go`, `sitebackup.go`, `siteexec.go`, `sitemount.go`, `import.go`, `traffic.go`, `staging.go` |
| `deploy.*` | 7 | deployment from Git and from an artefact, history, rollback | `deploy.go`, `zerodowntime.go` |
| `db.*` | 22 | shared databases, users, backups and schedules, remote access, dedicated instances, copies | `db.go`, `dbserver.go`, `dbinstance.go`, `dbaccess.go`, `dblinks.go`, `mongodb.go`, `engine.go` |
| `kv.*`, `valkey.*`, `redis.*` | 21 | Valkey and Redis for sites, the key browser, bulk operations, migration | `valkey.go`, `redis.go`, `kvbrowse.go`, `kvbulk.go`, `kvmigrate.go` |
| `mail.*` | 24 | outgoing mail and DKIM, mail hosting, mailboxes, aliases, filters, external mailboxes, the queue | `mail.go`, `mailhost.go`, `mailfetch.go` |
| `dns.*` | 9 | PowerDNS zones and records, secondary servers, DNSSEC | `dns.go`, `dnsextra.go` |
| `game.*`, `games.*` | 41 | game servers and the package catalogue | `games.go`, `gamenative.go`, `gamepkgs.go`, `gamecatalog.go`… |
| `mirror.*` | 18 | the mirror and high availability | `mirror*.go`, `windns.go` |
| `sys.*` | 32 | resources, metrics, updates, reboot, hostname, time, swap, disks, network, processes, SSH connections, logs | `system.go`, `sys.go`, `updates.go`, `syslog.go`, `procs*.go`, `sshsessions.go`, `updating.go`, `vulns.go` |
| `php.*`, `node.*`, `python.*` | – | installing and removing runtime versions, PHP settings | `phpversions.go`, `phpsettings.go`, `node.go`, `python.go` |
| `worker.*`, `cron.*`, `service.*` | – | workers, scheduled tasks, system services | `worker*.go`, `cron.go`, `service.go` |
| `fw.*`, `shield.*`, `fail2ban.*`, `ssl.*`, `ssh.set` | – | firewall, geoblocking, site protection, fail2ban, certificates, SSH | `firewall.go`, `geoblock.go`, `shield*.go`, `ssl.go`, `tls.go`, `ssh.go` |
| `offsite.*`, `server.backup*` | – | off-site backups (S3, FTP) and whole-server backup | `offsite*.go`, `serverbackup.go`, `serverrestore.go` |
| `env.*`, `client.*`, `panel.*`, `xhprof.*`, `pkg.*` | – | environment variables, client groups, the panel's address and upgrade, profiling, packages | `envfile.go`, `envvars.go`, `envrefs.go`, `envshared.go`, `client.go`, `access.go`, `upgrade.go`, `xhprof.go`, `packages.go` |

The `job.status` operation is handled by the server itself and is not in the
registry.

## Adding an operation

Example: an operation `site.set_note` that stores a note about a site in the
agent's state (a `Note` field would be added to `siteState` in `sitestate.go`).

### 1. Handler

In the area's file in `agent/internal/ops/`:

```go
// siteSetNote stores the administrator's note in the site's state.
func siteSetNote(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		Note   string `json:"note"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if len(p.Note) > 2000 {
		return nil, protocol.Invalid("note: at most 2000 bytes")
	}
	st, _, err := loadSite(env, p.Domain) // validates the domain
	if err != nil {
		return nil, err
	}
	st.Note = p.Note
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain}, nil
}
```

Rules:

- Parameters always through `decode()`, which rejects unknown keys.
- Every string that ends up in a path, a command or a configuration goes
  through a validator from `internal/validate` or a check of its own.
- Errors as `protocol.Invalid`, `protocol.Conflict`, `protocol.NotFound`;
  anything else comes back as `op_failed`.
- Commands only through `env.Exec` and only allowlisted binaries. A new binary
  goes into `binaries()` in `cmd/panel-agent/main.go`, with its absolute path
  and a comment saying what it may be used for.
- Files through `env.FS` (atomically, with owner and mode).
- A multi-step change can be rolled back: register compensations with `undo`.
- Add a secret parameter to the redaction in `internal/audit/redact.go`.

### 2. Registration

```go
{"site.set_note", true, siteSetNote},
```

`true` = mutating: the operation queues behind the other mutating ones. A long
operation also goes into `asyncOps`; it then returns a `job_id` and the panel
follows `job.status`.

### 3. Test

```go
func TestSiteSetNote(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]any{"domain": "example.com", "framework": "laravel", "php_version": "8.3"}); err != nil {
		t.Fatal(err)
	}

	if _, err := call(t, env, siteSetNote, map[string]any{"domain": "example.com", "note": "x"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, siteSetNote, map[string]any{"domain": "example.com", "extra": 1}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("unknown key accepted: %v", err)
	}
}
```

Test the rejected inputs too: an invalid domain, an unknown key, a path outside
the site. For operations that run commands, check `dry.Calls()`.

### 4. Calling it from the panel

A domain class in `panel/app/Actions/<Area>/` gets `AgentClient` in its
constructor:

```php
public function __construct(private readonly AgentClient $agent) {}

/** @throws AgentException */
public function setNote(Site $site, string $note): void
{
    $this->agent->call('site.set_note', ['domain' => $site->domain, 'note' => $note]);
}
```

Hand an asynchronous operation to `AgentTasks::start()`, which stores the
task, shows it in the top bar and calls the handler when it ends:

```php
$job = $this->agent->call('db.backup', ['engine' => $db->engine, 'name' => $db->name]);

return AgentTasks::start($job, 'db.backup', [
    'title' => __('Záloha databáze :name', ['name' => $db->name]),
    'done' => __('Záloha databáze :name hotová', ['name' => $db->name]),
], self::class.'@backupsChanged', $db);
```

### 5. End to end

If the operation changes the system in a way a unit test cannot cover
(systemd, the network, permissions), add a check to `dev/e2e.sh`.

## Game package operations

| Operation | Parameters | Response |
|---|---|---|
| `games.catalog` | – | `{"<game>": {"<flavor>": ["version", …]}, "games": {"<game>": {name, engine, proto, default_port, min_memory_mb, available, package, flavors}}}` |
| `games.packages` | `catalog` (bool, optional) | `{"packages": […], "problems": […], "catalog": […], "catalog_error": "…"}` |
| `games.package_install` | `id` | `{"installed": <package>}` |
| `games.package_upload` | `manifest` (the manifest's JSON as a string) | `{"installed": <package>}` |
| `games.package_remove` | `id` | `{"removed": "<id>"}` |
| `game.ports` | `id` | `{"ports": [{port, proto}], "refused": [{port, proto}]}`; `refused` are ports the system refused since the last start, read from the log |
| `game.set_ports` | `id`, `ports` (the whole list of `{port, proto}`) | rewrites the unit and the firewall; a running server can open a new port after its restart |
| `game.options` | `id` | options of a game with the `native` engine: `{"settings": […], "values": {…}, "secrets": {"<key>": true}}` |
| `game.set_options` | `id`, `values`, `secrets`, `clear`, `restart` | stores the options; empty secrets are kept, `clear` removes them |

`game.create` also stores the port's protocol in the server's state, so the
firewall stays right even if the package later disappears. A new game engine is
described in [Game engines](/en/developers/game-engines).

## Calling one by hand

On a server or in the dev container, as root:

```sh
php /opt/wspanel/dev/agent-call.php site.health '{"domain":"example.com"}'
```

The call goes into the audit log like any other.

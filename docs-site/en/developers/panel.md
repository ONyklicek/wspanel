---
description: "WSPanel's Laravel panel: directories, talking to the agent, long operations, permissions, the API and the scheduler."
---

# Panel (Laravel)

The panel is a Laravel 13 application with its UI built on **WireStack**
(Livewire 4, the `nyoncode/wire-*` packages: tables, forms, pages, the admin
shell). It runs as the unprivileged user `panel` and asks the
[agent](/en/developers/agent) for everything that needs root.

## Stack

| What | Version / choice |
|---|---|
| PHP | `^8.3`, 8.4 in production |
| Laravel | 13 |
| UI | WireStack 2.10 (wire-core, wire-forms, wire-table, wire-panels, wire-admin), Livewire 4 |
| sign-in | Fortify, 2FA (TOTP), passkeys |
| frontend | Vite 8, Tailwind CSS 4, CodeMirror 6, Chart.js 4 |
| database | SQLite (`/srv/panel/shared/database.sqlite`) |
| queue, cache, session | the `database` driver |
| tests | PHPUnit 13, Pint |

In production the panel runs as three services: **`panel-web`** (Caddy hands
requests to the `[panel]` PHP-FPM pool), **`panel-queue`**
(`artisan queue:work --tries=1 --timeout=3600`) and **`panel-scheduler`**
(`artisan schedule:work`).

## Directories

| Directory | Contents | Example |
|---|---|---|
| `app/Actions/<Area>/` | domain logic that calls the agent; `Manage*` classes from the container | `Actions/Databases/ManageDatabases.php` |
| `app/Livewire/Pages/` | standalone WirePanels pages | `ModulesPage.php`, `HelpPage.php` |
| `app/Livewire/<Area>/` | lists, detail views and tabs of resources | `Sites/ViewSite`, `SiteDeploy` |
| `app/Livewire/Concerns/` | shared page behaviour | `WatchesAgentTasks`, `TranslatesPageText` |
| `app/Wire/Resources/` | resource descriptors (table, pages, search) | `DatabaseResource.php` |
| `app/Wire/` | actions, forms, relation managers | `Wire/Actions/Action.php` |
| `app/Services/` | integrations: agent, DNS, GitHub, mail, notifications, webhooks | `Services/Agent/AgentClient.php` |
| `app/Support/` | static helpers | `Toast`, `Features`, `Limits`, `AgentTasks`, `Handbook` |
| `app/Models/`, `app/Enums/` | Eloquent models, enums with `HasLabel`/`HasColor` | `Site`, `UserRole` |
| `app/Http/Controllers/Api/` | REST API v1 | `V1Controller`, `GamesController` |
| `app/Console/Commands/` | `panel:*` commands for the scheduler | `panel:sync`, `panel:alerts` |
| `app/Dashboards/` | Overview and Monitoring | |

The UI is mounted by `Route::wire('panel')` in `routes/web.php`. The REST API
is registered in `bootstrap/app.php` (there is no `routes/api.php`).

## Talking to the agent

```php
$out = app(AgentClient::class)->call('site.health', ['domain' => $site->domain]);
```

`AgentClient::call(string $op, array $params = []): array` opens the socket
(`AGENT_SOCKET`, default `/run/panel-agent.sock`), sends the request and
returns `output`. On failure it throws `AgentException`:

- `errorCode` is the agent's code, or one of the client's own: `unreachable`
  (connection within 5 s), `timeout` (300 s, `config/agent.php`),
  `no_response`, `unknown`,
- `getMessage()` is the Czech message from `AgentMessages`; the original
  English text is in `$raw`.

The client is a singleton. Tests replace it with a mock, see
[Testing](/en/developers/testing#panel).

## Long operations and a live UI

The rule: nothing that may take more than a few seconds runs inside the
browser's request.

| Situation | Tool |
|---|---|
| an asynchronous agent operation (returns a `job_id`) | `AgentTasks::start($job, $op, $text, 'Class@method', $subject)` |
| several steps in the panel (several operations in a row, say) | `AgentTasks::queue($op, $text, Class::class, 'method', $args)` → the `RunPanelTask` queued job |
| a short wait for a job in code | `app(AgentJobs::class)->await($jobId, 20)` |

Both create an `AgentTask` model (`running` → `settling` → `done`/`failed`).
The `Class@method` handler is called **exactly once** when it ends.

The UI updates by Livewire polling, not broadcasting:

- `Livewire/TaskIndicator` in the top bar (`wire:poll.3s`, only while something runs),
- `WatchesAgentTasks` on a resource's page (the tasks of that site, database…),
- when a task ends, both dispatch the `agent-task-finished` event, which pages
  answer by reloading their data (`RefreshesWhenTasksEnd`),
- `RunningTasks::has()` drives the button spinners,
- every minute the scheduler calls `AgentTasks::settleAll()` for tasks nobody
  is watching.

## Permissions

- **Roles:** `UserRole` = `admin` | `client`.
- **Gates** in `AppServiceProvider::boot`: `admin`, `clients` (an
  administrator, with the module on), `games`, `game-packages`. There is no
  `app/Policies` directory.
- **Clients:** models with `OwnedByClient` are filtered by a global scope on
  `CurrentClient::id()`, which is also filled in on create. An administrator
  can act as a client (`Impersonation`).
- **Package limits:** `Limits::assertCanAdd($client, 'databases')` throws
  `LimitReachedException`.
- **2FA:** `EnsureTwoFactor`, following the `security.require_2fa` setting
  (`none` | `clients` | `all`).
- **A page** declares its permission in the static `$permission` property.

## REST API and CLI

- `/api/v1` (`V1Controller`, `GamesController`), authenticated with a
  `wspa_…` token (`AuthenticateApiToken`; only a hash is stored, with a write
  flag and an expiry). Limits: `api-v1` 120/min, `ci-deploy` 60/min,
  `webhooks` 30/min.
- `/api/deploy/{hook}` for deployment from CI, `/hooks/deploy/{hook}` for Git
  hosting webhooks (verified by signature).
- Specification: `docs/openapi.yaml` (OpenAPI 3.1). User reference:
  [REST API](/en/reference/api), [CLI](/en/reference/cli).
- Errors under `api/*` are returned as JSON.

A new endpoint: a controller method, a route in `bootstrap/app.php`, a
permission and ownership check, a test in `tests/Feature/ApiV1Test.php`, and an
entry in `openapi.yaml` and in the API reference.

## Scheduler

`routes/console.php`, every task with `withoutOverlapping`:

| Interval | Tasks |
|---|---|
| every minute | `panel:sync`, `panel:metrics`, settling agent tasks, `panel:alerts`, `panel:mirror-dns`, `panel:monitor` (only with [reports to a monitoring](/en/developers/monitoring) on) |
| every 5 min | `panel:heartbeat` (only with an address set), `panel:traffic`, `panel:dmarc`, XHProf expiry |
| daily | `panel:server-backup` (01:00–04:59, offset per server), `panel:game-backups`, release and runtime checks |
| weekly | geoblocking refresh |

Daily tasks that call services on the internet are offset by a value derived
from `app.key`, so servers do not all call in the same minute.

## Modules and settings

- `Support/Features::clients()` and `games()`: a value in `Setting`
  (`feature.clients`, `feature.games`) overrides `config('panel.*')` from
  `.env` (`PANEL_CLIENTS`, `PANEL_GAMES`, set by the installer).
- **Server → Modules** (`ModulesPage`) turns modules on and installs runtimes
  and services in the background.
- `Models/Setting`: a key → JSON value (`Setting::get`, `Setting::put`).
- `config/panel.php`: address and ports, version, release source, installation
  method (`apt` | `bundle`), `handbook_url`.

## Other patterns

- **Notifications in the UI:** `Toast::success`, `error` (stays), `warning`,
  `secret` (shows a secret value once).
- **Alerts:** `Services/Notify/Alerts` looks for problems, `AlertState`
  remembers what was announced, `Notifier::broadcast()` sends them by email,
  Slack, Discord, Telegram or ntfy.
- **Audit:** `AuditTable` reads the agent's log (`audit.tail`) and hides
  read-only operations.
- **Documentation:** `HelpPage` and `Support/Handbook` render the user part of
  this handbook right in the panel, see
  [Writing documentation](/en/developers/documentation).
- **Translations:** [Conventions](/en/developers/conventions#translations).

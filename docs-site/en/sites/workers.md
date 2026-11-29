---
description: Queues, Horizon, Reverb, Pulse, the scheduler, Messenger, Inertia SSR and Celery as site workers in WSPanel, how to control them, their limits and logs.
---

# Processes and workers

A worker is a long-running app process alongside the site itself: it works
through queues, runs scheduled tasks or serves WebSockets. WSPanel runs every
worker as a system service under the site's user, in a restricted
environment, and starts it again by itself after a crash.

## Available workers

| App type | Worker | What runs |
|---|---|---|
| Laravel | **Queue** | `artisan queue:work` |
| Laravel | **Horizon** | `artisan horizon` (replaces the queue) |
| Laravel | **Scheduler** | `artisan schedule:work` (replaces a cron with `schedule:run`) |
| Laravel | **Reverb** (WebSockets) | `artisan reverb:start`; the proxy sends `/app` and `/apps` to it |
| Laravel | Pulse (checks) | `artisan pulse:check` |
| Laravel | Pulse (Redis ingest) | `artisan pulse:work` (only with `PULSE_INGEST_DRIVER=redis`) |
| Laravel | **Inertia SSR** | `node bootstrap/ssr/ssr.js` ([Inertia SSR](/en/sites/frameworks#inertia-ssr)) |
| Symfony | **Messenger** | `messenger:consume async` |
| Symfony | **Scheduler** | `messenger:consume scheduler_default` |
| Django, Flask, FastAPI, Python | **Celery** | a Celery worker from the release's `.venv` |
| Django, Flask, FastAPI, Python | **Celery beat** | Celery's task scheduler ([Node.js and Python](/en/sites/node-python#python-sites)) |

Only these commands can run. You cannot add an arbitrary process as a worker;
one-off and recurring commands belong in scheduled jobs
([More site tools](/en/sites/tools)).

::: info
**Laravel Octane** is not a worker: it is the site's **Worker (FrankenPHP)**
mode; see [PHP](/en/sites/php#frankenphp).
:::

## Adding a worker

1. On the site detail, choose **More → Add worker**.
2. Pick the worker and confirm.

- Before the first deploy, the worker is only registered; it starts once the
  app is deployed.
- For Laravel and Symfony you can pick workers already when
  [creating the site](/en/sites/create#workers-at-creation).
- Horizon and Pulse with Redis ingest switch on the site's Valkey if it is not
  running yet.
- The panel prepares what each worker needs: Reverb gets a port, keys and the
  `/app` path on the site's domain; Inertia SSR gets a port and
  `INERTIA_SSR_URL`
  ([what the panel writes to `.env`](/en/sites/frameworks#what-the-panel-sets-up)).

## Controlling workers

The **Processes and workers** table on the site's **Overview** shows the app
process, workers and scheduled jobs of the site, live: status, how long each
has been running, memory and the number of restarts. Each worker has these
actions:

| Action | What it does |
|---|---|
| **Start** | starts a stopped worker |
| **Restart** | stops and starts the worker; the job in progress finishes |
| **Stop** | stops the worker until you start it again |
| **Reset after a failure** | clears the failed state (including the start limit) and starts the service again |
| **Log** | the worker's output |

The workers of all sites are listed in the **Services** menu. That is also
where you remove one: **Services** → the worker → **Remove worker**. The
worker stops and its service is removed.

To restart all of a site's workers at once, use **Restart the workers too
(queues, Horizon, Reverb…)** in **More → Restart**. Useful after changing the
`.env`.

## Workers and deploys

- After a deploy, workers restart by themselves so they run the new code.
- Queue, Horizon, Messenger, Pulse ingest and Celery finish the job in
  progress first. For a short while there are therefore **two instances**:
  the old one finishing, the new one already taking new jobs. The scheduler
  never runs twice.
- In **Worker (FrankenPHP)** mode, workers run on the system PHP CLI (the
  site's version, otherwise the newest installed one), not on FrankenPHP's
  PHP. Any extension the workers need must therefore also be installed under
  **Server → PHP**.
- While the site is switched off its workers do not run; they start again
  when it is switched on, if the app has been deployed.

## Limits

The **client's package** sets how many workers all of the client's sites may
have together (**Workers**). See [Clients and packages](/en/clients/overview).

Every worker also runs with safeguards that protect the other sites on the
server:

- it can write only to its own site folder; the rest of the system is
  read-only or hidden,
- a process with a memory leak is stopped before it endangers the server
  (a safety net at about 60% of the server's memory), and under memory
  pressure it goes before the web tier and databases,
- at most 2048 processes and threads per service,
- after a crash it is always restarted, with a pause that grows from 2 to 30
  seconds.

Regular recycling, so memory is not lost over time:

| Worker | When it exits and starts again by itself |
|---|---|
| Queue (Laravel) | after an hour or 256 MB of memory; a job is tried at most 3 times |
| Messenger (Symfony) | after an hour or 256 MB of memory |
| Scheduler (Symfony) | after an hour |

When stopping, the queue, Horizon, Messenger and Celery get 60 seconds to
finish the job in progress; other workers at most 30 seconds.

## Notes on individual workers

### Horizon

- Horizon processes the queues itself, so it is not added together with the
  queue.
- It needs the site's Valkey. The panel switches it on with settings that
  evict nothing and save data to disk, and sets `QUEUE_CONNECTION=redis`.
  Valkey then cannot be switched off while the site has Horizon
  ([Valkey and Redis](/en/sites/valkey)).
- `Worker STOPPED Interrupted` in the log with `balance => auto` is fine:
  Horizon adds and removes processes itself. It is only an error if the
  service keeps crashing.

### Reverb

- The panel assigns the port. Site ports are deliberately below 1024 (for
  example 606): an ordinary user cannot listen on them, and only the site's
  own service gets the port.
- Browsers connect to `wss://<domain>/app/…` over the site's HTTPS. The app
  publishes events directly on the server.
- The panel writes the `REVERB_APP_*` and `VITE_REVERB_*` keys. If you build
  the frontend in CI, `VITE_REVERB_*` must be there at build time.

### Pulse

- The Pulse checks worker (`pulse:check`) collects server data.
- Add the Pulse Redis ingest worker (`pulse:work`) only when Pulse ingests through
  Redis (`PULSE_INGEST_DRIVER=redis`); the panel then switches on the site's
  Valkey.

### Scheduler

Laravel's `schedule:work` replaces a cron running `schedule:run` every minute.
Tasks in `routes/console.php` (or the `Kernel`) therefore work with no further
set-up.

## Logs

- **Log** next to a worker in the **Processes and workers** table shows its
  output.
- The **Logs** part of the **Overview** has the application log
  (`laravel.log`, `prod.log`), PHP errors and the app process output.

## Troubleshooting

- **Status "crashes and restarts":** the process exits with an error. Open
  its **Log**. Most often a `.env` value is missing, or a service the app
  expects (Valkey/Redis) is. After fixing it, use **Reset after a failure**.
- **A newly added worker is not running:** the site has not had its first
  deploy yet; the worker starts once the app is deployed.
- **A worker processes jobs with the old code:** right after a deploy the old
  instance is still finishing, which is expected. If it persists, restart the
  worker.
- **Workers cannot be added:** the client's package has used up its worker
  allowance.

## Related

- [Laravel, Symfony and WordPress](/en/sites/frameworks)
- [Node.js and Python](/en/sites/node-python)
- [Valkey and Redis](/en/sites/valkey)
- [Load and logs](/en/server/monitoring)

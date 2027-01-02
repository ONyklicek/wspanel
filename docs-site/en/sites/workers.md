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

Add a long-running command that is not in the table as
[a worker of your own](#custom-worker). One-off and recurring commands belong
in scheduled jobs ([More site tools](/en/sites/tools)).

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

## Setting up the queue, Messenger and Celery {#settings}

Set them when you add the worker, or later with **Set** in the **Processes and
workers** table. An empty field = the default.

| Field | Queue (Laravel) | Messenger (Symfony) | Celery |
|---|---|---|---|
| **Queues / Transports** | `default` | `async` | the app's queue |
| **Number of processes** | 1 | 1 | by CPU |
| **Memory (MB)** | 256 | 256 | no limit |
| **Longest run of a job (s)** | 60 | – | no limit |
| **Renew the process after (s)** | – | 3600 | – |

- Separate queue names with commas. Earlier ones go first: `high, default`.
- After you save, the processes finish the job in progress and start with the
  new settings. When you lower the number, a process that is left over has 30
  seconds to finish.
- The queue, Messenger and your own worker can have up to 20 processes. Each is
  in the table separately (**Queue**, **Queue #2**…), has its own log and
  restarts by itself.
- In Laravel, the longest run of a job must be shorter than `retry_after` in
  `config/queue.php`, or a long job is processed twice.

Horizon's processes and queues are set by the app in `config/horizon.php`.

## A worker of your own {#custom-worker}

Any long-running command, such as `php artisan mqtt:listen` or
`node worker.js`. It can be added to every type of site, Node and plain PHP
included.

1. **More → Add worker**, type **Your own command**.
2. Fill in the **Name** (small letters and digits) and the **Command**.
3. If needed, the **Number of processes** and the **Time to finish** (1 to 110
   s, default 30).

- The command runs in the folder of the deployed version as the site's user.
  `php`, `node`, `npm` and `composer` are in the site's versions; on a Python
  site the release's `.venv` applies.
- It must keep running in the foreground. When it ends, it starts again.
- On SIGTERM it should finish its work and exit. After the time to finish it is
  killed.
- After a deploy the old process ends first and then the new one starts; they
  never run both at once.
- It accepts no connections from outside and may not listen on a fixed port.
- The app has to load the values from `.env` itself. Node does it with a flag:
  `node --env-file=.env worker.js`.
- A client can add one only when the package allows SSH with a shell, the same
  as commands of their own in the **Console**.

::: warning
The command is visible in the panel, and its arguments in the process list to
the server's other users too. Do not put passwords and keys in it; they belong
in the [Environment](/en/sites/environment).
:::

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
| **Set** | queues, processes and limits ([Settings](#settings)); the command of a worker of your own |
| **Remove worker** | stops the worker and removes it with all its processes |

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
have together (**Workers**). Each process of the queue, Messenger and a worker of
your own counts separately. See [Clients and packages](/en/clients/overview).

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

Regular recycling, so memory is not lost over time (defaults):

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

---
description: "Developing WSPanel on your own machine: the dry-run agent, a Debian dev server in Docker and the handbook."
---

# Development environment

WSPanel can be developed at three levels of fidelity. Start with the lightest
one your change needs.

| Level | What runs | When to use it |
|---|---|---|
| [Dry run on a Mac](#dry-run-without-a-server) | the panel locally, the agent only logs commands | UI, forms, translations, panel logic |
| [Dev server in Docker](#dev-server-in-docker) | a whole Debian 13 with systemd and real services | agent operations, the installer, deployment, email, DNS |
| [Mirror in three containers](/en/developers/testing#mirror-end-to-end) | two servers, Windows DNS and a witness | high availability |

## Requirements

- **Go** at the version in `agent/go.mod`,
- **PHP 8.4** with Composer (the panel requires `^8.3`; production runs 8.4),
- **Node.js 22** and npm (panel assets and the handbook),
- **Docker** with at least 8 GB of RAM for the dev server (25 GB of free disk for the mirror),
- `make`, `rsync`, `git`.

## Dry run without a server

```sh
make test                       # agent Go tests + panel PHPUnit tests
make agent-dry                  # agent on var/agent.sock, only logs commands
cd panel
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan wire:user           # the first administrator
php artisan serve               # the panel against the dry-run agent
```

`make agent-dry` starts the agent with the configuration
`dev/agent.dryrun.json` and a fake root in `var/dry-root`. The agent accepts
the same operations as on a server, but logs commands instead of running them.
Set `AGENT_SOCKET` in `panel/.env` to the absolute path of `var/agent.sock`.

::: tip Queue and scheduler
Long operations run in the queue. To try them, run `php artisan queue:work`
and `php artisan schedule:work` beside `php artisan serve`, just as the
`panel-queue` and `panel-scheduler` services do on a server.
:::

## Dev server in Docker

A Debian 13 container with systemd as PID 1 behaves like a real server:
PHP-FPM, FrankenPHP, MariaDB, PostgreSQL, Postfix, PowerDNS and Mailpit.
Docker is for development only; production always runs natively.

```sh
make dev-up          # builds and starts the container
make dev-provision   # install.sh inside (DB=mariadb,postgres PHP=8.3,8.4)
docker compose -f dev/compose.yaml exec devserver bash -c \
  'cd /srv/panel/current && runuser -u panel -- php artisan wire:user'
make dev-demo        # Laravel 13, Symfony Demo and WordPress over SFTP
make dev-shell       # a shell on the "server"
make dev-logs        # agent and proxy journal
make dev-down        # removes the container and its data
```

`make dev-provision` runs the installer with `--local-certs`, `--mail=capture`,
`--dns=powerdns` and with clients, mail hosting and XHProf turned on. Change the
database engines and PHP versions with the `DB` and `PHP` variables:
`make dev-provision DB=mariadb PHP=8.4`.

| Service | Address |
|---|---|
| Panel | `https://panel.localhost:8443` |
| Sites | `https://<domain>.localhost:8443` (browsers send `*.localhost` to your machine) |
| Mailpit | `https://panel.localhost:8443/mailpit/` |
| SSH/SFTP | `sftp -P 2222 web_<domain>@localhost` |

Certificates come from Caddy's internal CA, so the browser warns once.

### Fast iteration

The repository is mounted read-only in the container at `/opt/wspanel`.
After a code change:

| Change | Command |
|---|---|
| panel (PHP, Blade, CSS) | `dev/sync-panel.sh`: builds the assets, copies the panel into the current release, clears caches and reloads FPM |
| agent | `make agent-build`, then `make dev-provision` again (the installer is idempotent) |
| installer | `make dev-provision` |

Call a single agent operation directly as root:

```sh
docker compose -f dev/compose.yaml exec devserver \
  php /opt/wspanel/dev/agent-call.php agent.ping
```

### Forgotten password

```sh
docker compose -f dev/compose.yaml exec devserver bash -c 'cd /srv/panel/current && runuser -u panel -- php artisan tinker \
  --execute "App\\Models\\User::where(\"email\", \"admin@dev.local\")->sole()->forceFill([\"password\" => Hash::make(\"new-password\")])->save();"'
```

### Differences from a real server

- The container has `ip_unprivileged_port_start=0` (Docker's default), so
  things pass there that would not on Debian: low ports for site users. The
  installer sets 1024 on a server.
- `--allow-unenforced-socket-bind` turns off a check the kernel cannot enforce
  in a container. It is not used on a server.

## Handbook

```sh
cd docs-site
npm ci
npm run dev      # http://localhost:5173/wspanel/
npm run build    # fails on a dead link
```

The writing rules are in [Writing documentation](/en/developers/documentation).

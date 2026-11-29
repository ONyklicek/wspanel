---
description: "WSPanel's installer, panel releases, optional modules, the server layout and the .deb packages."
---

# Installer and server layout

Everything that is created on the server at installation and upgrade lives in
`provision/`. How the administrator runs the installation is described in the
handbook under [Installation](/en/installation/install).

## Installation paths

```
get.sh ──► release tarball (verifies SHA256SUMS + signature) ──► wspanel/install ──► install.sh
apt    ──► wspanel + wspanel-agent (.deb) ──► wspanel-install ─────────────────────► install.sh
```

| Script | Role |
|---|---|
| `get.sh` | one-line installation: downloads the release, verifies the checksums and the signature (mandatory from 1.7.1), unpacks to `/var/lib/wspanel-installer/<version>` and starts the guide |
| `wspanel-install.sh` | the guide (whiptail) or `--yes` with flags; takes a rollback snapshot before an upgrade; in the bundle as `wspanel/install` |
| `install.sh` | the installation and upgrade itself, idempotent |
| `panel-upgrade.sh` | an upgrade started from the panel (the agent runs it as the `wspanel-upgrade` unit) |
| `files/wspanel-update` | an upgrade through apt: channel `--stable`/`--pre`, `apt-get install`, then the installer |

## install.sh

It supports only **Debian 13 (trixie)** on amd64 and arm64, must run as root
and refuses WSL. Every step is idempotent: a second run with the same flags
breaks nothing, and that is exactly how an upgrade works.

Order of the steps:

1. apt: download retries, pins (Apache and PHP newer than the panel supports are never installed),
2. base packages, PHP from sury, databases,
3. FrankenPHP from `pkg.henderkes.com` (pinned key fingerprint), fnm and Node into `/opt/fnm`,
4. sysctl (`ip_unprivileged_port_start=1024`), system users and directories, quotas,
5. Postfix, OpenDKIM, Mailpit,
6. module scripts into `/usr/lib/wspanel/`, optional modules,
7. the agent (from the `.deb` in the bundle, from apt, or the binary), `agent.json`, `db.conf`,
8. configuration of the edge, `panel-web` and `panel-static`,
9. **the panel** as a new release (see below), phpMyAdmin and Adminer,
10. SSH, fail2ban, UFW,
11. starting the services and saving the flags to `/etc/wspanel/install.flags`.

An upgrade keeps what the server already has: database engines and PHP
versions from `agent.json`, installed modules (mail hosting, XHProf, Redis,
PowerDNS) and the flags from `install.flags`.

### The panel release

```
/srv/panel/
  releases/20261129101403/   panel code, vendor, built assets
  releases/…                 the last 5 releases
  current -> releases/20261129101403
  shared/.env
  shared/storage/
  shared/database.sqlite
```

A new release: rsync of the code, links to `shared/.env` and
`shared/storage`, `composer install --no-dev`, `npm ci && npm run build`, the
user part of the handbook into `resources/docs`, `migrate --force`,
`optimize` and finally an atomic switch of the `current` link.

## Optional modules

The scripts in `provision/` are copied to `/usr/lib/wspanel/`. The installer
calls them according to its flags, and so does the agent when the
administrator turns a module on in **Server → Modules**.

| Script | Module |
|---|---|
| `dns.sh install <host>` / `remove` | PowerDNS (authoritative, zones in SQLite) |
| `mail-hosting.sh <host>` / `--remove` | Dovecot, Rspamd, postsrsd, Roundcube |
| `clamav.sh enable` / `disable` | antivirus for Rspamd |
| `mongodb.sh` | MongoDB from MongoDB's repository, 127.0.0.1 only, with authentication |
| `valkey.sh`, `redis.sh` | Valkey (Debian) and Redis 8 (`packages.redis.io`) binaries |
| `xhprof.sh` | XHProf with XHGui |
| `quota.sh` | group quotas (ext4) |

A new module: a script with `install` and removal actions, an installer
flag, an agent operation for installing in the background and a card in
`ModulesPage`.

## Server layout

| Path | Contents |
|---|---|
| `/srv/panel/` | the panel (releases, `shared/`) |
| `/srv/sites/<domain>/` | sites (0751), deleted ones in `/srv/sites/.trash` |
| `/etc/panel-agent/agent.json`, `db.conf` | the agent's configuration (0600) |
| `/etc/panel-proxy/` | the edge's Caddyfile, `sites/` with the sites' blocks |
| `/etc/panel-web/`, `/etc/panel-static/` | the panel and static sites |
| `/etc/wspanel/` | `install.flags`, `release.conf`, mail hosting, mirror hooks |
| `/var/lib/panel-agent/` | the agent's state: sites, mirror, PKI |
| `/var/lib/wspanel/rollback/`, `kit/` | rollback snapshots (3) and the kits for it (2) |
| `/var/log/panel-agent/` | `audit.log`, deploy logs |
| `/var/backups/wspanel/` | backups |
| `/opt/fnm/` | Node.js versions |

| User | Purpose |
|---|---|
| `root` | `panel-agent` |
| `panel` | the panel, queue, scheduler |
| `panel-proxy`, `panel-web`, `panel-static` | the edge, the panel's server, static sites |
| `web_<domain>` | one site (dots replaced with `_`, at most 32 characters) |
| `wsc_<id>` (group) | a client and their sites |
| `dbtools`, `mailpit`, `vmail` | phpMyAdmin and Adminer, Mailpit, mail hosting |

| Socket | Who listens |
|---|---|
| `/run/panel-agent.sock` | the agent (0660 `root:panel`) |
| `/run/panel-web/web.sock` | the panel's server |
| `/run/panel-proxy/admin.sock`, `/run/panel-web/admin.sock` | Caddy's admin API |
| `/run/php/php8.4-panel.sock` | the panel's FPM pool |

## Systemd units

In `provision/files/`: `panel-agent`, `panel-proxy`, `panel-web`,
`panel-static`, `panel-queue`, `panel-scheduler`, `mailpit`. The units of
sites, workers, game servers and backup timers are generated by the agent
from the `unit.service` template.

## .deb packages

| Package | Contents | Script |
|---|---|---|
| `wspanel-agent_<v>_<arch>.deb` | `panel-agent`, the `wspanel` CLI, the unit, logrotate, man pages; dpkg triggers restart services after a FrankenPHP update | `build-deb.sh` |
| `wspanel_<v>_all.deb` | the bundle without binaries in `/usr/share/wspanel`, `wspanel-install`, `wspanel-update` | `build-installer-deb.sh` |
| `wspanel-archive-keyring_<v>_all.deb` | the repository key, the apt source, automatic updates | `build-keyring-deb.sh` |

Shared parts (DEP-5 copyright, changelog from commits, man pages, md5sums,
lintian overrides) are in `deb-common.sh`. Version `1.2.0-rc1` is written as
`1.2.0~rc1` in the package.

## Bundle

`provision/bundle.sh <version> <arch>` (or `make bundle`) creates
`dist/wspanel-<version>-linux-<arch>.tar.gz`:

```
wspanel/
  install          the guide (wspanel-install.sh)
  provision/       the installer and modules
  panel/           the panel's code without vendor and node_modules
  docs/            the user handbook (pages, toc.json, pictures)
  bin/             panel-agent, wspanel, the agent's and the keyring's .deb
  CHANGES VERSION REPO LICENSE
```

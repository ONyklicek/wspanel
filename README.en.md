<h1><img src="brand/github/header-en.svg" alt="WSPanel: hosting on your own server" width="100%"></h1>

[![Release](https://img.shields.io/github/v/release/ONyklicek/wspanel?label=release&color=0e7490)](https://github.com/ONyklicek/wspanel/releases/latest)
[![CI](https://github.com/ONyklicek/wspanel/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/ONyklicek/wspanel/actions/workflows/ci.yml)
[![MIT](https://img.shields.io/badge/licence-MIT-0e7490)](LICENSE)

[Česky](README.md) | **English**

WSPanel turns bare Debian into complete hosting. One command installs the panel
on your server; then you manage sites, Git deployment, databases, mail, DNS and
backups in the browser. The server and the data stay yours.

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

The wizard asks for the domain, databases and modules and sets up the rest. The
first site with HTTPS takes about 15 minutes: [Quick start](https://onyklicek.github.io/wspanel/en/guide/quick-start).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs-site/public/screens/sites-en-dark.webp">
  <img src="docs-site/public/screens/sites-en-light.webp" alt="The list of sites in WSPanel: Laravel, Symfony, Nuxt, Django and plain PHP side by side on one server" width="100%">
</picture>

## Why WSPanel

**A broken build does not take the site down.** A new version is built next to
the running one and the site switches once it is done. Going back is
immediate, with no new build.
[How deployment works](https://onyklicek.github.io/wspanel/en/deploy/overview)

**When a server fails, the other takes over.** A second server keeps a copy of
the sites, databases and mail. With automatic switching on, it takes over by
itself, shared IP address included. [How the mirror works](https://onyklicek.github.io/wspanel/en/high-availability/mirror)

**The panel has no root rights.** Only a small agent does; it knows a fixed set of
operations and writes each one to the audit log. Every site runs as its own
system user. [Security](https://onyklicek.github.io/wspanel/en/server/security)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs-site/public/screens/deploy-en-dark.webp">
  <img src="docs-site/public/screens/deploy-en-light.webp" alt="The Deploy page: the running version, the history of deployments and the log of the latest one" width="100%">
</picture>

## Why no Docker

Sites run directly on Debian. Each one still has its own user and its own version
of PHP, Node or Python; only the extra layer is gone.

- **Disk space:** sites share the system and the runtimes, with no images of
  hundreds of megabytes for each application.
- **One update:** Debian installs a fix for a system library once, for every site
  that uses it.
- **Fewer rights:** control over Docker is in practice root access. The WSPanel
  agent knows only a fixed set of operations.
- **Familiar tools:** systemd runs the services, apt the packages, and a site's
  files and logs are in its folder.

## What it does

| | |
|---|---|
| **[Sites](https://onyklicek.github.io/wspanel/en/sites/create)** | PHP and WordPress, Laravel, Symfony, Nuxt, Next.js, Django, Flask, FastAPI, each site with its own version of PHP, Node or Python |
| **[Deployment](https://onyklicek.github.io/wspanel/en/deploy/overview)** | from Git, GitHub Releases and GitHub Actions, webhooks, rollback |
| **[Workers](https://onyklicek.github.io/wspanel/en/sites/workers)** | queues, Horizon, Reverb, Pulse, Messenger, Celery and the scheduler |
| **[Databases](https://onyklicek.github.io/wspanel/en/databases/overview)** | MariaDB, PostgreSQL and MongoDB, scheduled backups, phpMyAdmin and Adminer |
| **[Mail](https://onyklicek.github.io/wspanel/en/mail/overview)** | sending with DKIM, SPF and DMARC, optional mailboxes with webmail and spam filtering |
| **[DNS and HTTPS](https://onyklicek.github.io/wspanel/en/network/dns)** | your own DNS server or Cloudflare, Let's Encrypt or your own authority for an internal network |
| **[Backups](https://onyklicek.github.io/wspanel/en/server/offsite-backups)** | to S3, FTP or a NAS: the server's settings and mail every night, sites and databases on schedule |
| **[Clients](https://onyklicek.github.io/wspanel/en/clients/overview)** | packages with limits, each client sees only their own sites, databases and mailboxes |
| **[Monitoring](https://onyklicek.github.io/wspanel/en/server/monitoring)** | load live and in charts for 30 days, messages to e-mail, Slack, Discord, Telegram and ntfy |
| **[Moving in](https://onyklicek.github.io/wspanel/en/migration/overview)** | from another panel, a cPanel backup or a server with no panel |
| **[Game servers](https://onyklicek.github.io/wspanel/en/games/overview)** | Minecraft, Factorio and Counter-Strike 2 as an optional module |

## When to choose something else

- You want to run containers. Applications run directly on Debian here.
- The server already has another panel, or a system other than Debian 13.
- You want to manage several independent servers from one place. That is only
  [planned](ROADMAP.md) so far (roadmap in Czech).

## Installation

You need a clean **Debian 13** (amd64 or arm64), 2 GB of RAM, 20 GB of disk and
root access. On Windows it runs in a [Hyper-V](https://onyklicek.github.io/wspanel/en/installation/hyper-v) virtual
machine.

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

The script checks the release's signature and checksum and starts the wizard. On
a server that already has WSPanel, the same command updates it. Other ways:
[through apt](https://onyklicek.github.io/wspanel/en/installation/apt), [all options](https://onyklicek.github.io/wspanel/en/installation/install).

## Documentation

- [Handbook](https://onyklicek.github.io/wspanel/en/) in English and Czech, also shown inside the panel
- [For developers](https://onyklicek.github.io/wspanel/en/developers/overview): architecture, security model, testing
- REST API: [guide](https://onyklicek.github.io/wspanel/en/reference/api) and [OpenAPI](docs/openapi.yaml)
- [Releases](https://github.com/ONyklicek/wspanel/releases)

## Get involved

Report a bug or an idea in [issues](https://github.com/ONyklicek/wspanel/issues). [CONTRIBUTING.md](CONTRIBUTING.md)
describes how to run the project and send a change. If WSPanel is useful to you,
give it a star so that others can find it.

WSPanel is free software under the [MIT](LICENSE) licence.

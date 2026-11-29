---
description: WSPanel is a hosting panel for your own Debian 13 server. It manages sites, Git deployment, databases, email, DNS, certificates and backups.
---

# What is WSPanel

WSPanel is a hosting panel you install on your own Debian 13 server. One
web interface manages sites, deployment from Git, databases, email, DNS,
certificates and backups, both for yourself and for the clients you host.

The panel runs natively on the server through systemd, without Docker. On
Windows, you run it in a Hyper-V virtual machine.

## Who it is for

| Who | What they use WSPanel for |
|---|---|
| **A developer or a small team** | their own server for Laravel, Symfony, Nuxt or Django apps: zero-downtime deployment from Git, workers, queues and the scheduler |
| **A web agency** | customers' sites on one server, each site isolated, WordPress in one click, off-server backups |
| **A hosting provider** | clients with packages and limits who sign in themselves and manage only their own sites, databases and DNS |
| **Company IT** | internal apps on the internal network with the server's own certificate authority, running on Windows Server in Hyper-V, a second server as a mirror |

## What it can do

### Sites and applications

- **App types:** plain PHP (WordPress too), Laravel, Symfony, Nuxt,
  Next.js, your own Node app, Django, Flask and FastAPI.
- **Run modes:** PHP-FPM, FrankenPHP worker (Laravel Octane, Symfony
  Runtime), Node SSR and Python (gunicorn, uvicorn).
- **Several PHP versions** side by side, chosen per site.
- **Workers:** queues, Horizon, Reverb, Pulse, Messenger, the scheduler,
  Celery. They run as services and restart themselves after a crash.
- **Files, SSH and SFTP:** a file manager with a code editor right in the
  panel, access over SFTP or SSH with a key or a password.
- **One-click apps:** WordPress, a Laravel or Symfony skeleton.
- **Valkey or Redis** for cache, queues and sessions, with an instance of
  its own for each site and a key browser.
- **Staging**, and moving a site over from another host.

### Deployment

- **From Git:** every deploy is a new release next to the running one. The
  site switches over only after a successful build, so a failed build
  causes no outage.
- **Rollback** to any of the kept releases in one click.
- **Webhooks** from GitHub, GitLab, Bitbucket, Gitea and Forgejo.
- **GitHub:** connect a repository with a button, deploy releases and
  builds from GitHub Actions.

### Databases

- **MariaDB, PostgreSQL and MongoDB**, and SQLite for simple apps.
- Scheduled backups and restore, a dedicated database server for one site.
- **phpMyAdmin and Adminer** with a temporary sign-in, no passwords shared.

### Email

- Sending from sites with DKIM, SPF and DMARC, or catching mail in Mailpit
  during development.
- Optionally full mail hosting: mailboxes, aliases, forwarding, webmail
  and spam filtering.

### Network and certificates

- **DNS** on the server itself (PowerDNS) or in Cloudflare, with secondary
  DNS and DNSSEC.
- **HTTPS** for every site: Let's Encrypt, the server's own certificate
  authority for the internal network, or your own certificate.

### Hosting for clients

- Clients with packages and limits (sites, databases, disk space,
  mailboxes).
- Each client sees only what is theirs. The kernel enforces disk quotas.

### Operations and security

- Server load live and with 30 days of history, broken down by site, and
  service logs.
- Notifications by e-mail, to Slack, Discord, Telegram or ntfy.
- Firewall, fail2ban, blocking by country, two-factor sign-in, an audit of
  every change made to the system.
- Off-server backups (S3, FTP, NAS), a nightly encrypted backup of the
  whole server, and disaster recovery onto a new machine.
- System updates and WSPanel's own upgrades from the panel, with a way
  back.

### Optional

- **Mirror:** a second server with a full copy that takes over by itself
  when the first one fails (floating IP, Windows DNS or Cloudflare).
- **Game servers:** Minecraft and Factorio with a console, backups and
  updates.
- **PHP profiling** with XHProf and XHGui.
- **REST API** and the `wspanel` command for scripts.

## How it is built

WSPanel consists of two parts that run separately on the server:

- **The panel** is the web interface. It runs as an unprivileged user and
  never touches the system itself.
- **The agent** is the only part with root privileges. The panel asks it
  for specific, predefined actions (create a site, restart a worker, issue
  a certificate). The agent does nothing else and records every action in
  the audit log.

Every site has its own system user, its own directory and its own
processes. Sites cannot see each other, and code from a repository never
runs as root.

Everything runs as ordinary systemd services directly on Debian: the web
server (FrankenPHP), PHP-FPM, databases, mail, DNS. You manage the server
like any other Debian machine, and updates arrive through apt.

::: info
WSPanel is designed for one server. You can add a second server as a
mirror for high availability, but managing several independent servers
from one panel is not available yet.
:::

## What WSPanel is not

- **It is not a container platform.** Applications do not run in Docker
  but as services on the server. WSPanel neither uses nor supports Docker
  in production.
- **It is not a manager for any Linux box.** The installer expects a clean
  Debian 13 and takes over the whole server: web server, databases, mail
  and firewall. Do not install it on a server with another hosting panel.
- **It is not a cloud service.** The server is yours, the data stays on
  it, and you are responsible for running it.

## Related

- [Quick start](/en/guide/quick-start)
- [Core concepts](/en/guide/concepts)
- [Requirements](/en/installation/requirements)
- [Security](/en/server/security)

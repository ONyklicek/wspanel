---
description: WSPanel's core concepts – site, system user, release, shared, client, package, module, agent and mirror.
---

# Core concepts

This page explains the terms you meet most often in the panel and in this
documentation. Once you know them, it is easier to see why the panel
behaves the way it does.

## Site

A **site** is one application on one main domain, for example
`example.com`. A site can have more domains: aliases (the same content on
another domain) and redirected domains.

Every site has:

- its own **system user**,
- its own directory, `/srv/sites/<domain>`,
- its own processes: a PHP-FPM pool, the app's process (FrankenPHP
  worker, Node, Python) and workers,
- its own HTTPS certificate.

A site on `www.example.com` is a separate domain. Either add it to the
site as an alias or a redirect, or create a separate site for it.

## System user

Everything that belongs to a site runs as the site's user: PHP, the app,
workers, scheduled jobs and every step of a deploy. It is called
`web_<domain>`, with dots and hyphens replaced by underscores
(`web_example_com`).

This is why **sites cannot see each other**. A compromised site cannot
reach the files, databases or processes of another site, and code from a
repository never runs as root.

You sign in over SFTP or SSH as the same user, if you switch them on for
the site. See [Files, SSH and SFTP](/en/sites/files).

## Release, current and shared

Sites that are deployed have this structure in their directory:

```
/srv/sites/example.com/
  current -> releases/20261129T101500Z   # the version running now
  releases/                              # the deployed versions
  shared/                                # .env, uploaded files, logs
  logs/  tmp/
```

| Term | What it means |
|---|---|
| **Release** | one deployed version of the app in `releases/<time>`. Every deploy creates a new release next to the running one. |
| **current** | a link to the release that is running. A deploy switches it only after a successful build, all at once and without downtime. |
| **shared** | files that survive every deploy: `.env` (`.env.local` for Symfony), uploaded files (`storage/`), logs. Every release has them linked in. |

The panel keeps several recent releases, so you can go back to any of
them in one click (rollback).

::: warning
The next deploy overwrites manual changes to files in `current`. Lasting
code changes belong in Git; configuration and data belong in `shared`.
:::

Sites without deploys (WordPress uploaded over SFTP, say) keep their files
directly in the site's folder, and nothing overwrites them. See
[How deployment works](/en/deploy/overview).

## Administrator and client

Two kinds of users sign in to the panel:

- An **administrator** manages the whole server: every client's sites,
  services, the firewall, PHP, mail, backups, modules and panel accounts.
- A **client** sees and manages only their own sites, databases, DNS
  zones, scheduled jobs and mail. They cannot touch the server.

Clients are an optional module. Without it, only administrators use the
panel.

## Package

A **package** is a set of limits you give to clients: how many sites,
databases, workers and mailboxes they may have, how much disk and
database space, whether they may use SSH, and which site modes and PHP
versions they see.

A change to a package applies at once to every client on it. You can
adjust a limit for a single client with an exception. See
[Clients and packages](/en/clients/overview).

## Module

WSPanel's base is deliberately light. Features that not every server
needs are **modules**, which you switch on during installation or at any
time later in **Server → Modules**:

| Module | What it adds |
|---|---|
| **Clients and packages** | hosting for several clients with limits and quotas |
| **Mail: mailboxes (IMAP, POP3, antispam)** | mailboxes, webmail, spam filtering and antivirus |
| **DNS server (PowerDNS)** | authoritative DNS for zones managed in the panel |
| **Python (Django, Flask, FastAPI)** | Python sites |
| **Game servers** | Minecraft and Factorio |
| **PHP profiling (XHProf + XHGui)** | performance measurement for PHP sites |

The same page also adds more database servers and Valkey or Redis. A
database engine can only be added, not removed, because removing it
would delete the sites' databases.

A module can be removed only when nothing uses it. See
[System, packages and modules](/en/server/system).

## Agent

The **agent** is the only part of WSPanel with root privileges. The panel
never touches the system itself: when you create a site or restart a
worker, the panel asks the agent for that specific operation. The agent
knows only a fixed list of operations and records each one in the audit
log (**Security → Audit**).

When the panel reports **The agent does not answer**, the server
keeps running; the panel just cannot change anything. See
[Troubleshooting](/en/reference/troubleshooting).

## Mirror

A **mirror** is a second WSPanel server that holds a full copy of the
first: sites, databases and mail. The server that serves the sites is the
**primary**. When the primary fails, the mirror takes over, by hand or
automatically, and a floating IP address or a DNS change sends visitors
to it.

Each server has its own panel for managing the machine itself. You manage
sites, databases and mail on the active server. See
[Mirror](/en/high-availability/mirror).

## Related

- [What is WSPanel](/en/guide/introduction)
- [Finding your way around](/en/guide/panel-tour)
- [Creating a site](/en/sites/create)
- [Security](/en/server/security)

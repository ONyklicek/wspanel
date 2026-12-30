---
description: Where to find things in WSPanel – the menu map, search, switching the panel's language, and the difference between an administrator and a client.
---

# Finding your way around

The menu on the left is split into groups by what they cover: hosting,
mail, network, server, security and your account. This page shows what
you find where.

## The menu map

| Menu | What is there |
|---|---|
| **Overview** | on a new server the **Finish setting up the server** list, then what **Needs attention** (failed services, sites not answering, certificates, failed deploys and backups, crashed game servers, a full disk), server load and recent deploys |
| **Hosting → Clients** | clients, their packages and limits, usage, suspension, signing in as a client |
| **Hosting → Sites** | the list of sites; a site's detail page with its status, processes, logs and actions, and the **Deploy**, **Files**, **Backups**, **DNS** and other tabs |
| **Hosting → Databases** | databases, their backups, phpMyAdmin and Adminer |
| **Hosting → Databases → Servers** | database servers, the database administrator password, access to databases from the internet |
| **Hosting → Game servers** | Minecraft and Factorio servers: console, players, backups, updates |
| **Hosting → Scheduled jobs** | the scheduled jobs (cron) of all sites |
| **Mail → Domains and mailboxes** | mail domains, mailboxes, aliases, forwarding, webmail, spam filtering, deliverability and sending limits |
| **Mail → Sending from sites** | sending or catching mail in Mailpit, DKIM, SPF and DMARC, relay, the mail queue and log |
| **Network → DNS** | zones on this server or in Cloudflare, records, checks, secondary DNS, DNSSEC |
| **Network → SSL** | certificates of all domains and their status, the root certificate of the internal certificate authority |
| **Server → Load** | CPU, memory, disks and network live and in 30-day charts, load by site |
| **Server → Logs** | logs of the server's services (mail, proxy and certificates, SSH, fail2ban, DNS, the agent) with filters and live following |
| **Server → Processes** | all processes with search and ending them, what takes disk space by folder |
| **Server → Services** | systemd services including sites' workers: start, stop, restart |
| **Server → System** | server name, time zone, NTP, swap, network, public address, disk health (SMART) |
| **Server → Packages** | search and install Debian packages, hold a version, remove |
| **Server → PHP** | PHP versions, extensions, adding another version, FrankenPHP |
| **Server → Backup storage** | copies of backups in S3, on FTP(S), SMB (NAS) or another disk, the nightly server backup, the recovery key |
| **Server → Modules** | add and remove modules, database servers, Valkey and Redis; the two-factor sign-in policy |
| **Server → Mirror** | a second server as a mirror, replication status, failover |
| **Server → Users** | panel accounts |
| **Security → Firewall** | firewall rules, panel access from chosen addresses only, blocking by country |
| **Security → Fail2ban** | blocked addresses and unblocking them |
| **Security → SSH** | who is connected over SSH, ending a connection, recent sign-ins |
| **Security → Updates** | WSPanel upgrades, packages to update (security ones separately), automatic updates, server restart |
| **Security → Audit** | exactly what the agent did on the server, and when |
| **Account → Integrations** | the GitHub connection, connected accounts and organisations |
| **Account → API and CLI** | API tokens for scripts and the `wspanel` command |
| **Account → Notifications** | channels (e-mail, Slack, Discord, Telegram, ntfy) and the events you want to hear about |
| **Help → Documentation** | this handbook inside the panel, in the panel's language; works without internet access |

Some items appear only once you switch the matching module on:
**Clients** with the clients module, **Game servers** with game servers,
and mailboxes in **Mail → Domains and mailboxes** with the mail module.

## Search

Press **⌘K** (macOS) or **Ctrl+K** (Windows, Linux) and start typing.
Search finds a site or a database by name and opens its detail page.

## The panel's language

The panel is in Czech and English. Each user chooses their own language:

1. Open the account menu at the top right.
2. Choose **English** or **Čeština**.

The choice is saved with the account and applies on every computer. A new
user gets the server's default language, which is Czech.

::: info
**Help → Documentation** shows this handbook in the language you have set in
the panel. The **Online handbook** button opens the same page on the website.
:::

## Administrator and client

What you see in the panel depends on your account's role.

| | Administrator | Client |
|---|---|---|
| Sites, databases, scheduled jobs | all | their own only |
| DNS zones and mail | all | their own only |
| Game servers | all | their own only |
| Clients and packages | manages them | sees their package and usage on the **Overview** |
| Server, security, modules | manages them | does not see them |
| Panel accounts | manages them | only their own sign-in |

A client signs in to the same panel at the same address. The panel checks
the limits of their package on every action: when a client hits a limit,
the panel tells them which one.

::: tip
An administrator can see the panel through a client's eyes. In
**Hosting → Clients**, open the client and choose **Sign in as the
client**. **Back to administration** in the bar at the top takes you back.
:::

## Related

- [Core concepts](/en/guide/concepts)
- [After installation](/en/installation/first-steps)
- [Clients and packages](/en/clients/overview)
- [Notifications](/en/server/notifications)

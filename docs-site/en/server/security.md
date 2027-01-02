---
description: How WSPanel is secured, and how to restrict panel access, block countries, manage the firewall and fail2ban, require two-factor sign-in, update the system and read the audit.
---

# Security

WSPanel is built so that a compromised site, or even a compromised panel,
does not mean a compromised server or compromised neighbouring sites. This
page explains how it achieves that and describes the tools you use to
control security yourself.

The security tools are in the **Security** menu and are for administrators
only.

## The security model in brief

**The panel has no root rights.** The web interface runs as an unprivileged
user. Everything that needs system administrator rights (creating a site,
restarting a service, issuing a certificate) is done for it by the
**agent**: a small service that knows only a fixed list of operations. It
checks every request, rejects unknown parameters and never runs commands
through a shell. Even an attacker in control of the panel cannot make the
agent do anything outside that list.

**Changes are checked and rolled back.** Before loading any new
configuration (PHP, the web server), the agent checks it. If the check
fails, it undoes the steps taken and the site keeps running as before.

**Every operation is recorded.** What the agent did on the server is in
the [audit](#audit).

**Hard limits for apps.** The sites' apps and workers may use at most 60 %
of the server's memory together (the system slows them down from 50 %) and
a limited number of processes. One broken site cannot exhaust the server.
When memory runs short, they go before the web server and the databases.

## Site isolation

Every site is kept apart from the others:

- **Its own system user** `web_<domain>` and its own folder, which other
  sites cannot see into.
- **PHP** may only reach its own site's folder, has its own temporary files
  and sessions, and has no functions for running commands.
- **Workers, Node and Python apps and deploy steps** run in an isolated
  environment: they may write only to their own site, cannot gain higher
  rights and cannot see the panel's configuration.
- **The web server does not serve other people's files.** A link (symlink)
  to another site's file is not served, so a site cannot use one to read,
  say, another site's configuration. PHP files and hidden files (starting
  with a dot) are never served as static files.
- **SSH and SFTP** allow no tunnels or port forwarding, only the panel
  manages keys, and fail2ban watches for password guessing. See
  [Files, SSH and SFTP](/en/sites/files).
- **Databases** each have their own user with rights to that database only.
  Temporary access through phpMyAdmin or Adminer lasts 30 minutes and
  covers one database. Even restoring a database from a backup runs with
  rights to that site's database only.
- **Mail:** a site may send only as its own domain.

### App ports

The sites' own servers (Node and Python apps, Reverb, a site's Valkey)
listen only inside the server. Only the front proxy, the agent and the
site's own user may connect to them. Another site's shell therefore cannot
get round a site's password, IP restrictions or maintenance mode.

Node and Reverb get ports below 1024, which only a service with explicit
permission can take. A restarting app thus cannot lose its port to another
site. The agent checks at start-up that the system really enforces these
rules; if it does not, it refuses to start Node and Reverb sites.

## Panel access from chosen addresses only {#panel-access}

The sites can stay public while the panel is reachable only from your
office or VPN.

1. Open **Security → Firewall → Panel access**.
2. In **Allowed addresses and networks**, enter addresses or networks, for
   example `203.0.113.7` or `10.8.0.0/24`. Empty means from anywhere.
3. Decide whether to keep **Webhooks and the CI API reachable from anywhere
   (deploys from GitHub keep working)**.
4. Save.

To every other address the panel answers as a page that does not exist
(404). The sites are not affected. The restriction also covers Mailpit,
phpMyAdmin and Adminer, because they run under the panel's domain.

- The panel refuses to save a list that does not include the address you
  are using it from.
- From the server itself (`127.0.0.1`) the panel is always reachable.
- With webhooks off, GitHub cannot start a deploy itself. Use automatic
  deploys by watching the repository, which need no connection from
  outside; see [Connecting GitHub](/en/deploy/github).
- A panel GitHub cannot reach can receive webhooks through a site's
  domain: GitHub then calls a single signed address of the site, and
  nothing else of the panel is reachable through the sites' domains.

You can set the same thing at install time with
`--panel-allow=10.8.0.0/24,203.0.113.7`.

::: warning
If you lock yourself out of the panel (your address changed), open it
through an SSH tunnel:

```sh
ssh -L 8443:127.0.0.1:443 root@<server>
```

and in the browser go to `https://<panel domain>:8443`. Fix the address
list there. Running the installer again with `--panel-allow=any` also
removes the restriction.
:::

## Country blocking

**Security → Firewall → Country blocking** drops new connections from the
addresses of chosen countries. The address lists are refreshed every week.

1. In **Blocked countries**, choose the countries.
2. In **What to block**, choose:
   - **Server administration only (SSH, a panel on its own port)**: sites
     and mail stay reachable from anywhere,
   - **The whole server, sites and mail included**.
3. Save.

Your address at the moment of saving and the addresses in **Panel access**
are never blocked. The rules survive a server restart.

::: info
"Server administration only" does not protect a panel that shares port 443
with the sites; that is what **Panel access** is for. Recognising a country
from an IP address is not perfect and a VPN gets round it. Treat it as a
sieve against mass attacks, not as a lock.
:::

## Firewall

**Security → Firewall** shows the firewall (UFW) rules and status.

1. Choose **Add rule**.
2. Enter the **Port**, the **Protocol** and **From (IP or network)**; empty
   means from anywhere.
3. Choose **Allow** or **Deny** and save.

When you allow a port from anywhere, the panel shows what runs on it now. If
the program runs as root or answers over unencrypted HTTP, it asks you to
confirm. It is safer to fill in **From**, or to leave the port closed and
connect through an SSH tunnel.

The SSH, 80 and 443 ports cannot be denied or deleted from the panel, so
you cannot cut off the sites or yourself. The panel opens the mail and DNS
ports itself when you install those modules. **Check status** reads the
current rules from the server.

Databases are not reachable from the internet by default. How to open them
to chosen addresses only, with encryption, is described in
[Servers and remote access](/en/databases/remote-access).

## Site protection {#site-protection}

An optional part of the panel (**Security → Site protection**). Every few
seconds it reads the records of requests to sites and recognizes:

| What | Default limit a minute |
| --- | --- |
| too many requests from one address | 1200, five times as many for a network (/24, /48 of IPv6) |
| scanning: different addresses the site does not have | 40; usual targets such as `/.env` count five times |
| password guessing: forms sent to `/login`, `/wp-login.php` and the like | 15 |
| an attack from many addresses on the whole site | 3000 and five times the usual, from at least 50 addresses |

Images, styles and scripts count as a tenth.

### Turning it on

1. Press **Turn on**. The protection **only reports** for now and blocks nobody.
2. After a few days go through **Latest events**. If somebody is there who
   should not be (a large office behind one address, monitoring), add them to
   **Limits and exceptions → Never block**, or raise the limit.
3. Choose **Blocks** at the site.

A blocked address reaches no site of the server for a time: the firewall
closes ports 80 and 443 to it, SSH stays open. For 15 minutes the first time,
four times as long at each return within a day, a day at most. You can unblock
it at once.

The local network, addresses allowed to the panel and real search engines
(Google, Bing, Seznam and others, verified by the name of the address) are
never blocked.

### Under attack mode

Cuts the limits to a quarter for an hour and blocks even at a site that
otherwise only reports. Then it turns itself off. An attack from many
addresses is announced once, and once more when it ends.

### What it cannot do

- A large attack that fills the line cannot be stopped by the server itself.
  Your provider or a service in front of the server helps.
- A site behind Cloudflare: requests come from its addresses, so they are only
  reported and have to be blocked there. Add your own proxy in front of the
  server to the exceptions, otherwise all of it would be blocked.
- Sign-ins an application sends to another address (through Livewire, for
  example) are not recognized. Limit them in the application.

If you block your own address, wait, or run
`sudo nft delete table inet wspanel_shield` on the server over SSH. The rules
come back with the next block, so add the address to the exceptions right away.

## Fail2ban

Fail2ban blocks an address that keeps failing to sign in to SSH, mail or
the databases.

**Security → Fail2ban** shows the addresses that are **Blocked now** and
what fail2ban watches. Release an address blocked by mistake (your own,
after a few wrong passwords, for example) with **Unblock**.

## SSH sign-ins {#ssh}

**Security → SSH** shows who is connected to the server now and the sign-ins of
the last 24 hours: the account, the address, and whether it came with a key
(its fingerprint) or a password. The sites' own accounts (SFTP and SSH) are
there too, with the name of the site.

**End** disconnects and also stops what runs in the connection. Signing in
again is still possible. To prevent it, remove the key, change the password or
deny the address in the [firewall](#firewall).

**Notifications** of new sign-ins are switched on in **Account →
Notifications**: tick **Sign-in to the server (SSH)** at a channel. They arrive
within a minute. Only the server's accounts are reported, not the sites', and
the same account from the same address with the same key again only after an
hour without a sign-in. In a mirror each server watches itself.

## Changing the password

A new password signs the account out of every other browser, removes the
paired phones and ends the API tokens; make new ones for your scripts.
Creating an API token and changing your own e-mail need the password.

## Two-factor sign-in

Two-factor sign-in protects an account even when the password leaks: on
top of the password it asks for a code from a phone app.

**Turning it on for your own account:** in your profile (the account menu
at the top right), choose **Turn on two-factor sign-in**, add the account
to an authenticator app on your phone and keep the backup codes in case you
lose the phone.

**Requiring it from others:**

1. Open **Server → Modules → Two-factor sign-in**.
2. In **Require**, choose **Nobody**, **Clients** or **Everyone
   (administrators too)**.
3. Save.

A user who does not have two-factor sign-in gets only to their profile
after signing in, to set it up.

::: tip
Turn on two-factor sign-in right after installation. It is the first item
of the checklist on the **Overview**.
:::

## System updates and restarts {#updates}

**Security → Updates** shows the system packages to update (security
updates separately) and whether the server is waiting for a restart
because of a new kernel or libraries.

- **Install security updates** installs only security updates, **Install
  all** installs everything. You can also tick single packages and update
  them on their own.
- While they install, the page shows apt's live output. Afterwards it is
  under **Output of the last update** (for a day after the update).
- **Automatic security updates** install them by themselves every day.
- Updates do not overwrite configuration files the panel changed.

**Restarting the server:**

1. Choose **Restart server**.
2. Pick **In a minute**, or **At a set time (e.g. at night)**.

The page shows a scheduled restart with a **Cancel restart** button.
**Automatic restart** restarts the server by itself at the set time, but
only when the automatic updates brought something that takes effect only
after a restart.

The same page also shows a new WSPanel version; see
[Updating the panel](/en/installation/updates). Packages you want to keep
at their current version are managed in
[Server → Packages](/en/server/system#packages).

::: warning
A server restart briefly takes down every site, mail and the databases.
Schedule it for the time with the least traffic.
:::

### Vulnerable packages {#vulnerable-packages}

Once a day the panel compares the installed packages with Debian's list of
security holes and with CISA's catalogue of those used in attacks. It downloads
both lists whole and sends nothing about the server anywhere. The result is in
**Security → Updates → Vulnerable packages**.

You are told at once when a package has a hole attackers already use, and
otherwise only when a fix has waited to be installed for more than a day and
a half. The panel installs nothing by itself; automatic security updates or you
do. Only Debian can be checked. Versions from other repositories (PHP, MariaDB)
are judged by their number, so a hole that is already fixed may rarely be
reported.

## Audit {#audit}

**Security → Audit** shows the last 500 operations the panel asked the
agent to carry out: which operation, when, with which parameters and with
what result. Sensitive values (`.env` contents, passwords, keys, tokens)
are never written to the audit.

Each operation also says who asked for it: the user, and the API token or
phone they came with. Jobs the panel starts by itself have no user.

The full log is on the server in `/var/log/panel-agent/audit.log`. It is
archived monthly (or at 100 MB) and 24 older files are kept.

::: info
Work done over SSH bypasses the panel and is therefore not in the audit.
That is why the panel shows on a site that SSH is turned on.
:::

## Related

- [System, packages and modules](/en/server/system)
- [Files, SSH and SFTP](/en/sites/files)
- [Servers and remote access](/en/databases/remote-access)
- [Updating the panel](/en/installation/updates)

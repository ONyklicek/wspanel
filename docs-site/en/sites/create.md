---
description: How to create a site in WSPanel, choose its mode (PHP-FPM, FrankenPHP, Node, Python) and app type, and then manage, switch off or delete it.
---

# Creating a site

In WSPanel a site is one domain with its own system user, its own folder and
its own PHP or application process. This page explains how to create a site,
what the panel sets up for it, and how to switch it on and off, change its
mode and delete it afterwards.

## Before you start

- **A public domain must point to the server** (an A record, and AAAA where
  used). Otherwise no Let's Encrypt certificate can be issued for it. If the
  panel manages your DNS, it writes the records itself (see
  [Site DNS](#site-dns)).
- **`www.` is a separate domain.** To send `www.example.com` to
  `example.com`, add it as a redirected domain after creating the site
  ([Domains and HTTPS](/en/sites/domains-ssl)).
- The **Python** mode needs Python installed on the server
  ([Node.js and Python](/en/sites/node-python#python-sites)).

## Creating a site

1. Open **Sites → New site**.
2. Under **Domain**, enter the **Domain**, for example `example.com`, and pick
   the **HTTPS certificate**:
   - **Let's Encrypt (public domain)**: free and renewed automatically,
   - **Internal certificate authority (local network)**: for
     `intranet.company.lan` and tests. For internal network domains (`.lan`,
     `.local`, `.internal`, `.test`, `.localhost`…) the panel preselects it.
3. Under **How the site will run**, choose the **Mode** and the **App type**
   (see the tables below) and, depending on the mode, the PHP, Node or Python
   version.
4. For Laravel and Symfony, tick the **Workers** that should run from the
   first deploy (see [Workers at creation](#workers-at-creation)).
5. Under **Databases** you can **Create a database** straight away (see
   [A database at creation](#a-database-at-creation)).
6. Under **DNS and mail**, choose where the site's DNS records are written
   (see [Site DNS](#site-dns)).
7. With the clients module, an administrator can assign the site to a
   **Client** under **Owner**. It then counts toward the client's package
   limits ([Clients and packages](/en/clients/overview)).
8. Confirm. The site is created in the background and you can watch the
   progress live. The **site detail** then opens, and the site already answers
   with a "Web běží" (site running) start page explaining how to continue.

::: tip
For a new project, start in **Classic (PHP-FPM)** mode and move to FrankenPHP
once the site works. That way you troubleshoot one thing at a time.
:::

### Modes

| Mode | Use it for | What it needs |
|---|---|---|
| **Classic (PHP-FPM)** | ordinary sites, WordPress, older apps | a choice of PHP version (8.1–8.5, whichever are installed) |
| **Worker (FrankenPHP)** | Laravel Octane, Symfony 7.4+: the app stays in memory between requests and answers faster | worker-safe code; PHP is set by the FrankenPHP version ([PHP](/en/sites/php#frankenphp)) |
| **Node SSR** | Nuxt, Next.js or your own `server.js` as a long-running process | a Node version installed on the server |
| **Python** | Django, Flask, FastAPI or your own `app.py` | Python installed (**Server → Modules**) |

### App type

The app type decides the folders, the `.env`, the workers on offer and the
deploy steps. The choice depends on the mode:

| Mode | App types |
|---|---|
| Classic (PHP-FPM) | Laravel, Symfony, **Plain PHP (no framework)** |
| Worker (FrankenPHP) | Laravel, Symfony |
| Node SSR | Nuxt, Next.js, **Node (server.js)** |
| Python | Django, Flask, FastAPI, **Python (app.py)** |

What the panel sets up for each type is described in
[Laravel, Symfony and WordPress](/en/sites/frameworks) and
[Node.js and Python](/en/sites/node-python).

### Workers at creation {#workers-at-creation}

The choice appears for Laravel and Symfony only:

- **Laravel:** **Queue** and **Scheduler** are preselected; Horizon, Reverb,
  Pulse and Inertia SSR are also available. Horizon replaces the queue, so you
  cannot pick both.
- **Symfony:** Messenger and **Scheduler** are preselected.

Horizon and Pulse with Redis ingest switch on the site's Valkey. Workers start
after the first deploy. Add more at any time (**More → Add worker**, see
[Processes and workers](/en/sites/workers)).

### A database at creation {#a-database-at-creation}

The **Databases** section appears only when the server has a database server.

1. Tick **Create a database**.
2. Choose the **Engine** (MariaDB, PostgreSQL…).
3. Fill in the **Database name (also the user)**, or leave it empty: the name
   is then derived from the domain (`shop.example.com` → `shop_example_com`).

The server writes the host, name and password straight into the site's `.env`
and the password is never displayed. If the database cannot be created (for
example because of a package limit), the site is created anyway and the panel
tells you why. Add more databases at any time (**More → New database**, see
[Databases](/en/databases/overview)).

## Site DNS {#site-dns}

### At creation

| Option | What happens |
|---|---|
| **Into the zone …** | The panel already manages the zone the domain belongs to (for `shop.example.com`, say `example.com`). It adds the site's missing records and leaves existing ones alone. Preselected when such a zone exists. |
| **A new zone on this server (PowerDNS)** | Creates the zone (by default the domain without `www.`) and writes the records into it. Then set the nameservers the panel shows at your registrar. |
| **A new zone in Cloudflare** | Writes the records through the API into a zone you already have in Cloudflare. Needs a **Cloudflare API token** with the "Edit zone DNS" permission. |
| **I manage DNS elsewhere (at the registrar)** | Nothing is written. The site's **DNS** tab shows what to set. |

With the mail module there is also **Mail for the domain (mailboxes)**: it
creates a mail domain and adds MX, SPF, DKIM, DMARC and the records for
webmail and mail client set-up to DNS
([Mailboxes and webmail](/en/mail/mailboxes)).

If the DNS step fails (for example an invalid Cloudflare token), the site is
created anyway and the panel tells you what to finish on the DNS tab.

### The DNS tab

The site's **DNS** tab shows what the site needs in DNS:

- A/AAAA for the site's domain and its other domains (aliases and redirects),
- CAA, SPF and DMARC for the domain (and DKIM when there is a key),
- with mail, MX, SRV and `webmail.`, `autoconfig.`, `autodiscover.`.

For zones the panel manages, each record shows whether the zone has it
(**present** / **missing** / **different value**) and whether the site's address in
public DNS points to this server. **Add the missing ones** writes what the
zone lacks; a record with a different value is shown, never overwritten.
Without a managed zone, **Manage DNS in the panel** creates a zone on this
server (or connects Cloudflare) and fills in the records.

When DNS is at your registrar, the tab shows a table laid out the way
registrar forms expect it: the **Name** relative to the domain (`@`, `www`,
`_dmarc`…) and in full, the priority for MX and SRV in its own field (for SRV
also weight and port), the **Value** without quotes, and the status according
to public DNS. Every item can be copied. Internal network domains (`.test`,
`.lan`…) are not checked publicly.

More on zones: [DNS](/en/network/dns).

The **Public address** button says where the site's domains should point:

- **The server's address** (the default): the public address from the server's
  settings.
- **Its own address**: the site has another IP, such as a second connection,
  another router or a load balancer.
- **Not watched**: the site is behind a CDN or someone else manages its DNS. The
  panel neither suggests nor checks the A and AAAA records.

The choice only changes what the panel suggests and checks in DNS. Records
already in the zone and the site itself stay as they are.

## What the panel sets up

- a system user `web_<domain>` (no sign-in until you switch on SSH or SFTP),
- the folder `/srv/sites/<domain>` (structure below),
- a PHP-FPM pool or an application process running as that user,
- a certificate for the domain (Let's Encrypt or from the internal CA),
- an SMTP login the site uses to send mail
  ([Sending from sites](/en/mail/sending)).

## Folder structure

```
/srv/sites/example.com/
  current -> releases/<release>   # the running version (deploys switch it atomically)
  public_html -> current/public   # Plain PHP only: upload here over SFTP
  releases/
    initial/public/index.php      # start page until the first deploy or upload
    20261107T140000Z/             # releases from deploys
  shared/
    .env                          # Laravel, Plain PHP, Node, Python (Symfony: .env.local)
    storage/                      # Laravel: uploads, cache, logs
    var/log/                      # Symfony: logs
  logs/php-error.log              # PHP errors
  tmp/                            # temporary files, sessions
```

- The site root is `current/public/`; for Node and Python sites it is
  `current/`. Files outside `public/` cannot be reached from the web.
- Data and the `.env` belong in `shared/` and apply to every release. Manual
  changes in `current` are replaced by the next deploy's new release.
- You can edit files at any time over SFTP or SSH; the panel never locks them
  ([Files, SSH and SFTP](/en/sites/files)). With production OPcache, a change
  to a PHP file takes effect after the site restarts.

## The site detail

Clicking a site in **Sites** opens its **Overview**:

- **Site:** address, status (**Running** / **Not answering** / **Off**), what
  it runs on, app type, system user, site folder and site root,
- **Access and services:** SFTP/SSH connection, databases, Valkey, mail, DNS
  and the last deploy,
- **Processes and workers:** the live state of the app process and workers
  ([Processes and workers](/en/sites/workers)),
- **Logs:** PHP errors, the application log (`laravel.log`, `prod.log`) and
  the app process output.

The header holds **Open site**, **Credentials**, **Deploy** and the **More**
menu (restart, **Check response**, **New database**, **Add worker** and
more).

The site's tabs:

| Tab | What it holds |
|---|---|
| **Deploy** | deploying from Git or CI, history, rollback ([How deployment works](/en/deploy/overview)) |
| **Environment** | `.env` variables and secrets ([Environment variables](/en/sites/environment)) |
| **Console** | commands in the current release ([More site tools](/en/sites/tools)) |
| **Files** | file manager and editor ([Files, SSH and SFTP](/en/sites/files)) |
| **Valkey** | key browser, only with Valkey switched on ([Valkey and Redis](/en/sites/valkey)) |
| **Backups** | site backups and restore ([Backups and restore](/en/sites/backups)) |
| **Mail**, **DNS** | the domain's mail and its DNS records |
| **Traffic** | requests, errors and uptime ([More site tools](/en/sites/tools)) |
| **Settings** | everything configured for the site, by area |

**Settings** is split into **Domains and HTTPS**, **Access**, **Runtime and
PHP**, **Web server rules**, **Performance and debugging**, **Staging and
migration**, **Owner** and **Danger zone**. Each area has a button that opens
its editor. Each editor also has its own address (for example
`…/settings?action=tls`), so you can send someone a link to it.

## Switching on, off and restarting

**Switch the site off** (**Settings → Danger zone**):

- visitors see a "temporarily switched off" page (HTTP 503),
- the app process, workers and scheduled jobs stop and do not start again
  after a server reboot,
- files, databases and settings stay as they are,
- deploys are blocked while the site is off.

**Switch the site on** brings everything back as it was. Workers start if the
app has been deployed.

**Restart** (**More → Restart**):

- **Classic:** the site's PHP processes finish the requests they have and new
  ones replace them; the site's OPcache is cleared. No downtime, no effect on
  other sites.
- **Worker, Node and Python:** a new process starts beside the old one and
  takes new requests only once it answers; the old one finishes. No downtime.
- **Restart the workers too (queues, Horizon, Reverb…)** restarts the workers
  as well. Useful after changing the `.env`.

## Changing the mode and version

Both are in **Settings → Runtime and PHP**.

- **Mode** (for example Classic → Worker): the new backend starts next to the
  old one and the proxy switches over once it is ready. If anything fails, the
  site keeps running as before. Workers are reconfigured for the new runtime;
  any the new type does not support are removed.
- **Version:**
  - **PHP** (Classic): a new FPM pool starts next to the old one, with no
    downtime,
  - **Node:** the process restarts on the new version (brief downtime),
  - **Python:** applies from the next deploy, because each release's
    virtualenv is built for one version,
  - in **Worker** mode the PHP version cannot be chosen; it is set by the
    FrankenPHP version.

## Deleting a site

1. Open **Settings → Danger zone → Delete site**.
2. To confirm, type the domain.

The proxy configuration, processes, workers and scheduled jobs, the system
user and the SMTP login are removed.

::: danger
Deleting a site cannot be undone in the panel. The files are moved to a trash
folder on the server (`/srv/sites/.trash/`, root only), from where only the
server administrator can restore them by hand.
:::

::: info
The site's databases are kept; delete them separately under **Databases**.
The site's backups are kept too; only their schedule is removed.
:::

## Related

- [Domains and HTTPS](/en/sites/domains-ssl)
- [Laravel, Symfony and WordPress](/en/sites/frameworks)
- [How deployment works](/en/deploy/overview)
- [Files, SSH and SFTP](/en/sites/files)

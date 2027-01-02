---
description: More site tools in WSPanel – the console and quick commands, web server rules, one-click apps, network disks, traffic and XHProf profiling.
---

# More site tools

Besides deployment, files and backups, every site has a set of tools for everyday work: a console with quick commands, custom web server rules, network disks, traffic statistics and PHP profiling. Creating apps in one click belongs here too.

## Console and quick commands

The **Console** tab runs commands as the site's user in the `current` folder (the current release). The environment is the same as during a deploy: the site's tools (`php`, `composer`, `npm` in the site's versions) are on the PATH and only the site itself can be written to.

- The output shows as it runs.
- A command may run for at most 30 minutes.
- **Recent commands**: the last 30 runs stay, with their output.

### Quick commands

The panel offers the usual commands for the site type:

| Site type | Quick commands |
|---|---|
| all with Composer and npm | `composer install --no-dev -o`, `composer dump-autoload -o`, `composer outdated`, `npm ci`, `npm run build` |
| Laravel | `artisan migrate --force`, `optimize`, `optimize:clear`, `config:cache`, `queue:restart`, `storage:link`, `about` |
| Symfony | `cache:clear`, `doctrine:migrations:migrate` |
| Django | `migrate`, `collectstatic`, `check --deploy` |

Migrations ask for confirmation before they run, because they change the site's database.

### Your own command

**Your own command** runs any command line (`bash -lc`). An administrator always has it; a client only with a package that allows SSH with a shell, since they would have the same access over SSH.

::: info
Interactive programs that read from the keyboard (such as `php artisan tinker` without `--execute`) do not work in the console. Use [SSH](/en/sites/files#turning-on-ssh-and-sftp) for them.
:::

## Web server rules

**Settings → Web server rules** adds custom rules for the site in Caddy syntax, the counterpart of "additional nginx directives" in other panels. The rules apply in the order written, after the panel's access rules (password, allowed IP addresses) and before the app.

```
encode gzip zstd
header /assets/* Cache-Control "public, max-age=31536000, immutable"
redir /old-article /new-article 301
@api path /api/*
header @api X-Robots-Tag "noindex"
request_body {
	max_size 64MB
}
```

| Allowed | |
|---|---|
| directives | `header`, `request_header`, `encode`, `rewrite`, `uri`, `redir`, `respond`, `error`, `abort`, `request_body`, `vars`, `map` |
| blocks | `handle`, `handle_path`, `route` |
| matchers | `path`, `path_regexp`, `header`, `header_regexp`, `method`, `query`, `remote_ip`, `client_ip`, `protocol`, `not`, `host` |

Anything that would let the site reach beyond itself is not allowed: `reverse_proxy`, file access (`root`, `file_server`, `{file.*}`), environment variables, `import`, and changing the `Host` or `X-Forwarded-*` headers. Write the header names in `request_header` and the variable names in `vars` out, without a `{…}` placeholder or `*`; the web server's own variables (such as `client_ip`) and names starting with `wsp_` cannot be used.

The server checks the rules before applying them. Faulty rules are not used and the previous ones stay in force.

### Converting from nginx or .htaccess

Paste your existing rules into **Convert from nginx or .htaccess** and choose **Convert**.

| Source | What is converted |
|---|---|
| nginx | `return`, `rewrite … permanent/redirect`, `rewrite` (internal rewrite), `add_header`, `expires`, `gzip`, `client_max_body_size`, `deny all`, `location` blocks |
| `.htaccess` | `Redirect`, `RewriteRule` (redirect, rewrite, `[F]`), `Header set/append/unset`, `Require all denied` |

Rules with `RewriteCond` and everything else stay as a comment for you to adjust by hand. There is no need to convert the front controller (`… index.php`); the panel handles it itself.

::: tip
For ordinary redirects, a password and IP restrictions, prefer **Settings → Domains and access**; see [Domains and HTTPS](/en/sites/domains-ssl). Keep web server rules for what cannot be set there.
:::

## One-click apps

**Sites → New app** creates a site, its database and the app in one go:

| App | What the panel does |
|---|---|
| **WordPress** | downloads the current version from wordpress.org and verifies its checksum; unpacks it under the site's user, places `wp-config.php` one level above the document root (out of visitors' reach) and fills in the database access (MariaDB) and random keys |
| **Laravel** / **Symfony** | deploys the official skeleton (`laravel/laravel`, `symfony/skeleton`) like an ordinary deploy, with a fresh `APP_KEY` / `APP_SECRET` |

In the dialog, choose the database engine and name (an empty name = from the domain). WordPress always has a database, in MariaDB. For Laravel and Symfony it can be switched off (**Create a database**); the app then uses whatever its `.env` says (Laravel defaults to SQLite).

Then:

- **WordPress**: finish the setup in WordPress (site title, administrator account). It updates itself, and the files stay editable over SFTP.
- **Laravel / Symfony**: enter your repository in **Deploy → Settings**; see [Deploying from Git](/en/deploy/git).

## Disks (NAS, FTP, another disk of the server)

You can connect remote storage to a site, and the app works with it like an ordinary folder. Only the server administrator connects disks.

| Kind | What it connects |
|---|---|
| **SMB** | a Windows share, a NAS (Synology, QNAP) or Samba, SMB 1 to 3.1.1 |
| **FTP / FTPS** | an FTP server, with explicit (AUTH TLS) or implicit encryption |
| **SFTP** | a server over SSH |
| **Local disk** | a folder on another disk of this server |

### Connecting a disk

1. Open the site and go to **Settings → Disks → Connect a disk**.
2. Choose the **Kind** and fill in the server, user and password.
3. For SMB, choose **Find shared folders**: the panel asks the server which shares the account can see. Pick one and click your way into subfolders (**↑ one level up** goes back). For each folder you see whether the account may write to it.
4. Enter a name for the disk and confirm.

The disk is mounted at `/srv/sites/<domain>/mounts/<name>`. Its files belong to the site's user: the app, workers, scheduled jobs and the site's SFTP read and write them as their own. Other sites on the server cannot see into the disk.

In Laravel, just add a disk to `config/filesystems.php` with its `root` set to this path.

### A disk of the server itself

For large data that should be copied neither to the mirror nor into backups. The disk must be formatted and mounted in the system (for example at `/mnt/data`, by an `/etc/fstab` entry with the `nofail` option). A folder on the system disk is refused.

1. In **Connect a disk**, choose **Local disk**, then **Browse disks**: pick a disk and click your way into a folder. You can also type the path, for example `/mnt/data/web`. The folder is created if it does not exist.
2. If the folder already holds data, turn on **Give the files to the site**. Only their owner changes, not the content.

Several sites can use the same disk, but each needs a folder of its own.

This data is not on the [mirror](/en/high-availability/mirror). After a takeover the site runs on, but the disk's folder is empty and writing to it fails. Once the service returns to this server, the disk is connected by itself. **Back up its data separately**.

### How the disk behaves

- Only the server knows the password; the panel does not store it.
- The disk is connected again after a server restart. When it cannot be connected, the panel says why (wrong password, unreachable server, a share that does not exist).
- When the disk is not connected, writing to its folder **fails**. Nothing is silently saved to the local disk instead.
- The panel's file manager saves to a network disk directly into the file, so write permission is enough; delete permission is not needed.
- With FTP and SFTP, a file being written is uploaded to the server once it is closed. Large files therefore take a while.
- The disk is **not part of the site's backups** and does not count towards the site's disk space.
- Deleting the site disconnects the disk; the files on the NAS stay.

::: warning
When the panel reports "permission denied" after connecting, it is the **SMB server** that refused the write, not WSPanel. Give the account write permission: on Windows the "Change" permission in both the share and the NTFS security settings, on a NAS read and write access to the share. Then choose **Disks → Reconnect**.
:::

## Traffic and uptime

The **Traffic** tab shows, for 24 hours, 7 or 30 days:

- requests over time, data transferred, 5xx errors, average response time and the share of bots,
- the most visited pages (without query strings), where people came from (other sites) and the most active IP addresses,
- uptime in per cent: the server checks the site every minute.

### Page speed

The **Page speed** section measures how long the server takes to answer the app's pages. Static files (CSS, JS, images, fonts), 304 responses and WebSockets are not counted, because they would skew the result.

- **Median (p50), p95 and p99:** half, 95 % and 99 % of the pages answered within this time. The colour shows how the site is doing: green up to 300 ms, orange up to 1 s, red over 1 s. p95 matters more than the average, because it shows what the slower share of visitors gets.
- **Distribution:** what share of pages answered within 100 ms, 300 ms, 1 s, 3 s, and slower.
- **p95 over time:** each bar is an hour, or a day for a longer period. The solid colour is the average, the light part p95. An hour with a spike shows when the site slows down, for example during a nightly job or a rush of visitors.
- **Slowest pages:** sorted by the total time the server spent on them, that is requests × average time. At the top is what slows the site down most. That is where optimising pays off first, for example with [profiling](#profiling-xhprof-and-xhgui).

This is the server's response time. How long the page then takes to render images and scripts in the visitor's browser is not measured by the panel.

The statistics are computed from the site's access log every 5 minutes. Traffic is kept for 90 days, uptime checks for 30 days. The panel stores nothing else from the log.

Set up alerts for a site that stops answering in [Notifications](/en/server/notifications).

## Search (Meilisearch) {#meilisearch}

::: info
Meilisearch is an optional module. An administrator installs (and later updates) it in **Server → Modules** (**Search (Meilisearch)**). The panel downloads the official release from GitHub and checks it against its SHA-256.
:::

Each site that switches it on (**Settings → Performance and debugging → Meilisearch**) has a Meilisearch of its own:

- it runs under the site's user, on `127.0.0.1` only and on a port no one else on the server can open;
- it has a master key of its own; without it nobody else can use it;
- its data is in the site's directory (`meilisearch/`), so it counts in the site's disk space and is backed up with it;
- the client's package limits its memory (**Meilisearch per site (MB, 0 = no)**).

The address and key go into `.env`: `MEILISEARCH_HOST` and `MEILISEARCH_KEY` for Laravel Scout (for Laravel also `SCOUT_DRIVER=meilisearch`), `MEILISEARCH_URL` and `MEILISEARCH_API_KEY` for Symfony. When switching it off you can delete the indexes or keep them in the site's directory for the next time.

## Search (Typesense) {#typesense}

::: info
Typesense is an optional module. The administrator installs it in **Server → Modules** (**Search (Typesense)**). The panel downloads the official release from `dl.typesense.org` and checks it against the SHA-256 WSPanel pins for its version; a newer Typesense comes with a newer WSPanel.
:::

Typesense is fast search with typo tolerance, filters and facets, and vector search too. Each site that switches it on (**Settings → Performance and debugging → Typesense**) has its own Typesense:

- it runs under the site's user, on `127.0.0.1` only, on two ports nobody else on the server can open;
- it has an API key of its own; without it nobody else can use it;
- its data is in the site's directory (`typesense/`);
- its memory is limited by the client's package (**Typesense per site (MB, 0 = no)**). Typesense keeps its indexes in memory, so give it more than the site's data takes.

The address and key go into `.env`: `TYPESENSE_HOST`, `TYPESENSE_PORT`, `TYPESENSE_PROTOCOL` and `TYPESENSE_API_KEY` for Laravel Scout (for Laravel also `SCOUT_DRIVER=typesense`) and `TYPESENSE_URL` for Symfony. When switching it off you can delete the collections, or keep them in the site's directory for the next time.

## Search (OpenSearch) {#opensearch}

::: info
OpenSearch is an optional module. An administrator installs it in **Server → Modules** (**Search (OpenSearch)**) from the official repository and chooses how much memory to give it. Java keeps it all the time; 1 GB is enough for a few smaller sites.
:::

OpenSearch is full-text search compatible with Elasticsearch. One runs on the server, on `127.0.0.1` only, and it does not answer without a name and password. Each site that switches it on (**Settings → Performance and debugging → OpenSearch**) gets:

- a user of its own that sees and changes only the indexes starting with its prefix (`<site user>.`); the server refuses it anyone else's;
- the details in `.env`: `OPENSEARCH_HOST`, `OPENSEARCH_USERNAME`, `OPENSEARCH_PASSWORD` and `OPENSEARCH_INDEX_PREFIX` (for Laravel also `SCOUT_PREFIX`, so Scout names its indexes correctly by itself).

The client's package decides on how many of its sites OpenSearch may be on (**Sites with OpenSearch (0 = no)**). When switching it off you can delete the site's indexes; deleting the site always deletes them.

## Message queues (RabbitMQ) {#rabbitmq}

::: info
RabbitMQ is an optional module. An administrator installs it in **Server → Modules** (**Message queues (RabbitMQ)**).
:::

The server runs one RabbitMQ, on `127.0.0.1` only, without the default `guest` account. Each site that switches it on (**Settings → Performance and debugging → RabbitMQ**) gets:

- a virtual host of its own and a user that may use only it, with a limit on connections and queues;
- the details in `.env`: `RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD`, `RABBITMQ_VHOST` and `RABBITMQ_DSN`;
- the PHP extension `amqp`, on for this site only.

For Symfony Messenger, set `MESSENGER_TRANSPORT_DSN=%env(RABBITMQ_DSN)%`. Laravel needs the `vladimir-yuldashev/laravel-queue-rabbitmq` package, which reads the `RABBITMQ_*` keys. Switching it off deletes the virtual host and its messages.

## Application errors {#application-errors}

The **Performance and errors → Errors** tab collects the application's errors from the logs the site already writes, so the app has nothing to install:

- **PHP's error log** (`logs/php-error.log`): fatal errors, uncaught exceptions and warnings. Notices and deprecations are left out.
- **Laravel** (`storage/logs`) and **Symfony** (`var/log`): entries of level ERROR and above, with the exception and its stack trace.

The same error is listed once, however often it happened. The panel recognises it by the exception's type and the place in your own code (without `vendor/`), not by its text, so `Order 98` and `Order 1234` are one error. Each shows its number of occurrences, its first and last occurrence, the release and the stack trace.

- **Resolved:** hides the error. If it comes back, the panel reopens it and tells you.
- **Ignore:** the error is still counted, but the panel does not write about it.
- **Delete:** the error leaves the list. If it happens again, the panel reports it as new.

Select several errors in the list to change them at once. **Resolve all** and **Delete all** apply to the whole site, whatever the filter shows. Delete all clears the chart too and keeps the ignored errors unless you choose otherwise.

A deploy neither deletes nor resolves errors: the panel could not tell then that a fixed error came back. An open error that does not happen for 14 days is marked as resolved by itself.

The panel announces a new error in [notifications](/en/server/notifications) (Problems), at most three errors of a site at once. Errors are read every minute. Resolved and ignored errors are deleted after 30 days without an occurrence.

With a [mirror](/en/high-availability/mirror), errors are collected and resolved only on the server the site runs on. The other server says so on the tab. At a takeover the errors move with what has been resolved.

## Continuous profiling {#continuous-profiling}

The **Performance and errors → Profiling** tab shows where the site's requests spend their time. Every few milliseconds the Excimer profiler notes where in the code a request is. The overhead is about 1 %, so unlike XHProf it can run all the time, in production too.

1. An administrator installs the extension for the site's PHP version: **Server → PHP → Add extensions**, the **Continuous profiling** set (`excimer`).
2. On the Performance and errors → Profiling tab, click **Set up profiling** and choose an interval, for example 20 ms. The first data appears within five minutes.

- **Pages:** endpoints (`GET /orders/{id}`, numbers and identifiers merged) sorted by their total time.
- **Flame graph:** a rectangle's width is its share of the time. Your code is orange, libraries (`vendor/`) grey, PHP's functions (database, network, files) blue. Click to zoom in.
- **Most self time:** the functions where the time is really spent.
- **What grew:** functions whose share of the time grew most against the previous period of the same length. Useful after a deploy or when a site slows down gradually.

The data is kept for 7 days. Profiling and XHProf cannot run on one site at the same time.

## Request tracing {#tracing}

The **Performance and errors → Tracing** tab shows what the site's requests wait for: SQL queries, API calls (HTTP), Redis and rendering views. The rest is PHP's own time. The app has nothing to install. The panel measures through the `opentelemetry` extension, but needs no OpenTelemetry packages in `composer.json`.

1. An administrator installs the extension for the site's PHP version: **Server → PHP → Add extensions**, the **Tracing** set (`opentelemetry`).
2. On the Performance and errors → Tracing tab, click **Set up tracing**. Choose a share of requests, for example 5 %, and a slow-request limit, for example 1 s. Slow requests are always traced.

- **N+1 queries:** the panel warns when the same query repeats five times or more in one request. Usually eager loading (`with()`) or a JOIN is missing.
- **Where the time goes:** each page's average request split into SQL, HTTP, cache, views and the rest of PHP.
- **Slowest SQL queries** and **External services (APIs)**: sorted by total time.
- **Slowest requests:** click one to see its waterfall, that is what the request did and when.

Only the shape of SQL queries is stored; values are replaced by `?`. For API calls only the service is stored (`https://api.example.com`), not the path or parameters. The data is kept for 7 days. Tracing and XHProf cannot run on one site at the same time; tracing and continuous profiling can.

## Diagnostics {#diagnostics}

The **Performance and errors → Diagnostics** tab is on sites in Classic (PHP-FPM) mode. It shows what the site is doing right now and where it loses time. At the top is advice, when the panel finds a problem in the numbers, for example a full OPcache or requests waiting for a free worker.

- **PHP-FPM workers:** how many processes are busy out of those allowed, the most at once, how many requests waited in the queue, and which requests are running right now. It refreshes every 15 s. When the worker limit is reached often, raise the site's [number of PHP processes](/en/sites/php#php-processes), or speed up the slowest pages.
- **OPcache:** hit rate, memory use, number of scripts and restarts. OPcache is shared by every site on the same PHP version.
- **Slow requests:** the **Slow requests** button sets a limit, for example 3 s. For a longer request, PHP-FPM records where in the code it was (the call stack). The panel groups the records by the place in your own code, that is without `vendor/`. It costs the server almost nothing and can stay on.
- **Slow SQL queries:** queries of the site's databases longer than the server's limit, grouped by the query's shape (values replaced by `?`) and sorted by total time. A site sets the limit for its own databases with the **The site's slow SQL** button. An administrator sets the server's default with **Server slow SQL**. MariaDB and PostgreSQL both apply it without a restart. PostgreSQL keeps the limit per database. MariaDB records at the lowest limit, and each database shows only the queries over its own limit. So far this covers the shared servers only, not a site's dedicated instance.

### Step debugging with Xdebug

Xdebug must be installed for the site's PHP version (**Server → PHP → Add extensions**, the **Debugging** set). By default it is off for every site, so it does not slow them down.

Xdebug takes its mode when PHP starts. A debugging site therefore gets its own PHP-FPM with Xdebug for the time it debugs: the same pool under the same user, just in a separate instance. The web server sends the site's requests there. Every other site stays on the main PHP-FPM, where Xdebug is off, so debugging does not slow them down at all. When debugging is switched off or expires, the site goes back to the main PHP-FPM and the instance is removed.

1. In the site's Diagnostics, click **Switch on Xdebug** and choose for how long (30 minutes to 8 hours). After that it switches itself off.
2. In the IDE (PhpStorm, VS Code), start listening on port 9003.
3. From the computer running the IDE, open the tunnel with the command the panel shows, for example `ssh -N -R /srv/sites/<site>/tmp/xdebug.sock:localhost:9003 <user>@<server>`. The connection goes through a unix socket in the site's own directory, so no other user of the server can intercept it. The site needs SSH access switched on.
4. Only a request carrying the `XDEBUG_TRIGGER` key the panel shows starts debugging. Use the Xdebug Helper browser extension, a URL parameter or a cookie.
5. In the IDE, map the path `/srv/sites/<site>/current` to the project root.

## Profiling (XHProf and XHGui)

::: info
Profiling is an optional module. The server administrator turns it on in **Server → Modules** (**PHP profiling (XHProf + XHGui)**), or during installation with `--xhprof=yes`.
:::

XHProf measures how much time and memory the app's individual functions took, and XHGui presents the results. Profiling works for sites in PHP-FPM (classic) mode.

### Switching it on

1. Open the site and go to **Settings → Performance and debugging → Profiling (XHProf)**.
2. Turn on **Profile requests**.
3. Set **How many requests to profile (%)**. Each profiled request is several times slower; a few per cent is enough in production.
4. Set **How long to measure (hours)**, at most 168. Profiling then switches itself off.
5. Save.

### Viewing the results

**Open XHGui** (in **Settings → Performance and debugging**, on the site overview or in the **More** menu) opens `https://<domain>/_wsp_xhgui/` through a one-time link from the panel. The link is valid for 2 minutes and only once. The sign-in is then kept by a cookie for this domain and path only, for 8 hours. Without a link from the panel, nobody gets into XHGui.

### Security and impact

- The XHProf extension is loaded only into the PHP of sites that have profiling on; other sites are not affected.
- Profiles stay in the site folder (`xhgui/`) and only those who can see the site can see them. Environment variables (passwords from `.env`) are not stored in the profiles.
- XHGui runs on the site's domain under its user and reads only its own profiles. Nothing the site controls can reach the panel.
- Profiling is not possible in FrankenPHP worker mode: the app stays in memory, so only its start-up would be measured.

When no site uses the module, uninstall it in **Settings → Performance and debugging** with **Uninstall XHProf**.

## Related

- [Files, SSH and SFTP](/en/sites/files)
- [Domains and HTTPS](/en/sites/domains-ssl)
- [Laravel, Symfony and WordPress](/en/sites/frameworks)
- [Load and logs](/en/server/monitoring)

---
description: Per-site PHP settings, PHP versions and extensions on the server, and the FrankenPHP worker mode in WSPanel.
---

# PHP

PHP sites run either in **Classic (PHP-FPM)** mode, where each site has its own
PHP-FPM pool on the PHP version you choose, or in **Worker (FrankenPHP)** mode,
where the app stays in memory between requests. This page covers a site's PHP
settings, managing PHP versions and extensions on the server, and working with
FrankenPHP.

## A site's PHP settings

1. On the site detail, open **Settings → Runtime and PHP → PHP settings** (or
   **More → PHP settings**).
2. Fill in only the values you want to change. An empty field means the
   default in the table.
3. Save.

| Setting | Default | Example | Note |
|---|---|---|---|
| `memory_limit` | `256M` | `512M` | 16M–8G, `-1` = no limit |
| `upload_max_filesize` | `64M` | `256M` | the largest uploaded file |
| `post_max_size` | `72M` | `260M` | the whole request; set it at least to `upload_max_filesize` |
| `max_execution_time` | `30` | `120` | seconds |
| `max_input_time` | `60` | `120` | seconds |
| `max_input_vars` | `5000` | `10000` | large forms (WooCommerce, Shopware…) |
| `session.gc_maxlifetime` | `1440` | `7200` | session lifetime in seconds |
| `date.timezone` | `UTC` | `Europe/London` | chosen from a list |
| `display_errors` | off | | keep it off in production; errors go to the site's log |
| `error_reporting` | production | | production (without deprecated), all (`E_ALL`), fatal errors only |
| `allow_url_fopen` | on | | open URLs as files |
| `short_open_tag` | off | | short tags `<?` |

How the values are applied:

- **Classic:** they are written to the site's PHP-FPM pool and PHP reloads
  gracefully, with no downtime. The app can still change them with
  `ini_set()`. An invalid configuration is not used and the previous one stays
  in force.
- **Worker:** they are written to the site's FrankenPHP configuration and the
  app restarts (a few seconds of downtime).

### Worker mode only

| Setting | Default | Note |
|---|---|---|
| **Number of FrankenPHP workers** | by CPU count (2–8) | more workers = more concurrent requests and more memory |
| **Recycle a worker after N requests** | `500` | guards against memory leaks; `0` = never |

## What a site's PHP may not do

To keep the sites on one server apart, every site has these limits:

- PHP sees only its own site folder (`open_basedir`) and keeps temporary files
  and sessions in the site's `tmp/`.
- Functions that run commands (`exec`, `shell_exec`, `system`, `popen`…)
  are disabled. Plugins and libraries that need them will not work.
  `proc_open` is allowed, as Laravel and Symfony (`Process`) need it. A
  process it starts runs as the site's user and is not bound by
  `open_basedir`.
- PHP errors are written to the site's `logs/php-error.log`, not to the page.

More on isolation: [Security](/en/server/security).

::: info
In the production configuration, OPcache does not check files for changes.
When you edit a PHP file by hand over SFTP or in the file manager, the change
takes effect after a **Restart**. Deploys restart the site themselves.
:::

## Number of PHP processes {#php-processes}

One PHP-FPM process handles one request; further requests wait in the queue. A
Classic site has at most 10 processes, or as many as the client's package
gives. Set another number for the site under **Settings → Runtime and PHP →
PHP processes → Number** (1 to 200, empty = the default).

- A client can set at most what the package allows
  ([Clients and packages](/en/clients/overview)). When the package's limit goes
  down, so does the site; its own number comes back once the package allows it.
- Processes start only when they are needed and end after two minutes without
  work, so a higher limit takes no memory by itself.
- The panel warns the administrator when the processes of all sites would not
  fit in the server's memory at once. It counts 64 MB per process; what an
  application really takes differs.

[Diagnostics](/en/sites/tools) show whether a site reaches its limit. In Worker
mode, concurrency is set by **Number of FrankenPHP workers** in **PHP
settings**.

## A site's PHP version

Switch a Classic site to another version under **Settings → Runtime and PHP →
Version**. A new PHP-FPM pool starts next to the old one and the site switches
to it, with no downtime. The versions installed on the server are offered.

## PHP versions and extensions on the server

The **Server → PHP** page shows the installed PHP-FPM versions, which sites
use them, their extensions and the version marked as the default for new
sites.

- **Install a PHP version:** installs a version from 7.4 to 8.6 with the usual
  set of extensions (intl, mbstring, xml, curl, zip, gd, redis…), database
  drivers included. Sites can then choose it under **Settings → Runtime and
  PHP → Version**.
- **Versions marked EOL** no longer get security fixes and may not be safe. Use
  them only for an application that does not run on a newer version, and move
  the site as soon as you can (**Move sites**). Profiling, tracing and XHProf
  cannot be switched on with PHP 7.4; for PHP 7.4 and 8.0 the panel downloads
  the official Composer, as Debian's does not run on them.
- **Add extension:** installs `php8.x-…` packages from the packages.sury.org
  repository (for example imagick, mongodb, amqp, xdebug) for every ticked PHP
  version at once and reloads PHP-FPM gracefully. **Sets** make choosing
  easier: Laravel, Symfony, WordPress, Images, Cache, Microsoft SQL Server,
  MongoDB, RabbitMQ and Debugging. Anything a version already has, or the
  repository does not publish for it, is skipped.
- **Remove extension:** removes it for the whole PHP version.

### Extensions per site

Like the PHP selectors of professional hosting, each PHP version has a **base set** for every site: intl, mbstring, xml, curl, zip, gd, bcmath, the database drivers, redis, apcu and OPcache, and with them everything that comes with PHP (ctype, dom, exif, fileinfo, iconv, openssl, sockets, sodium, tokenizer…, on the command line pcntl too). It holds all that Laravel, Symfony, Horizon and Filament require, and so does the Worker mode (FrankenPHP): a new site has nothing to install. A site turns any other extension on for itself:

- **Site settings → Runtime and PHP → PHP extensions:** the ticked extensions are loaded by this site only. That covers its PHP-FPM and its command-line PHP, so deploys, SSH, workers and scheduled tasks. What the server does not have yet, the panel installs and leaves off for the other sites.
- **Server → PHP → Extension scope:** an administrator can turn an installed extension on for every site of a version, or leave it to the sites that turn it on. A “chosen sites” badge marks which.
- **The batch install** (Server → PHP → Add extensions) asks whether to turn the extensions on for every site or only offer them.

Xdebug and OPcache are loaded when PHP starts. So they cannot be switched on for one site in its pool, only through an own PHP-FPM instance (see Isolated site and [Diagnostics](/en/sites/tools#diagnostics)).

### Isolated site

**Site settings → Runtime and PHP → Isolation** runs the site in its own PHP-FPM:

- its own processes and its own OPcache, nothing shared with the other sites on the same PHP version;
- memory and CPU limits from the client's package (**PHP memory of an isolated site**, **PHP CPU of an isolated site**), applied through systemd;
- a change of the package, or moving the site to another client, updates the limits at once.

Isolation costs a little more memory, because the site has its own master process and its own OPcache. It suits large or sensitive sites, and clients who must not affect the others.

### Extensions installed automatically

None of this has to be done by hand:

- **On deploy:** before `composer install` the panel reads the `ext-*`
  requirements from `composer.json` and `composer.lock`. It installs the
  extensions the site's PHP version lacks and records them in the deploy log.
  Turn this off under **Deploy → Settings → Install the PHP extensions**.
- **On a PHP version change** (for one site, or for several with **Move
  sites**): the target version gets the extensions the site needs. These are
  composer's requirements, or for a site without composer, the extensions its
  current version had.

Debugging and profiling extensions (Xdebug, PCOV, XHProf…), Swoole and the
MSSQL drivers are never installed automatically. Only an administrator adds
them; a deploy just lists them in its log.

### Microsoft SQL Server (MSSQL)

Sites can connect to a SQL Server that runs elsewhere (Windows Server, Azure
SQL). SQL Server itself is not installed on the panel's server.

1. Under **Server → PHP → Add extension**, choose the **Microsoft SQL Server**
   set (`sqlsrv`, `pdo-sqlsrv`).
2. Accept the licence of Microsoft ODBC Driver for SQL Server. The panel adds
   Microsoft's repository (only for `msodbcsql18` and `mssql-tools18`) and
   installs the extensions.
3. **Test MSSQL** checks that the server connects and signs in. For a server
   with a self-signed certificate, turn on **Trust the certificate** and set
   `TrustServerCertificate=1` in the app.

In Laravel, `DB_CONNECTION=sqlsrv` with the server's details in `.env` is all
it takes.

::: warning
A removed extension stops working for **every** site on that PHP version.
Before removing one, check which sites use the version.
:::

## FrankenPHP {#frankenphp}

**Worker (FrankenPHP)** mode keeps the app in memory between requests. The app
does not boot again for every request, so it answers faster (typically in
single to low double-digit milliseconds instead of tens to hundreds).

### What the app needs

- **Laravel:** the Octane package and the file `public/frankenphp-worker.php`:

  ```sh
  composer require laravel/octane
  php artisan octane:install --server=frankenphp
  ```

  Without `public/frankenphp-worker.php` the site will not run in Worker mode.
- **Symfony:** version 7.4 or newer with the Runtime component
  (`vendor/autoload_runtime.php`).
- **Worker-safe code:** no state in static properties or singletons that
  carries over from one request to the next. For Laravel, see the Octane
  documentation.

### Moving to FrankenPHP

1. Add Octane to the repository (Laravel) and deploy the release while still
   in Classic mode. Nothing changes yet.
2. Open **Settings → Runtime and PHP → Mode** and choose **Worker
   (FrankenPHP)**. The new backend is prepared next to the old one and the
   proxy switches over once it is ready.
3. Deploy later releases as usual. After each deploy the panel replaces the
   FrankenPHP workers with no downtime.

### What changes in Worker mode

- The site is served by FrankenPHP with the PHP built into it. The version is
  shown on **Server → PHP** and when choosing the mode. A different minor
  version from the system PHP is normal, and the version cannot be chosen per
  site.
- FrankenPHP has a fixed set of extensions, listed on **Server → PHP**. The
  PHP-FPM extensions do not apply to it. A new FrankenPHP version is installed
  under **Server → Services**.
- The `php` command over SSH and in deploy steps is FrankenPHP's PHP.
- **The site's workers** (queues, Horizon, scheduler, Reverb) still run on the
  system PHP CLI: the site's version, otherwise the newest installed one.
  The CLI built into FrankenPHP cannot handle signals reliably, so workers
  would not stop cleanly during a deploy. Any extension the workers need must
  therefore also be in the system PHP.
- XHProf profiling is not available in Worker mode.

## Troubleshooting

- **A Worker-mode site returns 502:** `public/frankenphp-worker.php` or the
  Octane package is missing. Add them and deploy again.
- **A change to a PHP file has no effect:** restart the site (OPcache).
- **The app reports a missing extension:** install it under **Server → PHP**
  for the version the site runs on. In Worker mode, check FrankenPHP's list of
  extensions.
- **A plugin reports that `exec` is disabled:** functions that run commands
  are disabled on purpose; the plugin will not run on WSPanel.

## Related

- [Creating a site](/en/sites/create)
- [Laravel, Symfony and WordPress](/en/sites/frameworks)
- [Processes and workers](/en/sites/workers)
- [System, packages and modules](/en/server/system)

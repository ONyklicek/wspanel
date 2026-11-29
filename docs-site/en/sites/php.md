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
2. Fill in only the values you want to change. An empty field means PHP's
   default.
3. Save.

| Setting | Default | Example | Note |
|---|---|---|---|
| `memory_limit` | `256M` | `512M` | 16M–8G, `-1` = no limit |
| `upload_max_filesize` | `2M` | `64M` | the largest uploaded file |
| `post_max_size` | `8M` | `64M` | the whole request; set it at least to `upload_max_filesize` |
| `max_execution_time` | `30` | `120` | seconds |
| `max_input_time` | `60` | `120` | seconds |
| `max_input_vars` | `1000` | `5000` | large forms (WooCommerce, Shopware…) |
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
- Functions that run commands (`exec`, `shell_exec`, `system`, `proc_open`…)
  are disabled. Plugins and libraries that need them will not work.
- PHP errors are written to the site's `logs/php-error.log`, not to the page.

More on isolation: [Security](/en/server/security).

::: info
In the production configuration, OPcache does not check files for changes.
When you edit a PHP file by hand over SFTP or in the file manager, the change
takes effect after a **Restart**. Deploys restart the site themselves.
:::

For clients, the package limits the number of concurrent PHP processes per
site ([Clients and packages](/en/clients/overview)). Without a package, a site
gets up to 10 PHP-FPM processes, started on demand.

## A site's PHP version

Switch a Classic site to another version under **Settings → Runtime and PHP →
Version**. A new PHP-FPM pool starts next to the old one and the site switches
to it, with no downtime. The versions installed on the server are offered.

## PHP versions and extensions on the server

The **Server → PHP** page shows the installed PHP-FPM versions, which sites
use them, their extensions and the version marked as the default for new
sites.

- **Install a PHP version:** installs a version from 8.1 to 8.5 with the usual
  set of extensions (intl, mbstring, xml, curl, zip, gd, redis…), database
  drivers included. Sites can then choose it under **Settings → Runtime and
  PHP → Version**.
- **Add extension:** installs a `php8.x-…` package from the
  packages.sury.org repository (for example imagick, swoole, mongodb, xdebug)
  and reloads PHP-FPM gracefully.
- **Remove extension:** removes it for the whole PHP version.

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

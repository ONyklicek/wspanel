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

Anything that would let the site reach beyond itself is not allowed: `reverse_proxy`, file access (`root`, `file_server`, `{file.*}`), environment variables, `import`, and changing the `Host` or `X-Forwarded-*` headers.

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

## Network disks (NAS, FTP)

You can connect remote storage to a site, and the app works with it like an ordinary folder. Only the server administrator connects disks.

| Kind | What it connects |
|---|---|
| **SMB** | a Windows share, a NAS (Synology, QNAP) or Samba, SMB 1 to 3.1.1 |
| **FTP / FTPS** | an FTP server, with explicit (AUTH TLS) or implicit encryption |
| **SFTP** | a server over SSH |

### Connecting a disk

1. Open the site and go to **Settings → Network disks → Connect a disk**.
2. Choose the **Kind** and fill in the server, user and password.
3. For SMB, choose **Find shared folders**: the panel asks the server which shares the account can see. Pick one and click your way into subfolders (**↑ one level up** goes back). For each folder you see whether the account may write to it.
4. Enter a name for the disk and confirm.

The disk is mounted at `/srv/sites/<domain>/mounts/<name>`. Its files belong to the site's user: the app, workers, scheduled jobs and the site's SFTP read and write them as their own. Other sites on the server cannot see into the disk.

In Laravel, just add a disk to `config/filesystems.php` with its `root` set to this path.

### How the disk behaves

- Only the server knows the password; the panel does not store it.
- The disk is connected again after a server restart. When it cannot be connected, the panel says why (wrong password, unreachable server, a share that does not exist).
- When the disk is not connected, writing to its folder **fails**. Nothing is silently saved to the local disk instead.
- The panel's file manager saves to a network disk directly into the file, so write permission is enough; delete permission is not needed.
- With FTP and SFTP, a file being written is uploaded to the server once it is closed. Large files therefore take a while.
- The disk is **not part of the site's backups** and does not count towards the site's disk space.
- Deleting the site disconnects the disk; the files on the NAS stay.

::: warning
When the panel reports "permission denied" after connecting, it is the **SMB server** that refused the write, not WSPanel. Give the account write permission: on Windows the "Change" permission in both the share and the NTFS security settings, on a NAS read and write access to the share. Then choose **Network disks → Reconnect**.
:::

## Traffic and uptime

The **Traffic** tab shows, for 24 hours, 7 or 30 days:

- requests over time, data transferred, 5xx errors, average response time and the share of bots,
- the most visited pages (without query strings), where people came from (other sites) and the most active IP addresses,
- uptime in per cent: the server checks the site every minute.

The statistics are computed from the site's access log every 5 minutes. Traffic is kept for 90 days, uptime checks for 30 days. The panel stores nothing else from the log.

Set up alerts for a site that stops answering in [Notifications](/en/server/notifications).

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

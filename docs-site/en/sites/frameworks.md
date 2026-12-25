---
description: What WSPanel sets up by itself for Plain PHP and WordPress, Laravel, Symfony and Inertia SSR, and what you need to do in the app.
---

# Laravel, Symfony and WordPress

A site's **App type** decides how the panel prepares it: the folders in
`shared/`, the keys in `.env`, the workers on offer and the deploy steps. This
keeps the services the panel runs (databases, Valkey, mail, Reverb) in line
with the app's configuration, and you do not have to write any of it by hand.

| App type | Shared `.env` | Shared folders | Deploy |
|---|---|---|---|
| **Plain PHP (no framework)** | `shared/.env` | | not needed; upload the files over SFTP |
| **Laravel** | `shared/.env` | `storage/` | Composer, npm, migrations, `storage:link`, `optimize` |
| **Symfony** | `shared/.env.local` | `var/log/` | Composer, npm, Doctrine migrations, `asset-map:compile`, `cache:warmup` |

## One-click apps

**Sites → New app** creates a site, its database and the app itself:

- **WordPress:** downloads the current version from wordpress.org and verifies
  its checksum. It puts `wp-config.php` one level above the site root (out of
  visitors' reach) and fills in the database access (MariaDB) and random keys.
  You finish the site name and the admin account in WordPress. WordPress
  updates itself, and the files stay editable over SFTP.
- **Laravel / Symfony:** deploys the official skeleton (`laravel/laravel`,
  `symfony/skeleton`) as an ordinary deploy, with a new `APP_KEY` /
  `APP_SECRET`. Then enter your own repository under **Deploy → Settings**.

Choose the database engine and name in the dialog (an empty name = derived
from the domain). WordPress always gets a MariaDB database. For Laravel and
Symfony the database can be switched off; the app then uses whatever its own
`.env` says (Laravel defaults to SQLite).

## Plain PHP and WordPress

For sites without a framework, choose the app type **Plain PHP (no
framework)**. You do not need a Git deploy; upload the files over SFTP:

1. On the site detail, open **Settings → Access → SSH / SFTP** and choose
   **SFTP only**. Paste a public key, or choose **Generate password**.
2. Connect with an SFTP client (FileZilla, Cyberduck, WinSCP, `sftp`):
   - server: the panel's domain or the server's IP, port 22,
   - user: `web_<domain>`,
   - the password or key.
3. Upload the site into the `public_html/` folder, replacing the start page
   `index.php`.
4. Create a database under **More → New database**. The panel writes its
   credentials to `~/shared/.env` (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`,
   `DB_PASSWORD`), and they are also shown under the site's **Credentials**.
   Put them into the app's configuration.

### Installing WordPress by hand

1. Download and unpack WordPress.
2. Upload the contents of the `wordpress/` folder into `public_html/`.
3. Create the site's database and copy the details from **Credentials** into
   `wp-config.php`.
4. Open the site and finish the installation.

::: warning
A site's PHP cannot call `exec`, `shell_exec`, `system` and the like, and sees
only its own site folder. Plugins that need either will not work
([PHP](/en/sites/php)).
:::

Moving a finished site from cPanel, another panel or a server without a
panel is covered in [Moving to WSPanel](/en/migration/overview).

## Laravel

### What the panel sets up by itself {#what-the-panel-sets-up}

| Action in the panel | What is written to `.env` |
|---|---|
| first deploy | `APP_KEY`, if the shared `.env` has none yet (then it is kept) |
| new database | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Valkey / Redis | `REDIS_CLIENT=phpredis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT`, `REDIS_PASSWORD`; depending on the chosen use, `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` = `redis` (otherwise `database`) |
| **Reverb** worker | `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID/KEY/SECRET` (generated once), `REVERB_HOST=127.0.0.1` and Reverb's port, `VITE_REVERB_HOST=<domain>`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https` |
| **Horizon** worker | switches on the site's Valkey (evicts nothing, saves to disk), `QUEUE_CONNECTION=redis` |
| **Pulse** worker with Redis ingest | switches on Valkey, `PULSE_INGEST_DRIVER=redis` |
| **Inertia SSR** worker | `INERTIA_SSR_URL=http://127.0.0.1:<port>`, `INERTIA_SSR_ENABLED=true` |
| mail | `MAIL_*` according to the mail mode (sends, or captures in Mailpit) |

Keys the panel does not know are left unchanged. Valkey cannot be switched
off while the site has Horizon or Pulse with Redis ingest.

### What a deploy does

1. Fetches the code (or unpacks the CI artifact) into a new release.
2. Links `.env` and `storage/` from `shared/`.
3. `composer install --no-dev --optimize-autoloader`.
4. `npm ci && npm run build`, when enabled and the repository has a
   `package.json`.
5. `artisan migrate --force`, `storage:link`, `optimize` and your own
   commands.
6. Switches `current` to the new release, restarts PHP and the workers and
   checks that the site answers.

If the repository versions a `public/storage` folder (for example with just a
`.gitignore`), the deploy replaces it with a link to `storage/app/public` so
that public uploads are visible. In detail:
[How deployment works](/en/deploy/overview).

### Reverb

- Browsers connect to `wss://<domain>/app/…`. The proxy hands the WebSocket
  to Reverb on the port the panel gave it. HTTPS ends at the proxy.
- Reverb's HTTP API (`/apps`) is not reachable from outside: the app sends
  events to it directly on the server.
- `VITE_REVERB_*` reach the frontend during `npm run build`. If you build in
  CI, they must already be in the `.env` there.

### Several domains

One Laravel app can serve several domains with `Route::domain()`; see
[Domains and HTTPS](/en/sites/domains-ssl#one-site-on-several-domains).

## Symfony

- The server's configuration lives in `shared/.env.local`. The `.env` in the
  repository stays a template with defaults.
- The panel writes `DATABASE_URL` (database), `REDIS_URL` (the site's Valkey)
  and `MAILER_DSN` (mail).
- The first deploy generates `APP_SECRET`.
- A deploy runs Doctrine migrations (when enabled), `asset-map:compile` and
  `cache:warmup` in the `prod` environment. Logs are in the shared `var/log/`.
- Workers: **Messenger** (`messenger:consume async`) and **Scheduler**
  (`messenger:consume scheduler_default`); see
  [Processes and workers](/en/sites/workers).
- **Worker (FrankenPHP)** mode works with Symfony 7.4+ through Symfony Runtime
  ([PHP](/en/sites/php#frankenphp)).

## Inertia SSR (Laravel with Vue, React or Svelte) {#inertia-ssr}

The **Inertia SSR** worker runs Inertia's SSR server next to the PHP site.
Laravel calls it on every request, so pages arrive already rendered by the
server.

1. Add the worker: **More → Add worker → Inertia SSR**.
2. Adjust the app so it takes its port from the panel. After you add the
   worker, the panel checks whether these changes are in place and tells you
   what is missing:

   `config/inertia.php`:

   ```php
   'ssr' => [
       'enabled' => true,
       'url' => env('INERTIA_SSR_URL', 'http://127.0.0.1:13714'),
   ],
   ```

   `resources/js/ssr.ts` (or `.tsx`):

   ```ts
   createServer((page) => createInertiaApp({ /* … */ }),
       Number(process.env.INERTIA_SSR_PORT) || 13714)
   ```

3. Deploy. After `npm run build`, the deploy also runs `npm run build:ssr`
   (the starter kits' script: `vite build && vite build --ssr`), and the worker
   runs the new release's `bootstrap/ssr/ssr.js` bundle.

::: info
The panel assigns the port from a protected range, as it does for Reverb. No
other site can take it and serve its own HTML instead. Inertia's default port
(13714) would be fought over by the sites on one server.
:::

## Related

- [Processes and workers](/en/sites/workers)
- [Environment variables](/en/sites/environment)
- [How deployment works](/en/deploy/overview)
- [Bringing an existing project](/en/deploy/existing-project)

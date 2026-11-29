---
description: A guide to bringing an existing Laravel application to WSPanel – site and database, a build in GitHub Actions, .env, the first deploy, the first user, workers, FrankenPHP and GitHub.
---

# Bringing an existing project

How to move a real Laravel application to WSPanel when it already has its own
build in GitHub Actions, private Composer packages, queues (Horizon),
WebSockets (Reverb) and a scheduler. The procedure was verified on a production
intranet (Laravel 13, Livewire 4, Horizon, Reverb, Pulse) in both PHP-FPM and
FrankenPHP.

For simpler applications without CI of their own,
[Deploying from Git](/en/deploy/git) or [Connecting GitHub](/en/deploy/github)
is enough.

## Overview

```
GitHub Release ──▶ Action: checkout, composer --no-dev, npm build, .env, tar.gz
                                   │  POST /api/deploy/<id>/artifact (CI token)
                                   ▼
panel: unpack → merge .env → shared/ → maintenance → migrations → storage:link
       → optimize → custom commands → switch current → check → workers
                                   │
                                   ▼
the Action reads the state and fails when the deploy fails or is rolled back
```

The server fetches and builds nothing, so it needs no access to private
packages and no Node.js.

::: tip
Go step by step, in this order. Move to FrankenPHP only after the first working
deploy in PHP-FPM; that way you track down problems one at a time.
:::

## 1. The site in the panel

1. **Sites → New site:** the domain, the **Classic (PHP-FPM)** mode, the
   Laravel framework and the PHP version from `composer.json`. See
   [Creating a site](/en/sites/create).
2. **Database:** create the site's database. The panel writes `DB_*` into the
   shared `.env`. See [Databases](/en/databases/overview).
3. **Valkey:** turn it on in the site's settings and choose to use it for
   cache, sessions and queues. The panel writes `REDIS_*`, `CACHE_STORE`,
   `SESSION_DRIVER` and `QUEUE_CONNECTION`. For Horizon, set a policy that
   evicts nothing (`noeviction`) and saving to disk. See
   [Valkey and Redis](/en/sites/valkey).
4. **Deploy → Settings:**
   - leave the **Repository** empty: the site is deployed from CI only,
   - **Custom commands after the deploy (artisan):** what the post-deploy
     script on the old server does today, apart from what the panel does
     itself (`migrate --force`, `storage:link`, `optimize`). For example
     `install:permissions`,
   - **Maintenance page during migrations:** turn it on when migrations change
     the schema in a way the old code cannot run on.
5. **Deploy → More → GitHub Actions / CI → Create a CI token**, and store it
   in GitHub as the `WSPANEL_TOKEN` secret. Or leave that to the panel through
   [Connecting GitHub](/en/deploy/github).
6. Add workers **only after the first deploy** (step 6). Until then there is
   nothing to run.

## 2. The build in GitHub Actions

A complete workflow is in
[Releases and GitHub Actions](/en/deploy/ci#a-complete-example-workflow-laravel).
For a real project these steps proved themselves:

```sh
# Laravel needs these directories for package:discover (post-autoload-dump)
mkdir -p storage/framework/{cache,sessions,views} bootstrap/cache

# A private Composer repository: sign in from secrets, not from auth.json in the repository
composer config http-basic.packages.example.com "$COMPOSER_USER" "$COMPOSER_PASSWORD"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

npm ci || (rm -rf node_modules && npm install)   # npm ci may fail on optional dependencies
npm run build

# The production .env: the template + production values + GitHub vars/secrets
cp .env.example .env    # then APP_ENV=production, APP_DEBUG=false, APP_URL=…

rm -rf .git .github node_modules tests .idea auth.json
tar --exclude='storage/logs/*' -czf /tmp/build.tar.gz .
```

- **`auth.json` belongs neither in the repository nor in the package.** It
  holds the login to the private Composer repository and would end up on the
  server with the package.
- **Packaging on macOS:** `COPYFILE_DISABLE=1 tar …`, or `._*` files end up in
  the release.
- **Size:** an ordinary application with `vendor/` and its build is tens of
  MB. The limit is 512 MB.
- **`APP_KEY`** does not go into `.env` in CI. The panel generates it on the
  first deploy. When you move an application with existing data (encrypted
  fields, sessions), paste the original key once by hand in **Deploy → More →
  .env**.
- **`VITE_*` variables** (for example Reverb's key for Echo) are baked into the
  JavaScript at build time. They must be in `.env` already in CI.

## 3. How the panel handles .env

The server has one shared `.env`, linked into every release. The package's
`.env` is merged into it during the deploy:

- the keys the panel sets (`DB_*`, `MAIL_*`, `REDIS_*`, the drivers chosen at
  Valkey, Reverb) stay as the panel set them,
- everything else is taken from the package,
- with **The deploy's configuration wins (.env from CI / GitHub Secrets)** the
  package's `.env` applies in full.

See the result in **Deploy → More → .env**. Details:
[.env from GitHub Secrets](/en/deploy/ci#env-from-github-secrets).

## 4. The first deploy and what to check

Publish a release (or run the workflow) and follow the log in the **History**
on the Deploy page. A successful deploy looks roughly like this:

```
==> Unpack artifact
==> .env from the release: 105 values taken into shared/.env; kept as the panel set them: …
==> APP_KEY            none in shared/.env: a new one was generated
==> Link shared files  .env, storage -> shared/
==> Build              skipped: the artifact was built in CI
==> Maintenance page up (migrations)
==> Migrations
==> Storage link
==> Optimize
==> artisan install:permissions
==> current -> releases/…
health: HTTP 302
==> Maintenance page down
```

Checklist:

- **`health: HTTP 302`** is fine (a redirect to the sign-in page). The panel
  takes any answer except 5xx as working.
- **`public/storage`** is a link to `storage/app/public`. When the repository
  versions `public/storage/.gitignore`, it is a folder and uploaded public
  files would not be visible. The panel replaces such a folder (when it holds
  only files starting with a dot) with the link itself and says so in the log.
  We still recommend removing the file from the repository.
- **The application's logs** (`storage/logs`, over SFTP or in the site's
  **Logs**) show no errors.
- **Signing in:** go through a few pages behind the sign-in. An empty database
  needs a first account (step 5).

## 5. The first user on an empty database

Generic commands for creating a user fail when the `users` table requires
extra columns (a username, an approval state, a verified e-mail). The reliable
way is SSH (see [Files, SSH and SFTP](/en/sites/files)) and `tinker` in the
current release:

```sh
cd ~/current
php artisan tinker --execute '
$u = App\Models\User::forceCreate([
  "name" => "Admin", "email" => "admin@example.com",
  "password" => Hash::make("…"), "email_verified_at" => now(),
]);'
```

Adjust the columns to your application. Alternatively, bring the database over
from the old server, see [Moving from another host](/en/sites/migration).

## 6. Workers

At the site, open **More → Add worker** and add what the application uses,
for example **Horizon**, the **scheduler** and **Reverb** (Pulse is collected
through the scheduler). The panel prepares what each worker needs: Horizon
turns Valkey on, Reverb gets a port, keys and the `/app` path on the site's
domain. See [Processes and workers](/en/sites/workers).

What looks suspicious but is fine:

- **Reverb and Valkey listen on a low port** (606 or 607, say). Site ports are
  deliberately below 1024, so that no other site can take them.
- **Horizon logs “Worker STOPPED Interrupted”.** With `balance => auto`,
  Horizon adds and removes workers itself. It is not an error unless the
  service keeps restarting (**Server → Services**).
- **Two instances of a worker run for a while after a deploy.** The old one
  finishes its job, the new one already takes new ones. The scheduler never
  runs twice.

## 7. Moving to FrankenPHP

In Worker mode the application stays in memory between requests and answers
much faster (on the verified intranet, the sign-in page in ~16 ms instead of
tens of ms).

1. **In the repository** (once):
   ```sh
   composer require laravel/octane
   php artisan octane:install --server=frankenphp
   ```
   The command creates `public/frankenphp-worker.php`; without it the site
   will not run in Worker mode.
2. Make sure the code is **worker-safe**: no state kept in static variables or
   singletons between requests. See the Laravel Octane documentation.
3. Deploy a release with Octane while still on PHP-FPM. Nothing changes.
4. At the site, open **Settings → Runtime and PHP → Mode → Worker
   (FrankenPHP)**. The switch happens without downtime.
5. Deploy further releases as usual. After a deploy the panel replaces
   FrankenPHP's PHP workers without downtime.

What changes:

- the site is served by FrankenPHP with its own built-in PHP (a different
  minor version from the system PHP is normal),
- `php` in SSH and in the deploy steps is FrankenPHP's PHP,
- **the site's workers (Horizon, queues, scheduler, Reverb) keep running on
  the system PHP.** The PHP extensions they need must therefore be installed
  in the system PHP as well. See [PHP](/en/sites/php).

## 8. Connecting GitHub

Instead of copying the token by hand, you can link the site to its repository
through the GitHub API: account menu → **Integrations** → **Connect GitHub**,
then **Deploy → GitHub** at the site. Deploys then show right in GitHub
(Deployments) with links to the site and the log. The guide with screenshots
is in [Connecting GitHub](/en/deploy/github).

When you deploy a finished build from CI, keep checking the repository in the
**Link to GitHub** window and switch automatic deploys from Git off, so a
release is not deployed twice.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| `storage:link` reports “link already exists”, uploaded files are not visible | the repository versions `public/storage/.gitignore` | the panel replaces the folder with the link; remove the file from the repository |
| the release contains `._*` files | `tar` on macOS | `COPYFILE_DISABLE=1 tar …` |
| creating a user reports “Field … doesn't have a default value” | the application has its own required columns | the first account through `tinker` (step 5) |
| after signing in, “awaiting approval” or “confirm your e-mail” | the application's own rules | set the account's state and `email_verified_at` (step 5) |
| a site in Worker mode answers 502 | `public/frankenphp-worker.php` or Octane is missing | step 7.1 |
| the application answers 500 after the first deploy | a value is missing from `.env` | add it in **Deploy → More → .env** and deploy again |

## Related

- [Releases and GitHub Actions](/en/deploy/ci)
- [How deployment works](/en/deploy/overview)
- [Processes and workers](/en/sites/workers)
- [Laravel, Symfony and WordPress](/en/sites/frameworks)

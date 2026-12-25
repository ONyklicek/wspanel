---
description: How WSPanel deploys new versions of your application without downtime – releases, shared files, the current switch, the health check, rollback and custom post-deploy commands.
---

# How deployment works

A deploy brings a new version of your application **without downtime**. The
panel prepares the new version beside the running one and switches the site
over only when it is ready and answers. If anything fails, the site keeps
running on the old version.

```
Git / CI ──► releases/20261107T140000Z ──► build ──► switch current ──► check
                                                         │                 │
                                                 the site keeps       if it does not answer:
                                                 running the old      back to the previous one
                                                 version
```

You find deploys on every site, in the **Deploy** tab.

## Three ways to get code on the server

| Way | When it fits | Where the build runs | Guide |
|---|---|---|---|
| **Git + button or webhook** | ordinary sites: a push to `main` deploys a new version | on the server (Composer, npm) | [Deploying from Git](/en/deploy/git), [Connecting GitHub](/en/deploy/github) |
| **Release or tag** | you deploy only released versions (`v1.4.0`) | on the server | [Deploying from Git](/en/deploy/git#automatic-deploys) |
| **Built package from CI** | build and tests run in GitHub Actions, a finished `tar.gz` goes to the server | in CI | [Releases and GitHub Actions](/en/deploy/ci) |

::: tip
A **plain PHP** site (your own scripts, WordPress) does not need deploys.
Upload the files over SFTP, see [Files, SSH and SFTP](/en/sites/files).
:::

## What a deploy does, step by step

The **Deploy** page shows the steps for the particular site. In general:

1. **Fetching the code.** The panel fetches the branch, tag or commit from Git
   into a new directory `releases/<time>`. For a package from CI it only
   unpacks it.
2. **Shared files.** Files that must survive every deploy are linked into the
   release: `.env` and `storage/` (Laravel), `.env.local` and `var/log`
   (Symfony). They live in the `shared/` directory.
3. **Composer.** `composer install --no-dev --optimize-autoloader`, when the
   repository has a `composer.json`.
4. **Assets.** `npm ci && npm run build`, when the option is on and the
   repository has a `package.json`.
5. **Framework.**
   - Laravel: migrations (`migrate --force`), `storage:link`, `optimize`,
   - Symfony: Doctrine migrations, `asset-map:compile`, `cache:warmup`.
6. **Custom commands**, if you set any (see below).
7. **Switch.** The `current` link switches to the new release in a single
   atomic step. PHP-FPM reloads gracefully, or the application process is
   replaced. Workers are restarted too.
8. **Check.** The panel sends a request to the site. If the site answers with a
   5xx error and automatic rollback is on, the previous release comes back.
9. **Clean-up.** Releases above the configured number are deleted.

Follow the progress live in the **Log** on the Deploy page. The deploy is done
when the log ends with the line `✓ deployed`. Every deploy stays in the
**History**.

::: info
When any step fails, the site is not switched and keeps running on the old
version. The log shows exactly which command failed and what it printed.
:::

Every step runs as the site's user, without root privileges, and may write
only into its own site's directory. A whole deploy is limited to 30 minutes.

### Site directories

| Directory | What it holds |
|---|---|
| `releases/<time>` | the deployed versions: the newest and a few older ones for rollback |
| `shared/` | files common to all releases: `.env`, `storage/`, uploaded files |
| `current` | a link to the release the site is running from |

You can still edit the site's files over SSH or SFTP. The next deploy, however,
replaces a release with a new version from Git; lasting changes belong in the
repository or in `shared/`.

## Deploy settings

**Deploy → Settings** opens the **Deploy settings** window:

| Option | Meaning |
|---|---|
| **Repository** | an SSH address (`git@github.com:company/app.git`) or a public `https://` one. An empty field means the site is deployed from CI only. |
| **Branch** | the branch the Deploy button and automatic deploys use |
| **Run migrations (artisan migrate --force)** | **Run Doctrine migrations** for Symfony |
| **Build assets (npm ci + npm run build)** | builds the frontend on the server |
| **Maintenance page during migrations** | visitors see a maintenance page from the migrations until the new release answers |
| **Download packages again every time (no cache)** | Composer, npm and uv keep no cache in the site's `tmp` folder; the old one is deleted by the next deploy. A deploy takes longer and needs the package sources to be reachable. Applies to commands in the site's console too, not to your own work over SSH. |
| **When a new release does not answer, go back to the previous one** | a release that does not answer is not shown to visitors; if it fails after the switch, the site goes back to the previous one. Off: a Classic site switches all the same. |
| **Keep releases** | how many versions to keep on disk for a quick rollback (2 to 10) |
| **Custom commands after the deploy (artisan)** | `bin/console` for Symfony, see below |
| **The deploy's configuration wins (.env from CI / GitHub Secrets)** | see [.env from CI](/en/deploy/ci#env-from-github-secrets) |
| **Tell the application its deployed version (APP_VERSION)** | each deploy writes the version into the site's `.env`, see [Application version](#application-version-app-version) |
| **Production OPcache (do not check for file changes)** | Classic mode only; faster, but manual edits over SFTP apply only after a restart or the next deploy |

## Zero downtime

- **The build runs beside the live site.** Composer, npm, migrations,
  optimisation and custom commands all finish before anything is switched.
  Visitors get the old version in the meantime.
- **Tried before the switch.** The panel asks the new release first. One that
  does not answer or returns a 5xx never reaches visitors; the site stays on
  the previous release.
- **Classic mode (PHP-FPM).** New requests go to the new release at once. The
  site's PHP processes finish the request they have and exit; new ones start
  for new requests. FPM is not reloaded, so no other site waits for a deploy
  and a long request is not cut off.
- **Worker mode (FrankenPHP / Octane), Node and Python.** The site has two
  slots. The new release starts in the free one, and only when it answers does
  the proxy send new requests there. The old process finishes (5 minutes at
  most) and stops. Both run during the switch, so allow memory for two.
- **Files of the previous build.** A visitor with a page open from before the
  deploy still gets its CSS and JavaScript for a day (Laravel with Vite,
  Symfony, Next.js).
- **Workers (queues, Horizon, Messenger, Pulse).** Each release has its own
  worker instance:
  - the new instance with the new code starts at once and takes new jobs,
  - the old one finishes the job it is on **with the old code** and takes no
    new one (for up to an hour; the queue does not stop meanwhile),
  - a release an old instance still runs from is not deleted by the clean-up.
- **The scheduler and Reverb** must never run twice. For them the old process
  stops first and then the new one starts.

::: warning
Migrations run before the switch, so for a short while the old code runs
against the new database schema. Write migrations backwards compatible: add a
column first and remove it only in the next release. Where that is not
possible, turn on **Maintenance page during migrations**.
:::

## Rollback

1. On the **Deploy** page, open **More → Rollback**.
2. Choose the release to go back to.
3. Confirm. The site switches back at once, without a new build, and the
   workers go back with it.

::: warning
Database migrations are **not** reverted by a rollback. If needed, revert them
by hand, for example over SSH with `php artisan migrate:rollback`.
:::

Automatic rollback (the option **When a new release does not answer, go back
to the previous one**) keeps a release that does not answer or returns a
5xx error away from visitors. If it fails only after the switch, `current` goes
back to the previous version.

## Deploy watch

30 minutes after each successful deploy, the panel compares the site with the two hours before it:

- **5xx errors:** what share of requests ended in a server error,
- **page speed:** p95 of the response time, without static files,
- **new errors:** errors first seen in the new release (the [Performance and errors → Errors](/en/sites/tools#application-errors) tab).

The result sits next to the deploy in the history as **fine after the deploy**, **worse after the deploy** or **made the site worse**. The reasons show on hover and in the deploy's detail. On the Traffic charts each deploy is a vertical line, red when it made the site worse. The panel announces a change for the worse in [notifications](/en/server/notifications).

The **When a deploy makes the site much worse, go back to the previous release** option (Deploy → Settings) takes the site back to the previous release by itself when it is much worse. Much worse means clearly more 5xx errors, or a new error that happened at least ten times. Slower pages alone do not trigger a rollback. With little traffic (under 20 requests) nothing is decided.

## Custom post-deploy commands

In **Deploy settings** you can enter console commands of your application, one
per line. You do not have to write `artisan` or `bin/console` in front:

```
install:permissions
livewire:publish --assets
```

- They run after migrations and optimisation, before the switch to the new
  release.
- When one fails, the new release is not used and the site stays on the old
  version.
- Only the application's console commands with arguments can run. A shell or
  other programs cannot.

## The application's .env

The application's configuration is in a shared file common to all releases
(`shared/.env`, `shared/.env.local` for Symfony). Edit it in **Deploy → More →
.env**.

- The panel writes the database and mail values (`DB_*`, `MAIL_*`,
  `MAILER_DSN`) itself.
- `APP_KEY` (Laravel) and `APP_SECRET` (Symfony) are generated by the first
  deploy.
- Missing keys are filled in from `.env.example`, see
  [Deploying from Git](/en/deploy/git#env-from-env-example).
- Changes apply at once for sites in Classic mode (Laravel with `optimize`
  only after the next deploy or a restart); for sites in Worker mode, Node.js
  sites and workers after **Restart**.

More about variables: [Environment variables](/en/sites/environment).

## Application version (APP_VERSION)

The application learns which version is deployed once you turn on **Tell the
application its deployed version (APP_VERSION)** in **Deploy → Settings**. Each
deploy (the button, a webhook, watching the repository or a build from CI) then
writes into the site's `.env`:

- the **tag** when a release or a tag is deployed (`APP_VERSION="v1.4.0"`),
- the **short commit** when a branch is deployed (`APP_VERSION="f7037c4"`).

In Laravel, expose it in `config/app.php` and read it with `config('app.version')`:

```php
'version' => env('APP_VERSION', 'dev'),
```

- It applies from the next deploy after you turn it on.
- When a deploy fails or the site goes back to an older release, that release's version comes back too.
- While on, it wins over an `APP_VERSION` from CI and from the site's environment settings.
- Turning it off removes the key from `.env`.

The site's **Overview** shows the deployed version whether this is on or off.

## Troubleshooting

| Message in the log | What to do |
|---|---|
| **Composer failed** | The log holds Composer's output. Most often a PHP extension is missing, or a `post-install-cmd` script failed. |
| **the new release does not answer: 500** | The application fails on the new version. Look at the site's **Logs**. Most often `APP_KEY` or another value in `.env` is missing. |
| **Permission denied (publickey)** | The deploy key is not added to the repository, see [Deploy key](/en/deploy/git#deploy-key). |
| **The deploy cannot start** | The site is switched off (turn it on first), or another deploy is running. |
| The **Deploy** button is disabled | **Deploy settings** have no repository; the site is then deployed from CI only. |

More problems with CI builds, `public/storage` and FrankenPHP:
[Bringing an existing project](/en/deploy/existing-project#troubleshooting).

## Related

- [Deploying from Git](/en/deploy/git)
- [Connecting GitHub](/en/deploy/github)
- [Releases and GitHub Actions](/en/deploy/ci)
- [Processes and workers](/en/sites/workers)

---
description: A site's environment variables and secrets, the shared .env file, and Composer access to private packages (auth.json) in WSPanel.
---

# Environment variables

An app's configuration (API keys, service addresses, switches) belongs in
environment variables, not in the code. WSPanel keeps them in the site's
shared `.env` file, and on the **Environment** tab you manage them much like
*variables* and *secrets* on GitHub.

## Where the `.env` lives

Every site has one shared file in the `shared/` folder, linked into every
release:

| App type | File |
|---|---|
| Laravel, Plain PHP, Node, Python | `shared/.env` |
| Symfony | `shared/.env.local` (the `.env` in the repository stays a template) |

Because the file lives outside the releases, deploys do not overwrite it and
it applies to every version of the app.

## Variables and secrets

Open the site detail → **Environment**.

- **Variables** are ordinary values (`APP_NAME`, `APP_LOCALE`, service
  addresses). You see them with their values and can edit or delete them.
- **Secrets** are passwords, API keys and tokens. They are write-only: the
  panel never displays them, never stores them itself and never writes them
  to the audit log. Change one by entering a new value.

### Adding a variable or a secret

1. Choose **Add variable** or **Add secret**.
2. Fill in the **Name** (letters, digits and `_`, not starting with a digit)
   and the **Value** (one line).
3. Save.
4. For the app to see the value, restart the site or deploy a new version
   (see [When a change takes effect](#when-a-change-takes-effect)).

::: info
A secret is written to the `.env` on the server, because the app needs to read
it. The panel simply never displays it. Anyone with SFTP or SSH access to the
site can see the whole file.
:::

### Variables the panel manages

The variables the panel sets itself (databases, Valkey, mail, workers) are only
listed on the tab, under **Managed by the panel (databases, Valkey, mail,
workers), not changed here**. They change along with whatever sets them: a new
database, switching on Valkey, adding a worker. Which variables these are for
each app type is described in
[Laravel, Symfony and WordPress](/en/sites/frameworks) and
[Node.js and Python](/en/sites/node-python).

### What happens during a deploy

- Whatever you set under **Environment** is **not overwritten** by a deploy,
  even when the repository or CI brings its own `.env`.
- The file's other lines (comments, variables added by hand) stay as they are.
- If the repository has a `.env.example`, the deploy adds the keys the `.env`
  does not have yet. Values that look like secrets (`…KEY`, `…SECRET`,
  `…TOKEN`, `…PASSWORD`…) are never taken from the repository: set those under
  **Environment**.
- A `.env` in a CI artifact is merged into the shared file. In detail:
  [How deployment works](/en/deploy/overview) and
  [Releases and GitHub Actions](/en/deploy/ci).

## References to data of the server {#references}

A value can take data of the server by itself. Write it in `${{ … }}`:

```
QUEUE_URL=redis://:${{ redis.password | url }}@${{ redis.host }}:${{ redis.port }}/1
CDN_URL=https://${{ site.domain }}/assets
```

The `.env` has the real value, the panel shows the reference. When the data
changes (a password, say), the panel rewrites the `.env`, renews the
configuration cache and restarts the workers once they finish the job in
progress. Restart the app itself in the Worker, Node and Python modes yourself.

In the variable's form, open **Insert data of the server**: it offers only what
the site really has.

| Group | Data |
|---|---|
| `site` | `domain`, `url`, `user`, `home` |
| `server` | `hostname`, `address` (the public IPv4 from the panel's settings) |
| `db` | `host`, `port`, `name`, `user`, `password`, `socket`, `url` (only where the app has `DATABASE_URL`) |
| `mongodb` | `url`, `name` |
| `redis` | `host`, `port`, `password`, `url` |
| `mail` | `host`, `port`, `user`, `password`, `from` (Laravel and PHP), `url` (Symfony) |
| `meilisearch` | `url`, `key` |
| `typesense` | `url`, `host`, `port`, `key` |
| `opensearch` | `url`, `user`, `password`, `prefix` |
| `rabbitmq` | `host`, `port`, `user`, `password`, `vhost`, `url` |
| `shared` | [shared values](#shared-values) |

- Write a password inside an address (URL) with the `| url` filter, which
  encodes special characters.
- The panel does not save a reference with a typo or to a service that is off.
- When you switch a service off later, the dialog names the variables that refer
  to it. They keep their last value and are marked as **missing** in the list.
- When you rewrite the line by hand over SFTP, the reference still applies: the
  panel points out the difference and puts the value back at the next write or
  deploy. For a value of your own, change the variable under **Environment**.
- Staging takes over the references of production and fills them from its own
  services. It lists what it does not have once it is created.

WordPress reads its settings from `wp-config.php`; references do not concern it.

## Shared values {#shared-values}

Enter one token for more sites once, under **Shared values** in the menu, and
refer to it in the sites' Environment, for example `${{ shared.SMTP_TOKEN }}`.
After a change it is rewritten for every site that uses it.

- For each value you choose the sites that may read it.
- A client manages their own values for their own sites, the administrator theirs
  for any site. If both have the same name, the client's applies.
- A value in use cannot be deleted, nor taken from a site that refers to it.

::: warning
Whoever manages a site you allow can read the value in its `.env`, even when it
is marked as secret.
:::

## The `.env.wspanel` file in the repository {#env-wspanel}

Variables and references can also live in the repository, in the `.env.wspanel`
file in the project's root. Every deploy applies it:

```
FEATURE_SEARCH=on
SEARCH_URL=${{ meilisearch.url }}
```

- It does not overwrite variables the panel manages or those set under
  **Environment**.
- An invalid line, or a reference without a value, stops the deploy before the
  new version goes live.
- When you remove a reference from the file, its last value stays in the `.env`,
  it just stops being updated. The panel keeps it hidden.
- Passwords do not belong in it; it is in the repository.

## When a change takes effect {#when-a-change-takes-effect}

| Site | When the app sees the new value |
|---|---|
| Classic (PHP-FPM) | on the next request |
| Laravel with a configuration cache | after the next deploy, or after `php artisan config:cache` in the **Console** |
| Worker (FrankenPHP), Node, Python | after a **Restart** |
| workers (queues, Horizon…) | after a restart with **Restart the workers too (queues, Horizon, Reverb…)** |

::: tip
A Laravel deploy builds the configuration cache (`optimize`). After a change
under **Environment**, run `config:cache` in the **Console** and restart the
site together with its workers.
:::

## Editing the whole file

To edit the whole file at once, you have two options:

- **Deploy → More → .env** opens the shared `.env` in an editor,
- the **Files** tab opens it in the file manager (the `shared/` folder).

Here too the panel manages the database and mail values (`DB_*`, `MAIL_*`,
`MAILER_DSN`). If someone else changed the file in the meantime (a deploy,
SFTP), saving is refused so their change is not overwritten.

## Composer: private packages (auth.json) {#composer-auth-json}

PHP sites can install packages from private repositories (Private Packagist,
Satis, private repositories on GitHub or GitLab). The credentials do not
belong in the repository; enter them on the **Environment** tab under
**Composer: access to private packages (auth.json)**.

1. Choose **Add credentials**.
2. Pick the type:

   | Type | When | Fill in |
   |---|---|---|
   | **HTTP Basic** | Private Packagist, Satis | the host (for example `repo.packagist.com`), the user name (`token` for Private Packagist) and the password or token |
   | **GitHub token** | private repositories on GitHub | the host `github.com` and the token |
   | **GitLab token** | private repositories on GitLab | the host (for example `gitlab.com`) and the token |
   | **Bearer token** | other repositories using a token | the host and the token |

3. Choose **Save access**.

Each set of credentials applies to one host. The panel writes them to the
site's `auth.json`, which Composer uses during deploys and over SSH
(`~/.config/composer/auth.json`). The file belongs to the site's user and only
that user can read it. The panel afterwards shows only the host and user
name, never the passwords or tokens.

::: warning
Never put `auth.json` in the repository or in a CI artifact: it would end up
on the server inside the release. When building in CI, pass the credentials
from secrets instead, for example
`composer config http-basic.<host> "$USER" "$PASSWORD"`
([Bringing an existing project](/en/deploy/existing-project)).
:::

## Troubleshooting

- **The app does not see a new value:** restart the site; for Laravel run
  `config:cache`; for workers, restart them too.
- **A variable cannot be added:** the name is taken (edit it in the list), or
  the panel manages it.
- **Composer reports 401/403 during a deploy:** check the host (without
  `https://`) and that the token is valid; if needed, delete the credentials
  and enter them again.

## Related

- [Laravel, Symfony and WordPress](/en/sites/frameworks)
- [How deployment works](/en/deploy/overview)
- [Releases and GitHub Actions](/en/deploy/ci)
- [Files, SSH and SFTP](/en/sites/files)

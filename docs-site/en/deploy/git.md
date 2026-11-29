---
description: Setting up deploys from Git in WSPanel – repository and branch, a deploy key for a private repository, automatic deploys by webhook or by checking the repository, and .env from .env.example.
---

# Deploying from Git

Deploy a site straight from a Git repository: GitHub, GitLab, Bitbucket, Gitea,
Forgejo or your own Git server. The server fetches the code, builds it
(Composer, npm) and switches the site without downtime. How a deploy runs is
described in [How deployment works](/en/deploy/overview).

::: tip
Using GitHub? Link the repository with one click and the panel sets up the
deploy key and the webhook itself, see [Connecting GitHub](/en/deploy/github).
This page describes the manual way, which works with any Git hosting.
:::

## Before you start

- The site exists (see [Creating a site](/en/sites/create)) and is switched on.
- You have the repository's address and know which branch to deploy.
- For a private repository, you may add a deploy key in your Git hosting.

## First setup

1. Open the site and its **Deploy** tab.
2. Click **Settings** and fill in:
   - **Repository:** `git@github.com:company/app.git` for a private repository
     (through a deploy key), or `https://github.com/company/app.git` for a
     public one,
   - **Branch:** for example `main`,
   - migrations and the asset build as your application needs,
   - **When a new release does not answer, go back to the previous one:** we
     recommend leaving it on,
   - **Keep releases:** how many older versions to keep for a quick rollback.
3. For a private repository, add the deploy key (see below).
4. Fill in the application's configuration in **More → .env**. The panel
   writes the database and mail details there itself.
5. Click **Deploy** and confirm. Follow the live log; the deploy is done when
   the log ends with the line `✓ deployed`.

::: warning
Do not put a password or token into the repository address
(`https://token@github.com/…`). The panel does not accept such an address.
Deploy a private repository through a deploy key.
:::

## Deploy key

Each site has its own SSH key. Add its public part to the repository as a
**read-only** *deploy key*: the server may then fetch the code, but cannot
write to the repository or reach other repositories.

1. On the **Deploy** page, open **More → Deploy key**.
2. Copy the **Public key**.
3. Add it to the repository:

| Hosting | Where |
|---|---|
| GitHub | Settings → Deploy keys → Add deploy key (leave *Allow write access* unticked) |
| GitLab | Settings → Repository → Deploy keys |
| Bitbucket | Repository settings → Access keys |
| Gitea / Forgejo | Settings → Deploy Keys |

::: info
GitHub does not allow the same deploy key in two repositories. Each site
therefore has a key of its own and links to one repository.
:::

## Automatic deploys

Instead of clicking **Deploy**, a new version can deploy itself. On the
**Deploy** page, open **Automatic deploy**, switch **On** and choose a trigger
in **What triggers a deploy**:

| Trigger | How it works | The panel must be reachable from the internet |
|---|---|---|
| **Push to the branch (webhook)** | the Git hosting sends a webhook; the latest commit of the branch is deployed | yes (only the webhook address) |
| **New release or tag (webhook)** | exactly the released tag (`v1.4.0`) is deployed; pushes to branches are ignored | yes (only the webhook address) |
| **The server checks the branch itself every minute** | once a minute the server looks into the repository and deploys a new commit | **no** |
| **The server checks for new versions (tags) itself every minute** | deploys the newest tag by version number (`v1.10.0` is newer than `v1.9.3`) | **no** |

Checking the repository is useful when the panel is not public (see
[Security](/en/server/security)) or the server is behind NAT. The server signs
in to the repository the same way as when deploying: with the deploy key or
over a public `https://` address. The **Automatic deploy** window shows the
result of the last check, or the error, in **Last repository check**.

How automatic deploys behave:

- Only a change since the last check is deployed, and only when the last
  deploy has not deployed it yet. A manual rollback is therefore not
  overwritten, and a commit whose build failed is not retried every minute.
  The next commit is deployed, or you deploy by hand.
- When a deploy is running, the new state is queued and deployed after it
  finishes.
- The same tag is deployed only once, even though GitHub sends both the
  release and the tag push when you publish a release.

## Webhook

For the webhook triggers, copy **Payload URL (webhook)** and **Secret** from
the **Automatic deploy** window and enter them in your Git hosting:

| Hosting | Where | Events |
|---|---|---|
| GitHub | Settings → Webhooks, Content type `application/json` | *Just the push event*; for releases *Releases* |
| Gitea / Forgejo | Settings → Webhooks → Gitea | *Push*, or *Release* |
| GitLab | Settings → Webhooks, *Secret token* = the secret | *Push events*, *Tag push events* or *Releases events* |
| Bitbucket | Repository settings → Webhooks | *Repository push* |

- Nothing runs without a valid signature. Every delivery, even a refused one,
  shows on the **Deploy** page.
- When the panel is not reachable from the internet but the site is, the
  window also shows **Payload URL from the internet (GitHub.com)**. It goes
  through the site's public domain, which passes only this signed request on
  to the panel. Details in
  [Connecting GitHub](/en/deploy/github#a-panel-on-the-local-network-or-a-public-one).
- **New URL and secret** issues new details. The old ones stop working at once
  and you have to enter the new ones in the Git hosting.

## .env from .env.example

When the repository has a `.env.example`, every deploy adds the keys missing
from the shared `.env` from it. The first deploy thus starts from what the
application expects, and a key a new version adds arrives with its default
value.

- **Nothing is overwritten.** Whatever is in `.env` already stays, even an
  empty value. Your edits in the panel and values from CI win.
- **The panel's keys** (database, mail, Valkey, Reverb) are written by the
  panel.
- **Empty values are not taken.** An empty value would override the default in
  the application's configuration; a missing key does not.
- **Development values are replaced with production ones:**
  `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<domain>`,
  `NODE_ENV=production`, `DEBUG=False`, `FLASK_DEBUG=0`.
- **Secrets are never taken.** Keys whose name contains `KEY`, `SECRET`,
  `TOKEN`, `PASSWORD`, `PASS`, `SALT`, `PRIVATE`, `CREDENTIAL` or `DSN` are not
  copied, because the value in the repository is public. `APP_KEY` and
  `APP_SECRET` are generated by the deploy; the deploy log lists the others for
  you to set in the site's `.env`.
- Lines are copied as written, so references such as `"${APP_NAME}"` keep
  working. The added keys sit in `.env` under the comment
  `# From .env.example`, and the deploy log lists them.

::: info
Symfony does not need this: its `.env` in the repository is the template
itself, and the shared `.env.local` only adds to it.
:::

## Troubleshooting

| Symptom | What to do |
|---|---|
| **Permission denied (publickey)** when fetching | The deploy key is not added to the repository, or was added to another one. |
| The webhook in the Git hosting reports delivery errors | The panel is not reachable from the internet. Switch to checking the repository every minute. |
| An automatic deploy deploys nothing | Look at **Last repository check** in the **Automatic deploy** window; a commit that failed once is not retried on its own. |
| The application answers 500 after the deploy | A value is missing from `.env`. The deploy log lists the secret keys from `.env.example` you need to fill in. |

## Related

- [How deployment works](/en/deploy/overview)
- [Connecting GitHub](/en/deploy/github)
- [Releases and GitHub Actions](/en/deploy/ci)
- [Environment variables](/en/sites/environment)

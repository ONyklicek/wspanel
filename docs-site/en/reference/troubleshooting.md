---
description: Fixing the most common problems in WSPanel – sites, processes and workers, deploys, GitHub, mail, SSH and SFTP and the panel itself, each as symptom, cause and fix.
---

# Troubleshooting

The most common problems, grouped by area. For each one you find how it
shows, what usually causes it and how to fix it.

::: tip
Before you start digging, look at the **Overview**. Its section of things
that need attention lists failed services, sites not answering,
certificate problems, deploy errors and a full disk.
:::

## Sites

### A "site is running" welcome page shows instead of the app

**Cause:** the app has not reached the site yet. For Laravel, Symfony and
Node no deploy has run; for plain PHP you have not uploaded the files.

**Fix:**
1. On the site detail, under **Access**, check the **Last deploy**.
2. Run a deploy, or upload a plain PHP site's files over SFTP into the
   `public_html/` folder. See [Files, SSH and SFTP](/en/sites/files).

### The site shows "Not answering" or returns error 500

**Cause:** the app is crashing. For Laravel, most often `APP_KEY` or
another value in `.env` is missing.

**Fix:**
1. On the site detail, open **Logs**: PHP errors and the app log show the
   exact error.
2. For a site in worker or Node mode, open the **Processes** table → the
   app → **Log**.
3. Fix `.env` (see [Environment variables](/en/sites/environment)) or the
   code, and deploy again.

### The browser reports a certificate error

**Cause:** the Let's Encrypt certificate could not be issued. The domain
does not point to the server, or port 80 or 443 is closed.

**Fix:**
1. On the site's DNS tab, run the **DNS check** and fix the records that do
   not point to the server.
2. In **Network → SSL**, look at the last certificate issuing error.
3. Check that the server's firewall, and your provider's, let ports 80
   and 443 through.

Once DNS is fixed, the certificate is issued by itself within a few
minutes. See [Domains and HTTPS](/en/sites/domains-ssl).

### A file changed over SFTP has no effect

**Cause:** PHP keeps the compiled code in memory (**Production OPcache (do
not check for file changes)** is on), or Laravel caches its configuration
and routes (`artisan optimize`).

**Fix:**
- On the site detail, choose **Restart**.
- For Laravel, after changing `.env` run a deploy, or `php artisan
  optimize` over SSH.

## Processes and workers

### A worker keeps crashing and restarting

**Cause:** usually missing Valkey/Redis settings (`REDIS_HOST=127.0.0.1`),
a missing `jobs` table (migrations have not run) or a bug in the code.

**Fix:**
1. On the site detail, in the **Processes** table, open the worker's
   **Log**.
2. Fix the cause (run the migrations, complete `.env`, fix the code).
3. Choose **Reset after failures and start**.

### A worker is waiting for a deploy

**Cause:** the app is not deployed yet; `artisan` or `bin/console` is
missing.

**Fix:** nothing to do. The worker starts by itself after the first
deploy.

### Horizon says "Worker STOPPED Interrupted"

**Cause:** with `balance => auto`, Horizon adds and removes workers by
itself. The message is not an error.

**Fix:** none needed, as long as the service does not keep restarting in
**Server → Services**.

### After a deploy, a FrankenPHP site's worker services stay *failed*

**Cause:** an older panel version started the workers of a FrankenPHP site
in a way that crashed (`status=11/SEGV`).

**Fix:** update the panel. The first deploy after the update sets the
workers up again. Clear the old failure records on the server with
`systemctl reset-failed`.

### A site's Reverb or Valkey listens on a port below 1024

That is intended, not a fault: only that site's service can take a port
below 1024, so no other site can grab it. See
[Security](/en/server/security).

## Deployment

The full log of every deploy is on the **Deploy** tab: click its row in
**History**.

| Symptom | Cause and fix |
|---|---|
| "Composer failed" | the log has Composer's output. Usually a PHP extension is missing (add it in [Server → PHP](/en/sites/php)), or a `post-install-cmd` script failed. |
| "the new release does not answer: 500" | the new version of the app crashes; the site stayed on the previous one. Find the error on the site detail → **Logs**; most often `APP_KEY` or another `.env` value is missing. |
| "Permission denied (publickey)" when fetching the repository | the site's deploy key is not on the repository. Add it; see [Deploying from Git](/en/deploy/git). |
| A deploy cannot start because the site is off | switch the site on first. |
| "no repository is set for …; it deploys only artifacts from CI" | the repository is empty in **Deploy settings**. Deploys from Git and automatic deploys need it; a CI bundle does not. |
| `storage:link`: "link already exists", uploaded files are not visible | the repository contains `public/storage/.gitignore`. Remove that file from the repository; the panel replaces the folder with a link. |
| The release contains `._*` files | the bundle was packed with `tar` on macOS. Pack it with `COPYFILE_DISABLE=1 tar …`. |

Bringing over an existing app (CI build, `.env`, `public/storage`,
FrankenPHP workers) is covered in
[Bringing an existing project](/en/deploy/existing-project).

### Connecting GitHub

| Message | Fix |
|---|---|
| "GitHub rejected the token" | the token expired or was revoked. Enter a new one in **Account → Integrations** with **Use a personal token**. |
| "Invalid or expired return from GitHub. Try again." | the return from GitHub came from another session or a second time. Click **Connect GitHub** again. |
| "Nothing to connect" | the app installation in an organisation must be approved by its owner, the app is not installed on the account, or you manage no repository in the installation. |
| "You are not an administrator of … on GitHub" | you do not have the Admin role on the repository, or the app installation does not include it. After fixing that, click **Connect GitHub** again. |
| The repository is missing from the list | for the app: on GitHub, use **Manage access** and add it to the installation; for a token: widen *Repository access*. The list refreshes every 5 minutes. |
| `key is already in use` | the site's key is already on the repository, or on another one as a deploy key, which GitHub does not allow. Remove it there (*Settings → Deploy keys*) and connect again. |
| "GitHub refused the webhook address: the panel is not reachable from the internet", or the webhook reports delivery errors | GitHub cannot see the panel. Choose checking the repository every minute: the deploy runs within a minute of a push. |
| GitHub returns HTTP 503 or 504 while creating the app | the app may well exist on GitHub; GitHub just did not hand over its keys. Choose **Finish creating the app** (the code is valid for an hour), later **I already have an app on GitHub** with the keys from its settings. Do not create the app again. |
| The GitHub app could not be created | the app name is taken on GitHub, or the code expired. Change the name or start again. |
| The deploy does not show on GitHub | a CI build with a commit that is not in the repository is skipped. Otherwise wait a minute. |

More in [Connecting GitHub](/en/deploy/github).

## Mail

### An e-mail from a site did not arrive

1. **Does the site send mail out?** When the site catches mail, the
   message is in Mailpit, not with the recipient.
2. **Find the message in the log:** **Mail → Sending from sites → Mail
   log**, search for the recipient's address.

   | In the log | Cause and fix |
   |---|---|
   | `status=deferred` and `Connection timed out` | the provider blocks outgoing port 25. Set up sending through a relay (the provider's SMTP). |
   | `status=bounced` and `SPF`, `DKIM` or `DMARC` | the domain's DNS records are missing or wrong. Add them as the panel shows. |
   | `Sender address rejected: not owned by user` | the sender is not from the site's domain. A site may send only as its own domain. |

See [Sending from sites](/en/mail/sending) and
[Deliverability and spam](/en/mail/deliverability).

### The panel's e-mail notifications do not arrive

The server cannot deliver mail to the outside world (port 25 blocked, no
PTR record). Set up an
[external SMTP server](/en/server/notifications#external-smtp).

## SSH and SFTP

### "Permission denied"

**Cause:** access is not turned on, the key or password does not match,
the user name is wrong, or fail2ban has blocked you.

**Fix:**
1. On the site detail → **Settings** → **Access**, check that SSH/SFTP is
   on and that the right key is added or a password is set.
2. The user is `web_<domain>` with underscores instead of dots and
   hyphens, for example `web_example_com`.
3. After 5 failed attempts, fail2ban blocks the IP address for an hour.
   Release it in **Security → Fail2ban** with **Unblock**.

### An SFTP-only account does not work with `ssh`

That is intended. If you need a shell, choose SSH and SFTP access on the
site (a client's package must allow it).

## Panel

### "The agent is not available"

**Cause:** the agent service is not running, so the panel cannot do
anything on the server.

**Fix:** on the server, as root, check the agent's status and log:

```sh
systemctl status panel-agent
journalctl -u panel-agent -n 100
```

Start the agent again with `systemctl restart panel-agent`. The sites keep
running meanwhile.

### I locked myself out of the panel

You restricted **Panel access** and your address changed. The SSH tunnel
procedure is in [Security](/en/server/security#panel-access).

### Where do I see what the panel did on the server?

In **Security → Audit**; the full log is on the server in
`/var/log/panel-agent/audit.log`.

### Useful commands on the server

As root:

```sh
systemctl list-units 'wspanel-*'                       # the sites' processes and workers
journalctl -u wspanel-web_example_com-queue -n 100     # a site worker's log
journalctl -u panel-proxy -n 100                       # certificates, proxy
postqueue -p                                           # mail queue
pdnsutil list-all-zones                                # local DNS zones
```

## Related

- [Load and logs](/en/server/monitoring)
- [FAQ](/en/reference/faq)
- [Processes and workers](/en/sites/workers)
- [How deployment works](/en/deploy/overview)

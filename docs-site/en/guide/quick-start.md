---
description: From a clean Debian 13 server to a first live site with HTTPS in about 15 minutes.
---

# Quick start

This guide takes you from a clean server to your first site on the
internet with an HTTPS certificate. It takes about 15 minutes, most of
which the installer runs on its own.

Every step links to a detailed page. If something in your environment is
different (an internal network, a server behind NAT, Windows), start
there.

## Before you start

You need:

- **A server with a clean Debian 13** (amd64 or arm64), at least 2 GB of
  RAM and 20 GB of disk, and access as root or as a user with `sudo`.
- **A domain for the panel**, for example `panel.example.com`, with an A
  record (and an AAAA record if you use IPv6) pointing to the server's IP
  address.
- **A domain for the site**, for example `example.com`. You can set its A
  record now or after creating the site.
- **Open ports** 22, 80 and 443.

See [Requirements](/en/installation/requirements) for details.

::: tip
Set the A record for the panel's domain first. By the time the server is
installed, DNS has propagated and the panel gets its Let's Encrypt
certificate straight away.
:::

## 1. Install WSPanel

Sign in to the server over SSH and run:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

The script checks that this is Debian 13, downloads the newest release,
verifies its signature and starts the setup wizard. Use the arrow keys,
the space bar and Enter to answer.

For a first site, these answers are enough:

| Question | What to choose |
|---|---|
| Where will the panel be? | **On a domain**, enter `panel.example.com` and an e-mail address for Let's Encrypt |
| Database servers | **MariaDB** (for WordPress and most PHP apps) |
| PHP, Node and Python versions | keep the defaults |
| Modules | none for now; you can add them at any time later |
| First administrator | name, e-mail and password (an empty password is generated) |

The wizard shows a summary before it installs anything. The installation
then takes 5 to 15 minutes and finishes by printing the panel's address
and the sign-in details.

::: warning
A generated password is shown only once. Save it in your password manager
before you close the window.
:::

The [Installing](/en/installation/install) page describes every question
and option.
To manage WSPanel as a system package, follow
[Installing through apt](/en/installation/apt).

## 2. Sign in and turn on two-factor sign-in

1. Open `https://panel.example.com` and sign in with the administrator's
   e-mail and password.
2. Open your profile from the account menu at the top right.
3. Turn on **Two-factor sign-in**: scan the code with an authenticator app
   on your phone (Google Authenticator, Aegis, 1Password…) and save the
   recovery codes.

The administrator account can do anything on the server. A second factor
protects it even if the password leaks.

## 3. Create a site

1. Open **Hosting → Sites** and click **New site**.
2. Enter the **Domain**, for example `example.com`.
3. Choose the **Mode** and the **App type**:
   - an ordinary PHP site or your own scripts: **Classic (PHP-FPM)** and
     **Plain PHP (no framework)**,
   - a Laravel or Symfony app: **Classic (PHP-FPM)** and that framework,
   - Nuxt or Next.js: **Node SSR**.
4. Under **Databases**, keep **Create a database** on if the app needs
   one. The panel writes the credentials straight into the site's `.env`.
5. Under **DNS and mail**, choose **I manage DNS elsewhere (at the
   registrar)** if your registrar hosts the domain's DNS.
6. Create the site. Its detail page opens, and the site already answers
   with a welcome page.

::: tip
Want WordPress? Choose **New app → WordPress** instead of **New site**.
The panel creates the site and its database and downloads the current
WordPress; you finish in WordPress's own installer.
:::

[Creating a site](/en/sites/create) describes every field of the form.

## 4. Point the domain at the server

On the site's detail page, open the **DNS** tab. It shows the records the
domain needs, and for each one whether public DNS already has it:

1. At your registrar, set an **A** record (and **AAAA** if the server has
   IPv6) for `example.com` to the server's address.
2. Wait for the record to propagate. This usually takes a few minutes.
3. As soon as the domain points at the server, the server issues a Let's
   Encrypt certificate by itself and the site runs over HTTPS. You can
   see the certificate's status in **Network → SSL**.

If WSPanel or Cloudflare hosts the DNS, the panel writes the records
itself. See [Domains and HTTPS](/en/sites/domains-ssl) and
[DNS](/en/network/dns).

## 5. Put your content on the site

Choose one of these:

- **Upload files:** on the site's detail page, open the **Files** tab and
  upload the files into the site's folder. Large transfers are easier
  over SFTP; see [Files, SSH and SFTP](/en/sites/files).
- **Deploy from Git:** in the **Deploy** tab, open **Settings**, enter the
  **Repository** and the **Branch**, and click **Deploy**. For a private
  repository, add the **Deploy key** to the repository as read-only. See
  [Deploying from Git](/en/deploy/git), or for GitHub the simpler
  [Connecting GitHub](/en/deploy/github).

A deploy builds a new release next to the running one and switches the
site over only after a successful build. If the build fails, the site
keeps running unchanged.

## Done. What next

The **Overview** shows a **Finish setting up the server** list. Work
through it before the server goes into production:

- [Notifications](/en/server/notifications), so you hear when a site goes
  down,
- [Off-site backups](/en/server/offsite-backups), so your data survives
  even losing the server,
- [After installation](/en/installation/first-steps) for the whole
  procedure.

## Related

- [Core concepts](/en/guide/concepts)
- [Finding your way around](/en/guide/panel-tour)
- [How deployment works](/en/deploy/overview)
- [Troubleshooting](/en/reference/troubleshooting)

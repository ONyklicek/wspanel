---
description: What to do after installing WSPanel – signing in, the Overview checklist, two-factor sign-in, notifications, off-server backups, PTR and SPF, and more panel accounts.
---

# After installation

The server is installed and the panel is running. Before the server goes
into production, work through the steps on this page. The panel reminds
you of most of them on the **Overview**.

## Signing in

At the end, the installation printed the panel's address and the
administrator's e-mail and password.

1. Open the panel's address, for example `https://panel.example.com`.
2. Sign in with the administrator's e-mail and password.

If you forget the password, use **Forgot your password?** on the sign-in
page. The panel sends a link to set a new password through this server's
mail, so the server must be able to send mail.

::: info
With the server's own certificate authority (on an IP address or an
internal network), the browser marks the panel as untrusted at first.
Download the root certificate from **Network → SSL → Root certificate**
and install it on the computers that open the panel. See
[Certificates](/en/network/certificates).
:::

## Finish setting up the server

On a new server, the **Overview** shows a **Finish setting up the server**
list. Steps tick themselves off once done, and when all are done, the list
disappears. Click a step to open the page where you complete it.

| Step | Why | Where |
|---|---|---|
| **Create the first site** | domain, application type and what it runs on | **Hosting → Sites → New site**; see [Creating a site](/en/sites/create) |
| **Turn on two-factor sign-in** | protects the administrator's account even if the password leaks | your profile in the account menu; see [below](#two-factor-sign-in) |
| **Set up notifications** | e-mail, Slack or a webhook when a site goes down or the disk fills up | **Account → Notifications**; see [below](#notifications) |
| **Off-server backups** | copies of the backups survive losing the server | **Server → Backup storage**; see [below](#off-server-backups) |
| **The server's DNS records** | the panel's address, the mail server, PTR and SPF are right | the domain's DNS and your server provider; see [below](#ptr-and-spf) |

You can hide the list with **Hide**. We recommend finishing it first,
though.

## Two-factor sign-in

1. Open your profile from the account menu at the top right.
2. Turn on **Two-factor sign-in**.
3. Scan the code with an authenticator app on your phone (Google
   Authenticator, Aegis, 1Password…) and type in the code it shows.
4. Save the **recovery codes** somewhere other than your phone, for
   example in a password manager.

::: warning
Without your phone and without the recovery codes, you cannot get into
your account. Save the recovery codes straight away.
:::

You can require two-factor sign-in from other users: in **Server →
Modules → Two-factor sign-in**, choose who it applies to (nobody, clients,
or everyone including administrators). A user without two-factor sign-in
then gets only to their profile after signing in, to set it up.

## Notifications

1. Open **Account → Notifications**.
2. Add a channel: e-mail, Slack, Discord, Telegram or ntfy.
3. Choose what should arrive: new problems (a site not answering, a failed
   service, a certificate, a full disk…), their resolution and optionally
   deploys.
4. Send a test message with **Try** and check that it arrived.

Each user sets up their own channels. When the whole server goes down, the
panel cannot report it: for that case, set up **Watching the server from
outside** on the same page.

See [Notifications](/en/server/notifications).

## Off-server backups

Backups of sites and databases first sit on the server itself. So that
they survive losing the server, set up a copy elsewhere:

1. Open **Server → Backup storage**.
2. Enter the storage: S3 (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi,
   MinIO), FTP(S), SMB (NAS) or another disk of the server (which does
   not survive losing the server). Before saving, the panel checks that it
   can write there.
3. Save the **Recovery key** outside the server, for example in a password
   manager.
4. Switch on scheduled backups for your sites, so that their data and
   databases reach the storage too.

Every night, an encrypted **Server backup** is also created, with the
settings of the panel, sites, mail and DNS. With it and the recovery key,
you can rebuild the server on a new machine.

::: danger
Without the recovery key, the server backup cannot be opened. If you lose
it together with the server, disaster recovery is impossible.
:::

See [Backup storage](/en/server/offsite-backups) and
[Backups and restore](/en/sites/backups).

## PTR and SPF

If the server sends mail (from sites or from mailboxes), recipients'
servers check that they can trust it:

- Set the **reverse record (PTR)** of the server's IP address with your
  server provider, to the mail server's name (by default the panel's
  domain). It is not set in your domain's DNS.
- The **SPF** record of the panel's domain and of your mail domains must
  allow the server's IP address.

The panel keeps watching these records (**Server → System**) and warns
when one stops being right. Sites' records are in the site's **DNS** tab.
See [Deliverability and spam](/en/mail/deliverability).

## More panel accounts

**More administrators:** open **Server → Users** and create an account
with a name, an e-mail address and a password. Another user's password
cannot be changed later: they change it themselves in their profile, or
with **Forgot your password?**.

**Clients** are created elsewhere: in **Hosting → Clients → New client**,
together with their package and first sign-in. Add more sign-ins for a
client on their detail page with **Add sign-in**. See
[Clients and packages](/en/clients/overview).

::: tip
Give every person their own account. The audit then shows who changed
what, and when an administrator leaves, you delete their account.
:::

## Panel access from chosen addresses only

If you manage the panel only from the office or over a VPN, restrict
access to it in **Security → Firewall → Panel access**. Sites stay public.
See [Security](/en/server/security).

## Where things are on the server

You manage most things in the panel. For work over SSH, these paths are
useful:

| Path | Contents |
|---|---|
| `/srv/sites/<domain>` | sites' files (`current`, `releases`, `shared`) |
| `/var/backups/wspanel` | backups of sites and databases, and the nightly server backup |
| `/srv/panel/shared/.env` | the panel's settings, for example the default language `APP_LOCALE` |
| `/etc/wspanel/install.flags` | the installation choices the next upgrade uses |
| `/var/log/panel-agent/audit.log` | the audit of everything the agent did (in the panel: **Security → Audit**) |
| `/var/log/panel-agent/deploys/` | deploy logs (in the panel: the site's **Deploy** page) |

::: warning
WSPanel generates the configuration of the web server, PHP and sites'
services. The next change in the panel overwrites manual edits to those
files. Change settings in the panel.
:::

## Related

- [Quick start](/en/guide/quick-start)
- [Finding your way around](/en/guide/panel-tour)
- [Security](/en/server/security)
- [Updating the panel](/en/installation/updates)

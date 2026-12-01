---
description: Moving sites from one WSPanel server to another – automatic, in the background and without downtime, with the client, databases and settings.
---

# Moving between WSPanel servers

Sites move from an old WSPanel server to a new one automatically: the new server copies them in the background with their client, databases, files and settings. The site keeps running on the old server until you switch it, and after the switch the old server passes its visitors on to the new one until DNS changes. The only downtime is the last sync.

A whole server (every site, the mail and the settings) moves with a [server backup](/en/server/offsite-backups) too; the site transfer is for a choice of sites or clients.

## What comes over

| Comes over | Note |
|---|---|
| the site and its settings | mode, PHP version, PHP settings, PHP extensions, isolation, aliases and redirects, the protected area (with its password), web server rules, SSH keys, the site's mail, deploys |
| the client and package | found by e-mail or name, or created together with the client's panel login (same password) |
| files | the site's whole home with `.env`; later syncs send only the changes |
| MariaDB and PostgreSQL databases | under the same names and with the same password (only its hash travels), so the application's configuration stays valid |
| Valkey/Redis | every key |
| cron, workers | |

What does not come over, and the panel says so on the transfer:

- **MongoDB and databases on the site's own server**: move them with a backup and restore.
- **The SSH/SFTP password**: set it again (keys work).
- **The deploy key** is new on the new server: add it to the repository, and connect GitHub again.
- **Meilisearch and OpenSearch indexes**: fill them again (for Laravel `php artisan scout:import`). Let RabbitMQ queues run empty before the switch.

## Steps

1. **On the old server:** **Server → Site transfer → Offer a transfer**. Enter the new server's address. The transfer port (7444) opens for it alone and the panel shows a one-time code, valid for 24 hours.
2. **On the new server:** **Server → Site transfer → Connect the source server**. Enter the old server's address and the code. The link is encrypted and both sides check each other's certificates; the code works once.
3. **Transfer sites here:** choose the sites. They are copied in the background and the page shows the step each is at. Meanwhile the site on the new server has a certificate from the panel's own authority.
4. Check the site on the new server (for example with an entry in your `hosts` file). **Sync again** brings the old server's changes over any time.
5. **Switch:** the old server shows the maintenance page for a moment, a last sync runs, then the old server passes the site's requests on to the new one, checking the new server's certificate.
6. Change the domain's A/AAAA records to the new server's address.
7. **Finish:** once the domain points at the new server, the site gets its own certificate (Let's Encrypt).
8. On the old server delete the site and withdraw the offer (**Withdraw the offer**); on the new one disconnect the source.

::: tip Going back
After the switch, **Back to the source** returns the site to the old server. Changes made on the new server meanwhile do not go back.
:::

When a step fails (the old server not answering for a while, say), **Try again** goes on from the step that failed.

## From another panel or server (SSH) {#ssh}

The same page moves sites from a server with **cPanel/WHM, Plesk, DirectAdmin, HestiaCP, ISPConfig** or without a panel. The new server connects over SSH and changes nothing there; it only reads.

1. **Server → Site transfer → From another server (SSH)**. The panel shows this server's key: add it on the old server to the `~/.ssh/authorized_keys` of `root` (another user does if it can read the sites' files; databases then come with the credentials of the site's configuration).
2. Enter the address, port and user and choose **Look at the server**.
3. **Confirm the server's key:** compare its fingerprint with the output of `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the old server. Until you confirm it, the panel does not sign in there; the confirmed key is checked on every connection afterwards.
4. The panel recognises the server's panel and lists the sites with their folders, aliases and the database each one uses (found in `wp-config.php`, `.env` or Joomla's configuration). On a server without a panel add a site with **Add a site by hand** (the domain and its document folder; for Laravel its `public`).
5. **Transfer the chosen sites:** optionally with the source server's accounts as clients and with the Redis keys.

What comes over:

| | |
|---|---|
| files | into a new release of the site; they belong to the site's user, without setuid bits or special files |
| databases | MariaDB/MySQL and PostgreSQL under the name of this server's client; a WordPress's `wp-config.php` is pointed at the new database by itself, Laravel gets the credentials in `.env` |
| Laravel | the whole project, `.env` and `storage/` as the site's shared files |
| aliases, Redis | the site's aliases, Redis keys (optional) |

Cron jobs and the number of mailboxes are listed in the transfer's notes: the paths differ on the new server, so add the cron jobs in the site again and bring the mail over with [external mailboxes](/en/mail/mailboxes#external-mailbox).

Then check the site on the new server, **Sync again**, change the A/AAAA records and **Finish** the transfer.

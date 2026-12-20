---
description: Moving sites from one WSPanel server to another – automatic, in the background and without downtime, with the client, databases and settings.
---

# From another WSPanel server

Sites move from an old WSPanel server to a new one automatically: the new server copies them in the background with their client, databases, files and settings. The site keeps running on the old server until you switch it, and after the switch the old server passes its visitors on to the new one until DNS changes. The only downtime is the last sync.

The site transfer works for a choice of sites and for a whole server (choose every site). An exact copy of the whole server, with mail, DNS and the panel's settings, comes from a [server backup restore](/en/server/offsite-backups#restoring-a-server-after-a-disaster) too.

## Before you start

- [Install the panel](/en/installation/install) on the new server, ideally the same version as on the old one.
- The servers must reach each other: the new server connects to the old one on port `7444`.
- Switch on the modules the sites use (PostgreSQL, Meilisearch, RabbitMQ…) on the new server in **Server → Modules**. The panel warns about a missing module on the transfer.

## What comes over

| Comes over | Note |
|---|---|
| the site and its settings | mode, PHP version, PHP settings, PHP extensions, isolation, aliases and redirects, the protected area (with its password), web server rules, SSH keys, sending the site's mail, deploys |
| the client and package | found by e-mail or name, or created together with the client's panel login (same password) |
| files | the site's whole home with `.env`; later syncs send only the changes |
| MariaDB and PostgreSQL databases | under the same names and with the same password (only its hash travels), so the application's configuration stays valid |
| Valkey/Redis | every key |
| cron, workers | |

What does not come over, and the panel says so on the transfer:

- **MongoDB and databases on the site's own server**: move them with a backup and restore.
- **The SSH/SFTP password**: set it again (keys work).
- **The deploy key** is new on the new server: add it to the repository, and connect GitHub again.
- **Meilisearch, Typesense and OpenSearch indexes**: fill them again (for Laravel `php artisan scout:import`). Let RabbitMQ queues run empty before the switch.
- **Mailboxes and DNS zones** belong to the server, not the site. Bring the mailboxes over with [external mailboxes](/en/mail/mailboxes#external-mailbox), or move the whole server with a backup restore.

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

## Troubleshooting

### A transfer step failed

When a step fails (the old server not answering for a while, say), **Try again** goes on from the step that failed.

### The source described the site in a format this panel does not understand

The servers run WSPanel versions too far apart. [Update](/en/installation/updates) the older one.

## Related

- [Moving to WSPanel](/en/migration/overview)
- [Off-site backups](/en/server/offsite-backups)
- [Mailboxes and webmail](/en/mail/mailboxes)

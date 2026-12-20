---
description: How to move to WSPanel – from another WSPanel server, from cPanel, Plesk and other panels, from a server without a panel, or by taking over sites on the same server.
---

# Moving to WSPanel

You can move to WSPanel from another panel, from a server without a panel and from another WSPanel server. In every case the old server keeps running until you have checked the copy, and you decide when to switch.

## Which way to choose

| From | To | How |
|---|---|---|
| a WSPanel server | a new WSPanel server | [From another WSPanel server](/en/migration/wspanel) |
| cPanel/WHM, Plesk, DirectAdmin, HestiaCP, ISPConfig | a new WSPanel server | [From another panel](/en/migration/other-panel) |
| a server without a panel (sites set up by hand in Apache or nginx) | a new WSPanel server | [From a server without a panel](/en/migration/no-panel) |
| a server without a panel | **the same server**, with the panel installed on it | [Taking over sites on the same server](/en/migration/takeover) |
| a site backup (`cpmove-…tar.gz`, an archive of files) | a site in WSPanel | [Importing a site backup](/en/migration/backup-import) |

For a move from another server, the new server only needs to reach the old one over SSH (or, between WSPanel servers, on port 7444). Nothing is installed or changed on the old server.

## Moving a whole server

A whole server moves with the same tools; you just choose every site at once:

- **From another panel or a server without a panel:** the panel finds every site on the server and creates its accounts as clients. Select them all and transfer them. See [From another panel](/en/migration/other-panel).
- **From a WSPanel server:** either transfer every site with the [site transfer](/en/migration/wspanel) (no downtime, site by site), or restore the whole server on the new one from a [server backup](/en/server/offsite-backups#restoring-a-server-after-a-disaster) (an exact copy with mail, DNS and the panel's settings, down until DNS switches).

What comes over between servers:

| | WSPanel → WSPanel | another panel / no panel |
|---|---|---|
| site files | yes | yes |
| MariaDB/MySQL, PostgreSQL databases | yes, same names and passwords | yes, under a new name; WordPress and Laravel are rewritten by themselves |
| clients | yes, with their panel login | optionally, the server's accounts as clients (no login) |
| domain aliases | yes | yes |
| Valkey/Redis | yes | optionally |
| cron | yes | listed, you add it by hand |
| workers | yes | for Laravel you switch them on in the site |
| site settings (PHP, rules, protected area, SSH keys, deploys) | yes | PHP version as on the source |
| mailboxes | no, see below | no, their number is listed |
| DNS zones, server settings | only with a server backup restore | no |

## Mail and DNS

- **Mailboxes:** create them on the new server and bring the messages over with [external mailboxes](/en/mail/mailboxes#external-mailbox). Between two WSPanel servers a server backup restore moves them too.
- **DNS:** change the domains' A/AAAA records only after checking the sites on the new server. If the new server runs DNS, see [DNS](/en/network/dns).

## The general steps

1. [Install the panel](/en/installation/install) on the new server; for a takeover on the same server, with `--takeover`.
2. Transfer the sites. They are copied in the background and the page shows live which step each is at.
3. Check the sites on the new server: put the domain in your computer's `hosts` file with the new server's address.
4. Just before the switch, **Sync again**: only the changes are copied.
5. Change the domains' A/AAAA records and finish the transfer. The Let's Encrypt certificate is issued by itself.

## Related

- [From another panel](/en/migration/other-panel)
- [Taking over sites on the same server](/en/migration/takeover)
- [Off-site backups](/en/server/offsite-backups)

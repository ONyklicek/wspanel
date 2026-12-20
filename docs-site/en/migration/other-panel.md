---
description: Moving sites from cPanel/WHM, Plesk, DirectAdmin, HestiaCP and ISPConfig to WSPanel over SSH – files, databases, aliases, clients and Redis.
---

# From another panel

Sites on a server with **cPanel/WHM, Plesk, DirectAdmin, HestiaCP or ISPConfig** move to WSPanel over SSH. The new server recognises the old panel by itself, reads its list of sites and copies them with their databases. It changes nothing on the old server, it only reads, and the sites keep running there until you switch DNS.

This moves single sites and whole servers alike: choose every site and switch on **The source server's accounts as clients**.

## Before you start

- [Install the panel](/en/installation/install) on the new server.
- The new server must reach the old one over SSH.
- The old server needs `rsync` (`apt install rsync` / `dnf install rsync`). The panel warns when it is missing.
- Sign in as `root` if you can: the panel then reads the databases directly. Another user does if it can read the sites' files; databases then come with the credentials of the site's configuration.
- Switch on the modules the sites need (PostgreSQL, say) on the new server in **Server → Modules**.

## Connecting to the old server

1. Open **Server → Site transfer → From another server (SSH)**. The panel shows this server's public key.
2. On the old server add it to the chosen user's `~/.ssh/authorized_keys`.
3. Enter the address, port and user and choose **Look at the server**.
4. **Confirm the server's key:** compare its fingerprint with the output of this command on the old server:

   ```sh
   ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
   ```

   Until you confirm it, the panel does not sign in there. The confirmed key is checked on every connection afterwards.

## Choosing and transferring sites

The panel lists the sites the old panel manages, with their folders, aliases, PHP version and database. It finds the database in `wp-config.php`, `.env` or Joomla's configuration. A site missing from the list is added with **Add a site by hand**.

1. Select the sites. A site already on the new server is marked **already here**.
2. Choose whether you want:
   - **The source server's accounts as clients:** each account (a cPanel user, a Plesk subscription…) becomes a client and its sites belong to it. The client has no panel login; set one up in **Clients**.
   - **Also the server's Redis keys:** copies every key of the old server's Redis. Switch it on only when it belongs to the sites you move, not to a hosting shared by several customers.
3. **Transfer the chosen sites.** They are copied in the background and the page shows the progress.

## What comes over

| | |
|---|---|
| files | into a new release of the site; they belong to the site's user, without setuid bits or special files |
| databases | MariaDB/MySQL and PostgreSQL under the name of this server's client; a WordPress's `wp-config.php` is pointed at the new database by itself, Laravel gets the credentials in `.env` |
| Laravel | the whole project, `.env` and `storage/` as the site's shared files |
| PHP | the same version as on the source if this server has it, else the newest |
| aliases, Redis | the site's aliases, Redis keys (optional) |

The transfer's notes list what is left for you:

- the source's **cron** jobs: the paths differ on the new server, so add them in the site → **Cron**,
- Laravel's **workers** (queue, scheduler): switch them on in the site → **Workers**,
- the domain's **number of mailboxes**: bring them over with [external mailboxes](/en/mail/mailboxes#external-mailbox), or create them again,
- a PHP version other than the source's, and aliases that already belong to another site here.

## Finishing

1. Check the site on the new server: put the domain in your computer's `hosts` file with the new server's address.
2. **Sync again** copies what changed on the old server meanwhile. Do it just before the switch.
3. Change the domain's A/AAAA records to the new server's address.
4. **Finish:** the site gets its Let's Encrypt certificate.
5. Once everything runs, disconnect the old server with **Forget the server** and remove its key from `authorized_keys`.

## Troubleshooting

### The server could not be looked at

Check that the new server reaches the old one on the given port and that the key is in the right user's `authorized_keys`.

### The site has no database

The panel finds a database only in the configuration of WordPress, Laravel (`.env`) and Joomla. Move any other database with a [backup and restore](/en/databases/overview).

## Related

- [Moving to WSPanel](/en/migration/overview)
- [From a server without a panel](/en/migration/no-panel)
- [Mailboxes and webmail](/en/mail/mailboxes)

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
- **Meilisearch, Typesense and OpenSearch indexes**: fill them again (for Laravel `php artisan scout:import`). Let RabbitMQ queues run empty before the switch.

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

## Sites on the server you install the panel on (takeover) {#takeover}

The panel can also be installed on a server whose sites already run on Apache or nginx. On its own the installer refuses such a server, because it would stop the running sites: the panel needs ports 80 and 443. With `--takeover` it leaves them to the existing web server until you take the sites over:

```bash
sudo ./install --takeover
```

- Apache or nginx keeps ports 80 and 443 and the sites run as before.
- The panel is on port `8443` (`--panel-port` sets another).
- The panel's sites can be tried on port `8444`. `--takeover-ports=8080,8444` changes the ports.
- Apache and the default PHP-FPM pool stay installed, and the firewall keeps open the FTP and mail ports the server offered so far. Databases and caches listening on every address (3306, 6379 and so on) are closed and listed by the installer.

Then open **Server → Site transfer** in the panel, where a **This server** section appears:

1. **Load this server's sites:** the panel finds the sites in Apache's and nginx's configuration: domains, aliases, folders, PHP version and the database named in `wp-config.php` or `.env`. As with the [transfer over SSH](#ssh), a site can also be added by hand.
2. **Transfer the selected sites:**
   - The files are copied as the user they belong to (never as root).
   - The database gets a name of its own beside the original, such as `blogdb_2`.
   - A WordPress gets its `wp-config.php` pointed at the new database.
   - The original site keeps running as before.
3. **Check the copy** on port `8444`: put the site's domain in your hosts file with the server's address and open `https://domain:8444`. You can **Sync again** at any time. **Check the sites** asks every site at the original server and in the panel and shows both answers side by side (status code and response time).
4. **Take over** runs in the background, in steps the page shows live:
   1. **Sync:** the sites are copied again while the original server still serves them. The last sync then copies only what changed since.
   2. **Comparison:** each site is asked at the original server and in the panel. If the copy answers worse (a server error, a page instead of a redirect, a missing page), the takeover ends here and nothing stops. The original server is asked over HTTPS when its certificate belongs to the domain, otherwise over HTTP on port 80.
   3. **The original server stops.** From this step on the sites are unavailable.
   4. **Last sync** of the changes, so nothing written is lost. If it fails or does not finish within 30 minutes, the original server starts again by itself.
   5. **Ports 80 and 443 taken over.** If that fails, the agent brings the original server back itself. The sites obtain their certificates.
   6. **Verification:** the sites are asked again on port 443. A site that does not answer is listed as a warning; rolling back is your call.

   After the takeover the panel shows how long the sites were unavailable. The run is kept in the database, so it survives a panel restart and a cleared cache. If a step is interrupted (the job queue dies), the panel undoes what it stopped. A takeover that fails or gets stuck shows up among the alerts.
5. If anything does not work, **Roll back** starts the original web server again, with its own data. The copies stay in the panel and the takeover can be repeated.
6. **Finish the takeover:** the original web server stays installed but stopped and disabled; uninstall it once you no longer need it. Port `8444` is closed in the firewall.

::: warning
- Sites you do not transfer into the panel stop working after the takeover. The panel lists them before you take over.
- The install refuses a server that receives mail (port 25) or runs MySQL instead of MariaDB. Move the mail elsewhere first. Move the databases, or install the panel with `--db=postgres` or `--db=none`.
- The copy takes disk space beside the original until you delete the original data.
:::

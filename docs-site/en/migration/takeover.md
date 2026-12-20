---
description: Installing WSPanel on a server whose sites already run on Apache or nginx, and taking them over into the panel with a comparison and a short downtime.
---

# Taking over sites on the same server

The panel can be installed on a server whose sites already run on Apache or nginx without a panel. The sites keep running, the panel copies them alongside, you check the copy, and then the panel takes over with downtime only for the last sync. If anything is off, one button puts everything back.

If you have a new server to hand, moving the sites there is safer; see [From a server without a panel](/en/migration/no-panel).

## Before you start

- The server must meet the [requirements](/en/installation/requirements), Debian 13 above all.
- The server must not receive mail (port 25). Move the mail elsewhere first.
- MariaDB must run instead of MySQL. Otherwise move the databases, or install the panel with `--db=postgres` or `--db=none`.
- The disk needs room for a copy of the sites beside the originals.
- Make a backup of the server.

## Installing with takeover {#installing}


On its own the installer refuses a server with running sites, because it would stop them: the panel needs ports 80 and 443. With `--takeover` it leaves them to the existing web server until you take the sites over:

```bash
sudo ./install --takeover
```

- Apache or nginx keeps ports 80 and 443 and the sites run as before.
- The panel is on port `8443` (`--panel-port` sets another).
- The panel's sites can be tried on port `8444`. `--takeover-ports=8080,8444` changes the ports.
- Apache and the default PHP-FPM pool stay installed, and the firewall keeps open the FTP and mail ports the server offered so far. Databases and caches listening on every address (3306, 6379 and so on) are closed and listed by the installer.

## Taking over the sites

Open **Server → Site transfer** in the panel, where a **This server** section appears:

1. **Load this server's sites:** the panel finds the sites in Apache's and nginx's configuration: domains, aliases, folders, PHP version and the database named in `wp-config.php` or `.env`. As with the [transfer over SSH](/en/migration/no-panel#a-site-the-panel-did-not-find), a site can also be added by hand.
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
Sites you do not transfer into the panel stop working after the takeover. The panel lists them before you take over.
:::

## After the takeover

1. Add the cron jobs and workers that ran on the server to the sites; see [From a server without a panel](/en/migration/no-panel#transfer).
2. Delete the original data once you no longer need it. The copy takes disk space beside the original.
3. Uninstall the original web server.

## Related

- [Moving to WSPanel](/en/migration/overview)
- [Installing](/en/installation/install)
- [From a server without a panel](/en/migration/no-panel)

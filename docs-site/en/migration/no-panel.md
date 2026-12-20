---
description: Moving sites from a server without a panel (Apache or nginx set up by hand) to WSPanel over SSH – the sites are found in the web server's configuration.
---

# From a server without a panel

Sites on a server without a panel move to WSPanel over SSH, just as [from another panel](/en/migration/other-panel). It does not matter that they are scattered around the server: the panel finds them in Apache's and nginx's configuration, and what it does not find you add by hand.

To install the panel on this very server and take the sites over in place, see [Taking over sites on the same server](/en/migration/takeover).

## Before you start

- [Install the panel](/en/installation/install) on the new server.
- The old server needs `rsync` and SSH access, best as `root`.
- Note what runs on the old server besides the sites (cron, queues, Redis, mail). The panel lists cron; you add the rest after the transfer.

## Connecting to the old server

The same as for another panel; see [Connecting to the old server](/en/migration/other-panel#connecting-to-the-old-server):

1. **Server → Site transfer → From another server (SSH)**; add this server's key to `~/.ssh/authorized_keys` on the old server.
2. Enter the address, port and user and choose **Look at the server**.
3. Confirm the fingerprint of the server's key.

## How the panel finds the sites

On a server without a panel it reads the web server's configuration:

| Where | What it takes |
|---|---|
| Apache: `/etc/apache2/sites-enabled/`, `/etc/httpd/conf.d/` | `ServerName`, `ServerAlias`, `DocumentRoot`, the PHP-FPM version |
| nginx: `/etc/nginx/sites-enabled/`, `/etc/nginx/conf.d/` | `server_name`, `root`, the PHP-FPM version |
| the site's folder | the files' owner as the account, the database from `wp-config.php`, `.env` or Joomla's configuration, Laravel by an `artisan` one level up |
| the owner's crontab | cron jobs, listed in the transfer's notes |

It skips `localhost`, wildcard domains (`*.example.com`) and sites on an IP address.

### A site the panel did not find

Add a site outside the configuration (just a subfolder of the default site, say) with **Add a site by hand**:

1. Enter the domain.
2. Enter **The site's document folder**, such as `/var/www/shop`. For Laravel its `public` folder; the panel finds the project one level up.
3. The panel looks at the folder and adds the site to the list, with the database from its configuration.

## Transfer

1. Select the sites and choose **Transfer the chosen sites**. Optionally switch on **The source server's accounts as clients** (by the files' owner) and **Also the server's Redis keys**.
2. What comes over and what is left for you is under [What comes over](/en/migration/other-panel#what-comes-over).
3. After the transfer add what ran on the old server outside the sites:
   - **cron:** from the transfer's notes, in the site → **Cron**,
   - **queues and daemons** (Laravel queue, Supervisor, your own systemd services): in the site → **Workers**, see [Processes and workers](/en/sites/workers),
   - **Valkey/Redis** for the site is switched on in the site, see [Valkey and Redis](/en/sites/valkey),
   - **mail** with [external mailboxes](/en/mail/mailboxes#external-mailbox).
4. Check the site, **Sync again**, change the A/AAAA records and **Finish** the transfer.

## Troubleshooting

### No sites

The old server's web server has no sites in those folders, or only the default site. Add the sites with **Add a site by hand**.

### The site could not be looked at

The folder does not exist on the old server, or the signed-in user cannot read it.

## Related

- [From another panel](/en/migration/other-panel)
- [Taking over sites on the same server](/en/migration/takeover)
- [Processes and workers](/en/sites/workers)

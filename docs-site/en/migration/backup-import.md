---
description: Moving a site from another host to WSPanel – importing a cPanel backup or an archive of the site's files, databases included.
---

# Importing a site backup

Move a site from another host, such as a WordPress from cPanel, by importing its backup. This suits a host you can reach only through a backup, without SSH. With SSH access a [transfer from another panel](/en/migration/other-panel) is easier: it moves several sites at once and can sync them again before the switch. The panel unpacks the files into a new site, loads each database from the backup into a new database and sets up WordPress's access to it straight away.

The import is meant for **Plain PHP** sites (WordPress, your own scripts). Move Laravel and Symfony with a deploy from Git; see [Bringing an existing project](/en/deploy/existing-project).

## Before you start

Prepare one of these backups:

| Backup | Where to get it |
|---|---|
| a full cPanel backup `cpmove-<account>.tar.gz` | cPanel → Backup → Full Backup |
| an archive of the site's files `.tar.gz` | with a `public_html/` or `public/` folder, or the site's content directly |

On the new server:

- create a Plain PHP site with the same domain; see [Creating a site](/en/sites/create),
- turn on SFTP for the site; see [Files, SSH and SFTP](/en/sites/files#turning-on-ssh-and-sftp).

## Importing the site

1. Upload the backup over SFTP into the site's `tmp/` folder.
2. Open the site and go to **Settings → Staging and migration**.
3. Choose **Import a site (cPanel, archive)**.
4. In **File in tmp/**, enter the file's name, for example `cpmove-jan.tar.gz`, and confirm.

The import runs in the background. It:

- unpacks the files into the site under its system user,
- loads each database dump in the backup (`mysql/*.sql`) into a new database of the site (MariaDB),
- if it finds a WordPress in the backup, sets up access to the new database in its `wp-config.php`.

::: tip
After the import, open the site through a temporary address or by editing the `hosts` file on your computer and test everything. Switch DNS only after that.
:::

## After the import

1. Check the site, the administration sign-in and the uploaded files.
2. If the app refers to old credentials outside `wp-config.php`, update them. The new database's details are under the site's **Credentials**.
3. Delete the backup from the `tmp/` folder; you no longer need it.
4. Point the domain's DNS records (A/AAAA) to the new server. The certificate is issued by itself once the domain points to the server.

## Mail

The panel does not move mail from the backup. Create the mailboxes in **Mail → Mailboxes** and move the messages with a mail program or the `imapsync` tool. See [Mailboxes and webmail](/en/mail/mailboxes).

## Troubleshooting

### The import did not find the file

The file must be directly in the site's `tmp/` folder, and you enter only its name, without a path.

### After the move the site shows a database error

The app probably reads its database access from a file other than `wp-config.php`. Fill in the details from **Credentials** by hand in the file manager.

## Related

- [Moving to WSPanel](/en/migration/overview)

- [Creating a site](/en/sites/create)
- [Files, SSH and SFTP](/en/sites/files)
- [Databases](/en/databases/overview)
- [Bringing an existing project](/en/deploy/existing-project)

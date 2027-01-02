---
description: Site backups in WSPanel – what they contain, the automatic backup schedule, downloading and a safe restore of files and databases.
---

# Backups and restore

A site backup stores the whole site in one archive: code, data, configuration and databases. Take one with a single button or on a schedule, and restore it without the risk of losing the current state.

## What a backup contains

A backup is one archive, `<domain>-<time>.tar.gz`, containing:

- the current release, i.e. the code as it runs right now,
- the `shared` folder: `.env`, uploaded files, `storage`,
- dumps of the site's databases (MariaDB and PostgreSQL),
- a list of the archive's content (`manifest.json`).

Backups are stored on the server in `/var/backups/wspanel/sites/<domain>/`. The archive is an ordinary `tar.gz`, so you can also unpack it by hand.

::: info
Network disks connected to the site (NAS, FTP) are not part of the backup and do not count towards the site's disk space.
:::

## Manual backup

1. Open the site and its **Backups** tab.
2. Choose **Back up now**.
3. Decide whether to include the databases (**Including the site's databases**) and confirm.

A large site is backed up in the background. The backup appears in the list by itself; there is no need to reload the page.

## Backup schedule

1. On the **Backups** tab, open **Backup schedule**.
2. Choose how often: daily, or weekly (on Sunday). The backup runs around 2:30.
3. Set how many recent backups to keep (**Keep the last**).
4. Choose whether to include the databases, and save.

After each automatic backup, older backups beyond the set number are deleted.

::: tip
To restore a whole server after a disaster, every site needs scheduled backups **with databases**. See [Backup storage](/en/server/offsite-backups).
:::

## Downloading a backup

In the backup list, choose **Download** next to a backup. The whole `tar.gz` archive is downloaded.

::: warning
The archive contains the site's `.env` with passwords to databases and other services. Keep it as safe as you keep credentials.
:::

## Restoring

1. On the **Backups** tab, choose **Restore** next to a backup. The **Restore the backup from …** dialog opens.
2. Choose what to restore: **Restore files (release and shared)**, **Restore databases**, or both.
3. To confirm, type the site's domain and confirm.

The restore runs in the background and destroys nothing:

1. First, a backup of the current state is taken. It appears in the list as *Before restore*.
2. The files are restored as a **new release** and the site switches to it. The original release stays; go back to it with **Deploy → Rollback**.
3. The current `shared` folder is kept beside it as `shared.before-restore-<time>`. Delete it in the file manager once you no longer need it.
4. The databases are overwritten with the backup's content. Databases that are no longer on the server are skipped.

A restore touches only the databases that belong to the site in the panel, whatever the archive contains.

::: warning
Restoring databases overwrites their current content. Data written since the backup was taken is then only in the *Before restore* backup.
:::

## Off-site backups

Site backups are on the same disk as the site. To protect against losing the whole server, the server administrator sets up [off-site backups](/en/server/offsite-backups). Every new backup is then uploaded to remote storage right away and the **Backups** tab gains:

| Element | Meaning |
|---|---|
| the **In the storage** column | whether a copy of the backup is also in the storage |
| **Upload to the storage** | uploads an older backup that is not there yet |
| **Only in the storage** | a backup that is no longer on the server, only in the storage |
| **Download to the server** | brings a backup back from the storage; then restore it like any other |

Backups taken right before a restore (*Before restore*) are not uploaded. Deleting a backup on the server does not remove its copy in the storage.

## Restore test

**Test the restore** restores the newest backup next to the site, checks it and deletes it. The site keeps running unchanged. The result of the last test is above the table of backups. The panel also runs the test by itself once a month, see [Restore tests](/en/server/offsite-backups#restore-tests).

## Backups when a site is deleted

Backups stay on the server even after the site is deleted; only their schedule goes. So even a site deleted by mistake does not take its data with it.

## Troubleshooting

### A scheduled backup ended with an error

When the upload to off-site storage fails, the local backup stays and the scheduled backup ends with an error so it is visible. Check the storage settings in **Server → Backup storage** and upload the backup again with **Upload to the storage**.

### An off-site backup cannot be downloaded

The panel brings back only a copy with a valid signature. If the backup comes from another server, follow [Off-site backups](/en/server/offsite-backups#signed-backups-and-the-recovery-key).

## Related

- [Backup storage](/en/server/offsite-backups)
- [Databases](/en/databases/overview)
- [How deployment works](/en/deploy/overview)
- [Files, SSH and SFTP](/en/sites/files)

---
description: Copies of backups off the server (S3, R2, B2, Wasabi, MinIO, FTP, SMB/NAS) or on another local disk, the nightly encrypted server backup and restoring a whole server after a disaster.
---

# Backup storage

Backups on the server do not protect you from losing the server or its disk. Once you set up storage off the server, every new site and database backup is uploaded there right away, signed so nobody can slip in a forged one. Together with the nightly server backup, a single command then rebuilds the whole server.

The page is **Server → Backup storage**. Only the server administrator can set it up.

## Before you start

Prepare storage or an account used **only for backups**. Backups contain the sites' `.env` files and data, passwords to databases included.

::: tip
Use a private bucket with a key that can access only that bucket. If the storage supports it, turn on encryption and versioning on its side: versioning also protects the backups from being deleted or overwritten.
:::

## Setting up the storage

1. Open **Server → Backup storage** and choose **Set up storage** (later **Edit storage**).
2. Turn on **Copy new backups to the storage**.
3. Choose the **Storage type** and fill in its details (see below).
4. Optionally enter a **Folder**: useful when several servers share one storage.
5. Set **Keep copies (days)**.
6. Choose **Test and save**.

The panel first tries to write, read and delete a test file in the storage. Only a working setup is saved.

### S3 and compatible storage

Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, MinIO, Hetzner Object Storage and others.

| Field | Meaning |
|---|---|
| **Provider** | fills in the address and region; adjust them to your account |
| **Address (endpoint)** | e.g. `https://s3.eu-central-1.amazonaws.com` |
| **Region** | e.g. `eu-central-1`; `auto` for R2 |
| **Bucket** | the bucket's name |
| **Address the bucket in the path (path-style)** | on for most S3-compatible storage, off for Amazon S3 |
| **Access key**, **Secret key** | the access key to the bucket |

### FTP and FTPS

| Field | Meaning |
|---|---|
| **Server**, **Port** | the server's address; an empty port means the default |
| **Encryption** | FTPS with explicit TLS (port 21), FTPS with implicit TLS (port 990), or no encryption |
| **Certificate fingerprint (SHA-256)** | only for a NAS with its own certificate |
| **User**, **Password** | the sign-in details |

A NAS with its own (self-signed) certificate: during the test the panel shows the certificate's fingerprint. Check it (for example in the NAS administration) and paste it into **Certificate fingerprint (SHA-256)**. The panel will then trust exactly this certificate.

::: warning
**No encryption (not recommended)** sends the password and the backups (including the sites' `.env`) over the network in readable form. Use it only on a trusted internal network.
:::

### SMB (NAS, Windows, Hetzner Storage Box)

| Field | Meaning |
|---|---|
| **Server** | e.g. `nas.example.com` or `192.168.1.10` |
| **Shared folder** | the name of the share |
| **User**, **Password** | an account allowed to write |
| **Domain / workgroup** | optional, e.g. `WORKGROUP` |
| **Require SMB3 encryption** | recommended; switch off only for an older NAS without encryption support |

You do not need to know the share in advance: fill in the server, user and password and choose **Find shared folders**. Then click your way into subfolders (**↑ one level up** goes back); for each folder you see whether the account may write to it.

### Local disk

Another disk of this server. Useful without a NAS or remote storage, or for restoring large backups quickly.

::: warning
A local disk protects against the system disk failing and against deleting by mistake. It does **not** protect against the loss, theft, fire or compromise of the whole server. Keep important data off the server as well.
:::

The disk must be formatted (ext4, XFS or Btrfs) and mounted in the system, for example at `/mnt/data` by an `/etc/fstab` entry with the `nofail` option.

1. Choose the type **Local disk**, then **Browse disks**. The panel offers the mounted data disks and their free space.
2. Pick a disk and click your way into a folder. To make a new one, add its name to the end of the path, for example `/mnt/data/backups`.

- A folder on the system disk or one connected to a site is refused. Nor can the backup folder be connected to a site.
- The folder and those above it must belong to root, and nobody else may write to them. Only root reads the copies.
- **When the disk is not mounted, the copy ends with an error.** Nothing is written to the system disk.
- Watch the free space: backups are deleted by **Keep copies (days)**, not by the space left.

### Stored passwords

Only the server knows the storage passwords and keys: the panel never gets them back and they are not written to the audit log. When editing, leave the password field empty and the password stays, but only if you do not change the server, port, account, encryption, fingerprint or share. Otherwise enter the password again.

## A second storage

Backups can go to two storages at once: to another disk of the server, for a quick restore, and off the server, where they survive even its loss. **Add a second storage** appears once the first one is set up.

- One storage is always a local disk, the other is off the server. Two remote storages at once are not possible.
- Each has its own **Keep copies (days)**. You can keep a week on the local disk and three months off the server.
- When one storage fails, the copy still goes to the other and the panel reports the error.

## How the copies work

- Every new site and database backup, manual or scheduled, is uploaded to the storage right away.
- Copies are stored in `<folder>/sites/<domain>/…` and `<folder>/db/<engine>/<database>/…`.
- Copies older than the set number of days are deleted; the newest copy always stays.
- Backups taken right before a restore are not uploaded.
- When an upload fails, the local backup stays and the scheduled backup ends with an error so it is visible.

Upload older backups, or bring a backup back from the storage, on the site's **Backups** tab; see [Backups and restore](/en/sites/backups#off-site-backups).

## Restore tests

A backup nobody has tried to restore may not be restorable. So once a month the panel tries it for every site: at night it restores the newest backup next to the site, checks it and deletes it again.

- Files are unpacked into a temporary folder and databases are loaded into temporary databases. The site keeps running and nothing in it changes.
- It checks that everything was unpacked and counts the tables in the databases.
- It tests the backup kept on the server. Copies in the storages are not tested this way, but their signature is verified when they are downloaded.
- When a test fails, the Overview and the [notifications](/en/server/notifications) say so.

Turn the tests on and off on the **Backup storage** page. To test one site at any time, use its [Backups](/en/sites/backups#restore-test) tab. For a while it takes as much disk space as the whole site.

## Signed backups and the recovery key

Each copy in the storage is stored with a signature (`<file>.sig`) made with a key only this server knows. The signature also covers the site or database and the backup's name, so a backup of one site cannot be passed off as a backup of another.

Only a copy with a valid signature is downloaded back to the server. Someone with access to the storage therefore cannot slip in a modified backup to be restored.

The same **recovery key** also encrypts the nightly server backup. Without it, the server cannot be restored after a disaster.

### Keeping the key

The panel does not show the key, because the server backup contains things the panel must not read (certificate keys, DKIM, mail credentials). Print it on the server as root:

```sh
sudo panel-agent -recovery-key
```

The **Recovery key** button on the **Off-server backups** page reminds you of this command.

::: danger
Keep the key safely **off the server**, for example in a password manager. If you lose both the server and the key, nobody can open the server backup again. Conversely, whoever knows the key can sign a forged backup: protect it like the root password.
:::

### Backups of another server

On a new server, import the old server's key (on standard input) so its backups can be verified:

```sh
sudo panel-agent -import-recovery-key < key.txt
```

A copy without a valid signature is downloaded only when you explicitly choose **Accept a copy without a valid signature too**. Use it only for a backup you trust: anyone with access to the storage could have changed it.

## Server backup

Every night, and at any time with **Back the server up now**, a server backup is created. It contains:

- the state of the panel and the agent (the panel's database and its configuration),
- the configuration WSPanel created: the sites' services, PHP pools, proxy settings, SSH keys, mail (domains, mailboxes, aliases), DKIM keys, certificates and its own certificate authority, DNS zones,
- the site users and client groups, and the database accounts (MariaDB users, PostgreSQL roles),
- the installation choices.

The server backup is **encrypted** (AES-256-GCM) with the recovery key. On the server it is stored in `/var/backups/wspanel/server`; the last 7 are kept. Beside it, a mail backup of every domain is created (`/var/backups/wspanel/mail/<domain>`, the last 3).

With off-site storage, both are uploaded there too (`server/`, `mail/<domain>/`), signed like the other backups.

::: warning
The server backup does not contain the sites' data and databases; those are in their own backups. For a full restore, give every site a [backup schedule](/en/sites/backups#backup-schedule) **with databases**.
:::

## Restoring a server after a disaster

A restore rebuilds the whole original server on a new one: sites, databases, mail, DNS and the panel.

### What you need

- a clean Debian 13 with the **same panel domain**,
- the newest server backup `server/server-….wspbak`, downloaded from the storage,
- the old server's recovery key,
- an installer of the **same or a newer** WSPanel version.

A server backup is restored only onto an **empty** server.

### Procedure

1. Copy the server backup to the new server, for example into `/root/`.
2. Run the installation with a restore:

   ```sh
   curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
     | sudo bash -s -- --restore=/root/server-20261109T021800Z.wspbak
   ```

   From an unpacked release: `sudo ./install --restore=…`; from the apt package: `sudo wspanel-install --restore=…`.
3. Enter the recovery key. Non-interactively, the installer takes it from the `WSPANEL_RECOVERY_KEY` variable.
4. Wait for it to finish. The installer:
   1. installs WSPanel with the same choices as the old server,
   2. restores the users, configuration, panel, DNS and database accounts from the server backup,
   3. downloads from the off-site storage the newest backup of every site (files and its databases), every other database, every domain's mail and every game server's data, only with a valid signature, and restores them; it rebuilds the game servers.
5. Go through the log `/var/log/wspanel-restore.log`. At the end of the installation you are told if any part did not come back.
6. Point the DNS records (A/AAAA) to the new server. The server renews the Let's Encrypt certificates by itself.

### Without off-site storage

If you have no off-site storage, move the old server's whole `/var/backups/wspanel` folder (for example from a disk copy) and add `--backups=<folder>` to the installation:

```sh
sudo ./install --restore=/root/server-20261109T021800Z.wspbak --backups=/root/wspanel-backups
```

Put the game server backups (`/var/backups/wspanel-games`) beside it.

## Troubleshooting

### The storage cannot be saved

The panel saves only a setup that passes the write, read and delete test. Check the details and the account's permissions. For SMB, check that the account may write to the share; for FTPS with its own certificate, add its fingerprint.

### The restore reports a newer backup version

The backup comes from a newer WSPanel version than the installer. Use an installer of the same or a newer version.

### The restore refused the server

The server already has sites. A server backup can be restored only onto a new, empty server.

## Related

- [Backups and restore](/en/sites/backups)
- [Installing](/en/installation/install)
- [Game servers](/en/games/overview)
- [The wspanel command](/en/reference/cli)

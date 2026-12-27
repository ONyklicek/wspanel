---
description: The server's disks and what is on them, moving backups to another disk, and the free space backups leave in reserve.
---

# Disks and storage

**Server → Disks and storage** shows the server's disks, their free space and what is kept on each. Only a server administrator can open it.

## Moving backups to another disk

By default backups are in `/var/backups`, often on the same disk as the databases. When `/var` is small, move them elsewhere:

1. Choose **Move the backups**.
2. Pick **What** (backups of sites, databases, mail and the server, or backups of game servers) and **Where to**.
3. Confirm with **Move**.

The move runs in the background and backups keep working meanwhile, they only wait for the short switch. Every file is verified after it is copied and the originals are deleted last. When anything fails, the backups stay where they were.

The path of the backups does not change: the new `backups` folder on the chosen disk is mounted over the original place by a line in `/etc/fstab`. The same button returns them to **The default place**.

You can choose a disk with an ext4, ext3, xfs, btrfs or zfs filesystem that is mounted after a restart too. An empty disk is only shown; you have to format and mount it yourself.

::: warning A move is not a copy
Backups on another disk of the same server do not protect against losing the server. Set up copies outside it in [Backup storage](/en/server/offsite-backups).
:::

## When space runs out

Backups leave a reserve free on the disk: a tenth of its size, 10 GB at most. A backup that would not fit, judging by the previous one, is not started, and a backup that fills the disk unexpectedly is stopped. A full disk would stop the databases too.

## When the disk is disconnected

No new backups are made until the disk is back, and the page says so. Otherwise they would quietly go to the system disk again. In a [mirror](/en/high-availability/mirror) each server has its own setting.

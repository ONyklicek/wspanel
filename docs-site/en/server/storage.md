---
description: The server's disks and what is on them, moving backups, databases and mail to another disk, and the free space backups leave in reserve.
---

# Disks and storage

**Server → Disks and storage** shows the server's disks, their free space and what is kept on each. Only a server administrator can open it.

## Recommendations and the forecast

When a disk is running out of space, or is small while another one has room, the top of the page says what to move where. **Move…** opens the move with that choice filled in; the panel moves nothing on its own. It does not recommend moving databases from an SSD to a hard drive.

The panel also watches how the disks grow and estimates in how many days they fill up. It needs at least a week of measuring and uses the last two weeks. One large upload, or backups that are deleted regularly, do not count as growth. When 14 days or fewer are left, the Overview and the [notifications](/en/server/notifications) say so. The estimate does not catch a disk that fills up within hours; the warning about a disk 90% full is there for that.

## Where a new server keeps its data

Debian's installer can split the disk into partitions. A separate `/var` is then small (about 13 GB of a 500 GB disk) and most of the room ends up in `/home` or `/srv`. WSPanel notices this during installation and keeps the databases, mail, backups and sites where the room is, in a folder named `wspanel-data`. There is nothing to set up and the paths stay the same, for example `/var/lib/mysql`.

The data stays in its default place when its disk has at least 100 GB, or when another disk would not bring at least 10 GB more and twice the free space. The installer does not use disks under `/mnt` and `/media` on its own, and it does not put databases from an SSD on a hard drive.

To choose the place yourself, install with [`--storage`](/en/installation/install#unattended-installation).

## Moving data to another disk

On a running server you can move backups, databases (MariaDB, PostgreSQL, MongoDB and dedicated database servers) and mail to another disk:

1. Choose **Move data**.
2. Pick **What** and **Where to**.
3. Confirm with **Move**.

The copy runs in the background and everything keeps working meanwhile. Every file is verified after it is copied and the originals are deleted last. A short switch comes at the end:

| What | What happens during the switch |
| --- | --- |
| Backups | a new backup waits until the switch is over |
| Databases | the database stops until the last changes are copied; the sites that use it, and possibly the panel, do not work until then |
| Mail | mailboxes are unavailable for a moment, incoming mail waits in the queue and is delivered afterwards |

A database is usually stopped for tens of seconds. For large databases it can take several minutes, because every file written to during the move is copied again. Pick a quiet time for it.

When anything fails, the data stays where it was. That includes a database or mail that does not start from the new disk: the panel puts the original data back and starts the service with it.

The path of the data does not change: the new folder in `wspanel-data` on the chosen disk is mounted over the original place by a line in `/etc/fstab`. The same button returns the data to **The default place**.

You can choose a disk with an ext4, ext3, xfs, btrfs or zfs filesystem that is mounted after a restart too. [Prepare](#a-new-disk) an empty disk first. Do not move databases from an SSD to a hard drive, they would slow down.

::: warning A move is not a copy
Backups on another disk of the same server do not protect against losing the server. Set up copies outside it in [Backup storage](/en/server/offsite-backups).
:::

## A new disk

The panel prepares an empty disk you added to the server:

1. Choose **Prepare…** next to the disk.
2. Check its size, model and serial number and set the folder, for example `/data`.
3. Type the disk's name and confirm with **Format and mount**.

The whole disk is formatted as ext4 and mounted by a line in `/etc/fstab`, so it stays mounted after a restart too. The original `/etc/fstab` is kept next to it. Then you can move data to the disk.

Formatting cannot be undone. The panel therefore refuses a disk on which it finds partitions, a filesystem, RAID, LVM or unknown data, one that something uses, and one that SMART reports as failing. It does not read a large disk whole, which would take hours: it goes through the beginning, the end and thousands of samples all over it, so a small remainder of data can be missed. So prepare only a disk you know you need nothing from.

Allow an old disk you need nothing from with **Delete unknown data too**. The panel never formats a disk with partitions or a filesystem; clear it yourself first.

## A disk that already holds data

A disk with a backup, or one from another server, is connected without formatting:

1. Choose **Connect…** at the disk.
2. Check the name, size and serial number, and name a new or empty folder, for example `/data`.
3. Confirm with **Connect**.

Nothing on the disk is deleted, and it stays connected after a restart (a line in `/etc/fstab` by its UUID). If it was not cleanly disconnected last time, the system repairs its filesystem while connecting it. If the connecting fails, the panel undoes its changes.

You can connect ext4, ext3, ext2, XFS, btrfs, NTFS, exFAT and FAT. The server's data can be moved only to a disk with a Linux filesystem. A disk in a RAID, in LVM or an encrypted one is shown, but make it available on the server first. A disk that is already in `/etc/fstab` and partitions smaller than 1 GB are not offered.

## Enlarging a disk

When a VPS provider or the administrator of the hypervisor makes a disk larger, the partition and the filesystem keep their original size. The panel notices, shows the unused room next to the disk and enlarges them while they are in use:

1. Make a backup or a snapshot of the server.
2. Choose **Enlarge…** next to the disk. If no unused room is shown, try **Read disk sizes again** first.
3. With LVM, set how many GB to add. The rest stays in the group for other volumes.
4. Confirm with **Enlarge**.

Nothing stops and the data stays where it is. It cannot be undone, the panel does not shrink disks. The original partition table is kept in `/var/lib/panel-agent/partitions`, and the panel puts it back if it changes in any other way than it should.

ext4, ext3 and XFS can be enlarged on a partition, on a whole disk or in LVM. The panel takes only the room right behind the partition. It does not delete or move partitions, so when another one is in the way, such as swap, it only says so. Enlarge software RAID, encrypted disks, btrfs and ZFS with their own tools.

## When space runs out

Backups leave a reserve free on the disk: a tenth of its size, 10 GB at most. A backup that would not fit, judging by the previous one, is not started, and a backup that fills the disk unexpectedly is stopped. A full disk would stop the databases too.

## When the disk is disconnected

No new backups are made until the disk is back, and databases or mail kept on it do not start. The page says so. Otherwise backups would quietly fill the system disk and mail would begin with empty mailboxes. In a [mirror](/en/high-availability/mirror) each server has its own setting.

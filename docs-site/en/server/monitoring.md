---
description: How to watch server and site load in WSPanel, read service logs, manage processes and services, and what to do when the server is overloaded.
---

# Load and logs

The panel shows how loaded the server is now and over the last 30 days,
which site is causing the load and what is happening in its services. It all
lives in the **Server** menu and is for administrators only.

| Page | What it is for |
|---|---|
| **Server → Load** | live values, 30-day graphs, load by site, disks, heaviest processes |
| **Server → Logs** | records of the server's services, with a filter and live following |
| **Server → Processes** | every process, with search and ending, and what takes the disk |
| **Server → Services** | systemd services of the server and the sites: start, stop, restart |

## Server load

Open **Server → Load**. The top part shows live values, refreshed every
5 seconds.

| Value | What it means | When to pay attention |
|---|---|---|
| **CPU** | use of all cores together, plus **iowait** (waiting for the disk) and **steal** (time taken by the host of a virtual server) | above 70 % for long; iowait above 10 % means a slow disk; steal above 5 % an overloaded host |
| **Memory** | RAM really used by processes. Cache is not counted; the system frees it at any time. | above 80 % |
| **Load** | how many processes want the CPU on average (over 1, 5 and 15 minutes) | above the number of cores for long |
| **Disk** | the fullest partition | above 80 %; at 100 % databases and sites stop working |
| **Swap** | memory moved out to disk | growing swap means RAM is running short |
| **Network**, **Disk I/O** | current transfers | – |

::: tip
You do not have to watch the key values yourself. The panel sends you a
[notification](/en/server/notifications) when the disk fills up, memory runs
short or the server is overloaded.
:::

### Graphs

Below the live values are graphs of CPU, memory, load, network, disk I/O
and disk usage. Each point is a one-minute average. Choose the range (an
hour, 24 hours, 7 days or 30 days) above the graph.

History is kept for 30 days. A graph tells you whether high load is an
exception or the normal state, and when it started.

### Load by site

The **Load by site** table adds up all processes of each site (PHP, the app,
workers, scheduled jobs):

- **CPU** as a percentage of one core (200 % = two cores fully used),
- **Memory**,
- **Processes** (the number of processes),
- **On disk** (the space the site takes; recalculated at most once every
  15 minutes).

Sort the rows by any column. Click a row to open the site detail. How much
memory a single worker takes is shown in the **Processes** table on the
site detail.

### Disks and heaviest processes

- **Disks** lists every partition with its usage and **inodes**. Inodes are
  the number of files: when they run out, nothing can be written even with
  free space left.
- **Heaviest processes** are sorted by CPU and memory, with their user.
  Processes of a `web_…` user belong to the site whose domain is in the user
  name (`web_example_com` is `example.com`).

## Service logs

**Server → Logs** shows records of the services the server runs for the
sites. The logs of a single site (PHP errors, the app log) are on the site
detail, in the **Logs** tab.

1. In **Source**, choose the service:

   | Source | What you find there |
   |---|---|
   | **Mail (Postfix, Dovecot, Rspamd)** | sent, received and rejected messages |
   | **Proxy (HTTPS, certificates)** | certificate issuing and proxy errors |
   | **SSH and SFTP** | SSH and SFTP sign-ins |
   | **Fail2ban** | blocked and unblocked addresses |
   | **DNS (PowerDNS)** | the DNS server, when installed |
   | **Panel agent** | operations the panel carried out on the server |
   | **System (warnings and errors)** | warnings and errors from the rest of the system |

2. Choose the **Period** (last 15 minutes up to 7 days) and the **Severity**
   (all, warnings and errors, errors only).
3. In the search box, type what you are looking for: an address, a message
   ID, an IP address.
4. To see new records as they arrive, turn on **Follow live**.

The page shows at most the last 1000 records. If the record you want is
missing, shorten the period or narrow the search.

## Processes

**Server → Processes** lists every process on the server.

1. In the search box, type a user, a command, a site's domain or a PID.
2. Sort the table by **CPU** or **Memory**.
3. On a process, choose:
   - **End**: asks the process to end (SIGTERM), so it can shut down
     cleanly,
   - **Force**: ends the process at once (SIGKILL); its unsaved data is
     lost.

The panel agent's process and kernel threads cannot be ended.

::: info
Services run by systemd (PHP, workers, databases) usually start again by
themselves after they end. Restart such services in **Server → Services**,
and a site's workers in the **Processes** table on the site detail.
:::

### What takes the disk

Below the process table is **What takes the disk**. It shows folder sizes
level by level: click a folder to go one level down, and **One level up**
to go back. Large folders take a while to count.

## Services

**Server → Services** shows every systemd service on the server, including
the sites' services (PHP, apps, workers). Each one shows its status, and
you can **Start**, **Stop** or **Restart** it. A service that stopped
starting after repeated failures runs again with **Reset after a failure**.

**Check status** reads the current status of all services from the server.

::: warning
The services the panel itself runs on cannot be stopped from the panel.
Stopping the database server, the proxy or mail, however, takes down every
site that uses them.
:::

## What to do under high load

**One site uses the CPU**
1. In **Load by site**, find the site with the highest CPU.
2. Open **Logs** on the site detail. Typically it is a bot crawling the
   pages, an unoptimised database query or a worker stuck in a loop.
3. Restart a looping worker in the **Processes** table on the site detail.

**Memory and swap keep growing**
- Restart a worker that leaks memory (site detail → **Processes** →
  **Restart**).
- A Laravel queue restarts itself after an hour of running, so a leak in it
  cannot grow without limit.
- If memory is short all the time, give the server more RAM, or change the
  swap size in [Server → System](/en/server/system).

**The disk is filling up**
1. In **Load by site**, sort the **On disk** column.
2. In **Server → Processes → What takes the disk**, find the large folders.
3. Check the backups in `/var/backups/wspanel`. Delete a site's old backups
   on its **Backups** tab and set how many to keep in the backup schedule.
4. Deploys remove old releases by themselves, according to **Keep
   releases**.

**The CPU waits for the disk (high iowait) or the host takes time (steal)**
- The problem is not in the sites but in the disk or the virtualisation.
  Contact your provider, or move to a more powerful server.

## Related

- [Notifications](/en/server/notifications)
- [Processes and workers](/en/sites/workers)
- [System, packages and modules](/en/server/system)
- [Troubleshooting](/en/reference/troubleshooting)

---
description: The WSPanel mirror – two servers as a pair, a full copy of sites, email and databases, automatic failover with a floating IP, and what survives an outage.
---

# Mirror

The mirror pairs two WSPanel servers for high availability. The **primary**
serves the sites; the **mirror** (standby) holds a full copy of it and takes
over when the primary fails – by itself, or when you tell it to. A planned
switchover loses no data, for example for maintenance.

Both servers are ordinary Debian 13 machines, physical or virtual (on Windows
in a [Hyper-V](/en/installation/hyper-v) virtual machine). They must be on
the same network and able to reach each other. You manage the mirror in
**Server → Mirror**.

Step-by-step setup: [Guide: setting up a mirror](/en/high-availability/mirror-setup).

## Where things are set {#where-things-are-set}

Everything is on the **Server → Mirror** page, in the buttons at the top.
Until the server has a role in a mirror, the page offers only **Set up as
the primary** and **Join as the mirror**. The other buttons appear right
after that, on the primary even before the mirror joins.

| Button | What it sets | When |
|---|---|---|
| **Set up as the primary** | the server's and the mirror's addresses, the IP for the local DNS, the public IPv4 for Cloudflare, the port, the floating IP (optional); shows the pairing code | once, on the first server |
| **Join as the mirror** | the primary's address, the pairing code, this server's address, the interface for the floating IP (the address comes from the primary) | once, on the second server |
| **Settings** | witnesses, automatic failover and its time, the sync interval, the IP for the local DNS, the public IPv4 for Cloudflare | the same on both servers |
| **Floating IP** | the address the active server holds, and the network interface; see [Floating IP](#floating-ip) | the same on both servers |
| **Windows DNS** | the domain controller, account and zones for rewriting A records; see [Windows DNS](/en/high-availability/windows-dns) | only without a floating IP |
| hooks | scripts in `/etc/wspanel/mirror/hooks/promote.d/`; see [Access from the internet](#access-from-the-internet) | optional |

The **Switch** section of the same page shows what is set.

## Each server has its own panel

As with virtualisation platforms, management is split into two layers:

| Layer | What belongs here | Where you manage it |
|---|---|---|
| **Server management** | updates, modules, services, network, the mirror itself, game servers | in each server's own panel, on its own domain (such as `srv1.corp.example` and `srv2.corp.example`); always reachable, also on the mirror |
| **Service management** | sites, databases, email, DNS zones, clients, deployment, cron, workers | only on the server currently serving the sites |

The mirror holds a copy that every sync overwrites. That is why, on the mirror
(and on a fenced server), the panel refuses **every change** to sites,
databases, email, DNS zones, clients, deployment, cron and workers, including
their backups. Deleting a database on the replica would break replication, and
a site switched on would run its scheduler and queues alongside the primary.
The mirror's panel shows administrators a banner linking to the active
server's panel.

On takeover, each server keeps its own panel domain and its own certificate
authority. It takes over only the data and configuration of the sites.

**The sites' certificates** (Let's Encrypt and your own) are copied with
their keys. Sites with an [internal certificate](/en/network/certificates)
have one CA on both servers: the root certificate of the server the mirror
was set up on. Computers that trust it need nothing new after a switchover.
The shared CA sets itself up once both servers run the same version and the
server the mirror was created on is the one serving.

## What is copied

All sites, email and databases are copied. The exceptions are game servers
(always) and sites you leave out of the mirror.

| Layer | How | Freshness |
|---|---|---|
| State and configuration (panel, sites, certificates, DKIM, accounts) | an encrypted archive, like a server backup | every minute and straight after a change on the primary |
| Site users and groups | with the same UIDs and GIDs | every minute |
| Site files | rsync (`tmp/` folders without content, no Valkey data) | every minute and straight after a deployment |
| Email (mailboxes) | rsync | every minute |
| MariaDB | GTID replication, the mirror is read-only | continuous (seconds) |
| PostgreSQL | streaming replication (hot standby) | continuous |
| MongoDB | a replica set, the mirror is a hidden read-only member | continuous |
| Dedicated database servers (MariaDB, PostgreSQL) | a replica of each server, like the shared ones | continuous |
| Each site's Valkey / Redis | a replica under the site's user | continuous |

The mirror connects to the primary over a single encrypted, mutually
authenticated connection (TLS, port 7443), which the primary opens only to
the mirror's address. Software the primary uses (database engines, PHP and
Python versions, Valkey, Redis, mail hosting, PowerDNS) is installed on the
mirror automatically. So is what the sites, mail and backups need: Node
versions, Meilisearch, Typesense, and the tools for network disks, SMB backups
and downloading mail from external mailboxes. Install OpenSearch and RabbitMQ
on the mirror yourself; their data is not copied.

**Printers** are copied if you choose so: on the primary switch on **Settings →
Copy printers**. The mirror then sets up the same [network
printers](/en/server/printing) with their drivers and follows their changes, and
the sites go on printing to them after a takeover. A network printer of the same
name on the mirror is replaced.

**Protection against a fault on the primary.** If more than half of what the
mirror already holds is missing from the primary's site or mail folder (an
unmounted disk, data deleted by mistake), that layer is not synced and the
mirror deletes nothing. The layer reports an error until the data is back.

**The `tmp/` folder** of each site is copied empty, with the right owner and
permissions, so it is ready straight after a takeover. Uploads in progress
and sessions are not copied.

::: details Writing to the MariaDB replica on the mirror
MariaDB cannot fully lock a replica, so root (an administrator, a cron script)
can still write to a database on the mirror. Such a transaction would stop
replication. The mirror detects it, reports it and seeds the replica again
from the primary. The previous content is saved first to
`/var/backups/wspanel/mirror/mariadb-before-seed-….sql.gz`.
:::

The **Sites in the mirror** section of the Mirror page shows, site by site,
what is copied and how that copy is doing, which workers start after a
takeover and which network disks are not copied. Database names are shown only
in the primary's panel.

::: details What runs on the mirror
Databases and Valkey/Redis run on the mirror as replicas of the primary. Sites,
workers and scheduled tasks are stopped there on purpose: otherwise the same job
would be processed twice and writes would diverge from the primary. A takeover
starts the sites' Valkey/Redis first, then the workers. Within a minute the
agent checks twice that they run, starts again what does not, and reports in the
events what still will not start.
:::

## Sites left out of the mirror

A site that does not need high availability (a test site, an internal tool)
can be left out of the mirror:

1. On the serving primary, open the site and choose the **Mirror** action.
2. Turn off **Copy to the mirror** and save.

The site then **belongs to this server**:

- Its files and databases are not copied to the mirror, and the existing copy
  there is deleted.
- **On takeover**, the other server only parks it: the site is visible in the
  panel ("On the other server") but does not run. It is **unavailable** until
  its server serves again. Its domain and ports stay taken, so the same site
  cannot be created again.
- **After switching back**, its own server serves it again with everything it
  had.
- Email and DNS for its domain are still copied, because they are shared by
  the whole server.

Limitation: a site left out of the mirror may only have databases in the
**shared MariaDB**, or SQLite. PostgreSQL is replicated for the whole server
at once, and MongoDB and dedicated database servers are copied whole, so the
panel refuses them for such a site. Its database cannot be shared with a site
that is copied.

Putting the site back (turn on **Copy to the mirror**) copies its files at the
next sync and seeds the MariaDB replica on the mirror again; the primary keeps
running meanwhile. The overview is on **Server → Mirror** under **Sites left
out of the mirror**.

::: tip
If the server the site belongs to never comes back, delete the site in the
other server's panel. Only its record disappears.
:::

## Game servers stay on their server

[Game servers](/en/games/overview) are **never copied and never
overwritten**. Each server has its own, manages them in its own panel, and
runs them even as the mirror or while fenced.

- On takeover, a server keeps its own game servers; the other server's game
  servers do not appear in its panel. It also keeps the **Game servers**
  module on or off as it was: where you want no games, it is not turned on.
- Players connect to the server's own address, not the floating IP, so a game
  does not move when the sites switch over.
- Off-server backups of games are stored separately for each server in
  a mirror, so they never mix.

## The mobile app belongs to its server {#phones}

A phone is paired with the panel of **one server**, at that server's own
address, whether it is the primary or the mirror at the moment. A takeover
changes nothing about it: the server keeps its paired phones, their
notifications and the key it proves itself to them with. The other server's
phones do not appear in its panel.

Pair the phone with both servers. When the primary goes down, the app then has
the one that took the sites over too, and you get its notifications. The user
needs the same e-mail and role on both servers, or loses the paired phones on
takeover. The same happens after a password change on the other server since.

A password changed on one server applies to the other only after a takeover. If
you suspect that somebody else knows it, change it on both.

## Mail server

When the mirror also holds [email with mailboxes](/en/mail/mailboxes), both
servers must have **the same mail server name** (the
`--mail-host=mail.example.com` option at installation), and that name must
point to the floating IP. Otherwise, after a takeover, the mail server's name
and certificate would no longer match the MX record and the mail clients'
settings. Any difference shows in the **Both servers' settings** section of
the Mirror page.

## Failover in the LAN: the floating IP {#floating-ip}

When both servers are on the same network, the simplest option is a
**floating IP**: one free address in the LAN (such as `192.0.2.30`) that is
always held by the server currently serving the sites.

- DNS (Windows DNS, PowerDNS, a `hosts` file) and the router's port forwarding
  point **permanently at the floating IP**. Nothing is rewritten on a
  switchover, Active Directory is not touched and there is no waiting for TTL.
- WSPanel itself decides who holds the address – there is no separate tool
  such as keepalived or VRRP that could disagree with it. The address is added
  to the network interface as a second address and announced on the network
  (gratuitous ARP). Switches and clients move over within one or two seconds.
  In Hyper-V there is no need to enable MAC spoofing.
- A fenced server and the mirror release the address at once. After a
  restart, a server takes it only when it is active.
- While running, the server checks every half minute whether anyone else
  answers for the address. Such answers can be spoofed on the network, so the
  server does not fence itself because of them: it asks the other server over
  the encrypted mirror connection and fences itself only if the other server
  confirms it has taken over. Otherwise it reports an address conflict and
  announces the address again.
- The servers' own addresses (such as `192.0.2.10` and `192.0.2.20`) stay.
  The mirror connects through them, and each server's panel runs on them.

### Setting up the floating IP

The simplest way is to enter it when pairing: the **Floating IP** field in
the **Set up as the primary** form. The mirror takes it over by itself when it
joins, on its own interface in the same network. If the mirror cannot take it
(it is not on that network), the pairing still goes through and the panel
tells you to set it on the mirror by hand.

Later, or to change it:

1. Pick a free address on the same network as both servers, **outside the
   DHCP range**, such as `192.0.2.30`.
2. On the **primary**, open **Server → Mirror** and choose **Floating IP**
   at the top. Enter the **Address**. Leave **This server's network
   interface** **by the address** unless the server has several interfaces
   on that network.
3. Do the same on the **mirror**, with the same address.
4. In the **Switch** section, check that on the primary the address is
   **held by this server** and on the mirror **held by the other server**.
5. Point the sites' DNS records (A) and the router's forwarding of ports 80
   and 443 at the floating IP, for good.

Before saving, the panel checks that no other device holds the address and
refuses it if one does. To remove it: **Remove the floating IP** on both
servers, after pointing DNS and the router at a server's own address.

Where the servers are not on the same network, failover switches DNS instead:
[Windows DNS](/en/high-availability/windows-dns), Cloudflare, or your own
scripts (hooks).

## Access from the internet {#access-from-the-internet}

| Situation | Solution |
|---|---|
| **Each server has its own public IP** | Fill in **Public IPv4 (for Cloudflare)** in both servers' mirror settings. The active server then rewrites, every minute, the A records of its sites in **Cloudflare** zones that point to the other server. Proxying and TTL stay as they are. |
| **One public IP behind a router, with a floating IP** | Forward ports 80 and 443 to the floating IP once. Nothing changes on a switchover. |
| **One public IP behind a router, without a floating IP** | The port forwarding has to change on a switchover. That is what **hooks** are for, see below. |

**Hooks** are root's executable files in
`/etc/wspanel/mirror/hooks/promote.d/`. They run after a server is promoted
to primary, with the arguments:

```sh
promote <node id> <LAN IP> <public IP>
```

Typically they call the router's API (for example MikroTik or OPNsense) to
forward the ports to the new primary.

## Scenarios

| What happens | Mirror | Primary |
|---|---|---|
| **The primary fails** (machine, network, power) | After the set time, if a witness answers, it promotes itself: databases accept writes, it starts the sites, takes the floating IP, switches DNS and runs the hooks | – |
| **Only the primary's panel fails**, the sites run | Does not fail over (the primary's sites answer), reports a connection error | The sites keep running |
| **The mirror is cut off** (sees neither the primary nor a witness) | Never promotes itself | Keeps running |
| **The primary is cut off** (sees neither the mirror nor a witness) | Promotes itself after the full time | After half the time it **fences itself**: releases the floating IP, stops serving sites and email, switches databases to read-only. If the connection returns and the mirror has not taken over, it comes back by itself |
| **The servers cannot see each other, but both see a witness** (firewall, faulty VLAN) | If the primary's machine still answers on the network, it **does not promote itself**: it reports this and leaves the decision to the administrator (**Promote to primary**) | Keeps running |
| **Two devices hold the floating IP** | The server that took the address last keeps it | The older holder asks the other server and fences itself only if the other confirms the takeover |
| **The servers run different WSPanel versions** | Does not promote itself; manual promotion asks for confirmation | – |
| **The replica is being seeded** (after switching back, rejoining, putting a site back into the mirror) | It does not have all the data: no automatic promotion, and a planned switchover is refused. Without the primary it can be promoted by hand, with a confirmation | The panel offers the **planned switchover** once the copy is complete; until then the **Switch** section shows what it waits for and how much data has been copied |
| **The copy is not in order** (a layer failed, a replica is behind) | Refuses a planned switchover and says what is missing | Serves on, it does not stop at all |
| **A planned switchover does not finish** | Does not take over | The mirror **puts it back into service at once**. If it cannot reach it, the primary serves again by itself within 2 minutes |
| **Only the mirror's link failed**, the primary's web server answers | Refuses a manual promotion until you confirm it: there would be two primaries | Keeps running |
| **The old primary comes back** after the mirror was promoted | – | Stays fenced (it learns of the newer promotion). If it is set as the [main one](#automatic-return), it rejoins and returns to service by itself. Otherwise use **Rejoin as the mirror** |
| **The primary restarts**, the mirror has not taken over | – | After start it does not serve until the mirror confirms it is still the mirror (usually within a second) |
| **Power fails for both**, only the primary comes back | – | After start it waits for the failover time. If the mirror is silent, a witness answers and nobody holds the floating IP, it starts serving |
| **Maintenance of the primary** | – | **Planned switchover**: the primary stops accepting writes, the mirror catches up and takes over **without data loss**, and the primary becomes the mirror (by itself, also when you start the switchover on the mirror with **Promote to primary**) |

::: details How two primaries are prevented
The **epoch** is a counter raised with every promotion. The mirror stores it
at the very start of a promotion, and a primary that hears of a newer epoch
fences itself. Just before the new primary starts serving, it repeats the
fencing to the old primary once more. Two primaries therefore never run at
the same time, even if the old one returns in the middle of a promotion.

**The start gate.** A primary that is starting (machine restart, crash, power
failure) does not know whether the mirror took over in the meantime. So after
start it does not serve at first: the sites do not run and the databases are
read-only (the panel shows **This server is fenced**, waiting after its start for the mirror to confirm). It starts serving once:

- the mirror answers as a mirror without a newer epoch (an ordinary restart,
  within a second), or
- the mirror is silent for the whole failover time, a witness answers and
  nobody holds the floating IP (a power failure for both).

Restarting just the panel's service (for example during an update) does not
go through the gate. A serving primary also checks every 5 seconds that its
MariaDB and PostgreSQL accept writes, and otherwise switches them back to
writable and reports it.
:::

### Returning to the main server by itself {#automatic-return}

The main server is the one the service should run on. Since version 1.31.3 a
new mirror starts with the server you set up as the primary. Change it, or
turn the return off, in **Settings → Main server**; doing it on one of the
servers is enough. For a mirror made in an older version, choose it there
once. When the main server fails and the mirror
takes over:

1. Once it is back, the main server **rejoins by itself**, whether the outage
   lasted a minute or a week. What only it had is saved aside (see below).
2. It catches up from the other server.
3. When the copy is complete and both servers have been in order for the set
   time (10 minutes by default), the service goes back by a **planned switchover,
   without data loss**. The sites are unavailable for about 10–20 seconds. A
   running deployment is not interrupted, the return waits for it.

The **Switch** section of the Mirror page shows when the service returns. Data on
a [local disk](/en/sites/tools) does not hold the return up.

The service does **not** return by itself:

- after a manual planned switchover (for maintenance, for example),
- after the main server's third outage in 24 hours; it does not rejoin by itself
  then either (a restart or shutdown by a command does not count),
- after three returns that failed.

The panel reports the last two. Check the server, then switch over by hand or
save the mirror's settings again, which also resets the count of outages. The choice applies from the next outage on.

### Coming back after an outage

**Rejoin as the mirror** turns a fenced server into the mirror of the new
primary. What only it had (writes after the connection was lost) is saved
first to `/var/backups/wspanel/mirror/rejoin-…`: its state including the
panel's database, MariaDB dumps, and the files and email the first sync will
overwrite. PostgreSQL data stays next to the database cluster as
`….before-rejoin-<time>`. After that you can switch back with a planned
switchover.

**Deleted sites do not come back:** on promotion, the configuration of sites
the primary deleted in the meantime is moved to
`/var/backups/wspanel/mirror/stale-sites-…`. Those sites' files stay in
place.

### When the mirror's panel does not open

On the mirror, from the command line:

```sh
sudo panel-agent -mirror-status     # mirror status, the floating IP included
sudo panel-agent -mirror-promote    # promote to primary
sudo panel-agent -mirror-vip 192.0.2.30   # the floating IP (on both servers)
sudo panel-agent -mirror-vip off          # remove the floating IP
```

The floating IP is checked the same way as in the panel. Choose the interface
with `-mirror-vip-interface eth1`; the default is the one whose network holds
the address.

With `-mirror-force` it promotes even with a different WSPanel version or an
incomplete copy, or while the primary's web server still answers.

## What does not survive an outage

- On an **unplanned** outage, whatever the primary wrote but had not yet
  passed on is lost: for databases (MariaDB, PostgreSQL, MongoDB and dedicated
  database servers) usually a fraction of a second, for files and email at
  most the sync interval (60 s).
- Email waiting in the primary's outgoing queue is not on the mirror. Sending
  servers will try to deliver it again.
- A **planned switchover** loses nothing, there or back. The mirror first
  copies everything while the primary serves. Then the primary stops accepting writes,
  the mirror copies the rest and checks that it has the last write too. If any
  of that fails, nothing is switched.
- While the replica of **MongoDB or a dedicated database server** is being
  filled or is not in order, the mirror copies their databases as dumps every
  5 minutes (the layer **MongoDB and dedicated DBs (dumps)**). An outage at
  that time uses whichever is newer.

::: tip The first time
Replication restarts MongoDB and each dedicated database server on the primary
once, usually for a few seconds. It happens at the first sync with the mirror,
so also after upgrading WSPanel to a version with this replication. The mirror
needs as much memory for dedicated servers as the primary, because their
replicas run on it.
:::

::: warning
The mirror does not replace backups. Data you delete on the primary is
deleted on the mirror as well. Server backups and
[off-server backups](/en/server/offsite-backups) keep running on the active
server.
:::

## Limitations

- Both servers must run **the same WSPanel version**. The panel warns about
  a difference and automatic failover does not happen until it is resolved.
  Update the mirror first, then the primary. On the primary the panel and the
  phone app watch this: they do not start the update while the mirror has an
  older version. In the panel you can do it anyway (**Update to … anyway**). An
  update from the command line is not checked.
- **Automatic failover**, its time and the floating IP must be the same on
  both servers. Differences show in **Both servers' settings**.
- PostgreSQL must have the same major version on both servers (17 on
  Debian 13).
- **Cloudflare:** the active server rewrites only the A records of its own
  sites' domains and of **More names that follow the active server**. The
  other server's panel and other names on its address stay.
- The floating IP is IPv4 only and only within one network (L2) shared by
  both servers. Otherwise failover goes through DNS (Windows DNS, Cloudflare)
  and hooks. Clients that keep a record longer than its TTL reach the new
  primary later.

## Related

- [Guide: setting up a mirror](/en/high-availability/mirror-setup)
- [Windows DNS](/en/high-availability/windows-dns)
- [Windows and Hyper-V](/en/installation/hyper-v)
- [Off-server backups](/en/server/offsite-backups)

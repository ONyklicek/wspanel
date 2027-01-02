---
description: Server settings in WSPanel – name, time zone, NTP, swap, public address, network and disk health, Debian packages and optional modules.
---

# System, packages and modules

Three pages in the **Server** menu look after the machine itself:
**System** for its basic settings, **Packages** for software from the
Debian repositories and **Modules** for the optional parts of the panel.
All of them are for administrators only.

## System

**Server → System** shows and changes the server's basic settings.

### Name and time

- **Server name** (hostname). The panel also writes it to `/etc/hosts`
  and, on cloud servers, makes sure the system does not change it back
  after a restart.
- **Time zone**. Scheduled jobs, the backup schedule and scheduled restarts
  follow it.
- **Time sync (NTP)**: turning it on and its status (whether the time is
  right). If the server lacks a time sync service, the panel installs one.
  The change runs in the background.

::: tip
Keep time sync on. A wrong clock breaks two-factor sign-in, certificates
and webhook signatures.
:::

### Swap

Swap is disk space where the system moves memory out when RAM is not
enough.

1. Enter the **Swap file size (MB)**: 0 (no swap) or 256 to 65,536 MB.
2. Optionally adjust **Swappiness** (how readily the system moves memory
   out).
3. Save. The change runs in the background.

Swap the panel did not create (a partition from your provider, for
example) is only shown, not changed.

### Public address

The **Public address** (IPv4, optionally IPv6) is the address that all the
DNS records the panel suggests for sites, mail and name servers point to. It is
only the default suggestion for sites on this server and redirects nothing by
itself. For a site that goes through another server, a proxy or a CDN, keep
their address in DNS; the panel then says that the record differs, which is
fine.

A server in an internal network (behind NAT) has no public address on its
interface. The panel therefore finds out which address the internet sees
it from, warns you when records point to an internal address, and offers a
**Use …** button with the router's public address.

Behind NAT, forward these ports on the router to the server:

| Service | Ports |
|---|---|
| Sites | 80, 443 |
| Mail | 25, 465, 587, 993 |
| DNS server | 53 |

The address belongs to this server only (a mirror has its own) and panel
upgrades do not overwrite it.

The **Server DNS** check verifies that the server's records (name servers,
mail) point the right way. In an internal network with its own DNS
(Windows DNS, for example), this server's LAN address also counts as
correct.

### Network

Interfaces, addresses, the default gateway and DNS servers. The page shows
whether the server's address is **fixed** or **from DHCP**.

An address from DHCP can change after a restart of the server or with a new
router. The server can then not be found: port forwarding, DNS and the other
server of a mirror point to the previous address.

**A fixed address:**

1. Choose **Make … fixed**. The server keeps the address it has now. Set
   another address, gateway or DNS servers with the **Server IP** button at
   the top.
2. Confirm. The network goes away for a few seconds.
3. Take the address out of the router's DHCP range so that no other device
   gets it.

A wrong change does not cut the server off: when the new address or gateway
does not work, or the panel does not get through at it within two minutes, the
previous setting comes back by itself. So it does after a restart in the
middle of the change. When you change the address you have the panel open at,
open it at the new one within two minutes, at **Server → System**.

In a [mirror](/en/high-availability/mirror) each server has its own fixed
address, and there is one floating address besides. Only the address the other
server looks for this one at can be set, or the present one. When the server
lost its address from DHCP, the page says so and the form offers the right one.

The panel handles a network set up by `ifupdown` (a usual Debian
installation), NetworkManager and `systemd-networkd`. With another one, or an
address fixed by the provider, it says why it cannot be changed. IPv6 is left
alone.

### Disk health (SMART)

Disk status, temperature, reallocated sectors and SSD wear. Monitoring is
installed only when you press **Install**; the system then also watches the
disks in the background and mails faults to root.

::: info
Virtual servers usually report no SMART status. That is fine: the provider
watches the physical disks.
:::

## Packages {#packages}

**Server → Packages** installs more software from the Debian repositories,
`htop` or `ncdu` for example.

**Installing a package:**

1. Under **Find and install**, enter a name or description and choose
   **Search**.
2. On the package, choose **Install**.
3. The panel shows exactly what will be installed. Confirm.

**Holding a version:** on an installed package, choose **Hold**. System
updates then skip it. **Release** removes the hold.

**Removing:** on a package, choose **Remove**. The panel shows what will be
removed. Only a package that neither the system nor the panel needs can be
removed, not even indirectly: if removing it would also take away something
PHP, the databases, mail, SSH or the panel depend on, the panel refuses.

The list of installed packages can be filtered by name. **Only installed by
hand and held** hides the packages that came with the system or as
dependencies.

Package updates are in
[Security → Updates](/en/server/security#updates).

## Modules

The base install of WSPanel is light. Features that not everyone needs are
**optional modules**: turn them on during installation, or at any time
later in **Server → Modules**. A module's software reaches the server only
when you turn it on.

| Module | What it adds |
|---|---|
| **Clients and packages** | hosting for several clients with limits; see [Clients and packages](/en/clients/overview) |
| **Mail: mailboxes (IMAP, POP3, antispam)** | incoming mail, mailboxes, webmail and antispam; see [Mailboxes and webmail](/en/mail/mailboxes) |
| **DNS server (PowerDNS)** | DNS zones on the server itself; see [DNS](/en/network/dns) |
| **Valkey / Redis (cache, queues, sessions)** | the sites' own Valkey or Redis 8 instances; see [Valkey and Redis](/en/sites/valkey) |
| **Python (Django, Flask, FastAPI)** | Python sites; see [Node.js and Python](/en/sites/node-python) |
| **Site protection** | recognizes attacks, scanning and password guessing and can block them; see [Site protection](/en/server/security#site-protection) |
| **PHP profiling (XHProf + XHGui)** | measuring how much time and memory the app's functions took |
| **Game servers** | Minecraft and Factorio servers; see [Game servers](/en/games/overview) |
| **Printing (CUPS)** | printing from sites and an office print server; see [Printing (CUPS)](/en/server/printing) |

Database engines (MariaDB, PostgreSQL, MongoDB) are added in
**Hosting → Databases → Servers**; see [Databases](/en/databases/overview).

### Turning a module on

1. Open **Server → Modules**.
2. On the module, choose the install or switch-on button (for example
   **Install the DNS server**, **Switch on clients and packages**).
3. Confirm. The dialog describes what will be installed and which ports
   will open.

Installation runs in the background and takes from a few seconds to a
few minutes. You can keep using the panel meanwhile; the panel shows the
progress and tells you when it is done. New menu items appear once the
module is on.

### Removing a module

A module can be removed only when nothing uses it:

| Module | Condition for removal |
|---|---|
| Clients and packages | there are no clients |
| Mail: mailboxes | no mail domain is left; sites keep sending mail |
| DNS server | no DNS zone is left on the server; zones in Cloudflare stay |
| Valkey, Redis 8 | no site uses it, and the other one stays installed |
| Python (a version) | no site runs on that version |
| PHP profiling | no site has profiling on |
| Game servers | there are no game servers |

If the condition does not hold, the panel refuses and tells you why.

::: info
Database engines can only be added, not removed: uninstalling one would
delete the sites' databases.
:::

## PHP

PHP versions, their extensions and FrankenPHP are managed in
**Server → PHP**. Everything about it is on the [PHP](/en/sites/php) page.

## Related

- [Load and logs](/en/server/monitoring)
- [Security](/en/server/security)
- [PHP](/en/sites/php)
- [Clients and packages](/en/clients/overview)

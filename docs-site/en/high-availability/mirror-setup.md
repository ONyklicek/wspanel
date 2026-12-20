---
description: Step-by-step guide – a WSPanel mirror with a Linux primary, the mirror in a Hyper-V virtual machine, a floating IP or Windows DNS, and automatic failover.
---

# Guide: setting up a mirror

This guide builds the most common high-availability setup: the primary on
a Linux server, the mirror in a Hyper-V virtual machine on Windows Server,
DNS in Windows and Active Directory, and failover through a floating IP. How
the mirror works and what it copies is described in
[Mirror](/en/high-availability/mirror).

The example this guide uses (replace the addresses and names with your own):

| Role | Name | Address |
|---|---|---|
| Primary, Debian 13 | `srv1` | `192.0.2.10` |
| Windows Server: domain controller, Windows DNS, Hyper-V | `dc1` | `192.0.2.5` |
| Mirror, Debian 13 in a VM on `dc1` | `srv2` | `192.0.2.20` |
| LAN gateway | | `192.0.2.1` |
| AD domain and DNS zone | `corp.example` | |
| Primary's / mirror's panel | `srv1.corp.example` / `srv2.corp.example` | the servers' own addresses |
| Floating IP (sites) | | `192.0.2.30` |

## Before you start

- The `corp.example` zone is **stored in Active Directory**
  (Active Directory-Integrated), and clients in the LAN use the domain
  controller as their DNS (usual in a domain, set by DHCP).
- Both servers have **fixed addresses**: set in Debian, or reserved in DHCP.
- Both will run **the same WSPanel version** and the same database engines.
- Each server has **its own panel domain** (`srv1.corp.example` and
  `srv2.corp.example`) with an A record pointing to its own address.
- The floating IP `192.0.2.30` is free and **outside the DHCP range**. Site
  domains will point to it in DNS.

## 1. Install the primary

Install WSPanel on `srv1` the usual way ([Installing](/en/installation/install)),
for example:

```sh
curl -fsSL https://github.com/onyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- \
  --yes --panel-domain=srv1.corp.example --local-certs --db=mariadb,postgres --admin-email=admin@corp.example
```

`--local-certs` is needed because an internal domain cannot get a certificate
from Let's Encrypt. The panel and sites get a certificate from the panel's own
certificate authority. Sites that should also be reachable from the internet
get a public certificate as soon as they have a public domain.

::: tip
If the mirror will also carry email with mailboxes, set the same mail server
name on both servers right away, for example `--mail-host=mail.example.com`.
That name must then point to the floating IP in DNS.
:::

## 2. Create the virtual machine for the mirror

On the Windows host, in PowerShell run as administrator:

```powershell
.\New-WSPanelVM.ps1 -Name srv2 -MemoryGB 4 -Cpus 2 -DiskGB 80 -Path D:\Hyper-V
```

The `New-WSPanelVM.ps1` script is in the WSPanel release bundle and in the
sources on GitHub (folder `provision/files/windows/`). You can also create the
VM by hand in Hyper-V Manager. Both ways, and what to keep in mind when the
host is a domain controller (disk location, fixed memory, network), are
described in [Windows and Hyper-V](/en/installation/hyper-v).

::: tip
Give the mirror the same memory and CPUs as the primary. After a takeover it
carries all the traffic.
:::

## 3. Install WSPanel in the VM

1. In the VM's console, install Debian 13 with only "SSH server" and
   "standard system utilities", and the address `192.0.2.20`.
2. In the VM, install WSPanel **with the same options as the primary, only
   with its own panel domain**:

   ```sh
   curl -fsSL https://github.com/onyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- \
     --yes --panel-domain=srv2.corp.example --local-certs --db=mariadb,postgres --admin-email=admin@corp.example
   ```

3. **Do not create any site** on the mirror. Everything comes from the
   primary.

With `--local-certs` each server has its own certificate authority (after
a takeover the mirror uses the primary's). Distribute the root certificates
of **both** servers to clients, ideally by Group Policy (GPO → Trusted Root
Certification Authorities).

## 4. Pair the servers

1. In the **primary's** panel (`https://srv1.corp.example`), open
   **Server → Mirror** and choose **Set up as the primary**:
   - **This server's address (as the mirror sees it):** `192.0.2.10`,
   - **The mirror's address (where it connects from):** `192.0.2.20`,
   - **Floating IP (optional):** `192.0.2.30`, a free LAN address outside
     the DHCP range (see [step 6](#floating-ip)).

   The panel shows a **Pairing code**. It is valid for an hour and only once;
   get a new one with **New pairing code**.
2. In the **mirror's** panel (`https://srv2.corp.example`), open
   **Server → Mirror** and choose **Join as the mirror**:
   - **The primary's address:** `192.0.2.10`,
   - **Pairing code:** the code from the primary,
   - **This server's address (as the primary sees it):** `192.0.2.20`.

   The mirror takes the floating IP over from the primary by itself. Choose
   an **Interface for the floating IP** only if the server has several
   interfaces on that network.
3. Wait for the first sync. On the mirror, every layer in the **Copies**
   table must be **OK**. How long that takes depends on the size of the sites
   and databases.

::: info
For a Hyper-V VM, the mirror's address is **the virtual machine's own IP** in
the LAN, not the Windows host's address.
:::

## 5. Set up witnesses and automatic failover

Once paired, the **Server → Mirror** page has more buttons at the top:
**Settings**, **Floating IP** and **Windows DNS**. The overview is in
[Where things are set](/en/high-availability/mirror#where-things-are-set).

On **both** servers, open **Server → Mirror → Settings**:

| Field | Value | Why |
|---|---|---|
| **Witnesses** | `192.0.2.1` (ping to the gateway) and `192.0.2.5:53` (the domain controller's DNS over TCP) | The mirror promotes itself only when the primary does not answer and most witnesses do. A cut-off mirror therefore never promotes itself. |
| **Automatic failover** | on | without it you promote by hand |
| **Fail over after (s)** | `60` | how long the primary must stay silent |

::: warning
Automatic failover and its time must be the same on both servers. Any
difference shows in **Both servers' settings**.
:::

## 6. Set up the floating IP {#floating-ip}

1. If you entered the floating IP when pairing (step 4), it is set on both
   servers; skip this point. Otherwise, on **both** servers, open
   **Server → Mirror → Floating IP**:
   - **Address:** `192.0.2.30`,
   - **This server's network interface:** **by the address (the interface
     whose network it is in)**.

   Without the panel it also works from the command line, on each server:
   `sudo panel-agent -mirror-vip 192.0.2.30`.
2. Check the **Switch** section of the **Server → Mirror** page: on the primary the address is **held by this
   server**, on the mirror **held by the other server**.
3. In Windows DNS, point the site domains at the floating IP once, by hand,
   for example the A record `intranet.corp.example → 192.0.2.30`.
4. If the sites should be reachable from the internet, forward ports 80 and
   443 on the router to `192.0.2.30`.

With a floating IP nothing changes in DNS on a switchover. Skip step 7.

## 7. Alternative: Windows DNS instead of a floating IP {#windows-dns}

You need this step only when a floating IP is not possible (the servers are
on different networks). The active server then keeps the A records of its
sites in the `corp.example` zone on its own address: `192.0.2.10`, and after
a takeover `192.0.2.20`. Clients in the LAN reach the new primary once the
TTL (60 s) runs out.

::: info
When a floating IP is set, the panel writes the floating IP into Windows DNS,
so the records do not change on a switchover.
:::

1. On **each** server, open **Server → Mirror → Windows DNS** and fill in:
   - **Windows server (DNS):** `192.0.2.5`, **SSH port:** `22`,
   - **Account:** `wspanel-dns@corp.example`,
   - **Zones:** `corp.example`,
   - **More names that follow the active server:** only names that should
     move with the active server (the panels' domains do not belong here; each
     has its own address).

   The panel shows **This server's public key**. Copy the keys of both
   servers.
2. Prepare the domain controller as described in
   [Windows DNS](/en/high-availability/windows-dns). The quickest way is the
   script, on `dc1` as a domain administrator:

   ```powershell
   .\Install-WSPanelDns.ps1 -Account 'CORP\wspanel-dns' -Zones corp.example `
       -AllowFrom 192.0.2.10, 192.0.2.20 `
       -PublicKey 'ssh-ed25519 AAAA… wspanel-node-…', 'ssh-ed25519 AAAA… wspanel-node-…'
   ```

   The script enables OpenSSH Server for the two servers only, creates an
   account that signs in with a key only, grants it rights on the chosen zone
   only, and lets it run a single script that changes only A/AAAA records. At
   the end it prints the host key fingerprint.
3. On each server, choose **Verify the Windows host** (compare the
   fingerprint with the script's output) and then **Test Windows DNS**.

To the domain controller, the Hyper-V VM is an ordinary machine on the
network; it connects to Windows DNS over OpenSSH just like the primary.

## 8. Set up notifications

Until it is promoted, the mirror's panel has its own database. Set up
**Notifications** (email, Slack, ntfy…) on **both** servers
([Notifications](/en/server/notifications)). The mirror sends the
"The primary does not answer" alert and copy errors.

## 9. Try it

### Planned switchover

1. In the primary's panel, choose **Server → Mirror → Planned switchover**. The mirror
   takes over without data loss and `srv1` becomes its mirror.
2. Check the sites from a computer in the LAN:
   - with a floating IP they keep running on `192.0.2.30`, and on `srv2`
     **Server → Mirror → Switch** shows **held by this server**,
   - with Windows DNS, `nslookup intranet.corp.example` returns `192.0.2.20`.
3. Switch back with the same button in `srv2`'s panel.

### Outage

Run this test at a quiet time.

1. Shut down `srv1`. After 60 seconds the mirror promotes itself, takes the
   floating IP (or switches DNS) and starts the sites.
2. Start `srv1`. It fences itself, because it learns of the newer promotion.
3. In its panel, choose **Rejoin as the mirror**.
4. Once it has caught up (every layer in **Copies** is **OK**), switch back
   with a planned switchover.

## Operations

- **Updates:** the mirror first, then the primary. The panel warns when the
  versions differ; automatic failover does not happen until they match.
- **Backups** keep running on the active server (server backup, off-server
  copies). The mirror does not replace backups: deleted data is deleted on the
  mirror too.
- **Hyper-V checkpoints** are not a substitute for backups. Reverting the VM
  to an older checkpoint would not agree with the mirror (promotions,
  replication).
- **The domain controller as a single point of failure:** when `dc1` fails,
  neither LAN DNS nor the mirror in its VM works. The primary keeps running,
  but clients cannot find it without DNS. A second domain controller with DNS
  solves this and is recommended in AD anyway. The AD zone replicates, so
  Windows DNS can then point at either of them.
- **Site code on a domain controller:** a Hyper-V VM is isolated from Windows
  (its own kernel, reaching the domain controller only over the network).
  A separate Windows host for the VM is still better, especially when the
  sites are not yours.

## Troubleshooting

| Symptom | What to check |
|---|---|
| A layer in **Copies** reports an error | the connection between the servers on port 7443, free space on the mirror; for files and email, whether data is missing on the primary (the mirror then deliberately stops syncing) |
| The floating IP cannot be saved | another device in the LAN holds the address; pick another one outside the DHCP range |
| The mirror did not promote itself during an outage | Are **Witnesses** set and answering? Do both servers run the same WSPanel version? Is the replica being seeded? |
| **Test Windows DNS** reports access denied | see [When delegation is not enough](/en/high-availability/windows-dns#when-delegation-is-not-enough) |
| The mirror's panel does not open | on the mirror `sudo panel-agent -mirror-status`, promotion with `sudo panel-agent -mirror-promote` |

## Related

- [Mirror](/en/high-availability/mirror)
- [Windows DNS](/en/high-availability/windows-dns)
- [Windows and Hyper-V](/en/installation/hyper-v)
- [Notifications](/en/server/notifications)

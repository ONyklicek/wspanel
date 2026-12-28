---
description: What a server needs for WSPanel – hardware, Debian 13, a domain, ports, outbound access and sizing advice.
---

# Requirements

WSPanel installs on a server of its own with a clean Debian 13 and takes
over the whole machine. Before you start, check that the server meets the
requirements below.

## Server

| | Requirement |
|---|---|
| **System** | **Debian 13 (trixie)**, a clean installation (a server whose sites already run: see [Takeover](/en/migration/takeover)) |
| **Architecture** | `amd64` or `arm64` |
| **Access** | root, or a user with `sudo` |
| **Memory** | at least 2 GB of RAM; at least 3 GB with the mail antivirus (ClamAV) |
| **Disk** | at least 20 GB |
| **Kind** | a physical server, a virtual server (VPS) or a virtual machine; on Windows a Hyper-V virtual machine |

The installer refuses any other system. Do not install WSPanel on a server
that already runs another hosting panel, web server or database with
data: the installer sets up the web server, PHP, databases, mail and the
firewall its own way.

::: info
WSPanel does not run on Windows directly. Install it in a Debian 13
virtual machine in Hyper-V; see [Windows and Hyper-V](/en/installation/hyper-v).
Docker and WSL are not supported for production.
:::

## Sizing

The minimum is enough for the panel and a few small sites. For
production, plan some headroom:

| Use | RAM | Disk | CPUs |
|---|---|---|---|
| A few small PHP sites or WordPress installs | 2 GB | 20 GB | 1–2 |
| Laravel or Symfony apps with workers, dozens of sites | 4 GB | 40–80 GB | 2 |
| Full mail hosting with antivirus | +1 GB | depends on the mailboxes | |
| Hosting for clients, dozens to hundreds of sites | 8 GB or more | 100 GB or more | 4 or more |
| Game servers | Minecraft from 2 GB per server, Counter-Strike 2 at least 4 GB | depends on the game, around 60 GB for CS2 | depends on the game |

The disk holds the sites, the databases and also the local backups
(`/var/backups/wspanel`). Leave room for at least a few backups of your
largest sites and databases.

When Debian's installer asks how to partition the disk, choose **All files
in one partition**. The room is then shared and no part of the server fills
up before the others. Other layouts work too: WSPanel keeps the data where
the room is, see [Disks and storage](/en/server/storage).

::: tip
A mirror needs the same resources as the primary server, because after a
failover it carries all the traffic.
:::

## Domain

The panel needs an address to open it at. There are three options:

- **A domain of its own**, for example `panel.example.com`, with an A
  record (and AAAA if you use IPv6) pointing to the server. The panel gets
  a Let's Encrypt certificate. This is the recommended option.
- **An IP address and a port**, for example `https://203.0.113.10:8443`.
  No domain, with a certificate from the server's own certificate
  authority.
- **An internal network domain**, for example `panel.company.lan`, for
  servers not reachable from the internet. The server's own certificate
  authority issues the certificates.

[Installing → Panel address](/en/installation/install#panel-address)
describes the details.

Sites' domains must point to the server (an A/AAAA record), otherwise Let's
Encrypt does not issue certificates for them.

## Ports

The installer configures the firewall itself and opens what the server
needs. If the server sits behind a provider's firewall or behind a router
with NAT, allow or forward these ports:

| Port | Protocol | What for | When |
|---|---|---|---|
| 22 | TCP | SSH and SFTP (the port can be changed during installation) | always |
| 80 | TCP | HTTP, Let's Encrypt validation, redirect to HTTPS | always |
| 443 | TCP | HTTPS for sites and the panel | always |
| your own, e.g. 8443 | TCP and UDP | the panel on a port of its own | when the panel is not on 443 |
| 53 | TCP and UDP | the DNS server | with the DNS server module |
| 25 | TCP | incoming mail from other servers | with the mail module |
| 465, 587 | TCP | sending mail from mail programs | with the mail module |
| 993 | TCP | IMAP | with the mail module |
| 995 | TCP | POP3 | with the mail module |
| 4190 | TCP | ManageSieve (mail filters) | with the mail module |

Game servers and access to databases from the internet open their own
ports in the panel when you switch them on.

::: warning
Many providers block **outgoing** port 25. Without it, mail from sites
cannot go straight to the recipients: set up a relay (sending through
another SMTP server); see [Sending from sites](/en/mail/sending).
:::

## Outbound access

The server needs internet access during installation and updates, and for
certificates:

| Address | What for |
|---|---|
| `deb.debian.org`, `security.debian.org` | Debian packages and security updates |
| `packages.sury.org` | PHP-FPM |
| `pkg.henderkes.com` | FrankenPHP |
| `github.com`, `api.github.com`, `onyklicek.github.io` | WSPanel releases, its apt repository, Mailpit, tools for Node and Python |
| `nodejs.org` | Node.js |
| `files.phpmyadmin.net` | phpMyAdmin |
| `packages.redis.io` | Redis 8, only if you choose it |
| `repo.mongodb.org` | MongoDB, only if you add it |
| Let's Encrypt (`acme-v02.api.letsencrypt.org`) | certificates |
| `cloudflare.com` | finding the public IP address behind NAT |

A server on an internal network that the internet cannot reach still
needs outbound access to these addresses. It does not need Let's Encrypt,
though: the server's own certificate authority issues its certificates.

## Other

- **A reverse record (PTR)** for the server's IP address, if the server
  sends mail. You set it with your server provider, not in the domain's
  DNS. Without it, recipients' servers often reject the mail.
- **Accurate time.** Check time synchronisation (NTP) in
  **Server → System**. Without it, certificates, two-factor codes and mail
  signatures stop matching.
- **An ext4 or XFS file system**, if you want to enforce clients' disk
  space. On ext4 the installer switches quotas on itself.

## Related

- [Installing](/en/installation/install)
- [Windows and Hyper-V](/en/installation/hyper-v)
- [Security](/en/server/security)
- [Mirror](/en/high-availability/mirror)

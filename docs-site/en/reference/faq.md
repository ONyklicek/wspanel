---
description: Answers to common questions about WSPanel – Docker, operating system, resources, Windows, WordPress, backups, moving from cPanel, clients, licence and languages.
---

# FAQ

Short answers to the questions people ask before installing WSPanel and in
their first days of running it. The linked pages have the details.

## Installation and running

### Does WSPanel need Docker?

No. WSPanel runs natively on Linux as ordinary system services (systemd),
without containers. Sites, databases and mail are ordinary Debian services
that the panel manages. See [What is WSPanel](/en/guide/introduction).

### Which operating system does it run on?

On a clean server with **Debian 13 (trixie)**, amd64 or arm64. The server
can be physical, virtual or in the cloud. Other distributions are not
supported. See [Requirements](/en/installation/requirements).

### What kind of server do I need?

The recommended minimum is 2 GB of RAM and 20 GB of disk; with the ClamAV
antivirus for mail, 3 GB of RAM. What you really need depends on the number
and weight of your sites. How much the server actually uses is shown in
[Load](/en/server/monitoring).

### Can I run WSPanel on Windows?

Yes, but only in a Hyper-V virtual machine with Debian 13. It is a
full Linux server, so everything works as on a physical server, including
site isolation and quotas. No other way of running it on Windows (WSL or
Docker, for example) is supported. See
[Windows and Hyper-V](/en/installation/hyper-v).

### Do I need a domain for the panel?

We recommend one: on a domain, the panel gets a Let's Encrypt certificate.
Without a domain, the panel can run on an IP address and its own port, or
in an internal network with the server's own certificate authority. The
installation wizard offers the choice. See
[Installing](/en/installation/install).

### How do I update WSPanel?

With one command on the server; the panel tells you about a new version
itself, on the **Overview** and in **Security → Updates**. Updates delete
no sites, accounts or settings, and the sites are unavailable for only a
few seconds. If an update goes wrong, `wspanel-rollback` takes the server
back to the previous version. See [Updating the panel](/en/installation/updates).

### Can one panel manage several servers?

No, every server has its own panel. Two servers can, however, form a
**mirror**: the second server keeps a full copy of the first and takes
over when it fails. See [Mirror](/en/high-availability/mirror).

### How do I set up a floating IP?

The floating IP belongs to the mirror: whichever server serves the sites
holds it. The easiest way is to enter it when pairing, in the **Floating
IP** field of the **Set up as the primary** form; the mirror takes it over by
itself. Later you set it on both servers in **Server → Mirror → Floating IP**,
or with `sudo panel-agent -mirror-vip <address>`. The button appears once the server has a role in a mirror
(**Set up as the primary** or **Join as the mirror**). The steps are in
[Setting up the floating IP](/en/high-availability/mirror#floating-ip), the
whole mirror in [Guide: setting up a mirror](/en/high-availability/mirror-setup).

### Which languages is the panel in?

Czech and English. Every user picks their own language in the account menu
at the top right, so an administrator can work in Czech and a client in
English. Some texts generated on the server (comments in configuration)
stay in Czech.

### Under what licence is WSPanel released?

The **MIT** licence. You may use it free of charge, change it and run it
for your customers. The source code and releases are on
[GitHub](https://github.com/ONyklicek/wspanel).

## Sites

### Can I host WordPress?

Yes. **Sites → New app** creates WordPress in one click, database
included: it downloads the current verified release and you finish its
own installer. You can also upload your own WordPress over SFTP into a
plain PHP site. Plugins that need to run system commands will not work.
See [Laravel, Symfony and WordPress](/en/sites/frameworks).

### Which technologies does WSPanel support?

PHP (8.1–8.5) for plain PHP, Laravel and Symfony, including worker mode on
FrankenPHP; Node.js for Nuxt, Next.js and your own servers; and, as an
optional module, Python (Django, Flask, FastAPI). On top of that: workers,
queues, the scheduler, Horizon, Reverb and Valkey or Redis. See
[Creating a site](/en/sites/create).

### Which databases can I use?

MariaDB and PostgreSQL, optionally MongoDB too; Laravel can also use
SQLite. You choose the engines during installation and can add more later.
phpMyAdmin and Adminer are available for working with the data. See
[Databases](/en/databases/overview).

### How do I get to a site's files?

Over SFTP (FileZilla, WinSCP, Cyberduck) or SSH, with a key or a password,
and also through the file manager right in the panel. Every site has its
own user, and the files always stay editable. See
[Files, SSH and SFTP](/en/sites/files).

### How do I move sites from cPanel, another panel or a server without a panel?

With SSH access to the old server, open **Server → Site transfer → From
another server (SSH)**. The panel recognises cPanel, Plesk, DirectAdmin,
HestiaCP, ISPConfig and servers without a panel, and moves the chosen sites
or the whole server with their databases. The panel can also be installed
on the very server the sites run on and take them over in place. Without
SSH, import a backup (`cpmove-<account>.tar.gz` or an archive of files)
into a site. Every option is in [Moving to WSPanel](/en/migration/overview).

### How do I deploy apps?

From Git (by hand, by webhook or automatically after a push), from GitHub
connected with one click, or as a finished build from GitHub Actions.
Every deploy is a new release; if the new version does not answer, the site
stays on the previous one. See [How deployment works](/en/deploy/overview).

## Data and security

### How are sites backed up?

You start a site backup (code, uploaded files, `.env` and databases) by
hand, or on a daily or weekly schedule. The panel can upload copies off the
server straight away (S3, FTP/FTPS, SMB), signed so they cannot be
tampered with. Every night an encrypted backup of the whole server is also
made, from which you restore the panel on a new machine. See
[Backups and restore](/en/sites/backups) and
[Off-site backups](/en/server/offsite-backups).

### Can clients see each other?

No. Every client sees only their own sites, databases and DNS zones in the
panel. On the server, every site has its own system user, and sites cannot
see into each other's files, not even those of the same client. See
[Clients and packages](/en/clients/overview).

### Can I sell hosting to customers?

Yes, that is what the optional **Clients and packages** module is for. You
create packages with limits (number of sites, disk space, databases,
mailboxes) and clients who sign in to their own part of the panel. You can
suspend a client at any time. See [Clients and packages](/en/clients/overview).

### How is the panel secured?

The panel itself has no root rights: privileged operations are carried out
by an agent that knows only a fixed list of operations and records each one
in the audit. Sites are isolated from each other, the panel can be limited
to chosen addresses, and there are a firewall, fail2ban, country blocking
and two-factor sign-in. See [Security](/en/server/security).

### Can the panel be reachable only from the office or a VPN?

Yes. In **Security → Firewall → Panel access**, enter the allowed addresses
and networks; to everyone else the panel does not show, while the sites
stay public. Deploys from GitHub can keep working. See
[Security](/en/server/security#panel-access).

## Mail and DNS

### Does WSPanel handle mail?

Sites send mail signed with DKIM, and during development you can catch it
in Mailpit. An optional module adds full mail hosting: mailboxes, aliases,
webmail and antispam. See [Email overview](/en/mail/overview).

### Do I have to run DNS on the server?

No. You can leave DNS at your registrar (the panel shows which records to
set), manage it in Cloudflare straight from the panel, or turn on the
server's own DNS server (PowerDNS) as an optional module. See
[DNS](/en/network/dns).

### Are HTTPS certificates free?

Yes. The panel issues and renews Let's Encrypt certificates by itself as
soon as the domain points to the server. For sites in an internal network,
the server's own certificate authority can issue a certificate. See
[Certificates](/en/network/certificates).

## Related

- [What is WSPanel](/en/guide/introduction)
- [Requirements](/en/installation/requirements)
- [Troubleshooting](/en/reference/troubleshooting)

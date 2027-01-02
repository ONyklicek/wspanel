---
description: Hosting for clients in WSPanel – packages with limits, creating a client, what a client sees, suspension, signing in as a client and disk quotas.
---

# Clients and packages

With the clients module, one server can host sites for several customers.
Every client signs in to the same panel but sees and manages only their own
things, within the limits of the **package** you give them.

::: info Optional module
Clients and packages is an optional module. Turn it on during installation
(`--clients=yes`), or later in **Server → Modules → Clients and packages**
with **Switch on clients and packages**. It can be switched off only when
there are no clients. Without the module, the panel is for a single
administrator.
:::

## What a client sees and what an administrator sees

| | Client | Administrator |
|---|---|---|
| Sites, their deploys, files, backups | their own only | all |
| Databases, DNS zones, scheduled jobs | their own only | all |
| Mailboxes, game servers | their own only, per package | all |
| The server (firewall, services, PHP, modules, load, audit) | no | yes |
| The server's mail, off-server backups, panel accounts | no | yes |
| Clients and packages | no | yes |

A client does not see other clients or their sites. They get
notifications only about their own sites.

## Package

A package is a set of limits you give to one or more clients.

1. Open **Hosting → Clients → Packages** and choose **New package**.
2. Enter a name and fill in the limits from the table below.
3. Save.

| Limit | What it limits |
|---|---|
| **Sites**, **Databases**, **Scheduled jobs**, **Workers** | how many the client may have |
| **Disk space (MB)** | the total size of all the client's sites |
| **Database size (MB)** | the total size of the client's databases |
| SSH / SFTP | off, SFTP only, or SSH and SFTP |
| **Concurrent PHP processes per site** | how many PHP requests one site handles at once (default 10); the client may set less for a site |
| Valkey per site (MB, 0 = no) | how much memory a site's own Valkey may have; 0 = not allowed |
| **Site modes (none = all)**, **PHP versions (none = all installed)** | what the client sees when creating a site and changing its version |
| **Domain aliases** | how many extra domains (aliases and redirects) the client's sites have in total |
| **Mailboxes**, **Mail space (MB)** | how many mailboxes and how much space (the sum of mailbox quotas) the client may have |
| **Game servers**, **Game server memory in total (MB)**, **CPU per game server (% of a core)** | the client's game servers, when that module is on |

An empty field means **unlimited**. A package change applies **at once**
to all its clients: limits are not copied, the clients share the package.

## Creating a client

1. Open **Hosting → Clients** and choose **New client**.
2. Fill in the contact details (name, company, e-mail) and choose the
   **Package**.
3. Enter the first panel sign-in: an e-mail and a password.
4. Save and pass the sign-in details on to the client.

Other people who should reach the panel on the client's behalf
(colleagues, a web developer) are added on the client detail with **Add
sign-in**.

::: tip
Require two-factor sign-in from clients: **Server → Modules → Two-factor
sign-in**, option **Clients**. See [Security](/en/server/security).
:::

## Usage and exceptions

The client detail shows **Usage and limits**: how much of everything the
client uses against their limits, and where each limit comes from (**from
the package**, or **an exception for this client**).

Set an exception for one client in **Client limits**:

- empty field: the package value applies,
- a number: overrides the package,
- `∞`: unlimited, even if the package has a limit.

## Clients' sites and databases

- Clients create sites themselves. The panel enforces the package limits
  and a client cannot exceed them.
- An administrator can create a site directly for a client (the **Owner**
  field when creating it) or assign an existing site to a client
  (**Settings → Owner**). The site's databases and DNS zone move with it.
  An administrator may knowingly exceed a client's limits.
- A client's databases get the prefix `c<client number>_` (for example
  `c12_shop`), so database names of different clients never clash.
- A domain is unique across the whole server: nobody else can create a
  domain that is already taken.

Assigning a site to another client moves its files and running processes
to the new client. For large sites this takes a while. The previous
client's access ends: SSH and SFTP are switched off, the CI token stops
working, the webhook gets a new address and secret, and the GitHub
connection is removed. The new owner sets them up again. Passwords in
`.env` and of the databases do not change.

## Suspending a client

When a client has not paid or breaks the terms, suspend them:

1. Open the client detail and choose **Suspend**.
2. Confirm.

The client's running sites are switched off (visitors see a 503 error) and
the client is signed out of the panel at once. **Resume** switches on
exactly the sites that were running before, and the client can sign in
again.

## Signing in as a client

To see the panel through a client's eyes (for support, say), choose **Sign
in as the client** on the client detail. You see what they see, with the
same rights. Go back with **Back to administration** in the bar at the
top.

## Deleting a client

**Delete client** is possible only once the client owns no site, database
or DNS zone. Delete the sites first, or assign them to another owner.

::: danger
Deleting a client's sites also deletes their files and databases. Download
backups before deleting.
:::

## Disk space and quotas

The system itself enforces **Disk space**: a write that would exceed the
limit fails at once, with no grace. A client cannot get round the limit,
not even for a moment.

The client detail shows whether the system enforces the quota or the panel
only measures it:

- **Enforced by the system:** the installer turns quotas on by itself on
  the ext4 file system (Debian's default).
- **Measured by the panel only:** the file system does not support quotas.
  The panel then only measures usage and refuses to create a new site over
  the limit, but does not stop writes to an existing site.

::: details Details: XFS and client groups
On an XFS file system, add the `grpquota` option to the partition in
`/etc/fstab` and restart the server.

Every client has their own system group on the server, which owns the
files of all their sites; the quota is counted on that group. One client's
sites are still isolated from each other: the group has no access to the
site folders and exists only for the quota. Files cannot be "hidden" from
the quota by changing their group.
:::

## Related

- [System, packages and modules](/en/server/system)
- [Security](/en/server/security)
- [Creating a site](/en/sites/create)
- [Databases](/en/databases/overview)

---
description: MongoDB in WSPanel – installation, databases for sites, backups and browsing over an SSH tunnel – and a dedicated MariaDB or PostgreSQL server for a single site.
---

# MongoDB and dedicated servers

This page covers two optional additions to the usual databases: the
**MongoDB** document database, and a **dedicated database server** for a site
that needs to be fully separated from the others.

## MongoDB

::: info
MongoDB is an optional engine. Turn it on under **Hosting → Databases →
Servers → Install an engine → MongoDB**. The installation runs in the
background.

MongoDB can only be installed on an amd64 server. Its maker does not publish
it for Debian on arm64.
:::

The panel installs MongoDB 8.0 from MongoDB's official repository. Updates
then arrive like those of any other system package. The `mongodb` PHP
extension is installed with it for every PHP version on the server.

The server listens on `127.0.0.1:27017` only and every connection requires a
sign-in.

### Creating a MongoDB database

1. Open **Hosting → Databases → New database**.
2. Choose MongoDB as the **Engine**.
3. Select the **Site** and enter the **Name (also the user)**.
4. Confirm.

Each database has an owner with the same name and a random password. The
owner can work with its own database only.

With a site attached, two variables are written to its `.env`:

```ini
MONGODB_URI=mongodb://<database>:<password>@127.0.0.1:27017/<database>?authSource=<database>
MONGODB_DATABASE=<database>
```

The application's main database (`DB_CONNECTION` and the rest) stays as it is.
MongoDB therefore typically runs alongside MariaDB or PostgreSQL. Laravel
with the `mongodb/laravel-mongodb` package and Doctrine ODM in Symfony both
read these variables.

::: info
A database physically appears in MongoDB only once the application first
writes to it. Until then the panel shows its size as 0.
:::

### Backups and restore

Backups work as for the other engines (see
[Databases](/en/databases/overview#backups-and-restore)): **Back up now**,
**Backup schedule**, **Download** and **Restore**. A backup is a `mongodump`
archive (`.archive.gz`). MongoDB is included in copies to staging and in the
full server backup (users included).

### Browsing the data

phpMyAdmin and Adminer do not manage MongoDB. To browse the data, use for
example **MongoDB Compass** over an SSH tunnel through a server administrator
account:

```sh
ssh -N -L 27017:127.0.0.1:27017 root@server.example.com
```

In Compass, use the `MONGODB_URI` from the site's `.env` (the address
`127.0.0.1:27017` matches the tunnel).

MongoDB does not offer a dedicated server for a single site yet.

## A dedicated server for one site

Normally all sites share one MariaDB server and one PostgreSQL server, each
database with its own user. A site that needs more separation (sensitive data,
a customer system, its own performance limits) can get **its own database
server**, MariaDB or PostgreSQL.

What a dedicated server gives you:

- **Its own user and data.** The server runs under its own system user and
  nobody else can see its data.
- **No network.** The server listens only on a local socket that only that
  site can reach. Other sites cannot get to it at all, not even with the
  right password.
- **Its own limits.** The system enforces memory and CPU limits. The database
  cache is sized from the memory limit.

### Creating one

1. Open **Hosting → Databases → Servers** and choose **Dedicated server for a
   site**.
2. Select the **Site** and the **Engine** (MariaDB or PostgreSQL).
3. Enter **Memory (MB)**: the server's memory ceiling; half of it goes to the
   data cache (MariaDB), a quarter to `shared_buffers` (PostgreSQL).
4. Enter **CPU (% of one core)**: `100` is one core, `200` two, `0` no
   limit.
5. Confirm. The server is created in the background.

### Databases on the dedicated server

1. Open **Hosting → Databases → New database** (or **More → New database** on
   the site).
2. Select the site and turn on **On the site's dedicated server**.
3. Confirm.

A socket connection is written to the site's `.env`:

| Site type | What is written |
|---|---|
| Laravel | `DB_SOCKET` (MariaDB); for PostgreSQL, the socket directory in `DB_HOST` |
| Symfony, Django | `DATABASE_URL` with the socket |
| WordPress | `DB_HOST` in the form `localhost:/path/to/socket` |

### Managing a dedicated server

Dedicated servers are listed under **Hosting → Databases → Servers** in the
**Sites' dedicated servers** section:

- **Start**, **Stop**, **Restart**,
- **Limits**: change memory and CPU; the server restarts afterwards (it is
  unavailable for a few seconds),
- **Delete**: possible once the server holds no databases.

Backups, restore and copies to staging work as on the shared servers.

### Working with the data

phpMyAdmin and Adminer cannot reach a dedicated server because it has no
network. Work with it over SSH as the site's user (see [Files, SSH and
SFTP](/en/sites/files)), for example:

```sh
mariadb --socket=/run/wspanel-db/<number>/mysqld.sock -u <database> -p
```

The exact socket path is in the site's `.env`.

::: warning
A site with a dedicated server cannot be deleted until you delete the server.
And the server cannot be deleted while it holds databases. Go in this order:
databases, server, site.
:::

::: details Full server backup and disaster recovery
The full server backup includes the databases of dedicated servers. When you
restore onto a new server, however, they return to the **shared** server of
their engine, and the final report says so. If the site should keep its own
server, create it again after the restore.
:::

## Related

- [Databases](/en/databases/overview)
- [Servers and remote access](/en/databases/remote-access)
- [Staging](/en/sites/staging)
- [Laravel, Symfony and WordPress](/en/sites/frameworks)

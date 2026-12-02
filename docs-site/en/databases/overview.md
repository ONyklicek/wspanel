---
description: Databases for sites in WSPanel – MariaDB, PostgreSQL and SQLite, creating a database, phpMyAdmin and Adminer without shared passwords, backups, restore, password changes and deletion.
---

# Databases

WSPanel creates databases for your sites and looks after them: it writes the
credentials straight into the site's configuration, backs the database up and
opens it in phpMyAdmin or Adminer without anyone sharing a password. You will
find everything under **Hosting → Databases**.

## Database engines

| Engine | When to use it |
|---|---|
| **MariaDB** | WordPress, most PHP applications, Laravel and Symfony |
| **PostgreSQL** | applications that require it or benefit from its features (JSON, extensions) |
| **MongoDB** | a document database alongside the application's main database, see [MongoDB and dedicated servers](/en/databases/mongodb) |
| **SQLite** | small applications and Laravel's default; no server needed |

Engines are optional. A server without databases is lighter, so install only
the ones you will actually use:

- **at install time** with `--db=mariadb`, `--db=postgres` or
  `--db=mariadb,postgres`,
- **at any time later** under **Hosting → Databases → Servers → Install an
  engine**. The installation runs in the background and also adds the drivers
  for every PHP version.

::: info
An installed engine cannot be removed from the panel: uninstalling it would
delete its data. Add an engine when you need it.
:::

The panel does not manage **SQLite** as a server. The database is just a file
inside the application (for example `database/database.sqlite` in Laravel)
and is backed up together with the site's files. If it is enough for your
application, the server needs neither MariaDB nor PostgreSQL.

Database servers listen on this server only (`127.0.0.1`) and are not
reachable from the internet by default. To open them up, see
[Servers and remote access](/en/databases/remote-access).

## Creating a database

1. Open **Hosting → Databases** and choose **New database**. You can also
   choose **More → New database** on a site's detail page.
2. Select the **Engine**. Only installed engines are offered.
3. Select the **Site** the database belongs to (or leave it without a site).
4. Enter the **Name (also the user)**: lower-case letters, digits and
   underscores, starting with a letter. The database user gets the same name.
5. Confirm. The panel creates the database and its owner with a random
   password.

**A database attached to a site.** The credentials are written straight into
the site's `.env` and the password is never shown; the panel does not know it:

| Site type | Variables in `.env` |
|---|---|
| Laravel, plain PHP | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_SOCKET`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Symfony | `DATABASE_URL` (including `serverVersion`) |
| Node.js | `DATABASE_URL` |

PHP sites (Laravel, Symfony, plain PHP, WordPress) reach the shared MariaDB
over its socket `/run/mysqld/mysqld.sock` rather than TCP: PHP connects anew
on every request, and over the socket that is faster and leaves no ports
behind. The panel moves older sites over by itself on upgrade, as long as
their `.env` (or `wp-config.php`) still holds the `127.0.0.1:3306` it wrote.
Tools over an SSH tunnel keep connecting to `127.0.0.1:3306`.

The shared MariaDB is sized for the server's memory: 15 % of the RAM for the
data and index cache, plus larger caches of tables (dozens of sites with
their own tables) and of temporary tables for sorting and `GROUP BY`. Settings
of your own go into a file in `/etc/mysql/mariadb.conf.d/` that sorts after
`60-wspanel.cnf`.

**A database without a site.** The password is shown **only once**, right
after the database is created. Keep it in a password manager; if you lose it,
generate a new one (see [Changing the password](#changing-the-password)).

::: tip
You can create the database while creating the site (**Create a database**),
or together with a one-click app (**Sites → New app**). WordPress always gets
a MariaDB database. Laravel and Symfony do not need one and use whatever is in
their `.env` (Laravel defaults to SQLite).
:::

## phpMyAdmin and Adminer

Each database row offers **phpMyAdmin** (MariaDB only) and **Adminer**
(MariaDB and PostgreSQL). The tool opens in a new tab and you are already
signed in.

How it works and why it is safe:

- The panel creates a **temporary database user** with rights to **this
  database only**. It is valid for 30 minutes and then deletes itself.
- The sign-in link works **once**.
- The sign-in form of both tools is switched off. Nobody can sign in by hand,
  so nobody needs to know the database password and nobody can guess it.

**All databases at once.** The server administrator can use the *phpMyAdmin*
or *Adminer* **· all databases** button under **Hosting → Databases →
Servers**. The temporary user has superuser rights (sees every database and
manages users), is also valid for 30 minutes and is then deleted.

::: info
phpMyAdmin and Adminer run under the panel's address. If the panel is limited
to your internal network (**Security → Firewall → Panel access**), the same
limit applies to them. These tools do not manage MongoDB or sites' dedicated
servers.
:::

## Vectors (pgvector) {#pgvector}

A PostgreSQL database can store and search vectors, such as embeddings for AI features or finding similar items, with no other service. The administrator installs the extension in **Server → Modules** (**Vectors in PostgreSQL (pgvector)**), then you switch it on for a database in **More → Switch pgvector on**. The extension needs a superuser, which a site does not have, so the panel switches it on.

The database then has the `vector` type and HNSW and IVFFlat indexes. In Laravel the `pgvector/pgvector` package is convenient. pgvector can be switched off only when no table uses it any more. Backups, restores and transfers to another server take it into account.

## Backups and restore

On the database's detail page:

| Action | What it does |
|---|---|
| **Back up now** | creates a backup (dump) in the background |
| **Backup schedule** | automatic backups: **Frequency** daily (around 3:00) or weekly (Sundays around 3:00) and how many to keep (**Keep backups**, 1–90) |
| **Download** | downloads a backup as a file (`.sql.gz`, PostgreSQL in the `pg_dump` custom format) |
| **Restore** | restores the backup over the database |

To restore from a backup:

1. On the database's detail page, find the backup in the **Backups** list.
2. Choose **Restore** next to it.
3. To confirm, type the database name.

::: warning
Restoring overwrites the current data. The panel automatically backs up the
current state first, so you can undo the restore by restoring that new
backup.
:::

Backups are stored on the same server as the database. A disk failure would
take them too, so switch on off-site copies under **Server → Off-server
backups** (see [Off-site backups](/en/server/offsite-backups)). Every new
database backup is then uploaded automatically.

## Changing the password

1. In the database row (or under **More** on its detail page), choose **New
   password**.
2. The panel generates a new password.

For a database attached to a site, the new password goes straight into the
site's `.env`. Classic PHP sites use it immediately. Applications in worker
mode, Node.js apps and workers pick it up after the site restarts.

For a database without a site, the new password is shown only once.

## Deleting a database

1. In the database row (or under **More**), choose **Delete**.
2. To confirm, type the name of the database.

::: danger
The database and its user are deleted. Existing backups stay on the server,
so you can still restore the data into a newly created database.
:::

## Troubleshooting

**MariaDB or PostgreSQL is missing from Engine.** The engine is not installed.
Add it under **Hosting → Databases → Servers → Install an engine**.

**The application cannot connect after a password change.** Applications in
worker mode and workers keep the old password in memory. Restart the site.

**phpMyAdmin says it cannot sign in.** The link works once and the temporary
user is valid for 30 minutes. Open the tool again from the database row.

## Related

- [Servers and remote access](/en/databases/remote-access)
- [MongoDB and dedicated servers](/en/databases/mongodb)
- [Environment variables](/en/sites/environment)
- [Off-site backups](/en/server/offsite-backups)

---
description: Database servers in WSPanel – the root and postgres superuser password, database access from the internet and its risks, and the safer SSH tunnel for DBeaver, TablePlus and the command line.
---

# Servers and remote access

The **Hosting → Databases → Servers** page shows the database servers
(MariaDB, PostgreSQL) and their settings. From here you set the superuser
password, allow connections from your own computer and install another
engine.

By default the databases can be reached from the server itself only. Sites
connect locally and do not depend on anything on this page.

## What the page shows

For each engine you will see:

- the version and port (MariaDB `3306`, PostgreSQL `5432`),
- **Who may connect**: this server only, selected addresses, or anyone,
- the **Superuser** status: with or without a password,
- a ready-made **SSH tunnel** command,
- the phpMyAdmin / Adminer **· all databases** buttons (see
  [Databases](/en/databases/overview#phpmyadmin-and-adminer)).

## Superuser password (root / postgres)

After installation, neither the `root` superuser (MariaDB) nor `postgres`
(PostgreSQL) has a password. They can sign in directly on the server only. You
need a password only if you want to connect as the superuser from your own
client (TablePlus, DBeaver, DataGrip…) or from another server.

1. On the engine's card, choose **Set password** (or **Change password** if it
   already has one).
2. Pick one of the options:
   - **Generate a strong password**: shown once after saving,
   - **Enter your own**: 16–128 characters, letters, digits and punctuation
     without quotes, backslashes, backticks or spaces,
   - **Remove the password (server only)**: the superuser can no longer sign
     in over the network.
3. Save.

The panel does not store the password. It reaches the databases another way,
so managing them does not depend on the password and a leaked password does
not break it.

::: warning
The superuser can do anything: read and change every database, create and
delete databases and users. Protect the password as you would access to the
server. For everyday work with one site's database, use that database's own
credentials instead.
:::

## Access from the internet

The **Access from the internet** button on the engine's card decides who may
connect to the database server over the network.

| Option | What happens |
|---|---|
| **This server only** (default) | the port is closed in the firewall; connect from your computer through an [SSH tunnel](#ssh-tunnel-without-opening-the-port) |
| **Selected addresses** | the port opens only for the IP addresses and networks you enter (office, VPN, CI), up to 50 entries, one per line |
| **Anyone on the internet** | the port is open to the whole internet; you must confirm that you understand the risk, and the panel flags it on the **Overview** |

In both open modes:

- connections are **encrypted only (TLS)**; the server refuses an unencrypted
  sign-in over the network,
- the **database owners** can sign in (the same name and password as in the
  site's `.env`), and so can the `root` / `postgres` superuser if it has a
  password,
- repeated failed sign-ins are blocked by **fail2ban** (5 attempts within
  10 minutes mean a one-hour block),
- sites on the server keep connecting locally and are not affected.

::: danger
With **Anyone on the internet**, bots start trying passwords within minutes.
A leaked password is then enough to read or delete the data, and a leak cannot
be undone. Use it only with strong passwords and only when **Selected
addresses** or an SSH tunnel will not do.
:::

### Connecting over the internet

Use the panel's domain as the server address:

```sh
# MariaDB
mariadb -h panel.example.com -u root -p --ssl

# PostgreSQL
psql "host=panel.example.com user=postgres dbname=postgres sslmode=require"
```

MariaDB uses the server's own (self-signed) certificate. Its SHA-256
fingerprint is shown on the engine's card under **Servers**. In graphical
clients (DBeaver, TablePlus), turn SSL on and either verify the certificate
against the fingerprint or choose *require* without certificate verification.

## SSH tunnel without opening the port

The safer way to work from your own computer is an SSH tunnel. The database
port stays closed and the connection is encrypted by SSH.

::: info
The tunnel goes through a **server administrator account** (for example
`root`, or another administrator if root sign-in over SSH is disabled). Site
accounts are not allowed to open tunnels.
:::

### From the command line

Start the tunnel and leave it running:

```sh
ssh -N -L 3306:127.0.0.1:3306 root@server.example.com     # MariaDB
ssh -N -L 5432:127.0.0.1:5432 root@server.example.com     # PostgreSQL
```

In another terminal, connect to `127.0.0.1`:

```sh
mariadb -h 127.0.0.1 -P 3306 -u <database> -p
psql "host=127.0.0.1 port=5432 user=<database> dbname=<database>"
```

If the port is already taken on your computer (you run a local MariaDB or
PostgreSQL), change the first number, for example
`-L 13306:127.0.0.1:3306`, and connect to port `13306`. The engine's card under
**Servers** shows the exact command for your server.

### DBeaver

1. Create a new connection (MariaDB or PostgreSQL).
2. On the main tab, enter host `127.0.0.1`, port `3306` / `5432`, and the
   database name and password.
3. On the **SSH** tab, turn on the SSH tunnel: the host is your server, the
   user is an administrator account, authentication by key.
4. Test the connection.

### TablePlus

1. Create a new connection and choose the type (MariaDB or PostgreSQL).
2. Host `127.0.0.1`, port `3306` / `5432`, the database name and password.
3. Choose **Over SSH**: the server, the administrator user and the private
   key.
4. Save and connect.

### Which credentials to use

- **The site's database credentials** (name and password from the site's
  `.env`). You see that database only.
- **The superuser** `root` / `postgres`, but only if it has a password.
  Without one, the superuser cannot sign in through the tunnel, only directly
  on the server.

## Troubleshooting

**The client says the server requires encryption.** When connecting over the
internet, turn SSL / TLS on in the client. Through an SSH tunnel the client
does not need it.

**After a few attempts the connection stopped working altogether.** fail2ban
has probably blocked your address because of wrong passwords. Wait an hour, or
unblock the address under **Security → Fail2ban**.

**The superuser cannot sign in through the tunnel.** It has no password. Set
one (**Set password**) or use the site's database credentials.

**The SSH tunnel refuses a site account.** Site accounts are not allowed to
open tunnels. Use a server administrator account.

## Related

- [Databases](/en/databases/overview)
- [MongoDB and dedicated servers](/en/databases/mongodb)
- [Security](/en/server/security)
- [Files, SSH and SFTP](/en/sites/files)

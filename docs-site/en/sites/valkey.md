---
description: A site's own Valkey or Redis 8 – switching it on, memory settings, connecting from the app, and the key browser with export, import and migration.
---

# Valkey and Redis

Every site can have its own key-value server for cache, queues and sessions: **Valkey** (the open, fully compatible fork of Redis) or **Redis 8**. It runs for that site only, with its own password and memory limit, and the panel's key browser lets you look inside.

## Valkey or Redis

Which server is available is chosen by the server administrator during installation, and later in **Server → Modules**:

| Choice | When to choose it |
|---|---|
| **Valkey** (default) | for most sites: cache, queues, sessions; BSD licence, package from Debian |
| **Redis 8** | when the app needs the JSON, Search, TimeSeries or Bloom modules; the official Redis from packages.redis.io |
| **both** | each site chooses for itself |

Both servers speak the same protocol, so neither the app nor `.env` changes with the choice.

::: info
Only a server no site uses can be removed, and at least one always stays. The mail spam filter runs on whichever is installed; when you remove its server, it moves to the other one and its statistics start learning again.
:::

## Switching it on for a site

1. Open the site and go to **Settings → Performance and debugging → Valkey (Redis)**.
2. Turn on **Enable Valkey / Redis for this site**.
3. If both are installed, choose the **Server**.
4. Set **Memory (MB)**.
5. Choose what happens **When the memory fills up** (see the table below).
6. Decide whether to **Persist data to disk (survives a restart)**. Yes for queues and sessions; a pure cache does not need it. The data is stored in `<site>/valkey/`.
7. For Laravel and Symfony, tick in **The app keeps in it** what the app should keep in the server (cache, sessions, queues; Messenger for Symfony). The panel sets the drivers in `.env` accordingly; unticked ones go back to the default (`database`).
8. Save.

| When the memory fills up | Suits |
|---|---|
| **Cache: when full, evicts the least recently used keys** | an ordinary cache |
| **Cache: when full, evicts the least frequently used keys** | a cache with a few very frequent keys |
| **Mixed: evicts only keys with an expiry** | cache and permanent data in one server |
| **Data and queues: evicts nothing, writes fail when full** | queues, sessions, data you must not lose |

::: warning
Do not put queues and sessions in a server that evicts keys when full: you would lose jobs or users' sign-ins. Choose **Data and queues: evicts nothing, writes fail when full**.
:::

::: warning
Switching between Valkey and Redis deletes the stored data, because each server writes a different file format. Export any data you want to keep first (see [Export and import](#export-and-import)).
:::

For clients, their package limits the memory (a Valkey limit per site; 0 means Valkey is not allowed). See [Clients and packages](/en/clients/overview).

## Connecting from the app

The server runs as the site's user on `127.0.0.1` and its own port (each site has a different one) and is protected by a password. The port is reachable only from the server, not from the internet. Nobody else can connect without the site's password, and `FLUSHALL` in one site does not delete another site's data.

The panel writes the connection into the site's `.env`:

| Site type | Variables |
|---|---|
| Laravel, Plain PHP | `REDIS_CLIENT=phpredis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT`, `REDIS_PASSWORD` |
| Symfony | `REDIS_URL=redis://:<password>@127.0.0.1:<port>` |
| Node.js, Python | `REDIS_URL` and `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` |

The values for manual setup are under the site's **Credentials**.

## Maintenance

The site overview shows the memory in use and the number of keys. From there you can **Flush Valkey** (deletes all keys) or **Restart Valkey**.

## Key browser

The site's **Valkey** tab shows what is stored in the server. It is visible only for a site with Valkey or Redis switched on; the **Keys** button on the site overview leads to it.

The panel connects to the site's server by itself. No extra program or web app runs on the server for this, and a client sees only the servers of their own sites.

### Keys

- Search by pattern (`user:*`, `?`, `[ab]`) and type. A name without an asterisk finds that exact key.
- Keys load page by page (`SCAN`), so searching does not block the server.
- Switch between the 16 databases. Laravel keeps its cache in database 1.
- Namespaces (the part of a name before `:`) can be expanded.

For a key you see its type, expiry, memory, encoding and value:

- a string as text, JSON or hex,
- hash, list, set, sorted set and stream page by page, for a stream also its consumer groups,
- a Redis 8 JSON document.

Everything can be edited: the value, fields, items, scores, stream entries, the expiry and the name. Delete a key or create a **New key**. An edit is refused when the value has changed in the meantime, which is common with queues.

::: info
Binary values (compressed or serialised) are only displayed; edit them in the console. For security reasons the panel does not unpack serialised PHP data.
:::

### Overview

Memory against the limit, operations per second and the cache hit rate with charts (refreshed every 5 s while the page is open), plus clients, fragmentation, persistence, keys per database and the most frequent commands.

### Memory analysis

Runs in the background and shows the biggest keys, memory by type and by namespace, and how many keys have no expiry. Useful when the server hits its memory limit.

### Slow queries

The slow query log (`SLOWLOG`), newest first. The log can be cleared.

### Console

Commands as in `valkey-cli`: the same quoting, history with the arrow keys, <kbd>Tab</kbd> completes a command and its syntax shows under the line. Each line runs on its own; to run several commands at once, use `EVAL`.

The console does not run:

- server administration commands (`CONFIG SET`, `MODULE`, `ACL`, replication, `SHUTDOWN`): that is what the site settings are for,
- blocking commands (`BLPOP`, `XREAD … BLOCK`),
- subscription commands (`MONITOR`, `SUBSCRIBE`).

The console refuses a reply larger than 32 MB (such as `KEYS *` over a million keys). Use `SCAN` or an export instead.

### Bulk action

Deletes keys by pattern and type, or sets or removes their expiry, in the background. You confirm the action, because it affects every matching key and cannot be undone.

## Export and import

Export and import run in the background. An export is saved into the `valkey-export/` folder in the site's home; download it from the tab or over SFTP.

| Export format | For |
|---|---|
| **JSON Lines** | migration: selected keys (database, pattern, type) with types, values and expiries; loads into Valkey and Redis of any version; compressed with gzip by default (`.jsonl.gz`, about ten times smaller) |
| **RDB snapshot** | an exact snapshot of the whole server, as a backup |

Large keys are exported in parts, so neither export nor import holds a whole value in memory. Stream consumer groups are transferred without pending messages.

Import recognises the kind of file by itself:

- an export from the panel (compressed too),
- a `dump.rdb` snapshot from another server, Valkey or Redis of any version,
- a command file, one command per line (as for `valkey-cli`; `SELECT` in it applies).

Upload the file (up to 512 MB) or pick it from the `valkey-export/` folder, where larger files go over SFTP. Choose whether the import overwrites or keeps existing keys. Expiries apply to the original moment, so a key that expired on the way is not written.

::: details Details: importing an RDB snapshot
An RDB snapshot is loaded by a temporary server started under the site's user, only on a socket in the site folder, and its keys move over one by one. A snapshot from a newer version than the site runs (say Redis 8 into a site with Valkey) is loaded by the other installed server. A type the target server does not know (a JSON document in Valkey) is skipped and named in the result.
:::

## Migration

**Migrations** moves keys directly, without a file, in the background:

- from another site on this server,
- from another server, such as an old host or a managed Redis. Enter the **Server address**, **Port**, optionally **User (ACL)**, **Password** and **Encrypted connection (TLS)**, self-signed certificates included. The source is only read.

Keys go into the database with the same number. From another server running WSPanel, use export and import, because its Valkey listens only locally.

Transfers run in batches: a million keys take about ten seconds, 500,000 keys between sites about 12 s.

## Troubleshooting

### An import or migration reports evicted keys

The target server hit its memory limit while writing and evicted keys; the result says how many. Raise **Memory (MB)** in the site settings and repeat the transfer.

### Edits cannot be saved on the standby node

On the standby node of a [mirror](/en/high-availability/mirror), the browser reads a replica, which is read-only. Browsing and queries work; edits, bulk actions, import and migration only on the primary.

### What goes into the audit log

Console commands and edits are written to the server's audit log. Edited values and command arguments are hidden there; only the command name stays.

## Related

- [Laravel, Symfony and WordPress](/en/sites/frameworks)
- [Processes and workers](/en/sites/workers)
- [Environment variables](/en/sites/environment)
- [System, packages and modules](/en/server/system)

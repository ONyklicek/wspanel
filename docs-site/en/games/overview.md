---
description: Game servers in WSPanel – Minecraft, Factorio and Counter-Strike 2 running natively on your server, with a console, players, backups and memory limits.
---

# Game servers

WSPanel runs game servers on the same machine as your sites: Minecraft Java,
Factorio and Counter-Strike 2. Each one runs natively as its own system
service with a fixed memory and CPU limit, and comes with a console, player
management and nightly backups right in the panel.

::: info Optional module
Turn game servers on at installation with `--games=yes`, or later in
**Server → Modules**. Until you do, nothing is installed on the server. Java
and the game server itself are downloaded with the first game server.
:::

## Supported games

| Game | Variants | Default port |
|---|---|---|
| Minecraft Java | **Paper** (plugins, better performance), **Vanilla** (the official server), **Fabric**, **Forge** and **NeoForge** (mods, modpacks); with a catalogue package also **Folia** (multi-threaded server for large worlds) | 25565/tcp |
| Factorio | stable release (x86-64 processors only) | 34197/udp |
| Counter-Strike 2 | package from WSPanel's catalogue; downloaded from Steam, x86-64 only, about 60 GB of disk, at least 4 GB of memory | 28015/udp |

Which games and variants can run is decided by **game packages** in
**Server → Game packages**. Minecraft and Factorio are built in, Folia and
Counter-Strike 2 are installed from the signed **WSPanel's catalog**, and you
can add another game or variant with a package of your own. See
[Game packages](/en/games/packages).

## Creating a server

1. Open **Hosting → Game servers → New server**.
2. Enter a name and choose the **Game**, **Flavor** and **Version**.
3. Leave **Port** empty (the panel takes the game's default port, or the next
   free one), or enter your own.
4. Set **Memory (MB)** and **CPU (% of one core, 0 = no limit)**; 200 means
   two cores.
5. For Minecraft, accept its licence terms (EULA). Without that, the server
   does not start.
6. Confirm. Installation runs in the background and the panel stays usable
   meanwhile.

Minecraft generates its world on the first start, which takes a minute or
two. Players connect to the address shown on the server's page: the panel's
domain and the port. Minecraft's default port is left out of the address.

### Versions and downloads

- The list of versions comes straight from the game's publisher (PaperMC,
  Mojang, Wube, Steam).
- Minecraft older than 1.20.5 is not offered: it needs Java 17, which
  Debian 13 does not have. The panel installs Java 21 or 25 (depending on the
  game version) by itself.
- Every download is checked against the checksum the publisher released.
  A file with a different checksum is refused.
- **Fabric, Forge and NeoForge** are installed with their official
  installer: Fabric with the latest stable loader, Forge with the recommended
  build for the Minecraft version (otherwise the latest), NeoForge with the
  latest stable build. The installer downloads libraries, which takes a few
  minutes.
- **Counter-Strike 2** has a single version, "latest". Installation downloads
  the current build from Steam (around 60 GB, tens of minutes on a slower
  connection). The server's page then shows the build number.

::: tip Create
Create 6 is for NeoForge with Minecraft 1.21.1 only. Create the server as
NeoForge with version 1.21.1 and install Create in the **Mods** tab, or as
a modpack from Modrinth.
:::

### Ports

The port is opened in the firewall when the server is created and closed
again when it is deleted. A rule you already had for that port is left
alone.

Game servers use ports 20000 to 40000, except 27000–27999 (reserved for
RCON) and the ports of well-known services. That is why Counter-Strike 2
starts at port 28015 instead of the usual 27015.

### Additional ports for plugins and mods

Some plugins and mods open a port of their own: a web map (BlueMap, Dynmap),
voice chat (Simple Voice Chat) or a resource pack server. A game server may
open only the ports it was allowed; otherwise the plugin reports
`Operation not permitted` in the log. A firewall rule alone is not enough.

1. On the server's page, click **Additional ports**.
2. Add the port and protocol from the plugin's settings (web maps use TCP,
   voice chat usually UDP).
3. Leave **Restart a running server now** on and confirm.

The panel allows the port for the server and opens it in the firewall. It is
closed again when you remove it or delete the server; a rule of your own for
that port is left alone.

When the system refuses a port to a plugin, the panel notices it in the log
and offers **Allow and restart** on the server's page. The port and protocol
are guessed from the error's text, so check them before you confirm.

An administrator can allow ports from 1025 up, except those of the panel and
well-known services; a client only ports of the game range. A server can have
at most 20 additional ports.

### Memory and CPU

For Minecraft, **Memory** is the size of the Java heap. 2048 MB is enough for
a few players; with plugins and more players plan for 4096 MB or more. The
process gets an extra allowance for Java itself.

**Sites come first.** Game servers only get the RAM that sites, databases and
the panel leave over:

- The default reserve for sites is a quarter of RAM, at least 1.5 GB. On
  a server with 8 GB of RAM, that leaves roughly 6 GB for games.
- One game server may use the whole budget, but it starts only if it fits
  next to the servers already running. Otherwise the panel lists which ones
  are running and how much they use, and you need to stop one.
- A server that does not fit after installation is installed but not
  started.
- If games still run short of memory, the kernel stops a game, not a site.
  A server that crashes for lack of memory is restarted with a delay that
  grows up to 5 minutes.

Set how capacity is shared in **Game servers → Resources** (administrators
only):

| Option | Meaning |
|---|---|
| **RAM reserved for sites** | **Automatically** (a quarter of RAM, at least 1.5 GB), or a **Custom** number of GB |
| **CPU and disk priority** | **Sites first** (games get the capacity the sites are not using, recommended), **Balanced**, **Games first** |
| **CPU cap for all games (cores)** | how many cores all games together may use, 0 = no cap |

Changes take effect immediately, also for running servers.

## The server page

The server list shows, live for each server, whether it is running, how many
players are online (and who) and how much memory it uses. You can start,
stop and restart straight from the row.

### Status

The status refreshes by itself: running (and for how long), starting,
stopping, stopped, crashed. Minecraft and Factorio stay "starting" until
they have loaded the world and their console answers.

You also see the players online by name, CPU load (100 % = one core),
memory against the limit, the address for players with a copy button, and
the number of automatic restarts after a crash. Use **Start**, **Stop** and
**Restart**; a stopped server stays stopped even after the whole machine
restarts.

### Console

The **Console** shows the server log live, together with the commands you
sent and their replies. The panel sends game commands over RCON, for
example:

- Minecraft: `list`, `say Hello`, `op Name`, `whitelist add Name`,
- Factorio: `/players`, `/promote Name`.

Common commands are ready below the field, and the ↑ ↓ arrows bring back the
ones you sent. Warnings are yellow, errors red, players joining and leaving
green.

### Game settings

- **Minecraft:** a form over `server.properties` in groups (game, players and
  access, world, performance and network, resource pack) with value ranges.
  Options the panel does not know (newer versions) are edited as text.
  **Save and restart** applies changes immediately. PvP, mob spawning and
  similar options are game rules since 1.21.9: in the console, for example,
  `gamerule pvp false`.
- **Factorio:** a form over `server-settings.json`: name, description, tags,
  player count, visibility (public list, LAN), player verification, who may
  use commands, pausing, autosave and more. The factorio.com account (name
  and token) and the game password can only be entered; the panel never
  shows them.
- **Counter-Strike 2:** map, player count, password and the Steam token
  (GSLT). Without the token the server is not in the public list. Your own
  `server.cfg` and the `addons/` folder (Metamod, plugins) live in the
  server's data and are part of its backups.

The panel manages the port and RCON; every other game setting is yours. Use
**Edit** to change the name, memory and CPU; a running server restarts to
apply them.

### Players

For Minecraft, the **Players** tab manages the whitelist (turn on, add,
remove), operators, bans of players and IP addresses, and kicks. Changes go
to the running server's console and apply at once; the lists are visible
even for a stopped server.

### Plugins and mods

The **Plugins and mods** tab searches the official catalogues and installs
with one click, including required dependencies.

| Variant | From | Into |
|---|---|---|
| Paper | **Modrinth** and **Hangar** (PaperMC), only versions for the server's Minecraft | plugins |
| Folia | Modrinth only, and only plugins that support Folia | plugins |
| Fabric, Forge, NeoForge | Modrinth, mods for the loader and version | mods; players need the same mods |
| Factorio | the mod portal mods.factorio.com, needs a factorio.com account in the server's settings | mods |

- A file is downloaded only from the catalogue's own storage and checked
  against the checksum the catalogue publishes. A plugin the catalogue only
  links to elsewhere is not installed; upload it by hand in **Files**.
- **Check for updates** finds newer versions. Stable versions take
  precedence over development ones.
- Plugins load after a restart (the **Restart now** button). Factorio enables
  a new mod by itself on start.

**Modpack from Modrinth** (Fabric, Forge, NeoForge) installs a whole set of
mods with their configuration. Only packs for the server's loader and version
are offered. Every file of the pack comes only from allowed storage and is
checked against its checksum. The server stops for the installation and then
starts again. A new version or a different pack removes what the previous one
brought; the world and mods you uploaded by hand stay.

### Databases

A game server can use a MariaDB database (LuckPerms, CoreProtect, a shop…)
and share it with a site of the same owner:

1. In the **Databases** tab, choose **Attach a database** (a site's
   database) or **New database** (counts towards the client's package).
2. Optionally **Share with a site**: the site gets its own login in `.env`
   under the prefix you choose (default `GAME_DB_HOST`, `GAME_DB_PORT`,
   `GAME_DB_DATABASE`, `GAME_DB_USERNAME`, `GAME_DB_PASSWORD`). Its own
   `DB_*` stay untouched.
3. Enter the game server's login into the plugin's configuration.

The game server and the site each get their own login to that one database
only. A database on a site's dedicated server cannot be shared. Deleting the
game server, the site or the database removes their logins too.

### Files and SFTP

- **Files:** a file manager over the server's folder, as for sites: edit
  configuration (`server.properties`, `bukkit.yml`, plugin settings), upload,
  download and unpack archives. Changes apply after the server restarts.
- **SFTP** (button in the page header): file transfer into the server's
  folder as its user, SFTP only, never a shell. Sign in with a key (safer)
  and/or a password; a generated password is shown only once. The page shows
  the sign-in command, for example:

  ```sh
  sftp -P 22 wsg_12@example.com
  ```

  Changing access ends open SFTP sessions, not the running game.

### Backups

- The server's data (world, settings, plugins or mods) is backed up every
  night between 4 and 5 a.m. and any time with **Back up now**.
- A running Minecraft saves the world before the backup and does not save
  during it.
- **Folia** is backed up while it runs too, and the players stay connected. It
  has no command to save the world, so the panel gives it a small plugin,
  `WSPanelSave.jar`, which saves the world and the players before the backup.
  It loads when the server starts: restart a Folia server made before this
  version of the panel once. It needs Minecraft 1.21 or newer. When the world
  cannot be saved, the panel says with the backup that it may lack the last
  few minutes of play.
- **Stop the server for a backup** (the **Edit** button) stops the server
  before every backup, the nightly one too, and starts it again as soon as the
  data is packed. Every game has the option; it is off by default and usually
  not needed.
- The last 10 backups are kept on the server. With
  [off-server backups](/en/server/offsite-backups) turned on, every backup is
  copied there too; **Fetch back** brings back a copy that is only stored
  off the server.

::: warning
Restoring a backup overwrites the server's current data. The server stops
for a moment, the current data is set aside and deleted only after the
backup has been unpacked successfully.
:::

### Updates

The **Update** button:

- **Paper** downloads the latest build of the chosen version, or a newer
  version.
- **Factorio** updates to the latest stable release; the map stays.
- **Counter-Strike 2** downloads only the changed files from Steam.

::: warning
A world converted to a newer Minecraft version cannot go back to an older
one. Always back up before updating.
:::

## Security

- Each server runs as its own system user (`wsg_<id>`) in a restricted
  service: it may write only to its own folder, open only its own port, and
  has a fixed memory limit (and CPU limit, when set).
- RCON listens locally only and only the panel may connect to it. The
  firewall refuses anyone else, such as a site's user on the same server.
  The panel never shows the RCON password.
- The game server comes only from its publisher and is checked against its
  checksum.

## Clients

With the [Clients and packages](/en/clients/overview) module turned on,
a game server can belong to a client. The client then sees and controls only
their own servers. The package in **Hosting → Clients → Packages** limits the
number of game servers, their total memory and the CPU per server. With a CPU
limit, a client's server always has a quota. The SSH/SFTP limit of the
client's package applies too.

## Restoring on a new server

A full server backup ([Off-server backups](/en/server/offsite-backups))
carries the game servers' settings; their data is in their own backups.
Restoring on a new server (`install --restore`) rebuilds every game server:

1. installs Java or SteamCMD and downloads the same game version,
2. loads the latest backup of its data,
3. opens the port in the firewall and starts the server if it was running on
   the old machine.

Data backups are taken from the off-server storage, or from a copy of the old
server's local backups (the `wspanel` and `wspanel-games` folders side by
side in the folder passed with `--backups`). A server without a data backup
starts with a new world; the restore report says so.

::: info
A game from your own package must be installed on the new server before you
run the restore. Otherwise the restore reports which package is missing.
:::

## Current limitations

- Terraria, Valheim and other games are neither built in nor in the
  catalogue. A game whose dedicated server is on Steam with anonymous login
  can be added with [your own package](/en/games/packages).
- Quilt for Minecraft.
- A server from your own file or URL (a custom JAR). You can still change the
  server's files after installation through **Files** or SFTP.

## Related

- [Game packages](/en/games/packages)
- [Clients and packages](/en/clients/overview)
- [Off-server backups](/en/server/offsite-backups)
- [System, packages and modules](/en/server/system)

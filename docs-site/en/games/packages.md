---
description: Game packages in WSPanel – how to add another game or variant, the manifest format, WSPanel's catalogue, the rules, the REST API and the command line.
---

# Game packages

What game servers can run is decided by **game packages**. A package is a JSON
manifest that either **adds a game** (Minecraft, Factorio, Counter-Strike 2…)
or **extends an existing game with variants** (Folia for Minecraft). The new
server form then offers its games, variants and versions, and the panel
downloads, configures and starts the server accordingly.

::: info Optional module
Game packages belong to the Game servers module. Turn it on in
**Server → Modules** (see [Game servers](/en/games/overview)). The
**Server → Game packages** page is for administrators only.
:::

## A package is a description, not a program

A manifest contains no commands that would run with administrator rights. It
only names mechanisms WSPanel already contains (an **engine** – how to start
the game and talk to its console – and a **source** – where to download the
server from and how to verify it) and their parameters.

A game with the `native` engine also describes which program in its folder to
run and with which arguments. That program runs as the game's user, in the
same restricted environment as every other game server.

Every field is validated before the package takes effect. An unknown field,
engine or source makes the package invalid.

## Where packages come from

| Origin | Contains | Added by |
|---|---|---|
| **built-in** | Minecraft Java, Factorio | ships with WSPanel |
| **from WSPanel's catalog** | Folia, Counter-Strike 2 and more | an administrator, in the panel, from the signed catalogue |
| **own** | anything you write | an administrator: upload in the panel, through the API, the CLI or as a file on the server |

The order in the table is also the precedence: when two packages clash, the
earlier one wins. See [Rules](#rules).

## Server → Game packages

| Section | What it shows |
|---|---|
| **Installed** | name, version, origin, which game the package adds or extends, its variants and how many servers use it. A catalogue or own package can be removed with **Remove** while no server uses it. |
| **Packages not in effect** | a file with an error, or a package that clashed with another, with the reason (for example `extends minecraft-x, which no package adds`) |
| **WSPanel's catalog** | what the catalogue offers: **Install**, or **Update to …** for a newer version. Only a catalogue with a valid signature is installed from. |
| **Upload own package** | paste a manifest (JSON). It is checked like any other. |

After an install or removal, the new server form offers the new games and
variants straight away.

## How to add a game or variant

### 1. Check that a package is enough

A package combines what WSPanel can do: the engines `minecraft`, `factorio`
and `native`, and the sources `papermc`, `mojang`, `fabric`, `forge`,
`factorio` and `steamcmd`.

| I want to add | How |
|---|---|
| A Minecraft variant from another PaperMC project (like Folia) | a package with `extends` |
| A separate game on an existing engine, such as "Modded Minecraft" with its own port and more memory | a package with `game` |
| A game whose dedicated server is on Steam with anonymous login (Valheim, Rust, ARK, Garry's Mod…) | a package with the `native` engine and the `steamcmd` source, see [Running the game](#running-the-game); Counter-Strike 2 is ready in the catalogue |
| A game downloaded another way (the publisher's website, Steam with a login) | a package is not enough: the game needs a new source in WSPanel |
| A server from your own file or URL (a custom JAR, a modpack from a website) | not possible, by design: servers come only from the game's publisher with a verified checksum. You can still change the server's files after installation through **Files** or SFTP. |

A PaperMC project must be a game server (`paper`, `folia`). `velocity` and
`waterfall` are proxies and will not run as a game server.

### 2. Write the manifest

Save it as `<id>.json`, where `<id>` is the package's `id`. An example of
a separate game on the Minecraft engine:

```json
{
  "id": "minecraft-modded",
  "name": "Modded Minecraft",
  "version": "1.0.0",
  "description": "A separate game for modded servers: more memory and its own port.",
  "game": {
    "id": "mcmodded",
    "label": "Modded Minecraft",
    "engine": "minecraft",
    "proto": "tcp",
    "default_port": 25600,
    "min_memory_mb": 4096,
    "arch": ["amd64", "arm64"]
  },
  "flavors": [
    {"id": "fabric", "label": "Fabric", "source": {"type": "fabric"},
     "addons": {"kind": "mods", "modrinth_loaders": ["fabric"]}},
    {"id": "forge", "label": "Forge", "source": {"type": "forge"},
     "addons": {"kind": "mods", "modrinth_loaders": ["forge"]}}
  ]
}
```

To extend an existing game with a variant, use `"extends": "minecraft"`
instead of `game` (example in [Manifest format](#manifest-format)). The
variant's `id` must not already exist in that game.

::: warning
`game.id` is stored with every server. Do not change it once the first server
exists. When you change anything else, raise `version`.
:::

- Pick a `default_port` that does not collide with another game. Otherwise the
  panel takes the next free port.
- Include `addons` only when the variant really loads plugins or mods. It
  decides whether the **Plugins and mods** tab appears and searches Modrinth.

### 3. Upload it

Use any of these; the manifest is fully checked every time.

- **Panel:** **Server → Game packages → Upload own package**, paste the JSON.
- **API:** `POST /api/v1/game-packages` with the manifest as the request body
  (see [REST API](#rest-api)).
- **CLI:** `wspanel game-package upload minecraft-modded.json`.
- **A file on the server:** `/etc/wspanel/games.d/minecraft-modded.json`
  (owned by root, mode 0644). No restart is needed. The new server form offers
  it after you open the **Game packages** page, otherwise within 10 minutes.

The panel and the API return a rejected manifest with the reason (for example
`game.engine: factorio or minecraft`). A file placed by hand shows up under
**Packages not in effect**.

### 4. Try it

1. In **Server → Game packages**, the package is listed under **Installed**
   with its game and variants.
2. In **Hosting → Game servers → New server**, choose the new game and
   variant. The version list comes from the publisher. An empty list means the
   source does not answer or has nothing for this architecture.
3. After installation the server's status goes from "starting" to "running"
   once the console answers. Try `list` in the console.

### 5. Share it (optional)

To let everyone install the package from **WSPanel's catalog**, send a pull
request with `games/catalog/<id>.json` to the
[WSPanel repository](https://github.com/ONyklicek/wspanel). With the next
release the catalogue is signed and the panel offers it.

## Manifest format

A package that extends a game with a variant:

```json
{
  "id": "minecraft-folia",
  "name": "Folia for Minecraft",
  "version": "1.0.0",
  "description": "Folia by PaperMC: a multi-threaded server for large worlds.",
  "extends": "minecraft",
  "flavors": [
    {
      "id": "folia",
      "label": "Folia (multi-threaded, large servers)",
      "source": {"type": "papermc", "project": "folia"},
      "addons": {"kind": "plugins", "modrinth_loaders": ["folia"]}
    }
  ]
}
```

A package that adds a game has a `game` object instead of `extends`:

```json
{
  "id": "minecraft",
  "name": "Minecraft Java",
  "version": "1.0.0",
  "game": {
    "id": "minecraft",
    "label": "Minecraft Java",
    "engine": "minecraft",
    "proto": "tcp",
    "default_port": 25565,
    "min_memory_mb": 1024,
    "arch": ["amd64", "arm64"]
  },
  "flavors": [
    {"id": "paper", "label": "Paper (plugins, performance)", "source": {"type": "papermc", "project": "paper"},
     "addons": {"kind": "plugins", "modrinth_loaders": ["paper", "spigot", "bukkit"], "hangar": true}},
    {"id": "vanilla", "label": "Vanilla (official server)", "source": {"type": "mojang"}}
  ]
}
```

### Package

| Field | Type | Required | Rule |
|---|---|---|---|
| `id` | string | yes | `^[a-z0-9][a-z0-9-]{1,40}$`; the file name is `<id>.json` |
| `name` | string | yes | 1–64 characters, no control characters, no `<` `>` |
| `version` | string | yes | `1`, `1.2` or `1.2.3` (each part at most 4 digits); the catalogue offers updates based on it |
| `description` | string | no | at most 300 characters |
| `game` | object | either `game` or `extends` | the package adds a game, see [Game](#game-game) |
| `extends` | string | either `game` or `extends` | id of the game it extends (`^[a-z][a-z0-9]{1,31}$`); another package must add that game |
| `flavors` | array | yes | 1–20 variants, see [Variant](#variant-flavors) |

A manifest with an unknown field (such as `"exec"`) or larger than 64 KB is
rejected.

### Game (`game`)

| Field | Type | Rule |
|---|---|---|
| `id` | string | `^[a-z][a-z0-9]{1,31}$`; stored with each server, do not change |
| `label` | string | 1–64 characters; the game's name in the panel |
| `engine` | string | `minecraft`, `factorio` or `native`, see [Engines and sources](#engines-and-sources) |
| `proto` | string | `tcp` or `udp`: the protocol of the game port, opened in the firewall |
| `default_port` | number | 1024–65535; the panel takes this port, or the next free one from 20000–40000 outside 27000–27999 |
| `min_memory_mb` | number | 256–65536; the smallest memory a server may have |
| `arch` | array | `amd64` and/or `arm64`; on another processor the game is not offered (SteamCMD is `amd64` only) |
| `run` | object | only, and always, with the `native` engine, see [Running the game](#running-the-game) |

### Variant (`flavors[]`)

| Field | Type | Rule |
|---|---|---|
| `id` | string | `^[a-z][a-z0-9-]{0,31}$`; unique within the game, also across packages |
| `label` | string | 1–64 characters; the name in the form |
| `source.type` | string | the server's source; the game's engine must support it, see [Sources](#sources) |
| `source.project` | string | `papermc` only: the PaperMC project (`paper`, `folia`), `^[a-z0-9][a-z0-9-]{0,31}$` |
| `source.app_id` | number | only, and always, with `steamcmd`: the Steam app of the dedicated server (CS2: `730`, Valheim: `896660`) |
| `source.branch` | string | `steamcmd` only, optional: a Steam beta branch (`^[a-z0-9][a-z0-9-]{0,31}$`), otherwise `public` |
| `addons` | object | optional: plugins or mods the variant loads |
| `addons.kind` | string | `plugins` (folder `data/plugins`) or `mods` (`data/mods`) |
| `addons.modrinth_loaders` | array | 1–10 Modrinth loader names (`paper`, `folia`, `fabric`…); used to search and check compatibility |
| `addons.hangar` | bool | also search the Hangar catalogue (PaperMC plugins); only with the `papermc` source |

## Running the game

With the `native` engine, the package itself describes how to run the game
in `game.run`. That is how Counter-Strike 2 is delivered, and another Steam
dedicated server can be added the same way.

```json
"game": {
  "id": "cs2", "label": "Counter-Strike 2", "engine": "native", "proto": "udp",
  "default_port": 28015, "min_memory_mb": 4096, "arch": ["amd64"],
  "run": {
    "command": "game/bin/linuxsteamrt64/cs2",
    "args": ["-dedicated", "-usercon", "-port", "{port}", "-maxplayers", "{setting:max_players}",
             "+map", "{setting:map}", "+hostname", "{name}", "+rcon_password", "{rcon_password}",
             {"when": "gslt", "args": ["+sv_setsteamaccount", "{setting:gslt}"]}],
    "stop_signal": "SIGINT",
    "console": {"protocol": "source-rcon", "port": "game", "commands": ["status", "changelevel "]},
    "query": "a2s",
    "disk_gb": 60,
    "links": {"game/csgo/cfg/server.cfg": "server.cfg", "game/csgo/addons/": "addons/"},
    "settings": [
      {"key": "map", "label": "Map", "type": "text", "default": "de_dust2", "pattern": "^[a-z0-9_]{1,40}$"},
      {"key": "max_players", "label": "Players", "type": "int", "default": "10", "min": 2, "max": 64},
      {"key": "gslt", "label": "Steam Game Server Login Token", "type": "secret", "pattern": "^[A-F0-9]{32}$"}
    ]
  }
},
"flavors": [{"id": "public", "label": "Stable release (Steam)", "source": {"type": "steamcmd", "app_id": 730}}]
```

| Field | Rule |
|---|---|
| `command` | a program in the game's `server/` folder (relative path, no `..`); runs as the game's user |
| `args` | at most 64 arguments; each a single line up to 200 characters with placeholders (below). A group `{"when": "<setting>", "args": [...]}` is used only when the setting has a value (for `bool`, when it is on) |
| `stop_signal` | `SIGINT`, `SIGTERM` (default) or `SIGQUIT`: how the game is stopped so that it saves the world |
| `console` | `{"protocol": "source-rcon", "port": "game" \| "own", "commands": [...]}`. `game`: RCON on the game's TCP port (Source, CS2); `own`: a separate port, the arguments must pass `{rcon_port}`. `commands` (at most 12): quick commands below the console. Without `console` the game has no console in the panel, only its log |
| `query` | `a2s`: the panel asks the game for players over Steam's protocol and the game is "running" once it answers. Without it the game is ready as soon as it starts |
| `disk_gb` | free space the installation needs; on a smaller disk the installation is refused before anything is downloaded |
| `links` | files and folders the game reads from its installation but which belong to its data: `"path/in/server": "path/in/data"` (a folder ends with `/`). They move to `data/`, where backups keep them and game updates do not overwrite them. Only things Steam does not ship (your own `server.cfg`, `addons/`) |
| `backup.exclude` | paths in `data/` left out of backups |
| `settings` | at most 30 options the panel shows in the **Settings** tab and fills into the arguments |

**Placeholders in arguments:**

| Placeholder | Replaced with |
|---|---|
| `{port}` | the game port |
| `{rcon_port}` | the RCON port (with `console.port: "own"`) |
| `{rcon_password}` | a random RCON password nobody sees |
| `{name}` | the server's name in the panel |
| `{memory_mb}` | the server's memory in MB |
| `{setting:<key>}` | the value of a setting from `settings` |

Any other curly braces make the manifest invalid.

**Settings (`settings[]`):**

| Field | Rule |
|---|---|
| `key` | `^[a-z][a-z0-9_]{0,31}$` |
| `label`, `help` | text for the panel (at most 64 / 300 characters) |
| `type` | `text`, `int`, `bool`, `select` or `secret` (a password or token: the panel only writes it, never shows it, and hides it in the audit log) |
| `default` | the default value (not for `secret`); must satisfy the setting's own rules |
| `required` | the setting must not be empty |
| `pattern` | for `text` and `secret`: a regular expression (RE2 syntax) the value must match |
| `min`, `max` | for `int` |
| `options` | for `select`: 1–50 items `{"value", "label"}` |

A value is always a single line without quotes or backslashes (`text` at most
128 characters). It is passed as a single argument, never through a shell.

::: info Security and ports
The program runs as the game's user in the same restricted environment as
every game server: it writes only to its own folder, opens only its own port
and has memory and CPU limits. Other users on the server cannot see the
game's command line (RCON password, token). RCON is reachable locally only,
and the firewall opens only the game port with its protocol.

Game servers get ports 20000–40000 except 27000–27999 (RCON), which is why
CS2 starts at 28015 instead of the usual 27015.
:::

Installation and updates run in the background. SteamCMD is installed into
the game's folder under its user; only the 32-bit libraries SteamCMD needs are
added from Debian. **Update** downloads only the changed files from Steam.

## Engines and sources

The **engine** decides how WSPanel starts the game, where its settings live,
how it talks to its console and how it finds out who is playing. Engines are
part of WSPanel; a package only names one.

| Engine | Takes care of | Sources |
|---|---|---|
| `minecraft` | Java from Debian (21 or 25 depending on the version), `server.properties` (port, RCON), the EULA, console over RCON, players, backups with a world save, the **Settings** and **Players** tabs | `papermc`, `mojang`, `fabric`, `forge` |
| `factorio` | the headless server, `server-settings.json`, the first map, console over RCON, players, mods from the mod portal | `factorio` |
| `native` | runs the program from `game.run` with arguments from the panel and the settings; console over Source RCON and players over Steam A2S when the game has them; the **Settings** form from `settings` | `steamcmd` |

### Sources

Every source downloads only from the game's publisher and checks the file
against the checksum the publisher releases. A file with a different checksum
is refused.

| Source | From | Verification | Versions |
|---|---|---|---|
| `papermc` | the PaperMC API, latest build of the version | SHA-256 from the API | from the project's API, Minecraft 1.20.5 and later |
| `mojang` | Mojang's manifest, the official server | SHA-1 from the manifest | releases (no snapshots), 1.20.5 and later |
| `fabric` | the official installer from Fabric's Maven, latest stable loader | SHA-256 from Maven | stable game versions |
| `forge` | the installer from Forge's Maven, recommended (otherwise latest) build | SHA-256 from Maven | versions with a Forge build |
| `factorio` | factorio.com, headless for Linux | SHA-256 from `sha256sums` | latest stable |
| `steamcmd` | Steam through SteamCMD, anonymous login | SteamCMD checks the game files against Steam's signed manifests | `latest` only: the newest build of the branch |

The version list is cached for an hour (per source). A source that does not
answer offers nothing until it does.

## Rules

- **Extending:** a package with `extends` is in effect only when another valid
  package adds the game.
- **Conflicts:** with the same package `id`, the same game, or the same
  variant `id` in the same game, the earlier one wins by origin order
  (built-in, catalogue, own). Uploading through the panel or the API refuses
  such a package straight away.
- **Engine and source:** a variant must use a source its game's engine
  supports (Folia with the `factorio` source is not possible).
- **Removal:** a built-in package cannot be removed. Others cannot be removed
  while a server uses them; a package with a game cannot be removed while
  another package extends that game.
- **Updating a package** (a newer catalogue version, or uploading your own
  again with the same `id`) replaces the manifest. Running servers stay as
  they are and use the new definition at their next installation or update.
- **A package that disappears:** a server whose game or variant no package
  provides any more keeps running, but cannot be updated or recreated.

## WSPanel's catalogue and signing

The catalogue is a single file with all its manifests, signed with every
WSPanel release using the same key as WSPanel's apt repository:

```
https://onyklicek.github.io/wspanel/games/catalog.json
https://onyklicek.github.io/wspanel/games/catalog.json.asc
```

The panel downloads both and checks the signature against WSPanel's key (the
`wspanel-archive-keyring` package) before reading the catalogue. A catalogue
without a valid signature is rejected as a whole. A manifest in a newer
format than your WSPanel version understands is left out of the offer.

::: details Your own catalogue address
The catalogue address and the key can be changed in
`/etc/panel-agent/agent.json` (`game_catalog_url`, `archive_keyring`). This is
useful for your own, internally signed catalogue.
:::

## REST API

The same API and tokens as for the rest of the panel apply (see
[REST API](/en/reference/api)). The game endpoints exist only with the Game
servers module turned on, and packages are for administrators only. Changes
need a token that is allowed to write.

| Method | Path | Who | What it does |
|---|---|---|---|
| GET | `/api/v1/games` | everyone | games, their variants and the versions that can be installed |
| GET | `/api/v1/game-servers` | everyone (clients their own) | game servers |
| GET | `/api/v1/game-servers/{id}` | everyone (clients their own) | one server |
| GET | `/api/v1/game-packages` | administrator | installed packages and those not in effect |
| GET | `/api/v1/game-packages/catalog` | administrator | what WSPanel's catalogue offers |
| POST | `/api/v1/game-packages` | administrator, write | uploads your own package; the request body is the manifest |
| POST | `/api/v1/game-packages/{id}/install` | administrator, write | installs or updates a package from the catalogue |
| DELETE | `/api/v1/game-packages/{id}` | administrator, write | removes a catalogue or own package |

Errors: `422` an invalid manifest or parameter, `409` a conflict (servers use
the package, the variant already exists…), `404` an unknown package or the
module is off, `502` the panel could not reach its agent. The error body is
`{"error": "…"}` in the panel's language.

```sh
# games and variants with versions
curl -H "Authorization: Bearer $TOKEN" https://panel.example.com/api/v1/games

# your own package from a file (body = manifest)
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  --data-binary @minecraft-modded.json https://panel.example.com/api/v1/game-packages

# a package from the catalogue
curl -X POST -H "Authorization: Bearer $TOKEN" \
  https://panel.example.com/api/v1/game-packages/minecraft-folia/install

# removal
curl -X DELETE -H "Authorization: Bearer $TOKEN" \
  https://panel.example.com/api/v1/game-packages/minecraft-folia
```

::: details Response shapes
An item of `GET /api/v1/game-packages`:

```json
{"id": "minecraft-folia", "name": "Folia for Minecraft", "version": "1.0.0",
 "description": "…", "origin": "catalog", "extends": "minecraft",
 "flavors": [{"id": "folia", "label": "Folia (multi-threaded, large servers)"}],
 "servers": [9]}
```

- `origin` is `builtin`, `catalog` or `local`.
- `servers` are the ids of the game servers using the package.
- A package with a game has `game`, `game_label`, `engine` and `arch` instead
  of `extends`.
- The `problems` list has items `{"origin", "file", "id", "error"}`.
- A catalogue item also has `installed` (the installed version, or an empty
  string).

The response of `GET /api/v1/games`:

```json
{"data": [{
  "id": "minecraft", "name": "Minecraft Java", "engine": "minecraft", "proto": "tcp",
  "default_port": 25565, "min_memory_mb": 1024, "available": true,
  "flavors": [
    {"id": "paper", "label": "Paper (plugins, performance)", "package": "minecraft",
     "addons": {"kind": "plugins", "modrinth_loaders": ["paper", "spigot", "bukkit"], "hangar": true},
     "versions": ["1.21.10"]}
  ]
}]}
```
:::

## Command line

The [`wspanel`](/en/reference/cli) command calls the same API:

```sh
wspanel games                                  # games and variants
wspanel game-servers                           # game servers
wspanel game-packages                          # installed packages (administrator)
wspanel game-catalog                           # what the catalogue offers
wspanel game-package upload minecraft-modded.json
wspanel game-package install minecraft-folia   # from the catalogue (also a newer version)
wspanel game-package remove minecraft-folia
```

With `--json` it prints the API response as received.

## Related

- [Game servers](/en/games/overview)
- [REST API](/en/reference/api)
- [The wspanel command](/en/reference/cli)

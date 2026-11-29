---
description: "Adding a game to WSPanel: a package in the catalogue, or a new engine and source in the agent."
---

# Game engines

A game gets into WSPanel in one of two ways:

| What you add | Where | Code |
|---|---|---|
| a game or variant an existing engine and source can run | a game package manifest | none |
| a game that downloads differently or needs different control | a new engine or source in the agent | Go |

The handbook describes the manifest format and how to write one in
[Game packages](/en/games/packages). This page is what a developer needs.

## Packages: built-in and from the catalogue

- **Built-in** packages are in `agent/internal/ops/gamepkgs/*.json`
  (embedded in the binary with `embed`) and in `Game::BUILTIN` in the panel.
- **WSPanel's catalogue** is `games/catalog/<id>.json`. The `apt.yml` workflow
  merges them with `provision/game-catalog.sh` into `catalog.json`, signs it
  with the repository key (`catalog.json.asc`) and publishes it on GitHub
  Pages under `games/`. The agent downloads the catalogue and verifies it with
  `gpgv` (`internal/ops/gamecatalog.go`).
- `game-catalog.sh` checks that `id` matches `^[a-z0-9][a-z0-9-]{1,40}$`, the
  file is named `<id>.json` and the package has at least one variant.

A new game for the `native` engine with the `steamcmd` source is therefore
just a new file in `games/catalog/`.

## When a new engine is needed

An engine is code, not configuration: the agent runs as root and a manifest
must not run anything as root. A new engine or source is needed for a game
that:

- **downloads differently** from the existing sources (a new source),
- has a console other than Source RCON or a player query other than A2S,
- needs a generated configuration file or a first world created by a special
  command.

## The engine in the agent

In `agent/internal/ops/`:

1. **The engine and its sources:** the engine's name and the sources it
   supports go into `gameEngines` in `gamepkgs.go`. From then on a manifest
   with this engine passes the check.
2. **Source** (a new way of downloading) in `games.go`:
   - `fetchSourceVersions`: the list of versions from the publisher,
   - `resolveGameDownload`: the file's address and digest (`sha256:` or
     `sha1:`). A download without the publisher's digest is not accepted
     (for SteamCMD its own check applies).
3. **Installation and running** in `games.go`:
   - `placeDownload`: where and how the downloaded file is unpacked
     (`server/`),
   - `configureGame`: port, RCON, first map or world; on every start it
     restores the port and RCON the panel manages,
   - `gameExecStart`: the systemd service's command line, absolute paths
     only, no shell. The agent adds the sandbox and the memory and CPU limits
     itself.
4. **Console and players:** commands go through `rconExec` (Source RCON;
   another protocol = a new function beside it). `gamePlayers` returns
   `online`, `max` and `names`. An engine that cannot tell the players returns
   `errNoPlayerQuery`, and the server is then considered ready as soon as it
   starts.
5. **Backups:** `gameBackupExcludes` (what not to back up, such as a cache)
   and, in `gameBackup`, saving the world before a backup if needed
   (Minecraft: `save-off` and `save-all flush`).
6. **Tests:** `gamepkgs_test.go` (a manifest with the new engine passes, a
   broken one does not) and `games_test.go` (the source against a fake
   publisher, `configureGame`, `gameExecStart`).

## The panel

Nothing is needed in the panel for the game to work: it takes games,
variants, ports and versions from the agent (`App\Enums\Game`). Status,
console, log, backups, files and SFTP are shared by all games.

Tabs written for a particular game follow the engine (`Game::is('<engine>')`)
and, for a new engine, only say they have nothing for that game until you add
a branch:

- **Settings:** `GameServerSettings`, `games/settings.blade.php`,
- **Players:** `GamePlayers`, `games/players.blade.php`,
- **Plugins and mods:** `GamePlugins` (for Minecraft, following the variant's
  `addons`),
- suggestions of common console commands: `GameConsole::suggestions()`.

## Finally

- the package with the game into `games/catalog/`, or as a built-in one into
  `agent/internal/ops/gamepkgs/` and `Game::BUILTIN`,
- a row in the [Engines and sources](/en/games/packages#engines-and-sources)
  table of the handbook in both languages (`docs-site/games/packages.md`,
  `docs-site/en/games/packages.md`),
- game package operations: [Agent operations](/en/developers/agent-operations#game-package-operations).

Game servers always run natively (systemd, their own user, a sandbox,
limits), never in a container.

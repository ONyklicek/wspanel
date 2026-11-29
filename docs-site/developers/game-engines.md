---
description: "Přidání hry do WSPanelu: balíček v katalogu, nebo nový engine a zdroj v agentovi."
---

# Herní enginy

Hra se do WSPanelu dostane jedním ze dvou způsobů:

| Co přidáváte | Kde | Kód |
|---|---|---|
| hru nebo variantu, kterou umí existující engine a zdroj | manifest herního balíčku | žádný |
| hru, která se stahuje jinak nebo potřebuje jiné ovládání | nový engine nebo zdroj v agentovi | Go |

Formát manifestu a jeho psaní popisuje příručka v
[Herních balíčcích](/games/packages). Tady je, co potřebuje vývojář.

## Balíčky: vestavěné a z katalogu

- **Vestavěné** balíčky jsou v `agent/internal/ops/gamepkgs/*.json`
  (vložené do binárky přes `embed`) a v `Game::BUILTIN` v panelu.
- **Katalog WSPanelu** je `games/catalog/<id>.json`. Workflow `apt.yml` je
  spojí skriptem `provision/game-catalog.sh` do `catalog.json`, podepíše
  klíčem repozitáře (`catalog.json.asc`) a zveřejní na GitHub Pages
  v `games/`. Agent katalog stáhne a ověří přes `gpgv`
  (`internal/ops/gamecatalog.go`).
- `game-catalog.sh` kontroluje, že `id` odpovídá `^[a-z0-9][a-z0-9-]{1,40}$`,
  jméno souboru je `<id>.json` a balíček má aspoň jednu variantu.

Nová hra pro engine `native` se zdrojem `steamcmd` je tak jen nový soubor
v `games/catalog/`.

## Kdy je potřeba nový engine

Engine je kód, ne konfigurace: agent běží jako root a manifest nesmí nic
spouštět pod rootem. Nový engine nebo zdroj potřebuje hra, která:

- se **stahuje jinak** než stávající zdroje (nový zdroj),
- má jinou konzoli než Source RCON nebo jiný dotaz na hráče než A2S,
- potřebuje vygenerovaný konfigurační soubor nebo první svět vytvořený
  zvláštním příkazem.

## Engine v agentovi

V `agent/internal/ops/`:

1. **Engine a jeho zdroje:** jméno enginu a zdroje, které umí, do
   `gameEngines` v `gamepkgs.go`. Od té chvíle manifest s tímto enginem
   projde kontrolou.
2. **Zdroj** (nový způsob stažení) v `games.go`:
   - `fetchSourceVersions`: seznam verzí od vydavatele,
   - `resolveGameDownload`: adresa a otisk souboru (`sha256:` nebo `sha1:`).
     Stažení bez otisku od vydavatele se nepřijímá (u SteamCMD platí jeho
     vlastní kontrola).
3. **Instalace a běh** v `games.go`:
   - `placeDownload`: kam a jak se stažený soubor rozbalí (`server/`),
   - `configureGame`: port, RCON, první mapa nebo svět; při každém spuštění
     vrací port a RCON, které spravuje panel,
   - `gameExecStart`: příkazový řádek služby systemd, jen absolutní cesty,
     žádný shell. Sandbox a limity paměti a CPU doplní agent sám.
4. **Konzole a hráči:** příkazy jdou přes `rconExec` (Source RCON; jiný
   protokol = nová funkce vedle něj). `gamePlayers` vrací `online`, `max`
   a `names`. Engine, který hráče zjistit neumí, vrátí `errNoPlayerQuery`
   a server se pak považuje za připravený hned po spuštění.
5. **Zálohy:** `gameBackupExcludes` (co nezálohovat, třeba cache)
   a v `gameBackup` případné uložení světa před zálohou (Minecraft:
   `save-off` a `save-all flush`).
6. **Testy:** `gamepkgs_test.go` (manifest s novým enginem projde, chybný
   ne) a `games_test.go` (zdroj proti falešnému vydavateli, `configureGame`,
   `gameExecStart`).

## Panel

Aby hra fungovala, není v panelu potřeba nic: hry, varianty, porty i verze
bere od agenta (`App\Enums\Game`). Stav, konzole, log, zálohy, soubory a SFTP
jsou společné všem hrám.

Záložky napsané pro konkrétní hru se řídí enginem (`Game::is('<engine>')`)
a u nového enginu jen řeknou, že pro tu hru nic nemají, dokud jim nepřidáte
větev:

- **Nastavení:** `GameServerSettings`, `games/settings.blade.php`,
- **Hráči:** `GamePlayers`, `games/players.blade.php`,
- **Pluginy a módy:** `GamePlugins` (u Minecraftu podle `addons` varianty),
- návrhy častých příkazů v konzoli: `GameConsole::suggestions()`.

## Nakonec

- balíček s hrou do `games/catalog/`, nebo jako vestavěný do
  `agent/internal/ops/gamepkgs/` a `Game::BUILTIN`,
- řádek do tabulky [Enginy a zdroje](/games/packages#enginy-a-zdroje)
  v příručce v obou jazycích (`docs-site/games/packages.md`,
  `docs-site/en/games/packages.md`),
- operace herních balíčků: [Operace agenta](/developers/agent-operations#operace-hernich-balicku).

Herní servery běží vždy nativně (systemd, vlastní uživatel, sandbox, limity),
nikdy v kontejneru.

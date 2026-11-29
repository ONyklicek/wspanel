---
description: Herní balíčky ve WSPanelu – jak přidat další hru nebo variantu, formát manifestu, katalog WSPanelu, pravidla, REST API a příkazová řádka.
---

# Herní balíčky

Co mohou herní servery spustit, určují **herní balíčky**. Balíček je JSON
manifest, který buď **přidá hru** (Minecraft, Factorio, Counter-Strike 2…),
nebo **rozšíří existující hru o varianty** (Folia pro Minecraft). Formulář
nového serveru pak nabízí jeho hry, varianty a verze a panel podle něj server
stáhne, nastaví a spustí.

::: info Volitelný modul
Herní balíčky patří k modulu Herní servery. Zapnete ho v **Server → Moduly**
(viz [Herní servery](/games/overview)). Stránka **Server → Herní balíčky** je
jen pro správce.
:::

## Balíček je popis, ne program

Manifest neobsahuje žádné příkazy, které by běžely s právy správce. Jen
jmenuje mechanismy, které WSPanel sám obsahuje (**engine** – jak hru
spustit a mluvit s její konzolí, a **zdroj** – odkud a jak ověřeně stáhnout
server), a jejich parametry.

Hra s enginem `native` navíc popíše, který program ze své složky spustit
a s jakými argumenty. Ten ale běží jako uživatel hry ve stejném omezeném
prostředí jako každý herní server.

Každé pole se ověří dřív, než balíček začne platit. Neznámé pole, engine nebo
zdroj balíček odmítne.

## Odkud se balíčky berou

| Původ | Co obsahuje | Kdo ho přidá |
|---|---|---|
| **vestavěný** | Minecraft Java, Factorio | přichází s WSPanelem |
| **z katalogu WSPanelu** | Folia, Counter-Strike 2 a další | správce v panelu z podepsaného katalogu |
| **vlastní** | cokoli, co si napíšete | správce: nahrání v panelu, přes API, CLI nebo souborem na serveru |

Pořadí v tabulce je zároveň přednost: když se dva balíčky střetnou, platí
dřívější. Viz [Pravidla](#pravidla).

## Server → Herní balíčky

| Sekce | Co v ní najdete |
|---|---|
| **Nainstalované** | název, verze, původ, jakou hru balíček přidává nebo rozšiřuje, jeho varianty a kolik serverů ho používá. Balíček z katalogu a vlastní jde **Odebrat**, dokud ho žádný server nepoužívá. |
| **Balíčky, které neplatí** | soubor s chybou nebo balíček, který se střetl s jiným, i s důvodem (např. `extends minecraft-x, which no package adds`) |
| **Katalog WSPanelu** | co katalog nabízí: **Nainstalovat**, u novější verze **Aktualizovat na …**. Instaluje se jen z katalogu s platným podpisem. |
| **Nahrát vlastní balíček** | vložení manifestu (JSON). Zkontroluje se stejně jako každý jiný. |

Po instalaci nebo odebrání nabízí formulář nového serveru nové hry a
varianty hned.

## Jak přidat hru nebo variantu

### 1. Ověřte, že stačí balíček

Balíček skládá to, co WSPanel umí: enginy `minecraft`, `factorio`
a `native` a zdroje `papermc`, `mojang`, `fabric`, `forge`, `factorio`
a `steamcmd`.

| Chci přidat | Jak |
|---|---|
| Variantu Minecraftu z jiného projektu PaperMC (jako Folia) | balíček s `extends` |
| Samostatnou hru nad existujícím enginem, např. „Minecraft s módy“ s vlastním portem a víc pamětí | balíček s `game` |
| Hru, jejíž dedikovaný server je na Steamu s anonymním přihlášením (Valheim, Rust, ARK, Garry's Mod…) | balíček s enginem `native` a zdrojem `steamcmd`, viz [Běh hry](#beh-hry-game-run); hotový je Counter-Strike 2 v katalogu |
| Hru, která se stahuje jinak (web vydavatele, Steam s přihlášením) | balíček nestačí, hra potřebuje nový zdroj ve WSPanelu |
| Server z vlastního souboru nebo adresy (vlastní JAR, modpack z webu) | nejde, záměrně: stahuje se jen od vydavatele hry s ověřeným otiskem. Soubory serveru ale můžete po instalaci změnit přes **Soubory** nebo SFTP. |

Projekt PaperMC musí být herní server (`paper`, `folia`). `velocity`
a `waterfall` jsou proxy a jako herní server nepoběží.

### 2. Napište manifest

Uložte ho do souboru `<id>.json`, kde `<id>` je `id` balíčku. Příklad
samostatné hry nad enginem Minecraftu:

```json
{
  "id": "minecraft-mody",
  "name": "Minecraft s módy",
  "version": "1.0.0",
  "description": "Samostatná hra pro módované servery: víc paměti a vlastní port.",
  "game": {
    "id": "mcmody",
    "label": "Minecraft s módy",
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

Rozšíření existující hry o variantu má místo `game` pole
`"extends": "minecraft"` (příklad v [Formátu manifestu](#format-manifestu)).
`id` varianty nesmí v té hře už existovat.

::: warning Pozor
`game.id` se ukládá k serverům. Po založení prvního serveru ho neměňte.
Při změně čehokoli jiného zvyšte `version`.
:::

- `default_port` volte tak, aby se nepletl jiné hře. Jinak panel vezme
  další volný port.
- `addons` uveďte, jen když varianta pluginy nebo módy opravdu načítá. Podle
  něj se zobrazí záložka **Pluginy a módy** a hledá se v Modrinthu.

### 3. Nahrajte ho

Zvolte kteroukoli cestu; manifest se pokaždé celý zkontroluje.

- **Panel:** **Server → Herní balíčky → Nahrát vlastní balíček**, vložte
  JSON.
- **API:** `POST /api/v1/game-packages`, tělo požadavku je manifest
  (viz [REST API](#rest-api)).
- **CLI:** `wspanel game-package upload minecraft-mody.json`.
- **Soubor na serveru:** `/etc/wspanel/games.d/minecraft-mody.json`
  (vlastník root, práva 0644). Restart není potřeba. Formulář nového serveru
  ho nabídne po otevření stránky **Herní balíčky**, jinak do 10 minut.

Odmítnutý manifest panel i API vrátí s důvodem (např. `game.engine:
factorio or minecraft`). Soubor vložený ručně se ukáže mezi **Balíčky, které
neplatí**.

### 4. Vyzkoušejte ho

1. V **Server → Herní balíčky** je balíček mezi **Nainstalovanými** a u něj
   jeho hra a varianty.
2. V **Hosting → Herní servery → Nový server** vyberte novou hru a variantu.
   Seznam verzí přichází od vydavatele. Prázdný seznam znamená, že zdroj
   neodpovídá nebo pro tuto architekturu nic nemá.
3. Po instalaci přejde stav serveru přes „spouští se“ na „běží“, jakmile
   odpoví konzole. V konzoli zkuste `list`.

### 5. Sdílejte ho (volitelné)

Aby balíček mohli instalovat všichni z **Katalogu WSPanelu**, pošlete pull
request se souborem `games/catalog/<id>.json` do
[repozitáře WSPanelu](https://github.com/ONyklicek/wspanel). S nejbližším
vydáním se katalog podepíše a panel ho nabídne.

## Formát manifestu

Balíček, který rozšiřuje hru o variantu:

```json
{
  "id": "minecraft-folia",
  "name": "Folia pro Minecraft",
  "version": "1.0.0",
  "description": "Folia od PaperMC: vícevláknový server pro velké světy.",
  "extends": "minecraft",
  "flavors": [
    {
      "id": "folia",
      "label": "Folia (vícevláknový, velké servery)",
      "source": {"type": "papermc", "project": "folia"},
      "addons": {"kind": "plugins", "modrinth_loaders": ["folia"]}
    }
  ]
}
```

Balíček, který přidává hru, má místo `extends` objekt `game`:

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
    {"id": "paper", "label": "Paper (pluginy, výkon)", "source": {"type": "papermc", "project": "paper"},
     "addons": {"kind": "plugins", "modrinth_loaders": ["paper", "spigot", "bukkit"], "hangar": true}},
    {"id": "vanilla", "label": "Vanilla (oficiální server)", "source": {"type": "mojang"}}
  ]
}
```

### Balíček

| Pole | Typ | Povinné | Pravidlo |
|---|---|---|---|
| `id` | string | ano | `^[a-z0-9][a-z0-9-]{1,40}$`; jméno souboru je `<id>.json` |
| `name` | string | ano | 1–64 znaků, bez řídicích znaků a `<` `>` |
| `version` | string | ano | `1`, `1.2` nebo `1.2.3` (každá část nejvýš 4 číslice); podle ní katalog nabízí aktualizaci |
| `description` | string | ne | nejvýš 300 znaků |
| `game` | objekt | buď `game`, nebo `extends` | balíček přidává hru, viz [Hra](#hra-game) |
| `extends` | string | buď `game`, nebo `extends` | id hry, kterou rozšiřuje (`^[a-z][a-z0-9]{1,31}$`); hru musí přidávat jiný balíček |
| `flavors` | pole | ano | 1–20 variant, viz [Varianta](#varianta-flavors) |

Manifest s neznámým polem (třeba `"exec"`) nebo větší než 64 KB se odmítne.

### Hra (`game`)

| Pole | Typ | Pravidlo |
|---|---|---|
| `id` | string | `^[a-z][a-z0-9]{1,31}$`; ukládá se k serveru, neměnit |
| `label` | string | 1–64 znaků; název hry v panelu |
| `engine` | string | `minecraft`, `factorio` nebo `native`, viz [Enginy a zdroje](#enginy-a-zdroje) |
| `proto` | string | `tcp` nebo `udp`: protokol portu hry, otevírá se ve firewallu |
| `default_port` | číslo | 1024–65535; panel vezme tento port, nebo další volný z rozsahu 20000–40000 mimo 27000–27999 |
| `min_memory_mb` | číslo | 256–65536; nejmenší paměť serveru |
| `arch` | pole | `amd64` a/nebo `arm64`; na jiném procesoru se hra nenabízí (SteamCMD jen `amd64`) |
| `run` | objekt | jen a vždy s enginem `native`, viz [Běh hry](#beh-hry-game-run) |

### Varianta (`flavors[]`)

| Pole | Typ | Pravidlo |
|---|---|---|
| `id` | string | `^[a-z][a-z0-9-]{0,31}$`; v rámci hry jedinečné, i napříč balíčky |
| `label` | string | 1–64 znaků; název ve formuláři |
| `source.type` | string | zdroj serveru; musí ho umět engine hry, viz [Zdroje](#zdroje) |
| `source.project` | string | jen u `papermc`: projekt PaperMC (`paper`, `folia`), `^[a-z0-9][a-z0-9-]{0,31}$` |
| `source.app_id` | číslo | jen a vždy u `steamcmd`: aplikace dedikovaného serveru na Steamu (CS2: `730`, Valheim: `896660`) |
| `source.branch` | string | jen u `steamcmd`, volitelně: betaverze Steamu (`^[a-z0-9][a-z0-9-]{0,31}$`), jinak `public` |
| `addons` | objekt | nepovinné: pluginy nebo módy, které varianta načítá |
| `addons.kind` | string | `plugins` (složka `data/plugins`) nebo `mods` (`data/mods`) |
| `addons.modrinth_loaders` | pole | 1–10 jmen loaderů Modrinthu (`paper`, `folia`, `fabric`…); podle nich se hledá a ověřuje kompatibilita |
| `addons.hangar` | bool | hledat i v katalogu Hangar (pluginy PaperMC); jen se zdrojem `papermc` |

## Běh hry (`game.run`) {#beh-hry-game-run}

S enginem `native` balíček sám popíše, jak hru spustit. Tak přichází
Counter-Strike 2 a stejně jde přidat jiný dedikovaný server ze Steamu.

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
      {"key": "map", "label": "Mapa", "type": "text", "default": "de_dust2", "pattern": "^[a-z0-9_]{1,40}$"},
      {"key": "max_players", "label": "Počet hráčů", "type": "int", "default": "10", "min": 2, "max": 64},
      {"key": "gslt", "label": "Steam Game Server Login Token", "type": "secret", "pattern": "^[A-F0-9]{32}$"}
    ]
  }
},
"flavors": [{"id": "public", "label": "Stabilní vydání (Steam)", "source": {"type": "steamcmd", "app_id": 730}}]
```

| Pole | Pravidlo |
|---|---|
| `command` | program ve složce `server/` hry (relativní cesta, bez `..`); spouští se jako uživatel hry |
| `args` | nejvýš 64 argumentů; každý jeden řádek do 200 znaků se zástupnými hodnotami (níže). Skupina `{"when": "<volba>", "args": [...]}` se použije, jen když má volba hodnotu (u `bool` když je zapnutá) |
| `stop_signal` | `SIGINT`, `SIGTERM` (výchozí) nebo `SIGQUIT`: čím se hra zastaví, aby uložila svět |
| `console` | `{"protocol": "source-rcon", "port": "game" \| "own", "commands": [...]}`. `game`: RCON na TCP portu hry (Source, CS2); `own`: vlastní port, argumenty musí předat `{rcon_port}`. `commands` (nejvýš 12): rychlé příkazy pod konzolí. Bez `console` nemá hra v panelu konzoli, jen log |
| `query` | `a2s`: panel se ptá hry protokolem Steamu na hráče a hra je „běží“, až odpoví. Bez něj je připravená hned po spuštění |
| `disk_gb` | volné místo, které instalace potřebuje; na menším disku se instalace odmítne dřív, než se cokoli stáhne |
| `links` | soubory a složky, které hra čte ze své instalace, ale patří k jejím datům: `"cesta/v/server": "cesta/v/data"` (složka s `/` na konci). Přesunou se do `data/`, kde je zálohy uchovají a aktualizace hry je nepřepíše. Jen věci, které Steam nedodává (vlastní `server.cfg`, `addons/`) |
| `backup.exclude` | cesty v `data/`, které se nezálohují |
| `settings` | nejvýš 30 voleb, které panel ukáže v záložce **Nastavení** a dosadí do argumentů |

**Zástupné hodnoty v argumentech:**

| Hodnota | Co se dosadí |
|---|---|
| `{port}` | port hry |
| `{rcon_port}` | port RCON (s `console.port: "own"`) |
| `{rcon_password}` | náhodné heslo RCON, které nikdo nevidí |
| `{name}` | název serveru z panelu |
| `{memory_mb}` | paměť serveru v MB |
| `{setting:<klíč>}` | hodnota volby ze `settings` |

Jiné složené závorky manifest odmítne.

**Volby (`settings[]`):**

| Pole | Pravidlo |
|---|---|
| `key` | `^[a-z][a-z0-9_]{0,31}$` |
| `label`, `help` | text pro panel (nejvýš 64 / 300 znaků) |
| `type` | `text`, `int`, `bool`, `select` nebo `secret` (heslo, token: panel ho jen zapíše, nikdy nezobrazí, v auditu je skrytý) |
| `default` | výchozí hodnota (ne u `secret`); musí splnit vlastní pravidla volby |
| `required` | volba nesmí být prázdná |
| `pattern` | u `text` a `secret`: regulární výraz (syntaxe RE2), který hodnota musí splnit |
| `min`, `max` | u `int` |
| `options` | u `select`: 1–50 položek `{"value", "label"}` |

Hodnota je vždy jeden řádek bez uvozovek a zpětných lomítek (`text`
nejvýš 128 znaků). Do argumentů jde jako jeden argument, nikdy přes shell.

::: info Bezpečnost a porty
Program běží jako uživatel hry ve stejném omezeném prostředí jako každý
herní server: zapisuje jen do vlastní složky, otevře jen svůj port, má limity
paměti a procesoru. Příkazový řádek hry (heslo RCON, token) ostatní uživatelé
serveru nevidí. RCON je dostupný jen lokálně a firewall otevře jen port hry
jejím protokolem.

Herní servery dostávají porty 20000–40000 kromě 27000–27999 (RCON), proto
CS2 začíná na 28015 místo obvyklého 27015.
:::

Instalace a aktualizace běží na pozadí. SteamCMD se instaluje do složky hry
pod jejím uživatelem; z Debianu se doinstalují jen 32bitové knihovny, které
SteamCMD potřebuje. **Aktualizovat** stáhne ze Steamu jen změněné soubory.

## Enginy a zdroje

**Engine** určuje, jak WSPanel hru spustí, kde má nastavení, jak mluví s její
konzolí a jak zjistí hráče. Engine je součást WSPanelu, balíček ho jen
jmenuje.

| Engine | Co obstará | Zdroje |
|---|---|---|
| `minecraft` | Java z Debianu (21 nebo 25 podle verze), `server.properties` (port, RCON), EULA, konzole přes RCON, hráči, záloha s uložením světa, záložky **Nastavení** a **Hráči** | `papermc`, `mojang`, `fabric`, `forge` |
| `factorio` | headless server, `server-settings.json`, první mapa, konzole přes RCON, hráči, módy z mod portálu | `factorio` |
| `native` | spustí program z `game.run` s argumenty z panelu a z voleb; konzole přes Source RCON a hráči přes Steam A2S, když je hra má; formulář **Nastavení** ze `settings` | `steamcmd` |

### Zdroje

Každý zdroj stahuje jen od vydavatele hry a soubor ověřuje otiskem, který
vydavatel zveřejňuje. Soubor s jiným otiskem se odmítne.

| Zdroj | Odkud | Ověření | Verze |
|---|---|---|---|
| `papermc` | API PaperMC, nejnovější sestavení verze | SHA-256 z API | z API projektu, od Minecraftu 1.20.5 |
| `mojang` | manifest Mojangu, oficiální server | SHA-1 z manifestu | vydání (ne snapshoty), od 1.20.5 |
| `fabric` | oficiální instalátor z mavenu Fabricu, nejnovější stabilní loader | SHA-256 z mavenu | stabilní verze hry |
| `forge` | instalátor z mavenu Forge, doporučené (jinak nejnovější) sestavení | SHA-256 z mavenu | verze s buildem Forge |
| `factorio` | factorio.com, headless pro Linux | SHA-256 ze `sha256sums` | nejnovější stabilní |
| `steamcmd` | Steam přes SteamCMD, anonymní přihlášení | soubory hry ověřuje SteamCMD proti podepsaným manifestům Steamu | jen `latest`: nejnovější build větve |

Seznam verzí se drží hodinu (každý zdroj zvlášť). Zdroj, který neodpovídá,
nenabízí nic, dokud neodpoví.

## Pravidla

- **Rozšíření:** balíček s `extends` platí, jen když hru přidává jiný platný
  balíček.
- **Konflikty:** při stejném `id` balíčku, stejné hře nebo stejném `id`
  varianty ve stejné hře platí dřívější podle pořadí původů (vestavěný,
  katalog, vlastní). Nahrání přes panel nebo API takový balíček rovnou
  odmítne.
- **Engine a zdroj:** varianta musí mít zdroj, který umí engine její hry
  (Folia se zdrojem `factorio` nejde).
- **Odebrání:** vestavěný balíček odebrat nejde. Ostatní ne, dokud ho
  používá nějaký server; balíček s hrou ne, dokud ji rozšiřuje jiný balíček.
- **Aktualizace balíčku** (novější verze z katalogu, nebo nové nahrání
  vlastního se stejným `id`) nahradí manifest. Běžící servery zůstanou a nové
  nastavení použijí při příští instalaci nebo aktualizaci.
- **Zmizelý balíček:** server, jehož hru nebo variantu už žádný balíček
  nepřidává, běží dál, jen ho nejde aktualizovat ani založit znovu.

## Katalog WSPanelu a podpis

Katalog je jeden soubor se všemi manifesty, který se s každým vydáním
WSPanelu podepíše stejným klíčem jako jeho apt repozitář:

```
https://onyklicek.github.io/wspanel/games/catalog.json
https://onyklicek.github.io/wspanel/games/catalog.json.asc
```

Panel stáhne obojí a podpis ověří proti klíči WSPanelu (balíček
`wspanel-archive-keyring`). Teprve pak katalog čte. Katalog bez platného
podpisu odmítne celý. Manifest v novějším formátu, kterému vaše verze
WSPanelu nerozumí, z nabídky vypadne.

::: details Podrobnosti: vlastní adresa katalogu
Adresu katalogu a klíč lze změnit v `/etc/panel-agent/agent.json`
(`game_catalog_url`, `archive_keyring`). Hodí se pro vlastní, interně
podepsaný katalog.
:::

## REST API

Platí stejné API a tokeny jako pro zbytek panelu (viz [REST API](/reference/api)).
Herní endpointy existují jen se zapnutým modulem Herní servery, balíčky jen
pro správce. Změny potřebují token s právem zápisu.

| Metoda | Cesta | Kdo | Co dělá |
|---|---|---|---|
| GET | `/api/v1/games` | každý | hry, jejich varianty a verze, které jdou nainstalovat |
| GET | `/api/v1/game-servers` | každý (klient jen své) | herní servery |
| GET | `/api/v1/game-servers/{id}` | každý (klient jen své) | jeden server |
| GET | `/api/v1/game-packages` | správce | nainstalované balíčky a ty, které neplatí |
| GET | `/api/v1/game-packages/catalog` | správce | co nabízí katalog WSPanelu |
| POST | `/api/v1/game-packages` | správce, zápis | nahraje vlastní balíček; tělo požadavku je manifest |
| POST | `/api/v1/game-packages/{id}/install` | správce, zápis | nainstaluje nebo aktualizuje balíček z katalogu |
| DELETE | `/api/v1/game-packages/{id}` | správce, zápis | odebere balíček z katalogu nebo vlastní |

Chyby: `422` neplatný manifest nebo parametr, `409` konflikt (balíček
používají servery, varianta už existuje…), `404` neznámý balíček nebo
vypnutý modul, `502` panel se nespojil s agentem. Tělo chyby je
`{"error": "…"}` v jazyce panelu.

```sh
# hry a varianty s verzemi
curl -H "Authorization: Bearer $TOKEN" https://panel.example.com/api/v1/games

# vlastní balíček ze souboru (tělo = manifest)
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  --data-binary @minecraft-mody.json https://panel.example.com/api/v1/game-packages

# balíček z katalogu
curl -X POST -H "Authorization: Bearer $TOKEN" \
  https://panel.example.com/api/v1/game-packages/minecraft-folia/install

# odebrání
curl -X DELETE -H "Authorization: Bearer $TOKEN" \
  https://panel.example.com/api/v1/game-packages/minecraft-folia
```

::: details Podrobnosti: tvar odpovědí
Položka `GET /api/v1/game-packages`:

```json
{"id": "minecraft-folia", "name": "Folia pro Minecraft", "version": "1.0.0",
 "description": "…", "origin": "catalog", "extends": "minecraft",
 "flavors": [{"id": "folia", "label": "Folia (vícevláknový, velké servery)"}],
 "servers": [9]}
```

- `origin` je `builtin`, `catalog` nebo `local`.
- `servers` jsou id herních serverů, které balíček používají.
- U balíčku s hrou je místo `extends` uvedeno `game`, `game_label`, `engine`
  a `arch`.
- Seznam `problems` má položky `{"origin", "file", "id", "error"}`.
- Položka katalogu má navíc `installed` (nainstalovaná verze, nebo prázdný
  řetězec).

Odpověď `GET /api/v1/games`:

```json
{"data": [{
  "id": "minecraft", "name": "Minecraft Java", "engine": "minecraft", "proto": "tcp",
  "default_port": 25565, "min_memory_mb": 1024, "available": true,
  "flavors": [
    {"id": "paper", "label": "Paper (pluginy, výkon)", "package": "minecraft",
     "addons": {"kind": "plugins", "modrinth_loaders": ["paper", "spigot", "bukkit"], "hangar": true},
     "versions": ["1.21.10"]}
  ]
}]}
```
:::

## Příkazová řádka

Příkaz [`wspanel`](/reference/cli) volá stejné API:

```sh
wspanel games                                  # hry a varianty
wspanel game-servers                           # herní servery
wspanel game-packages                          # nainstalované balíčky (správce)
wspanel game-catalog                           # co nabízí katalog
wspanel game-package upload minecraft-mody.json
wspanel game-package install minecraft-folia   # z katalogu (i novější verze)
wspanel game-package remove minecraft-folia
```

S `--json` vypíše odpověď API, jak přišla.

## Související

- [Herní servery](/games/overview)
- [REST API](/reference/api)
- [Příkaz wspanel](/reference/cli)

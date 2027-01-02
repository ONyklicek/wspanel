<h1><img src="brand/github/header.svg" alt="WSPanel: hosting na vlastním serveru" width="100%"></h1>

[![Release](https://img.shields.io/github/v/release/ONyklicek/wspanel?label=release&color=0e7490)](https://github.com/ONyklicek/wspanel/releases/latest)
[![CI](https://github.com/ONyklicek/wspanel/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/ONyklicek/wspanel/actions/workflows/ci.yml)
[![MIT](https://img.shields.io/badge/licence-MIT-0e7490)](LICENSE)

**Česky** | [English](README.en.md)

WSPanel udělá z čistého Debianu hotový hosting. Jeden příkaz nainstaluje panel
na váš server a weby, deploy z Gitu, databáze, poštu, DNS i zálohy pak
spravujete v prohlížeči. Server i data zůstávají vaše.

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

Průvodce se zeptá na doménu, databáze a moduly a zbytek nastaví sám. Na první
web s HTTPS stačí asi 15 minut: [Rychlý start](https://onyklicek.github.io/wspanel/guide/quick-start).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs-site/public/screens/sites-cs-dark.webp">
  <img src="docs-site/public/screens/sites-cs-light.webp" alt="Seznam webů ve WSPanelu: Laravel, Symfony, Nuxt, Django a čisté PHP vedle sebe na jednom serveru" width="100%">
</picture>

## Proč WSPanel

**Chyba v buildu web neshodí.** Nová verze se staví vedle té běžící a web se na
ni přepne, až když je hotová. Návrat k předchozí je okamžitý, bez nového
buildu.
[Jak deploy funguje](https://onyklicek.github.io/wspanel/deploy/overview)

**Když server vypadne, druhý převezme práci.** Druhý server drží kopii webů,
databází i pošty. Se zapnutým automatickým přepnutím převezme provoz sám,
i se společnou IP adresou. [Jak zrcadlo funguje](https://onyklicek.github.io/wspanel/high-availability/mirror)

**Panel nemá práva roota.** Má je jen malý agent, který umí předem dané úkony
a každý zapíše do auditu. Každý web běží pod vlastním systémovým uživatelem.
[Bezpečnost](https://onyklicek.github.io/wspanel/server/security)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs-site/public/screens/deploy-cs-dark.webp">
  <img src="docs-site/public/screens/deploy-cs-light.webp" alt="Stránka Deploy: běžící verze, historie nasazení a log posledního z nich" width="100%">
</picture>

## Proč bez Dockeru

Weby běží přímo na Debianu. Každý má dál vlastního uživatele i verzi PHP, Node
nebo Pythonu, jen vrstva navíc odpadá.

- **Místo na disku:** weby sdílejí systém i runtimy, neleží tu stovky megabajtů
  obrazů pro každou aplikaci.
- **Jedna aktualizace:** opravu systémové knihovny nainstaluje Debian jednou pro
  všechny weby, které ji používají.
- **Méně práv:** kdo ovládá Docker, má v praxi práva roota. Agent WSPanelu umí
  jen předem dané úkony.
- **Známé nástroje:** služby řídí systemd, balíčky apt a soubory i logy webu leží
  v jeho složce.

## Co umí

| | |
|---|---|
| **[Weby](https://onyklicek.github.io/wspanel/sites/create)** | PHP a WordPress, Laravel, Symfony, Nuxt, Next.js, Django, Flask, FastAPI, každý web s vlastní verzí PHP, Node nebo Pythonu |
| **[Deploy](https://onyklicek.github.io/wspanel/deploy/overview)** | z Gitu, z GitHub Releases a z GitHub Actions, webhooky, návrat k předchozí verzi |
| **[Workery](https://onyklicek.github.io/wspanel/sites/workers)** | fronty, Horizon, Reverb, Pulse, Messenger, Celery a plánovač |
| **[Databáze](https://onyklicek.github.io/wspanel/databases/overview)** | MariaDB, PostgreSQL a MongoDB, plánované zálohy, phpMyAdmin a Adminer |
| **[Pošta](https://onyklicek.github.io/wspanel/mail/overview)** | odesílání s DKIM, SPF a DMARC, volitelně schránky s webmailem a antispamem |
| **[DNS a HTTPS](https://onyklicek.github.io/wspanel/network/dns)** | vlastní DNS server nebo Cloudflare, Let's Encrypt i vlastní autorita pro vnitřní síť |
| **[Zálohy](https://onyklicek.github.io/wspanel/server/offsite-backups)** | do S3, na FTP nebo NAS: nastavení serveru a pošta každou noc, weby a databáze podle plánu |
| **[Klienti](https://onyklicek.github.io/wspanel/clients/overview)** | balíčky s limity, každý vidí jen své weby, databáze a schránky |
| **[Dohled](https://onyklicek.github.io/wspanel/server/monitoring)** | vytížení živě i v grafech za 30 dní, zprávy e-mailem, do Slacku, Discordu, Telegramu a ntfy |
| **[Přechod odjinud](https://onyklicek.github.io/wspanel/migration/overview)** | z jiného panelu, ze zálohy cPanelu i ze serveru bez panelu |
| **[Herní servery](https://onyklicek.github.io/wspanel/games/overview)** | Minecraft, Factorio a Counter-Strike 2 jako volitelný modul |

## Kdy sáhnout po něčem jiném

- Chcete provozovat kontejnery. Aplikace tu běží přímo na Debianu.
- Máte na serveru jiný panel nebo jiný systém než Debian 13.
- Chcete z jednoho místa řídit víc nezávislých serverů. To je zatím jen
  v [plánu](ROADMAP.md).

## Instalace

Potřebujete čistý **Debian 13** (amd64 nebo arm64), 2 GB RAM, 20 GB disku
a přístup jako root. Na Windows běží ve virtuálním stroji
[Hyper-V](https://onyklicek.github.io/wspanel/installation/hyper-v).

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

Skript ověří podpis i kontrolní součet vydání a spustí průvodce. Na serveru, kde
už WSPanel je, stejný příkaz panel aktualizuje. Další cesty:
[instalace bez otázek](https://onyklicek.github.io/wspanel/installation/install#instalace-bez-otazek),
[ruční instalace z vydání](docs/technicky-prehled.md#ruční-instalace-z-vydání).

### Instalace přes apt

```sh
cd "$(mktemp -d)"
curl -fLO https://onyklicek.github.io/wspanel/apt/wspanel-archive-keyring.deb
sudo env WSPANEL_CHANNEL=stable apt install ./wspanel-archive-keyring.deb
sudo apt update && sudo apt install wspanel
sudo wspanel-install
```

Otisk klíče, kanály a aktualizace popisuje
[Instalace přes apt](https://onyklicek.github.io/wspanel/installation/apt).

## Dokumentace

- [Příručka](https://onyklicek.github.io/wspanel/) v češtině a angličtině, stejnou ukazuje i panel
- [Technický přehled](docs/technicky-prehled.md): balíčky, režimy webu, porty, struktura
- [Pro vývojáře](https://onyklicek.github.io/wspanel/developers/overview): architektura, bezpečnostní model, testování
- REST API: [popis](https://onyklicek.github.io/wspanel/reference/api) a [OpenAPI](docs/openapi.yaml)
- [Roadmapa](ROADMAP.md) a [seznam vydání](https://github.com/ONyklicek/wspanel/releases)

## Jak je repozitář uspořádaný

```
agent/      agent v Go, jediná část s právy roota
panel/      panel v Laravelu (Livewire, WireStack), běží bez práv roota
provision/  instalátor, balíčky a služby systemd pro Debian 13
docs-site/  příručka a web projektu (VitePress)
docs/       OpenAPI a technický přehled
dev/        vývojové prostředí a zkoušky celého systému
```

## Zapojte se

Chybu nebo nápad [napište do issues](https://github.com/ONyklicek/wspanel/issues). Jak projekt rozběhnout
a poslat změnu, popisuje [CONTRIBUTING.md](CONTRIBUTING.md). Pokud se vám WSPanel
hodí, dejte mu hvězdičku, ať ho najdou i ostatní.

WSPanel je svobodný software pod licencí [MIT](LICENSE).

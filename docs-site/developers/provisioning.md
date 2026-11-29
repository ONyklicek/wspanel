---
description: "Instalátor WSPanelu, release panelu, volitelné moduly, rozložení serveru a balíčky .deb."
---

# Instalátor a rozložení serveru

Všechno, co vzniká na serveru při instalaci a upgradu, je v `provision/`.
Jak instalaci spouští správce, popisuje příručka v [Instalaci](/installation/install).

## Cesty instalace

```
get.sh ──► tarball vydání (ověří SHA256SUMS + podpis) ──► wspanel/install ──► install.sh
apt    ──► wspanel + wspanel-agent (.deb) ──► wspanel-install ──────────────► install.sh
```

| Skript | Úloha |
|---|---|
| `get.sh` | jednořádková instalace: stáhne vydání, ověří kontrolní součty a podpis (od 1.7.1 povinný), rozbalí do `/var/lib/wspanel-installer/<verze>` a spustí průvodce |
| `wspanel-install.sh` | průvodce (whiptail) nebo `--yes` s přepínači; před upgradem uloží snímek pro rollback; v bundlu jako `wspanel/install` |
| `install.sh` | samotná instalace a upgrade, idempotentní |
| `panel-upgrade.sh` | upgrade spuštěný z panelu (agent ho pouští jako jednotku `wspanel-upgrade`) |
| `files/wspanel-update` | upgrade přes apt: kanál `--stable`/`--pre`, `apt-get install`, pak instalátor |

## install.sh

Podporuje jen **Debian 13 (trixie)** na amd64 a arm64, musí běžet jako root
a odmítne WSL. Každý krok je idempotentní: druhé spuštění se stejnými
přepínači nic nerozbije, a přesně tak funguje upgrade.

Pořadí kroků:

1. apt: opakování stahování, připnutí (Apache a PHP novější, než panel umí, se nikdy nenainstalují),
2. základní balíčky, PHP ze sury, databáze,
3. FrankenPHP z `pkg.henderkes.com` (připnutý otisk klíče), fnm a Node do `/opt/fnm`,
4. sysctl (`ip_unprivileged_port_start=1024`), systémoví uživatelé a adresáře, kvóty,
5. Postfix, OpenDKIM, Mailpit,
6. skripty modulů do `/usr/lib/wspanel/`, volitelné moduly,
7. agent (z `.deb` v bundlu, z apt, nebo binárka), `agent.json`, `db.conf`,
8. konfigurace hrany, `panel-web` a `panel-static`,
9. **panel** jako nový release (viz níže), phpMyAdmin a Adminer,
10. SSH, fail2ban, UFW,
11. spuštění služeb a uložení přepínačů do `/etc/wspanel/install.flags`.

Při upgradu se zachová, co server už má: databázové enginy a verze PHP
z `agent.json`, nainstalované moduly (poštovní hosting, XHProf, Redis,
PowerDNS) a přepínače z `install.flags`.

### Release panelu

```
/srv/panel/
  releases/20261129101403/   kód panelu, vendor, sestavené assety
  releases/…                 posledních 5 releasů
  current -> releases/20261129101403
  shared/.env
  shared/storage/
  shared/database.sqlite
```

Nový release: rsync kódu, odkazy na `shared/.env` a `shared/storage`,
`composer install --no-dev`, `npm ci && npm run build`, uživatelská část
příručky do `resources/docs`, `migrate --force`, `optimize` a nakonec atomické
přepnutí odkazu `current`.

## Volitelné moduly

Skripty v `provision/` se kopírují do `/usr/lib/wspanel/`. Volá je instalátor
podle přepínačů i agent, když správce modul zapne v **Server → Moduly**.

| Skript | Modul |
|---|---|
| `dns.sh install <host>` / `remove` | PowerDNS (autoritativní, zóny v SQLite) |
| `mail-hosting.sh <host>` / `--remove` | Dovecot, Rspamd, postsrsd, Roundcube |
| `clamav.sh enable` / `disable` | antivirus pro Rspamd |
| `mongodb.sh` | MongoDB z repozitáře MongoDB, jen 127.0.0.1, s autentizací |
| `valkey.sh`, `redis.sh` | binárky Valkey (Debian) a Redis 8 (`packages.redis.io`) |
| `xhprof.sh` | XHProf s XHGui |
| `quota.sh` | skupinové kvóty (ext4) |

Nový modul: skript s akcemi `install` a odebráním, příznak instalátoru,
operace agenta pro instalaci na pozadí a karta v `ModulesPage`.

## Rozložení serveru

| Cesta | Obsah |
|---|---|
| `/srv/panel/` | panel (releasy, `shared/`) |
| `/srv/sites/<doména>/` | weby (0751), smazané v `/srv/sites/.trash` |
| `/etc/panel-agent/agent.json`, `db.conf` | konfigurace agenta (0600) |
| `/etc/panel-proxy/` | Caddyfile hrany, `sites/` s bloky webů |
| `/etc/panel-web/`, `/etc/panel-static/` | panel a statické weby |
| `/etc/wspanel/` | `install.flags`, `release.conf`, poštovní hosting, háčky zrcadla |
| `/var/lib/panel-agent/` | stav agenta: weby, zrcadlo, PKI |
| `/var/lib/wspanel/rollback/`, `kit/` | snímky pro rollback (3) a sady pro něj (2) |
| `/var/log/panel-agent/` | `audit.log`, logy deployů |
| `/var/backups/wspanel/` | zálohy |
| `/opt/fnm/` | verze Node.js |

| Uživatel | Účel |
|---|---|
| `root` | `panel-agent` |
| `panel` | panel, fronta, plánovač |
| `panel-proxy`, `panel-web`, `panel-static` | hrana, server panelu, statické weby |
| `web_<doména>` | jeden web (tečky nahrazené `_`, nejvýš 32 znaků) |
| `wsc_<id>` (skupina) | klient a jeho weby |
| `dbtools`, `mailpit`, `vmail` | phpMyAdmin a Adminer, Mailpit, poštovní hosting |

| Socket | Kdo poslouchá |
|---|---|
| `/run/panel-agent.sock` | agent (0660 `root:panel`) |
| `/run/panel-web/web.sock` | server panelu |
| `/run/panel-proxy/admin.sock`, `/run/panel-web/admin.sock` | admin API Caddy |
| `/run/php/php8.4-panel.sock` | FPM pool panelu |

## Systemd jednotky

V `provision/files/`: `panel-agent`, `panel-proxy`, `panel-web`,
`panel-static`, `panel-queue`, `panel-scheduler`, `mailpit`. Jednotky webů,
workerů, herních serverů a časovačů záloh generuje agent ze šablony
`unit.service`.

## Balíčky .deb

| Balíček | Obsah | Skript |
|---|---|---|
| `wspanel-agent_<v>_<arch>.deb` | `panel-agent`, CLI `wspanel`, jednotka, logrotate, manuálové stránky; dpkg triggery restartují služby po aktualizaci FrankenPHP | `build-deb.sh` |
| `wspanel_<v>_all.deb` | bundle bez binárek v `/usr/share/wspanel`, `wspanel-install`, `wspanel-update` | `build-installer-deb.sh` |
| `wspanel-archive-keyring_<v>_all.deb` | klíč repozitáře, zdroj apt, automatické aktualizace | `build-keyring-deb.sh` |

Společné části (copyright DEP-5, changelog z commitů, manuálové stránky,
md5sums, výjimky lintianu) jsou v `deb-common.sh`. Verze `1.2.0-rc1` se
v balíčku zapisuje jako `1.2.0~rc1`.

## Bundle

`provision/bundle.sh <verze> <arch>` (nebo `make bundle`) vytvoří
`dist/wspanel-<verze>-linux-<arch>.tar.gz`:

```
wspanel/
  install          průvodce (wspanel-install.sh)
  provision/       instalátor a moduly
  panel/           kód panelu bez vendor a node_modules
  docs/            uživatelská příručka (stránky, toc.json, obrázky)
  bin/             panel-agent, wspanel, .deb agenta a klíče
  CHANGES VERSION REPO LICENSE
```

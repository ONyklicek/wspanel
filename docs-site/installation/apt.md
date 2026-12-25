---
description: Instalace WSPanelu z apt repozitáře – přidání repozitáře, ověření klíče, instalace, přechod ze serveru nainstalovaného jedním příkazem a soubory .deb.
---

# Instalace přes apt

Celý WSPanel jde nainstalovat z jeho apt repozitáře. Aktualizace pak
spravujete stejně jako ostatní balíčky systému. Výsledek je stejný jako
u [instalace jedním příkazem](/installation/install).

## Než začnete

- Server splňuje [Požadavky](/installation/requirements): čistý Debian 13,
  amd64 nebo arm64.
- Jste přihlášeni jako uživatel se `sudo` (nebo jako root, pak `sudo`
  vynechte).

## Postup

1. **Nástroje**, které minimální Debian nemusí mít:

   ```sh
   sudo apt update
   sudo apt install -y curl gnupg ca-certificates
   ```

2. **Repozitář.** Balíček `wspanel-archive-keyring` přidá klíč, zdroj apt
   i automatické opravy najednou:

   ```sh
   cd "$(mktemp -d)"
   curl -fLO https://onyklicek.github.io/wspanel/apt/wspanel-archive-keyring.deb
   sudo env WSPANEL_CHANNEL=stable apt install ./wspanel-archive-keyring.deb
   gpg --show-keys /usr/share/keyrings/wspanel-archive-keyring.asc
   ```

   Výpis musí obsahovat otisk:

   ```
   51525652EBC466696C479E9DEECED19A06101F1F
   ```

3. **Kontrola repozitáře.** Řádek `Candidate:` ukazuje verzi, která se
   nainstaluje:

   ```sh
   sudo apt update
   apt policy wspanel
   ```

4. **Instalace a průvodce** (tentýž jako u instalace jedním příkazem):

   ```sh
   sudo apt install wspanel
   sudo wspanel-install
   ```

   Bez otázek: `sudo wspanel-install --yes --panel-domain=…` se stejnými
   volbami jako v [Instalaci bez otázek](/installation/install#instalace-bez-otazek).

5. **Kontrola:**

   ```sh
   dpkg-query -W 'wspanel*'
   systemctl status panel-agent --no-pager | head -3
   ```

::: danger Nevratné
Pokud výpis v kroku 2 ukazuje jiný otisk, klíč nepatří WSPanelu. Balíček
hned odeberte (`sudo apt purge wspanel-archive-keyring`) a dál
nepokračujte.
:::

Samotné nainstalování balíčků systém ještě nenastaví. Databáze, webserver,
poštu a konfiguraci zakládá až `wspanel-install`.

## Balíčky

| Balíček | Obsah |
|---|---|
| `wspanel` | instalátor a panel, příkazy `wspanel-install` a `wspanel-update` |
| `wspanel-agent` | agent (jediná část s právy roota) a příkaz `wspanel` pro REST API |
| `wspanel-archive-keyring` | klíč a zdroj apt repozitáře WSPanelu, opravy v automatických aktualizacích |

## Přechod na apt

Server nainstalovaný jedním příkazem má repozitář už nastavený. Na správu
přes apt přejde kdykoli příkazem `sudo apt install wspanel`.

## Aktualizace

```sh
sudo wspanel-update
```

Příkaz nainstaluje nejnovější balíčky a použije stávající nastavení. Více
v [Aktualizaci panelu](/installation/updates).

## Jiné postupy

::: details Repozitář ručně, bez balíčku s klíčem
```sh
sudo install -d -m 0755 /etc/apt/keyrings
curl -fsSL https://onyklicek.github.io/wspanel/apt/wspanel-archive-keyring.asc \
  | sudo tee /etc/apt/keyrings/wspanel.asc > /dev/null
gpg --show-keys /etc/apt/keyrings/wspanel.asc      # otisk viz výše
printf '%s\n' 'Types: deb' 'URIs: https://onyklicek.github.io/wspanel/apt' \
  'Suites: stable' 'Components: main' 'Signed-By: /etc/apt/keyrings/wspanel.asc' \
  | sudo tee /etc/apt/sources.list.d/wspanel.sources > /dev/null
```

Balíček `wspanel-archive-keyring` se při `apt install wspanel` stejně
nainstaluje (`wspanel` na něm závisí) a zdroj přepne na svůj klíč.
:::

::: details Instalace ze stažených souborů .deb (bez repozitáře)
Pro konkrétní verzi nebo server, který na GitHub Pages nevidí. Soubory
jsou přiložené ke každému vydání na stránce
[Releases](https://github.com/ONyklicek/wspanel/releases).

```sh
V=1.18.0                            # verze bez „v“
ARCH=$(dpkg --print-architecture)   # amd64 nebo arm64
BASE=https://github.com/ONyklicek/wspanel/releases/download/v$V
cd "$(mktemp -d)"
curl -fLO "$BASE/wspanel_${V}_all.deb"
curl -fLO "$BASE/wspanel-agent_${V}_$ARCH.deb"
curl -fLO "$BASE/wspanel-archive-keyring_${V}_all.deb"
curl -fLO "$BASE/SHA256SUMS"
sha256sum -c SHA256SUMS --ignore-missing          # všechny tři soubory: OK
sudo apt install ./wspanel_${V}_all.deb ./wspanel-agent_${V}_$ARCH.deb \
  ./wspanel-archive-keyring_${V}_all.deb
sudo wspanel-install
```

`apt install ./soubor.deb` doinstaluje i závislosti z Debianu. Balíček
`wspanel-archive-keyring` přitom přidá apt repozitář WSPanelu kvůli
opravám. Pokud ho nechcete, podržte balíčky:
`sudo apt-mark hold 'wspanel*'`.
:::

## Související

- [Instalace](/installation/install)
- [Po instalaci](/installation/first-steps)
- [Aktualizace panelu](/installation/updates)

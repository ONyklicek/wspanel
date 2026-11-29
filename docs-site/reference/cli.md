---
description: Příkaz wspanel – instalace na Linuxu a macOS, přihlášení tokenem a běžné příkazy pro weby, deploye, databáze, poštu, DNS a herní servery.
---

# Příkaz wspanel

`wspanel` je příkazová řádka pro WSPanel. Ovládá panel přes
[REST API](/reference/api) osobním tokenem, takže funguje na serveru i na vašem
počítači a hodí se do skriptů a CI.

## Instalace

### Na serveru s WSPanelem

Příkaz je na serveru nainstalovaný spolu s panelem jako `/usr/bin/wspanel`
a aktualizuje se s ním. Nic dalšího instalovat nemusíte.

### Na jiném počítači s Linuxem

Příkaz je jeden samostatný soubor bez závislostí. Najdete ho v archivu vydání
`wspanel-<verze>-linux-<arch>.tar.gz` na stránce
[vydání](https://github.com/ONyklicek/wspanel/releases), v adresáři `bin/`:

```sh
tar -xzf wspanel-<verze>-linux-amd64.tar.gz wspanel/bin/wspanel-linux-amd64
sudo install -m 0755 wspanel/bin/wspanel-linux-amd64 /usr/local/bin/wspanel
```

Pro procesory ARM použijte archiv a soubor s `arm64`. Stejně dobře můžete
zkopírovat `/usr/bin/wspanel` ze serveru, má-li počítač stejnou architekturu.

### Na macOS

Pro macOS se příkaz sestaví ze zdrojového kódu. Potřebujete Go 1.25 nebo
novější:

```sh
git clone https://github.com/ONyklicek/wspanel.git
cd wspanel/agent
go build -trimpath -o wspanel ./cmd/wspanel
sudo install -m 0755 wspanel /usr/local/bin/wspanel
```

Ověřte instalaci:

```sh
wspanel help
```

## Přihlášení

1. V panelu vytvořte osobní token v menu účtu → **API a CLI**, viz
   [REST API → Tokeny](/reference/api#tokeny). Pro deploy a restart zvolte
   **Smí i měnit (deploy, restart)**.
2. Přihlaste se adresou panelu a tokenem:

```sh
wspanel login https://panel.example.com wspa_…
```

```
Signed in as jana@example.com (admin). Saved to /home/jana/.config/wspanel/config.json
```

Adresa panelu musí začínat `https://`. Přihlášení se uloží do souboru
`config.json` v uživatelském konfiguračním adresáři (na Linuxu
`~/.config/wspanel/`), čitelného jen pro vás.

### Přihlášení v CI a skriptech

Proměnné prostředí `WSPANEL_URL` a `WSPANEL_TOKEN` mají přednost před uloženým
přihlášením. V CI tak `wspanel login` nepotřebujete:

```sh
export WSPANEL_URL=https://panel.example.com
export WSPANEL_TOKEN=wspa_…
wspanel sites
```

## Příkazy

| Příkaz | Co dělá |
|---|---|
| `wspanel login <url> <token>` | uloží adresu panelu a token |
| `wspanel whoami` | kdo je přihlášený |
| `wspanel sites` | seznam webů |
| `wspanel site <doména>` | detail webu |
| `wspanel deploy <doména> [ref] [--wait]` | spustí deploy (tag, větev nebo commit) |
| `wspanel deploys <doména>` | historie deployů |
| `wspanel restart <doména>` | restart aplikace a jejích workerů |
| `wspanel databases` | databáze |
| `wspanel mail` | poštovní domény |
| `wspanel dns` | DNS zóny |
| `wspanel games` | hry a varianty, které herní servery umí spustit |
| `wspanel game-servers` | herní servery |
| `wspanel game-packages` | nainstalované herní balíčky (správce) |
| `wspanel game-catalog` | katalog herních balíčků WSPanelu (správce) |
| `wspanel game-package upload <manifest.json>` | nahraje vlastní herní balíček (správce) |
| `wspanel game-package install <id>` | nainstaluje nebo aktualizuje balíček z katalogu (správce) |
| `wspanel game-package remove <id>` | odebere herní balíček (správce) |
| `wspanel help` | nápověda |

Volba `--json` vypíše odpověď API tak, jak přišla, místo tabulky.

## Příklady

Seznam webů:

```sh
wspanel sites
```

```
DOMAIN        MODE     FRAMEWORK  STATUS  HEALTHY  URL
example.com   classic  laravel    active  yes      https://example.com
shop.example  worker   laravel    active  yes      https://shop.example
```

Nasazení tagu a čekání na výsledek:

```sh
wspanel deploy example.com v1.4.0 --wait
```

```
deploy started: 20261129T101500Z
deployed 20261129T101500Z
```

S `--wait` příkaz počká, až deploy skončí (nejvýš 30 minut). Když deploy
selže nebo se vrátí zpět, skončí s chybou a nenulovým návratovým kódem, takže
se hodí do skriptů. Bez `ref` se nasadí větev nastavená v **Nastavení deploye**.

Historie deployů:

```sh
wspanel deploys example.com
```

Restart aplikace po ruční změně `.env`:

```sh
wspanel restart example.com
```

Zpracování výstupu v JSON, například pomocí `jq`:

```sh
wspanel sites --json | jq -r '.data[] | select(.healthy == false) | .domain'
```

## Řešení problémů

| Hláška | Co s tím |
|---|---|
| `not signed in` | Spusťte `wspanel login`, nebo nastavte `WSPANEL_URL` a `WSPANEL_TOKEN`. |
| `the panel URL must be https://…` | Zadejte adresu panelu včetně `https://`. |
| `unauthenticated (HTTP 401)` | Token je neplatný, prošlý nebo zneplatněný. Vytvořte nový. |
| `this token is read-only (HTTP 403)` | Pro deploy a restart potřebujete token s volbou **Smí i měnit (deploy, restart)**. |
| `a deploy is already running (HTTP 409)` | Počkejte, až doběhne předchozí deploy. |
| HTTP 404 u webu | Web neexistuje, nebo k němu váš účet nemá přístup. |

## Související

- [REST API](/reference/api)
- [Jak deploy funguje](/deploy/overview)
- [Releasy a GitHub Actions](/deploy/ci)

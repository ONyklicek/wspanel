---
description: Instalace WSPanelu na Debian 13 jedním příkazem, přes apt nebo bez otázek, a volba adresy panelu.
---

# Instalace

WSPanel nainstalujete na čistý Debian 13 jedním příkazem. Průvodce se
zeptá na adresu panelu, databáze, verze PHP a moduly a pak server
nastaví celý. Instalace trvá 5 až 15 minut.

## Než začnete

- Server splňuje [Požadavky](/installation/requirements): Debian 13,
  amd64 nebo arm64, alespoň 2 GB RAM a 20 GB disku.
- Doména panelu (např. `panel.example.com`) má záznam A na server.
  Bez domény jde panel provozovat i na IP adrese, viz
  [Adresa panelu](#adresa-panelu).
- Jste přihlášeni jako root, nebo jako uživatel se `sudo`.

## Instalace jedním příkazem

Doporučený způsob. Na serveru spusťte:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

Skript `get.sh` před instalací ověří:

1. že běží jako root, na Debianu 13 a na architektuře amd64 nebo arm64,
2. že je podpis kontrolních součtů vydání (`SHA256SUMS`) od klíče WSPanelu,
3. že stažený balíček vydání odpovídá kontrolnímu součtu. Podvržený nebo
   poškozený balíček odmítne.

Pak balíček rozbalí do `/var/lib/wspanel-installer/<verze>/` a spustí
průvodce.

Na serveru, kde už WSPanel je, stejný příkaz panel aktualizuje. Viz
[Aktualizace panelu](/installation/updates).

::: details Konkrétní verze nebo testovací verze
Konkrétní verze:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo env WSPANEL_VERSION=1.18.0 bash
```

Nejnovější testovací verze (release candidate), pokud je novější než
poslední stabilní:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo env WSPANEL_VERSION=pre bash
```

Testovací verze přinášejí nové funkce dřív, ale mohou obsahovat chyby.
Na produkční server instalujte stabilní verze.
:::

::: details Prohlédnout skript před spuštěním
Kdo nechce spouštět skript přímo z internetu, stáhne ho, prohlédne
a spustí sám:

```sh
curl -fsSLO https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh
less get.sh
sudo bash get.sh
```

Původ skriptu ověří [GitHub CLI](https://cli.github.com): příkaz potvrdí,
že soubor sestavil workflow repozitáře WSPanelu na GitHubu.

```sh
gh attestation verify get.sh --repo ONyklicek/wspanel
```
:::

## Průvodce instalací

Průvodce běží v terminálu. Ovládá se šipkami, mezerníkem (výběr
v seznamu) a klávesou Enter. Postupně se zeptá:

| Otázka | Možnosti |
|---|---|
| **Kde bude panel?** | na doméně s Let's Encrypt, na IP adrese a portu, na doméně s vlastním portem, nebo ve vnitřní síti bez internetu (viz [Adresa panelu](#adresa-panelu)) |
| **Je server za NATem?** | veřejná IP adresa (průvodce ji zjistí a předvyplní) a přesměrované porty; panel podle nich navrhne DNS záznamy a ukáže správné adresy pro připojení |
| **Port SSH a přihlášení správců** | heslem i klíčem (výchozí), nebo jen klíčem; úplný zákaz přihlášení roota nabídne, jen když má klíč jiný správce se `sudo` |
| **Databázové servery** | MariaDB, PostgreSQL; další (i MongoDB) přidáte později v panelu |
| **Verze PHP** | verze s bezpečnostní podporou: 8.3, 8.4, 8.5, 8.6. Starší přidáte později v panelu |
| **Node.js** | 22, 24, 26 (pro weby v Nuxtu a Next.js) |
| **Python** | 3.11 až 3.15 (pro weby v Djangu, Flasku a FastAPI) |
| **Moduly** | klienti a balíčky, herní servery, pošta se schránkami, DNS server, profilování PHP |
| **Server pro cache, fronty a session** | Valkey, Redis 8, nebo oba (každý web si vybere) |
| **Pošta z webů** | odesílat, nebo zachytávat v Mailpitu (vývojový server) |
| **Omezit přístup k panelu?** | jen z vybraných adres nebo sítí (VPN, kancelář); weby zůstanou veřejné |
| **První správce** | jméno, e-mail a heslo (alespoň 12 znaků; prázdné se vygeneruje) |

Na konci průvodce ukáže souhrn a teprve po potvrzení začne instalovat.
Po instalaci vypíše adresu panelu a přihlašovací údaje.

::: warning Pozor
Vygenerované heslo správce se ukáže jen jednou. Uložte si ho dřív, než
okno zavřete. Změníte ho později ve svém profilu.
:::

::: tip Doporučení
Nejste si jistí volbou? Moduly, databázové servery, verze PHP, Pythonu
a Valkey nebo Redis doinstalujete kdykoli později v **Server → Moduly**
a **Server → PHP**. Server tak zůstane lehký a přidáte jen to, co
opravdu potřebujete.
:::

## Co instalace nastaví

- **Webserver** FrankenPHP (z jeho oficiálních balíčků) jako vstupní proxy
  s automatickými certifikáty, a **PHP-FPM** zvolených verzí.
- **Databázové servery** podle volby a **Valkey** nebo **Redis 8**.
- **Node.js**, **Composer** a **Git** pro buildy při deployi.
- **Poštu:** Postfix pro odchozí poštu s DKIM a Mailpit, se schránkami
  i příjem pošty, webmail a antispam.
- **phpMyAdmin a Adminer** na adrese `https://<panel>/dbtools/`.
- **SSH** s fail2ban, který blokuje opakované neúspěšné pokusy
  o přihlášení.
- **Firewall** (UFW), který povolí SSH, HTTP a HTTPS a porty zapnutých
  modulů.
- **Agenta WSPanelu** z balíčku `wspanel-agent` a **apt repozitář
  WSPanelu**, přes který chodí opravy.

## Instalace bez otázek

Pro automatizaci (Ansible, cloud-init, vlastní skripty) zadejte volby jako
parametry. Volba `--yes` vypne všechny otázky:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- --yes \
  --panel-domain=panel.example.com --acme-email=admin@example.com \
  --db=mariadb --php=8.3,8.4 --mail-hosting=yes --clients=yes \
  --admin-email=admin@example.com
```

Heslo správce se vygeneruje a vypíše na konci instalace.

| Volba | Výchozí | Význam |
|---|---|---|
| `--yes` | | nic se neptá, chybějící volby mají výchozí hodnoty |
| `--panel-domain=` | | doména panelu; povinná, pokud nezadáte `--panel-port` |
| `--panel-port=` | `443` | port panelu, např. `8443` |
| `--acme-email=` | `admin@<panel>` | e-mail pro Let's Encrypt; u panelu ve vnitřní síti není výchozí žádný |
| `--local-certs` | | certifikát panelu od vlastní certifikační autority serveru (panel ve vnitřní síti); weby mají každý své nastavení a na veřejných doménách dostanou Let's Encrypt |
| `--admin-name=`, `--admin-email=` | | první správce panelu |
| `--db=` | `none` | `mariadb`, `postgres`, `mariadb,postgres` nebo `none` |
| `--php=` | `8.4` | verze PHP-FPM, např. `8.3,8.4`; verzi bez bezpečnostní podpory nový server odmítne, přidáte ji z panelu (totéž `--node` a `--python`) |
| `--node=` | `22,24` | verze Node.js; `none` = jen pro sestavení panelu |
| `--python=` | `none` | verze Pythonu, např. `3.13` |
| `--kv=` | `valkey` | `valkey`, `redis` nebo `both` |
| `--clients=` | `no` | `yes` = klienti a balíčky |
| `--mail-hosting=` | `no` | `yes` = schránky, webmail a antispam |
| `--mail-host=` | doména panelu | jméno poštovního serveru, např. `mail.example.com` |
| `--mail=` | `send` | výchozí režim pošty webů: `send` (odesílat) nebo `capture` (Mailpit) |
| `--dns=` | `none` | `powerdns` = server je autoritativní DNS pro zóny z panelu |
| `--games=` | `no` | `yes` = herní servery |
| `--xhprof=` | `no` | `yes` = profilování PHP (XHProf + XHGui) |
| `--ssh-port=` | `22` | port SSH |
| `--ssh-password=` | `no` | `yes` = správci se přihlašují i heslem; `no` = jen klíčem |
| `--ssh-key=` | | veřejný klíč pro roota, např. `"ssh-ed25519 AAAA… popis"` |
| `--no-root-ssh` | | zakáže přihlášení roota přes SSH; odmítne se, pokud jiný správce se `sudo` nemá klíč |
| `--panel-allow=` | veřejný | panel jen z těchto adres, např. `10.8.0.0/24,203.0.113.7` |
| `--public-ipv4=`, `--public-ipv6=` | zjistí se | veřejné adresy pro navrhované DNS záznamy (server za NATem) |
| `--public-https-port=`, `--public-ssh-port=` | `443`, `22` | porty, jak je vidí internet, když je router přesměrovává na jiné |
| `--storage=` | `auto` | kam na novém serveru uložit databáze, poštu, zálohy a weby: `auto` = na disk, kde je místo, `none` = výchozí cesty, nebo přípojný bod disku, např. `/srv`; viz [Disky a úložiště](/server/storage) |
| `--takeover` | | server, kde už weby běží na Apache nebo nginx: ty běží dál, dokud je panel nepřevezme, viz [Převzetí](/migration/takeover) |
| `--takeover-ports=` | `8080,8444` | porty HTTP a HTTPS panelu do převzetí |

::: info Poznámka
U `--ssh-password=no` instalace nikdy nezamkne přístup: bez klíče si root
ponechá přihlášení heslem, pokud ho měl už před instalací.
:::

## Adresa panelu

Panel nemusí mít vlastní subdoménu:

| Varianta | Volby | Panel je na |
|---|---|---|
| vlastní subdoména | `--panel-domain=panel.example.com` | `https://panel.example.com` s Let's Encrypt |
| port domény webu | `--panel-domain=example.com --panel-port=8443` | `https://example.com:8443`; web `example.com` dál běží na 443 |
| jen IP adresa a port | `--panel-port=8443` | `https://<IP serveru>:8443` s certifikátem vlastní certifikační autority |
| vnitřní síť | `--panel-domain=panel.firma.lan --local-certs` | `https://panel.firma.lan` s certifikátem vlastní certifikační autority |

Port panelu instalace otevře ve firewallu a chrání ho, abyste se k panelu
nezablokovali.

U variant s vlastní certifikační autoritou prohlížeč certifikátu napoprvé
nedůvěřuje. Kořenový certifikát stáhněte v **Síť → SSL → Kořenový
certifikát** a jednou ho nainstalujte do počítačů, které panel a weby
otevírají. Postup pro Windows, macOS a Linux popisuje
[Certifikáty](/network/certificates).

::: warning Pozor
Prohlížeče posílají cookies podle domény, ne podle portu. Web na stejné
doméně jako panel tak dostává i přihlašovací cookie panelu. Proto na doméně
panelu smí běžet jen web správce, kterému věříte, a klient ji nezaloží ani
jako alias. Pokud hostujete cizí weby, dejte panelu vlastní subdoménu nebo
IP adresu.
:::

## Instalace přes apt

WSPanel jde nainstalovat i z jeho apt repozitáře příkazem
`sudo apt install wspanel`. Nejdřív je potřeba přidat repozitář a ověřit
jeho klíč. Celý postup popisuje stránka
[Instalace přes apt](/installation/apt).

## Další způsoby instalace

::: details Ruční instalace z archivu vydání
Archiv vydání obsahuje instalátor, panel i agenta. Stáhněte ho, ověřte
a spusťte instalátor sami:

```sh
V=1.18.0
ARCH=$(dpkg --print-architecture)
curl -fLO https://github.com/ONyklicek/wspanel/releases/download/v$V/wspanel-$V-linux-$ARCH.tar.gz
curl -fLO https://github.com/ONyklicek/wspanel/releases/download/v$V/SHA256SUMS
sha256sum -c SHA256SUMS --ignore-missing          # musí vypsat: OK
gh attestation verify wspanel-$V-linux-$ARCH.tar.gz --repo ONyklicek/wspanel   # volitelně
tar -xzf wspanel-$V-linux-$ARCH.tar.gz && cd wspanel && sudo ./install
```

`./install` přijímá stejné volby jako `get.sh`, včetně `--yes`.
:::

::: details Vydání ze soukromého repozitáře (vlastní fork)
Pro fork WSPanelu v soukromém repozitáři potřebuje `get.sh` token GitHubu.
Vytvořte token typu *fine-grained* jen pro tento repozitář s oprávněním
*Contents: Read-only* (GitHub → Settings → Developer settings → Personal
access tokens):

```sh
gh release download --repo <vlastník>/<repozitář> --pattern get.sh
sudo env WSPANEL_TOKEN=github_pat_… bash get.sh
```

Server si token nikam neukládá. Aby panel viděl nové verze soukromého
repozitáře, zapište token do `PANEL_RELEASE_TOKEN` v souboru
`/srv/panel/shared/.env`.
:::

## Obnova na nový server

Pokud server havaroval a máte jeho noční zálohu, instalátor ho obnoví na
novém čistém Debianu 13 i se všemi weby, databázemi a poštou:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo bash -s -- --restore=/root/server-20261109T021800Z.wspbak
```

Instalátor se zeptá na klíč pro obnovu. Celý postup popisuje
[Úložiště záloh](/server/offsite-backups).

## Řešení problémů

| Hlášení | Co dělat |
|---|---|
| `Debian 13 (trixie) required` | server běží na jiném systému; přeinstalujte ho na Debian 13 |
| `unsupported architecture` | WSPanel podporuje jen amd64 a arm64 |
| `… does not match the release's SHA256SUMS` | stažený soubor je poškozený nebo podvržený; spusťte příkaz znovu, a pokud chyba trvá, nahlaste ji |
| `sqv or gpgv is needed` | doinstalujte ověřovací nástroj: `sudo apt install sqv` |
| panel po instalaci nemá certifikát | doména panelu nemíří na server, nebo port 80 či 443 není z internetu dostupný; viz [Certifikáty](/network/certificates) |

Další problémy řeší [Řešení problémů](/reference/troubleshooting).

## Související

- [Požadavky](/installation/requirements)
- [Instalace přes apt](/installation/apt)
- [Po instalaci](/installation/first-steps)
- [Aktualizace panelu](/installation/updates)
- [Windows a Hyper-V](/installation/hyper-v)

---
description: Jak ve WSPanelu založit web, zvolit režim (PHP-FPM, FrankenPHP, Node, Python) a typ aplikace a jak web dál spravovat, vypnout nebo smazat.
---

# Založení webu

Web je ve WSPanelu jedna doména s vlastním systémovým uživatelem, vlastním
adresářem a vlastním procesem PHP nebo aplikace. Tato stránka popisuje, jak web
založit, co přitom panel připraví a jak web potom zapínat, vypínat, přepínat
a mazat.

## Než začnete

- **Veřejná doména musí mířit na server** (záznam A, případně AAAA). Jinak se
  pro ni nevydá certifikát Let's Encrypt. Pokud DNS spravuje panel, záznamy
  zapíše sám (viz [DNS webu](#dns-webu)).
- **`www.` je samostatná doména.** Chcete-li, aby `www.example.com` vedla na
  `example.com`, přidejte ji po založení jako přesměrovanou doménu
  ([Domény a HTTPS](/sites/domains-ssl)).
- Pro režim **Python** musí být na serveru doinstalovaný Python
  ([Node.js a Python](/sites/node-python#python-weby)).

## Založení webu

1. Otevřete **Weby → Nový web**.
2. V části **Doména** vyplňte **Doménu**, např. `example.com`, a zvolte
   **HTTPS certifikát**:
   - **Let's Encrypt (veřejná doména)**: zdarma, obnovuje se sám,
   - **Interní certifikační autorita (lokální síť)**: pro `intranet.firma.lan`
     a testy. U domén vnitřní sítě (`.lan`, `.local`, `.internal`, `.test`,
     `.localhost`…) ji panel předvyplní sám.
3. V části **Jak web poběží** zvolte **Režim** a **Typ aplikace** (viz tabulky
   níže) a podle režimu verzi PHP, Node nebo Pythonu.
4. U Laravelu a Symfony zaškrtněte **Workery**, které mají běžet od prvního
   deploye (viz [Workery při založení](#workery-pri-zalozeni)).
5. V části **Databáze** můžete rovnou **Založit databázi** (viz
   [Databáze při založení](#databaze-pri-zalozeni)).
6. V části **DNS a pošta** zvolte, kde se zapíší DNS záznamy webu (viz
   [DNS webu](#dns-webu)).
7. Správce s modulem klientů může v části **Vlastník** web rovnou přidělit
   **Klientovi**. Web se mu pak počítá do limitů balíčku
   ([Klienti a balíčky](/clients/overview)).
8. Potvrďte. Web se zakládá na pozadí a průběh vidíte živě. Pak se otevře
   **detail webu** a web už odpovídá úvodní stránkou „Web běží“ s návodem, jak
   pokračovat.

::: tip Doporučení
U nového projektu začněte v režimu **Classic (PHP-FPM)**. Do režimu
FrankenPHP přejděte, až web funguje. Chyby se tak hledají po jedné.
:::

### Režimy

| Režim | K čemu | Co potřebuje |
|---|---|---|
| **Classic (PHP-FPM)** | běžné weby, WordPress, starší aplikace | volitelná verze PHP (8.1–8.5, podle toho, co je nainstalované) |
| **Worker (FrankenPHP)** | Laravel Octane, Symfony 7.4+: aplikace zůstává v paměti mezi požadavky, odpovídá rychleji | kód musí být „worker-safe“; PHP je dané verzí FrankenPHP ([PHP](/sites/php#frankenphp)) |
| **Node SSR** | Nuxt, Next.js nebo vlastní `server.js` jako stále běžící proces | verze Node nainstalovaná na serveru |
| **Python** | Django, Flask, FastAPI nebo vlastní `app.py` | doinstalovaný Python (**Server → Moduly**) |

### Typ aplikace

Typ aplikace určuje adresáře, `.env`, nabízené workery a postup deploye.
Nabídka závisí na režimu:

| Režim | Typy aplikace |
|---|---|
| Classic (PHP-FPM) | Laravel, Symfony, **Čisté PHP (bez frameworku)** |
| Worker (FrankenPHP) | Laravel, Symfony |
| Node SSR | Nuxt, Next.js, **Node (server.js)** |
| Python | Django, Flask, FastAPI, **Python (app.py)** |

Co panel pro jednotlivé typy nastaví, popisují stránky
[Laravel, Symfony a WordPress](/sites/frameworks) a
[Node.js a Python](/sites/node-python).

### Workery při založení {#workery-pri-zalozeni}

Nabídka se ukáže jen u Laravelu a Symfony:

- **Laravel:** předvybrané jsou **Fronta** a **Plánovač**, dál Horizon, Reverb,
  Pulse a Inertia SSR. Horizon frontu nahrazuje, obojí najednou vybrat nejde.
- **Symfony:** předvybrané jsou Messenger a **Plánovač**.

Horizon a Pulse s ingestem z Redisu webu rovnou zapnou Valkey. Workery se
spustí až po prvním deployi. Další přidáte kdykoli (**Další → Přidat worker**,
viz [Procesy a workery](/sites/workers)).

### Databáze při založení {#databaze-pri-zalozeni}

Část **Databáze** se ukáže, jen když je na serveru databázový server.

1. Zaškrtněte **Založit databázi**.
2. Zvolte **Engine** (MariaDB, PostgreSQL…).
3. Vyplňte **Název databáze (i uživatel)**, nebo pole nechte prázdné: název se
   odvodí z domény (`shop.example.com` → `shop_example_com`).

Host, jméno a heslo zapíše server rovnou do `.env` webu a heslo se nikde
nezobrazuje. Když se databázi nepodaří založit (třeba kvůli limitu balíčku),
web se i tak založí a panel napíše proč. Další databáze přidáte kdykoli
(**Další → Nová databáze**, viz [Databáze](/databases/overview)).

## DNS webu {#dns-webu}

### Při založení

| Volba | Co se stane |
|---|---|
| **Do zóny …** | Panel už spravuje zónu, pod kterou doména patří (pro `shop.example.com` třeba `example.com`). Doplní do ní záznamy webu, které chybí; existující nemění. Je předvybraná, když taková zóna je. |
| **Nová zóna na tomto serveru (PowerDNS)** | Založí zónu (výchozí je doména bez `www.`) a zapíše do ní záznamy. U registrátora pak nastavte nameservery, které panel ukáže. |
| **Nová zóna v Cloudflare** | Zapíše záznamy přes API do zóny, kterou v Cloudflare už máte. Potřebuje **Cloudflare API token** s oprávněním „Edit zone DNS“. |
| **DNS spravuji jinde (u registrátora)** | Nic se nezapisuje. Co nastavit, ukáže záložka **DNS** webu. |

S poštovním modulem je tu i **Pošta pro doménu (schránky)**: založí poštovní
doménu a do DNS přidá MX, SPF, DKIM, DMARC a záznamy pro webmail a nastavení
poštovních programů ([Schránky a webmail](/mail/mailboxes)).

Když se DNS nepovede (např. neplatný token Cloudflare), web se i tak založí
a panel napíše, co dokončit v záložce DNS.

### Záložka DNS

Záložka **DNS** u webu ukazuje, co web v DNS potřebuje:

- A/AAAA pro doménu webu a jeho další domény (aliasy a přesměrování),
- CAA, SPF a DMARC domény (a DKIM, je-li klíč),
- s poštou MX, SRV a `webmail.`, `autoconfig.`, `autodiscover.`.

U zón spravovaných panelem je u každého záznamu stav **je / chybí / jiná
hodnota** a zda adresa webu ve veřejném DNS míří na tento server. Tlačítko
**Doplnit chybějící** zapíše, co v zóně chybí; záznam s jinou hodnotou panel
nepřepíše, jen ho ukáže. Bez spravované zóny tlačítko **Spravovat DNS
v panelu** založí zónu na tomto serveru (nebo připojí Cloudflare) a záznamy
doplní.

Když DNS spravujete u registrátora, záložka ukáže tabulku tak, jak ji chtějí
jeho formuláře: **Název** vůči doméně (`@`, `www`, `_dmarc`…) i celý, u MX
a SRV zvlášť prioritu (u SRV i váhu a port), **Hodnotu** bez uvozovek a stav
podle veřejného DNS. Každou položku jde zkopírovat. Domény vnitřní sítě
(`.test`, `.lan`…) se veřejně neověřují.

Podrobně o zónách: [DNS](/network/dns).

Kam mají domény webu mířit, určíte tlačítkem **Veřejná adresa**:

- **Adresa serveru** (výchozí): veřejná adresa z nastavení serveru.
- **Vlastní adresa**: web má jinou IP, třeba druhé připojení, jiný router nebo
  load balancer.
- **Nehlídat**: web je za CDN nebo jeho DNS spravuje někdo jiný. Panel záznamy
  A a AAAA nenavrhuje ani nekontroluje.

Volba mění jen to, co panel v DNS navrhuje a kontroluje. Záznamy, které už
v zóně jsou, ani samotný web nemění.

## Co panel při založení připraví

- systémového uživatele `web_<doména>` (bez přihlášení, dokud nezapnete SSH
  nebo SFTP),
- adresář `/srv/sites/<doména>` (struktura níže),
- PHP-FPM pool nebo proces aplikace pod tímto uživatelem,
- certifikát pro doménu (Let's Encrypt nebo z interní CA),
- SMTP přihlášení, kterým web odesílá poštu ([Odesílání z webů](/mail/sending)).

## Struktura adresáře

```
/srv/sites/example.com/
  current -> releases/<release>   # běžící verze (deploy ji přepíná atomicky)
  public_html -> current/public   # jen u Čistého PHP: sem nahrávejte přes SFTP
  releases/
    initial/public/index.php      # úvodní stránka do prvního deploye nebo nahrání
    20261107T140000Z/             # releasy z deployů
  shared/
    .env                          # Laravel, Čisté PHP, Node, Python (Symfony: .env.local)
    storage/                      # Laravel: nahrané soubory, cache, logy
    var/log/                      # Symfony: logy
  logs/php-error.log              # chyby PHP
  tmp/                            # dočasné soubory, sessions
```

- Kořen webu je `current/public/`, u Node a Python webů `current/`. Soubory
  mimo `public/` nejsou z webu přístupné.
- Data a `.env` patří do `shared/`, platí pro všechny releasy. Ruční úpravy
  v `current` přepíše příští deploy novým releasem.
- Soubory můžete kdykoli upravit přes SFTP nebo SSH, panel je nezamyká
  ([Soubory, SSH a SFTP](/sites/files)). S produkční OPcache se změna PHP
  souboru projeví po restartu webu.

## Detail webu

Klik na web v seznamu **Weby** otevře jeho **Přehled**:

- **Web:** adresa, stav (**Běží** / **Neodpovídá** / **Vypnutý**), na čem
  web běží, typ aplikace, systémový uživatel, adresář a kořen webu,
- **Přístup a služby:** připojení přes SFTP/SSH, databáze, Valkey, pošta, DNS
  a poslední deploy,
- **Procesy a workery:** živý stav procesu aplikace a workerů
  ([Procesy a workery](/sites/workers)),
- **Logy:** chyby PHP, log aplikace (`laravel.log`, `prod.log`) a výstup
  procesu aplikace.

V hlavičce jsou akce **Otevřít web**, **Přístupové údaje**, **Deploy**
a menu **Další** (restart, **Ověřit odezvu**, **Nová databáze**,
**Přidat worker** a další).

Záložky webu:

| Záložka | Co v ní je |
|---|---|
| **Deploy** | nasazení z Gitu nebo CI, historie, rollback ([Jak deploy funguje](/deploy/overview)) |
| **Prostředí** | proměnné a tajné hodnoty `.env` ([Proměnné prostředí](/sites/environment)) |
| **Konzole** | příkazy v aktuálním releasu ([Další nástroje webu](/sites/tools)) |
| **Soubory** | správce souborů a editor ([Soubory, SSH a SFTP](/sites/files)) |
| **Valkey** | prohlížeč klíčů, jen se zapnutým Valkey ([Valkey a Redis](/sites/valkey)) |
| **Zálohy** | zálohy a obnova webu ([Zálohy a obnova](/sites/backups)) |
| **Pošta**, **DNS** | pošta domény a záznamy v DNS |
| **Návštěvnost** | požadavky, chyby a dostupnost ([Další nástroje webu](/sites/tools)) |
| **Nastavení** | vše, co je u webu nastavené, po oblastech |

**Nastavení** je rozdělené na oblasti **Domény a HTTPS**, **Přístup**,
**Běh a PHP**, **Pravidla webserveru**, **Výkon a ladění**, **Staging
a přesun**, **Vlastník** a **Nebezpečná zóna**. U každé oblasti je tlačítko,
které otevře její úpravu. Každá úprava má vlastní adresu
(např. `…/settings?action=tls`), takže na ni jde poslat odkaz.

## Zapnutí, vypnutí a restart

**Vypnout web** (**Nastavení → Nebezpečná zóna**):

- návštěvníci uvidí stránku „Web je dočasně vypnutý“ (HTTP 503),
- zastaví se proces aplikace, workery i naplánované úlohy a po restartu
  serveru se samy nespustí,
- soubory, databáze ani nastavení se nemění,
- deploy je u vypnutého webu zakázaný.

**Zapnout web** vrátí vše do původního stavu. Workery se spustí, pokud je
aplikace nasazená.

**Restartovat** (**Další → Restartovat**):

- **Classic:** PHP procesy webu dokončí rozdělané požadavky a nahradí je nové,
  OPcache webu se vyprázdní. Bez výpadku a bez vlivu na ostatní weby.
- **Worker, Node a Python:** nový proces naběhne vedle starého a převezme
  nové požadavky, až když odpovídá; starý doběhne. Bez výpadku.
- Volba **Restartovat i workery (fronty, Horizon, Reverb…)** restartuje
  i workery. Hodí se po změně `.env`.

## Změna režimu a verze

Obojí najdete v **Nastavení → Běh a PHP**.

- **Režim** (např. Classic → Worker): nový backend naběhne vedle starého
  a proxy se přepne, až je připravený. Když něco selže, web běží dál jako dřív.
  Workery se přenastaví na nové prostředí; ty, které nový typ nepodporuje, se
  odeberou.
- **Verze:**
  - **PHP** (Classic): nový FPM pool naběhne vedle starého, bez výpadku,
  - **Node:** proces se restartuje s novou verzí (krátký výpadek),
  - **Python:** platí od příštího deploye, protože virtualenv releasu je
    postavený pro konkrétní verzi,
  - ve **Worker** režimu verzi PHP zvolit nejde, je daná verzí FrankenPHP.

## Smazání webu

1. Otevřete **Nastavení → Nebezpečná zóna → Smazat web**.
2. Pro potvrzení napište doménu.

Odstraní se konfigurace proxy, procesy, workery a naplánované úlohy, systémový
uživatel a SMTP přihlášení.

::: danger Nevratné
Smazání webu nejde vrátit zpět v panelu. Soubory se přesunou do koše na
serveru (`/srv/sites/.trash/`, přístupný jen pro roota), odkud je obnoví jen
správce serveru ručně.
:::

::: info Poznámka
Databáze webu zůstávají, smažte je zvlášť v **Databáze**. Zálohy webu také
zůstávají, smaže se jen jejich plán.
:::

## Související

- [Domény a HTTPS](/sites/domains-ssl)
- [Laravel, Symfony a WordPress](/sites/frameworks)
- [Jak deploy funguje](/deploy/overview)
- [Soubory, SSH a SFTP](/sites/files)

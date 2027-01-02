---
description: Nastavení PHP pro jednotlivé weby, verze PHP a rozšíření na serveru a režim FrankenPHP worker ve WSPanelu.
---

# PHP

PHP weby běží buď v režimu **Classic (PHP-FPM)**, kde má každý web vlastní
pool PHP-FPM ve zvolené verzi, nebo v režimu **Worker (FrankenPHP)**, kde
aplikace zůstává v paměti mezi požadavky. Tato stránka popisuje nastavení PHP
u webu, správu verzí a rozšíření na serveru a práci s FrankenPHP.

## Nastavení PHP u webu

1. Na detailu webu otevřete **Nastavení → Běh a PHP → PHP nastavení** (nebo
   **Další → PHP nastavení**).
2. Vyplňte jen hodnoty, které chcete změnit. Prázdné pole znamená výchozí
   hodnotu z tabulky.
3. Uložte.

| Nastavení | Výchozí | Příklad | Poznámka |
|---|---|---|---|
| `memory_limit` | `256M` | `512M` | 16M–8G, `-1` = bez limitu |
| `upload_max_filesize` | `64M` | `256M` | největší nahrávaný soubor |
| `post_max_size` | `72M` | `260M` | celý požadavek; nastavte aspoň jako `upload_max_filesize` |
| `max_execution_time` | `30` | `120` | sekundy |
| `max_input_time` | `60` | `120` | sekundy |
| `max_input_vars` | `5000` | `10000` | velké formuláře (WooCommerce, Shopware…) |
| `session.gc_maxlifetime` | `1440` | `7200` | životnost session v sekundách |
| `date.timezone` | `UTC` | `Europe/Prague` | výběr ze seznamu |
| `display_errors` | vypnuto | | na produkci nechte vypnuté, chyby jsou v logu webu |
| `error_reporting` | produkční | | produkční (bez deprecated), vše (`E_ALL`), jen fatální chyby |
| `allow_url_fopen` | zapnuto | | otevírání URL jako souborů |
| `short_open_tag` | vypnuto | | krátké značky `<?` |

Jak se hodnoty použijí:

- **Classic:** zapíšou se do PHP-FPM poolu webu a PHP se plynule znovu načte,
  bez výpadku. Aplikace je může dál měnit přes `ini_set()`. Neplatná
  konfigurace se nepoužije a platí dál předchozí.
- **Worker:** zapíšou se do konfigurace FrankenPHP webu a aplikace se
  restartuje (pár sekund výpadek).

### Jen v režimu Worker

| Nastavení | Výchozí | Poznámka |
|---|---|---|
| **Počet workerů FrankenPHP** | podle počtu CPU (2–8) | víc workerů = víc souběžných požadavků i víc paměti |
| **Recyklovat worker po N požadavcích** | `500` | chrání před únikem paměti; `0` = nikdy |

## Co PHP webu nesmí

Kvůli oddělení webů na jednom serveru platí pro každý web:

- PHP vidí jen adresář svého webu (`open_basedir`), dočasné soubory a session
  má v `tmp/` webu.
- Funkce pro spouštění příkazů (`exec`, `shell_exec`, `system`, `popen`…)
  jsou zakázané. Pluginy a knihovny, které je vyžadují, nebudou fungovat.
  Povolená je `proc_open`, kterou potřebuje Laravel a Symfony (`Process`).
  Spuštěný proces běží pod uživatelem webu a `open_basedir` pro něj neplatí.
- Chyby PHP se zapisují do `logs/php-error.log` webu, ne do stránky.

Podrobnosti o izolaci: [Bezpečnost](/server/security).

::: info Poznámka
OPcache v produkčním nastavení nekontroluje změny souborů. Když PHP soubor
upravíte ručně přes SFTP nebo ve Správci souborů, změna se projeví po
**Restartovat**. Deploy restartuje sám.
:::

## Počet PHP procesů {#pocet-php-procesu}

Jeden proces PHP-FPM zpracovává jeden požadavek, další čekají ve frontě. Web
v režimu Classic má nejvýš 10 procesů, nebo tolik, kolik dává balíček klienta.
Jiný počet nastavíte u webu v **Nastavení → Běh a PHP → PHP procesy → Počet**
(1 až 200, prázdné pole = výchozí).

- Klient může nastavit nejvýš tolik, kolik dovolí jeho balíček
  ([Klienti a balíčky](/clients/overview)). Když se limit balíčku sníží, sníží
  se i web; vlastní číslo webu se vrátí, až ho balíček zase dovolí.
- Procesy vznikají, až když jsou potřeba, a po dvou minutách bez práce končí.
  Vyšší limit proto sám o sobě paměť nezabere.
- Správce panel upozorní, když by se procesy všech webů najednou nevešly do
  paměti serveru. Počítá 64 MB na proces, skutečná spotřeba závisí na aplikaci.

Jestli web na limit naráží, ukazuje [Diagnostika](/sites/tools). V režimu
Worker určuje souběh **Počet workerů FrankenPHP** v **PHP nastavení**.

## Verze PHP webu

Web v režimu Classic přepnete na jinou verzi v **Nastavení → Běh a PHP →
Verze**. Nový pool PHP-FPM naběhne vedle starého a web se na něj přepne, bez
výpadku. Nabízejí se verze nainstalované na serveru.

## Verze PHP a rozšíření na serveru

Stránka **Server → PHP** ukazuje nainstalované verze PHP-FPM, které weby je
používají, jejich rozšíření a verzi označenou jako výchozí pro nové weby.

- **Doinstalovat verzi PHP:** doinstaluje verzi 7.4 až 8.6 s obvyklou sadou
  rozšíření (intl, mbstring, xml, curl, zip, gd, redis…) včetně ovladačů
  databází. Weby ji pak zvolí v **Nastavení → Běh a PHP → Verze**.
- **Verze označené EOL** už nedostávají bezpečnostní opravy a nemusí být
  bezpečné. Použijte je jen pro aplikaci, která na novější verzi neběží, a web
  převeďte, jakmile to půjde (**Převést weby**). Na PHP 7.4 nejdou zapnout
  profilování, trasování ani XHProf; pro PHP 7.4 a 8.0 panel sám stáhne
  oficiální Composer, protože ten z Debianu na nich neběží.
- **Přidat rozšíření:** nainstaluje balíčky `php8.x-…` z repozitáře
  packages.sury.org (např. imagick, mongodb, amqp, xdebug) najednou pro
  všechny zaškrtnuté verze PHP a plynule znovu načte PHP-FPM. Výběr usnadní
  **sady**: Laravel, Symfony, WordPress, Obrázky, Cache, Microsoft SQL Server,
  MongoDB, RabbitMQ a Ladění. Co verze už má, nebo co pro ni repozitář
  nevydává, se přeskočí.
- **Odebrat rozšíření:** odebere ho pro celou verzi PHP.

### Rozšíření pro jednotlivé weby

Stejně jako PHP selektory profesionálních hostingů má každá verze PHP **základní sadu** pro všechny weby: intl, mbstring, xml, curl, zip, gd, bcmath, ovladače databází, redis, apcu a OPcache, a s nimi vše, co je součástí PHP (ctype, dom, exif, fileinfo, iconv, openssl, sockets, sodium, tokenizer…, na příkazové řádce i pcntl). Je v ní všechno, co vyžadují Laravel, Symfony, Horizon a Filament; stejně tak v režimu Worker (FrankenPHP). Nový web proto nic doinstalovat nemusí. Ostatní rozšíření si web zapíná sám:

- **Nastavení webu → Běh a PHP → Rozšíření PHP:** zaškrtnutá rozšíření načte jen tento web. Platí v jeho PHP-FPM i v PHP na příkazové řádce, tedy pro deploy, SSH, workery a naplánované úlohy. Co server ještě nemá, panel nainstaluje a ostatním webům nechá vypnuté.
- **Server → PHP → Rozsah rozšíření:** správce může nainstalované rozšíření zapnout pro všechny weby dané verze, nebo ho nechat jen webům, které si ho zapnou. U rozšíření je to vidět na štítku „vybrané weby“.
- **Hromadná instalace** (Server → PHP → Přidat rozšíření) se ptá, jestli rozšíření zapnout pro všechny weby, nebo je jen nabídnout.

Xdebug a OPcache se načítají při startu PHP. Pro jeden web proto nejdou zapnout v jeho poolu, ale vlastní instancí PHP-FPM (viz Izolovaný web a [Diagnostika](/sites/tools#diagnostika)).

### Izolovaný web

**Nastavení webu → Běh a PHP → Izolace** spustí web ve vlastním PHP-FPM:

- vlastní procesy a vlastní OPcache, nic sdíleného s ostatními weby na stejné verzi PHP;
- limity paměti a procesoru z balíčku klienta (**Paměť PHP izolovaného webu**, **Procesor PHP izolovaného webu**), uplatněné přes systemd;
- změna balíčku nebo přesun webu k jinému klientovi limity hned upraví.

Izolace stojí trochu víc paměti, protože web má vlastní hlavní proces a vlastní OPcache. Hodí se pro velké nebo citlivé weby a pro klienty, kteří nesmí ovlivnit ostatní.

### Rozšíření doinstalovaná automaticky

Nic z toho se nemusí dělat ručně:

- **Při deployi:** před `composer install` panel přečte požadavky `ext-*`
  z `composer.json` a `composer.lock`. Rozšíření, která webu chybí, mu zapne
  (jen jemu, viz výše) a zapíše do logu deploye. Vypíná se v **Deploy → Nastavení →
  Doinstalovat rozšíření PHP**.
- **Při změně verze PHP** (u webu i hromadně přes **Převést weby**): cílová
  verze dostane rozšíření, která web potřebuje. Jde o požadavky z composeru,
  a pokud web composer nemá, o rozšíření, která měla jeho dosavadní verze.

Automaticky se nikdy neinstalují ladicí a profilovací rozšíření (Xdebug, PCOV,
XHProf…), Swoole ani ovladače MSSQL. Ty přidává jen správce. Deploy je
v logu jen vypíše.

### Microsoft SQL Server (MSSQL)

Weby se mohou připojit k SQL Serveru, který běží jinde (Windows Server,
Azure SQL). Sám SQL Server se na server panelu neinstaluje.

1. V **Server → PHP → Přidat rozšíření** zvolte sadu **Microsoft SQL Server**
   (`sqlsrv`, `pdo-sqlsrv`).
2. Přijměte licenci ovladače Microsoft ODBC Driver for SQL Server. Panel
   přidá repozitář Microsoftu (jen pro `msodbcsql18` a `mssql-tools18`)
   a rozšíření nainstaluje.
3. Tlačítkem **Otestovat MSSQL** ověříte, že se server připojí a přihlásí.
   U serveru s certifikátem podepsaným sám sebou zapněte **Důvěřovat
   certifikátu** a v aplikaci nastavte `TrustServerCertificate=1`.

V Laravelu pak stačí `DB_CONNECTION=sqlsrv` s údaji serveru v `.env`.

::: warning Pozor
Odebrané rozšíření přestane fungovat **všem** webům na dané verzi PHP. Než ho
odeberete, podívejte se, které weby verzi používají.
:::

## FrankenPHP {#frankenphp}

Režim **Worker (FrankenPHP)** drží aplikaci v paměti mezi požadavky.
Aplikace nestartuje u každého požadavku znovu, a proto odpovídá rychleji
(typicky jednotky až desítky milisekund místo desítek až stovek).

### Co aplikace potřebuje

- **Laravel:** balíček Octane a soubor `public/frankenphp-worker.php`:

  ```sh
  composer require laravel/octane
  php artisan octane:install --server=frankenphp
  ```

  Bez `public/frankenphp-worker.php` web v režimu Worker nepoběží.
- **Symfony:** verze 7.4 nebo novější s komponentou Runtime
  (`vendor/autoload_runtime.php`).
- **Worker-safe kód:** žádný stav ve statických proměnných ani singletonech,
  který by se přenášel mezi požadavky. U Laravelu viz dokumentace Octane.

### Přechod na FrankenPHP

1. Do repozitáře přidejte Octane (Laravel) a nasaďte release ještě v režimu
   Classic. Nic se tím nezmění.
2. Otevřete **Nastavení → Běh a PHP → Režim** a zvolte **Worker
   (FrankenPHP)**. Nový backend se připraví vedle starého a proxy se přepne,
   až je hotový.
3. Další releasy nasazujte jako obvykle. Po deployi panel workery FrankenPHP
   vymění bez výpadku.

### Co se v režimu Worker mění

- Web obsluhuje FrankenPHP s PHP, které má zabudované. Verze je vidět na
  **Server → PHP** a při volbě režimu. Jiná minor verze než systémové PHP je
  normální a verzi u webu zvolit nejde.
- FrankenPHP má pevnou sadu rozšíření, kterou vypíše **Server → PHP**.
  Rozšíření z části PHP-FPM se ho netýkají. Novou verzi FrankenPHP
  nainstalujete v **Server → Služby**.
- Příkaz `php` v SSH a v krocích deploye je PHP z FrankenPHP.
- **Workery webu** (fronty, Horizon, plánovač, Reverb) dál běží na
  systémovém PHP CLI: ve verzi webu, jinak v nejnovější nainstalované. CLI
  zabudované ve FrankenPHP neumí spolehlivě obsloužit signály a workery by se
  při deployi nezastavily čistě. Rozšíření, která workery potřebují, proto
  musí být i v systémovém PHP.
- Profilování XHProf v režimu Worker nejde.

## Řešení problémů

- **Web v režimu Worker vrací 502:** chybí `public/frankenphp-worker.php` nebo
  balíček Octane. Doplňte je a nasaďte znovu.
- **Změna v PHP souboru se neprojevila:** restartujte web (OPcache).
- **Aplikace hlásí chybějící rozšíření:** doinstalujte ho v **Server → PHP**
  pro verzi, na které web běží. V režimu Worker zkontrolujte seznam
  rozšíření FrankenPHP.
- **Plugin hlásí zakázanou funkci `exec`:** funkce pro spouštění příkazů jsou
  zakázané záměrně; plugin na WSPanelu nepoběží.

## Související

- [Založení webu](/sites/create)
- [Laravel, Symfony a WordPress](/sites/frameworks)
- [Procesy a workery](/sites/workers)
- [Systém, balíčky a moduly](/server/system)

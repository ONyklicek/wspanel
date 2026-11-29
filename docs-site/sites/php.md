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
   hodnotu PHP.
3. Uložte.

| Nastavení | Výchozí | Příklad | Poznámka |
|---|---|---|---|
| `memory_limit` | `256M` | `512M` | 16M–8G, `-1` = bez limitu |
| `upload_max_filesize` | `2M` | `64M` | největší nahrávaný soubor |
| `post_max_size` | `8M` | `64M` | celý požadavek; nastavte aspoň jako `upload_max_filesize` |
| `max_execution_time` | `30` | `120` | sekundy |
| `max_input_time` | `60` | `120` | sekundy |
| `max_input_vars` | `1000` | `5000` | velké formuláře (WooCommerce, Shopware…) |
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
- Funkce pro spouštění příkazů (`exec`, `shell_exec`, `system`, `proc_open`…)
  jsou zakázané. Pluginy a knihovny, které je vyžadují, nebudou fungovat.
- Chyby PHP se zapisují do `logs/php-error.log` webu, ne do stránky.

Podrobnosti o izolaci: [Bezpečnost](/server/security).

::: info Poznámka
OPcache v produkčním nastavení nekontroluje změny souborů. Když PHP soubor
upravíte ručně přes SFTP nebo ve Správci souborů, změna se projeví po
**Restartovat**. Deploy restartuje sám.
:::

U klientů omezuje balíček počet souběžných PHP procesů na web
([Klienti a balíčky](/clients/overview)). Bez balíčku má web až 10 procesů
PHP-FPM, které vznikají podle potřeby.

## Verze PHP webu

Web v režimu Classic přepnete na jinou verzi v **Nastavení → Běh a PHP →
Verze**. Nový pool PHP-FPM naběhne vedle starého a web se na něj přepne, bez
výpadku. Nabízejí se verze nainstalované na serveru.

## Verze PHP a rozšíření na serveru

Stránka **Server → PHP** ukazuje nainstalované verze PHP-FPM, které weby je
používají, jejich rozšíření a verzi označenou jako výchozí pro nové weby.

- **Doinstalovat verzi PHP:** doinstaluje verzi 8.1–8.5 s obvyklou sadou
  rozšíření (intl, mbstring, xml, curl, zip, gd, redis…) včetně ovladačů
  databází. Weby ji pak zvolí v **Nastavení → Běh a PHP → Verze**.
- **Přidat rozšíření:** nainstaluje balíček `php8.x-…` z repozitáře
  packages.sury.org (např. imagick, swoole, mongodb, xdebug) a plynule znovu
  načte PHP-FPM.
- **Odebrat rozšíření:** odebere ho pro celou verzi PHP.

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

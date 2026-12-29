---
description: Tisk z webů přes CUPS ve WSPanelu – tiskárny bez ovladačů, vyhledání v síti, přidělení tiskáren webům, fronta úloh a sdílení do kancelářské sítě.
---

# Tisk (CUPS)

Weby na serveru můžou tisknout: faktury, štítky, dodací listy, účtenky.
Tiskárny spravuje správce v **Server → Tisk**, každému webu přidělí ty, na
které smí tisknout. Tiskárny jde sdílet i počítačům v kancelářské síti.

::: info Poznámka
Tisk je volitelný modul. Správce ho nainstaluje v **Server → Moduly**
(**Tisk (CUPS)**). Nainstaluje se tiskový server CUPS z balíčků Debianu,
bez ovladačů. Odinstalovat jde, jen když žádný web nemá přidělenou tiskárnu.
:::

## Přidání tiskárny

Na stránce **Server → Tisk** jsou dvě cesty:

- **Vyhledat tiskárny** najde tiskárny v síti (Bonjour/DNS-SD, SNMP) a na
  USB. Hledání běží na pozadí asi půl minuty; u nalezené tiskárny stačí
  **Přidat**, adresa se vyplní sama.
- **Přidat tiskárnu** podle adresy, například `ipp://192.168.1.20/ipp/print`
  (IPP), `socket://192.168.1.20:9100` (starší síťové tiskárny) nebo
  `lpd://192.168.1.20/queue`.

Server najde tiskárny jen v síti, ve které je. Tiskárnu v jiné síti (třeba
v kanceláři, když server běží v datacentru a vidí ji přes VPN) přidejte
podle IP adresy.

Ovladač vyberete ze tří možností:

| Volba | Kdy |
|---|---|
| **Bez ovladače (IPP Everywhere)** | Doporučeno. Skoro všechny síťové tiskárny z posledních let (AirPrint, Mopria). Panel se tiskárny při přidání sám zeptá, co umí, takže musí být zapnutá. |
| **Raw** | Štítkové tiskárny (Zebra ZPL, EPL) a pokladní tiskárny: aplikace posílá data přímo pro tiskárnu a CUPS je nemění. |
| **Ovladač ze seznamu** | Starší tiskárny. Chybí-li ovladač, doinstalujte balík ovladačů v sekci **Ovladače** (Gutenprint, HP, Brother, Epson, Samsung, Brother P-touch, virtuální PDF tiskárna a další). |

## Tiskárny webu

V nastavení webu (**Nastavení → Výkon a ladění → Tisk**) zaškrtnete
tiskárny, na které web smí tisknout, a vyberete výchozí. Panel pak:

- dovolí v CUPS tisk na tyto tiskárny jen uživateli webu. Na ostatní
  tiskárny ho CUPS nepustí a web se nemůže vydávat za jiný web;
- dá webu heslo pro přihlášení k CUPS. Platí jen pro tisk, systémová hesla
  CUPS nepřijímá vůbec;
- zapíše do `.env` webu:

| Klíč | Obsah |
| --- | --- |
| `PRINTER` | výchozí tiskárna (název, pro `lp`) |
| `CUPS_PRINTERS` | všechny přidělené tiskárny, oddělené čárkou |
| `PRINTER_ID` | výchozí tiskárna jako adresa (`ipp://localhost:631/printers/…`) |
| `PRINTING_DRIVER`, `CUPS_SERVER_IP`, `CUPS_SERVER_PORT`, `CUPS_SERVER_SECURE`, `CUPS_SERVER_USERNAME`, `CUPS_SERVER_PASSWORD` | přihlášení k CUPS pro balíček `rawilk/laravel-printing` |

### Z Laravelu: balíček rawilk/laravel-printing

Balíček mluví s CUPS přímo (IPP přes HTTP), takže tiskne i z webového
požadavku. Do aplikace ho přidáte:

```bash
composer require rawilk/laravel-printing -W
php artisan vendor:publish --tag=printing-config
```

Přepínač `-W` dovolí Composeru stáhnout Guzzle na verzi 7: balíček zatím
Guzzle 8 z nové Laravel aplikace nepodporuje. V `config/printing.php` pak
nastavte výchozí tiskárnu:

```php
'default_printer_id' => env('PRINTER_ID'),
```

Ostatní hodnoty si balíček vezme z `.env`, nic dalšího se nenastavuje.
Tisk:

```php
use Rawilk\Printing\Facades\Printing;

Printing::newPrintTask()
    ->printer(Printing::defaultPrinterId())
    ->file(storage_path('app/faktura.pdf'))
    ->jobTitle('Faktura 2026-001')
    ->send();
```

Na jinou přidělenou tiskárnu tisknete s adresou
`ipp://localhost:631/printers/<název>`. `Printing::printers()` vypíše
tiskárny serveru; tisknout jde jen na ty přidělené.

Když webu odeberete všechny tiskárny, heslo přestane platit a klíče zmizí
z `.env`. Při novém přidělení dostane web heslo nové.

### Příkazem lp

Bez balíčku tiskne aplikace příkazem `lp`:

```bash
lp -d "$PRINTER" faktura.pdf
lp -d Stitky -o raw stitek.zpl
```

Z webového požadavku jde `lp` spustit jen přes `proc_open` (v Laravelu
`Process`), `exec` je vypnutý. Lepší je tisknout z úlohy ve frontě (worker)
nebo z plánovače, aby stránka na tiskárnu nečekala. V Laravelu třeba:

```php
use Illuminate\Support\Facades\Process;

// app/Jobs/PrintInvoice.php, v metodě handle():
Process::run(['lp', '-d', config('services.printer'), $this->path])->throw();
```

a v kontroleru `PrintInvoice::dispatch($path);`. Do `config/services.php`
přidejte `'printer' => env('PRINTER')`. Aplikace v Node.js a Pythonu můžou
`lp` volat přímo.

PDF, obrázky a text CUPS převede pro tiskárnu sám. Když tiskárnu odeberete,
weby, které na ni tiskly, ji ztratí i z `.env`.

## Tiskové úlohy

Sekce **Tiskové úlohy** ukazuje frontu živě: kdo úlohu poslal (u webu jeho
doménu), velikost, čas a stav. Úlohu jde zrušit, pozdržet a uvolnit,
hotovou nebo neúspěšnou vytisknout znovu (CUPS si soubory úloh drží den).
**Dokončené** ukazují tisk za posledních 7 dní.

U tiskárny dále najdete:

- **Zkušební stránka**: vytiskne testovací stránku CUPS;
- **Pozastavit / Spustit**: tiskárna úlohy přijímá, ale netiskne (třeba
  při výměně papíru);
- **Nepřijímat / Přijímat**: nové úlohy odmítá, rozpracované dotiskne;
- **Nastavit jako výchozí**, **Upravit** (popis, umístění, sdílení) a
  **Odebrat**.

Důvod, proč tiskárna netiskne (došel papír, nedostupná), je u ní napsaný
červeně.

## Sdílení do kancelářské sítě

Server může sloužit jako tiskový server kanceláře. V **Sdílení v síti**
zapněte sdílení a zadejte sítě kanceláře, například `192.168.1.0/24`. Pak:

- CUPS přijímá tisk na portu 631 jen ze zadaných sítí a firewall pustí jen
  je. Panel přijme jen soukromé sítě, do internetu se tiskárny nesdílí;
- tiskárny označené **Sdílet v kancelářské síti** se ohlásí v síti
  (Bonjour), takže je počítače a telefony najdou samy. Ručně je přidáte
  jako IPP tiskárnu `http://adresa-serveru:631/printers/název`;
- správa CUPS zůstává jen na serveru, ze sítě ji nikdo nezmění.

::: warning Upozornění
Na sdílenou tiskárnu může tisknout kdokoli z povolených sítí a také každý
web na serveru, stejně jako u běžného kancelářského tiskového serveru.
Úlohy na sdílené tiskárně se nepřihlašují, takže je kdokoli z těchto sítí
může i zrušit nebo pozdržet. Obsah tištěných dokumentů ze sítě nikdo
nestáhne. Tiskárnu jen pro vybrané weby nesdílejte.
:::

## Co panel nedělá

- Webové rozhraní CUPS (port 631) je vypnuté: vše jde přes panel.
- Tiskárny a jejich fronty nejsou v záloze serveru; po obnově na nový
  server je přidejte znovu, přidělení webům zůstane.
- Na [zrcadlo](/high-availability/mirror) se tiskárny kopírují, jen když v jeho
  nastavení na primáru zapnete **Kopírovat tiskárny**. Síťové tiskárny primáru
  pak budou i s ovladači a nastavením také na zrcadle. Tiskárny na USB zůstávají
  jen na svém serveru. Bez této volby přidejte tiskárny na obou serverech **pod
  stejnými názvy**: server, který převezme provoz, pak webům tisk povolí sám.
  Chybějící tiskárnu uvede v událostech zrcadla.

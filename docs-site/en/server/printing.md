---
description: Printing from sites through CUPS in WSPanel – driverless printers, finding printers on the network, giving printers to sites, the job queue and sharing to the office network.
---

# Printing (CUPS)

Sites on the server can print: invoices, labels, delivery notes, receipts.
The administrator manages the printers in **Server → Printing** and gives
each site the ones it may print to. Printers can also be shared with the
computers on the office network.

::: info Note
Printing is an optional module. The administrator installs it in
**Server → Modules** (**Printing (CUPS)**). It installs the CUPS print
server from Debian's packages, without drivers. It can be removed only
while no site has a printer.
:::

## Adding a printer

**Server → Printing** offers two ways:

- **Find printers** finds printers on the network (Bonjour/DNS-SD, SNMP)
  and on USB. The search runs in the background for about half a minute;
  for a printer it found, **Add** fills in the address.
- **Add printer** by address, for example `ipp://192.168.1.20/ipp/print`
  (IPP), `socket://192.168.1.20:9100` (older network printers) or
  `lpd://192.168.1.20/queue`.

The server finds printers only on the network it is on. Add a printer on
another network (in the office, when the server runs in a data centre and
reaches it over a VPN) by its IP address.

Choose the driver from three options:

| Option | When |
|---|---|
| **Driverless (IPP Everywhere)** | Recommended. Nearly every network printer of recent years (AirPrint, Mopria). The panel asks the printer what it can do when adding it, so it must be switched on. |
| **Raw** | Label printers (Zebra ZPL, EPL) and receipt printers: the application sends the printer's own data and CUPS leaves it as it is. |
| **A driver from the list** | Older printers. If the driver is missing, install a driver package under **Drivers** (Gutenprint, HP, Brother, Epson, Samsung, Brother P-touch, a virtual PDF printer and more). |

## A site's printers

In the site's settings (**Settings → Performance and tuning → Printing**)
tick the printers the site may print to and choose the default one. The
panel then:

- lets only the site's user print to those printers in CUPS. CUPS turns it
  away from every other printer, and the site cannot pose as another site;
- gives the site a password to sign in to CUPS. It is good for printing
  only; CUPS takes no system password at all;
- writes into the site's `.env`:

| Key | Holds |
| --- | --- |
| `PRINTER` | the default printer (its name, for `lp`) |
| `CUPS_PRINTERS` | all the site's printers, comma-separated |
| `PRINTER_ID` | the default printer as an address (`ipp://localhost:631/printers/…`) |
| `PRINTING_DRIVER`, `CUPS_SERVER_IP`, `CUPS_SERVER_PORT`, `CUPS_SERVER_SECURE`, `CUPS_SERVER_USERNAME`, `CUPS_SERVER_PASSWORD` | the CUPS sign-in for the `rawilk/laravel-printing` package |

### From Laravel: the rawilk/laravel-printing package

The package talks to CUPS itself (IPP over HTTP), so it prints from a web
request too. Add it to the application:

```bash
composer require rawilk/laravel-printing -W
php artisan vendor:publish --tag=printing-config
```

`-W` lets Composer move Guzzle down to version 7: the package does not
support the Guzzle 8 of a new Laravel application yet. Then set the
default printer in `config/printing.php`:

```php
'default_printer_id' => env('PRINTER_ID'),
```

The package takes everything else from `.env`; nothing more to set.
Printing:

```php
use Rawilk\Printing\Facades\Printing;

Printing::newPrintTask()
    ->printer(Printing::defaultPrinterId())
    ->file(storage_path('app/invoice.pdf'))
    ->jobTitle('Invoice 2026-001')
    ->send();
```

Another of the site's printers is `ipp://localhost:631/printers/<name>`.
`Printing::printers()` lists the server's printers; only the site's own
take a job.

When the site loses all its printers, the password stops working and the
keys leave `.env`. Given printers again, the site gets a new password.

### With lp

Without the package, the application prints with `lp`:

```bash
lp -d "$PRINTER" invoice.pdf
lp -d Labels -o raw label.zpl
```

A web request can run `lp` only through `proc_open` (`Process` in Laravel);
`exec` is off. It is better to print from a queued job (a worker) or from the
scheduler, so that the page does not wait for the printer. In Laravel, for
example:

```php
use Illuminate\Support\Facades\Process;

// app/Jobs/PrintInvoice.php, in handle():
Process::run(['lp', '-d', config('services.printer'), $this->path])->throw();
```

and in the controller `PrintInvoice::dispatch($path);`. Add
`'printer' => env('PRINTER')` to `config/services.php`. Node.js and Python
applications may call `lp` directly.

CUPS converts PDF, images and text for the printer. When you remove a
printer, the sites that printed to it lose it, from `.env` too.

## Print jobs

**Print jobs** shows the queue live: who sent the job (for a site, its
domain), size, time and state. A job can be cancelled, held and released,
and a finished or failed one printed again (CUPS keeps the job files for a
day). **Completed** shows the printing of the last 7 days.

Each printer also has:

- **Test page**: prints CUPS's test page;
- **Pause / Start**: the printer takes jobs but does not print (while
  changing paper, for example);
- **Reject jobs / Accept jobs**: it turns new jobs away and finishes those
  it has;
- **Make default**, **Edit** (description, location, sharing) and
  **Remove**.

Why a printer does not print (out of paper, unreachable) is written in red
beside it.

## Sharing to the office network

The server can be the office's print server. In **Network sharing** switch
sharing on and name the office networks, for example `192.168.1.0/24`.
Then:

- CUPS takes print jobs on port 631 from those networks only, and the
  firewall lets only them in. The panel accepts private networks only;
  printers are never shared to the internet;
- printers marked **Share on the office network** are announced on the
  network (Bonjour), so computers and phones find them by themselves. Add
  one by hand as an IPP printer `http://server-address:631/printers/name`;
- CUPS administration stays on the server; nobody changes it from the
  network.

::: warning Warning
Anybody on the allowed networks may print to a shared printer, and so may
every site on the server, as with any office print server. Do not share a
printer meant for chosen sites only. Jobs on a shared printer are not
signed in, so anybody on those networks may also cancel or hold them;
nobody fetches the printed documents from the network.
:::

## What the panel does not do

- CUPS's web interface (port 631) is off: everything goes through the panel.
- Printers and their queues are not in the server backup; after a restore to
  a new server add them again, what the sites were given stays.
- Printers are copied to the [mirror](/en/high-availability/mirror) only when
  you switch on **Copy printers** in its settings on the primary. Then its
  network printers are kept on the mirror too, with their drivers and
  settings. USB printers stay on their own server. Without the switch add the
  printers to both servers **under the same names**: the server that takes
  over then lets the sites print by itself. A missing printer is named in the
  mirror's events.

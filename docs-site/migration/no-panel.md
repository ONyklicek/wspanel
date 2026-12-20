---
description: Přenos webů ze serveru bez panelu (ručně nastavený Apache nebo nginx) do WSPanelu přes SSH – weby se najdou z konfigurace webserveru.
---

# Ze serveru bez panelu

Weby, které běží na serveru bez panelu, přenesete do WSPanelu přes SSH stejně jako [z jiného panelu](/migration/other-panel). Nevadí, že jsou po serveru „poházené“: panel je najde v konfiguraci Apache a nginx a co nenajde, přidáte ručně.

Chcete-li panel nainstalovat přímo na tento server a weby převzít na místě, viz [Převzetí webů na stejném serveru](/migration/takeover).

## Než začnete

- Na novém serveru [nainstalujte panel](/installation/install).
- Na starém serveru musí být `rsync` a SSH přístup, nejlépe jako `root`.
- Poznamenejte si, co na starém serveru kromě webů běží (cron, fronty, Redis, pošta). Panel vypíše cron, zbytek doplníte po přenosu.

## Připojení ke starému serveru

Postup je stejný jako u jiného panelu, viz [Připojení ke starému serveru](/migration/other-panel#pripojeni-ke-staremu-serveru):

1. **Server → Přenos webů → Z jiného serveru (SSH)**, klíč tohoto serveru přidejte do `~/.ssh/authorized_keys` na starém serveru.
2. Zadejte adresu, port a uživatele a zvolte **Prohlédnout server**.
3. Potvrďte otisk klíče serveru.

## Jak panel weby najde

Na serveru bez panelu projde konfiguraci webserveru:

| Odkud | Co z ní vezme |
|---|---|
| Apache: `/etc/apache2/sites-enabled/`, `/etc/httpd/conf.d/` | `ServerName`, `ServerAlias`, `DocumentRoot`, verzi PHP-FPM |
| nginx: `/etc/nginx/sites-enabled/`, `/etc/nginx/conf.d/` | `server_name`, `root`, verzi PHP-FPM |
| složka webu | vlastníka souborů jako účet, databázi z `wp-config.php`, `.env` nebo konfigurace Joomly, Laravel podle `artisan` o úroveň výš |
| crontab vlastníka | cron úlohy, které panel vypíše v poznámkách |

Vynechá `localhost`, zástupné domény (`*.example.com`) a weby na IP adrese.

### Web, který panel nenašel

Web mimo konfiguraci (třeba jen podsložka výchozího webu) přidáte tlačítkem **Přidat web ručně**:

1. Zadejte doménu.
2. Zadejte **Složku s dokumenty webu**, třeba `/var/www/shop`. U Laravelu jeho složku `public`, projekt panel najde o úroveň výš.
3. Panel složku prohlédne a web přidá do seznamu i s databází z konfigurace.

## Přenos

1. Označte weby a zvolte **Přenést vybrané weby**. Volitelně zapněte **Účty zdrojového serveru jako klienti** (podle vlastníka souborů) a **I klíče Redis ze serveru**.
2. Co se přenese a co doděláte sami, popisuje [Co se přenese](/migration/other-panel#co-se-prenese).
3. Po přenosu doplňte, co na starém serveru běželo mimo weby:
   - **cron:** z poznámek přenosu ho přidejte ve webu → **Cron**,
   - **fronty a démoni** (Laravel queue, Supervisor, vlastní systemd služby): ve webu → **Workery**, viz [Procesy a workery](/sites/workers),
   - **Valkey/Redis** pro web zapnete ve webu, viz [Valkey a Redis](/sites/valkey),
   - **poštu** přes [externí schránky](/mail/mailboxes#externi-schranka).
4. Web zkontrolujte, **Synchronizujte znovu**, změňte záznamy A/AAAA a **Dokončete** přenos.

## Řešení problémů

### Žádné weby

Webserver na starém serveru nemá weby v uvedených složkách, nebo má jen výchozí web. Přidejte weby tlačítkem **Přidat web ručně**.

### Web se nepodařilo prohlédnout

Zadaná složka na starém serveru neexistuje, nebo ji přihlášený uživatel nemůže číst.

## Související

- [Z jiného panelu](/migration/other-panel)
- [Převzetí webů na stejném serveru](/migration/takeover)
- [Procesy a workery](/sites/workers)

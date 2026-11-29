---
description: Jak v WSPanelu sledovat vytížení serveru a webů, číst logy služeb, spravovat procesy a služby a co dělat, když je server přetížený.
---

# Vytížení a logy

Panel ukazuje, jak je server zatížený teď i za posledních 30 dní, který web
ho zatěžuje a co se děje v jeho službách. Vše najdete v menu **Server** a
všechno je jen pro správce.

| Stránka | K čemu je |
|---|---|
| **Server → Vytížení** | živé hodnoty, grafy za 30 dní, vytížení podle webů, disky, nejnáročnější procesy |
| **Server → Logy** | záznamy služeb serveru s filtrem a živým sledováním |
| **Server → Procesy** | všechny procesy s hledáním a ukončením, co zabírá disk |
| **Server → Služby** | systemd služby serveru i webů: spustit, zastavit, restartovat |

## Vytížení serveru

Otevřete **Server → Vytížení**. Horní část ukazuje živé hodnoty, které se
obnovují každých 5 sekund.

| Hodnota | Co znamená | Kdy zpozornět |
|---|---|---|
| **CPU** | využití všech jader dohromady, k tomu **iowait** (čekání na disk) a **steal** (čas, který si vzal hostitel virtuálního serveru) | trvale nad 70 %; iowait nad 10 % znamená pomalý disk; steal nad 5 % přetíženého hostitele |
| **Paměť** | RAM, kterou opravdu používají procesy. Cache se nepočítá, systém ji kdykoli uvolní. | nad 80 % |
| **Zátěž** | kolik procesů průměrně chce procesor (za 1, 5 a 15 minut) | trvale nad počtem jader |
| **Disk** | nejplnější oddíl | nad 80 %; při 100 % přestanou fungovat databáze i weby |
| **Swap** | paměť odložená na disk | rostoucí swap znamená, že dochází RAM |
| **Síť**, **Disk I/O** | aktuální přenosy | – |

::: tip Doporučení
Na nejdůležitější hodnoty nemusíte dohlížet sami. Panel vám pošle
[notifikaci](/server/notifications), když se zaplní disk, dochází paměť nebo
je server přetížený.
:::

### Grafy

Pod živými hodnotami jsou grafy procesoru, paměti, zátěže, sítě, diskového
I/O a zaplnění disku. Každý bod je minutový průměr. Rozsah (hodina,
24 hodin, 7 dní nebo 30 dní) zvolíte nad grafem.

Historie se uchovává 30 dní. Graf tak ukáže, jestli je vysoké vytížení
výjimka, nebo trvalý stav, a kdy začalo.

### Vytížení podle webů

Tabulka **Vytížení podle webů** sčítá pro každý web všechny jeho procesy
(PHP, aplikaci, workery, naplánované úlohy):

- **CPU** v procentech jednoho jádra (200 % = plně vytížená dvě jádra),
- **Paměť**,
- **Procesů** (počet procesů),
- **Na disku** (místo, které web zabírá; přepočítává se nejvýš jednou za
  15 minut).

Řádky jde řadit podle kteréhokoli sloupce. Kliknutím na řádek otevřete detail
webu. Kolik paměti bere jednotlivý worker, ukáže tabulka **Procesy** na
detailu webu.

### Disky a nejnáročnější procesy

- **Disky** ukazují všechny oddíly s obsazeností a **inody**. Inody odpovídají
  počtu souborů: když dojdou, nejde zapisovat ani při volném místě.
- **Nejnáročnější procesy** seřazené podle procesoru a paměti, včetně
  uživatele. Procesy uživatele `web_…` patří webu, jehož doména je v názvu
  uživatele (`web_example_com` je `example.com`).

## Logy služeb

**Server → Logy** ukazuje záznamy služeb, které server provozuje kvůli
webům. Logy jednotlivých webů (PHP chyby, log aplikace) jsou na detailu
webu v záložce **Logy**.

1. Ve **Zdroj** vyberte službu:

   | Zdroj | Co v něm najdete |
   |---|---|
   | **Pošta (Postfix, Dovecot, Rspamd)** | odeslané, přijaté a odmítnuté zprávy |
   | **Proxy (HTTPS, certifikáty)** | vydávání certifikátů a chyby proxy |
   | **SSH a SFTP** | přihlášení přes SSH a SFTP |
   | **Fail2ban** | zablokované a odblokované adresy |
   | **DNS (PowerDNS)** | DNS server, je-li nainstalovaný |
   | **Agent panelu** | operace, které panel na serveru provedl |
   | **Systém (varování a chyby)** | varování a chyby ostatních částí systému |

2. Zvolte **Období** (posledních 15 minut až 7 dní) a **Závažnost** (vše,
   varování a chyby, jen chyby).
3. Do pole hledání zadejte, co hledáte: adresu, ID zprávy, IP adresu.
4. Chcete-li vidět nové záznamy hned, jak vznikají, zapněte **Sledovat živě**.

Stránka ukáže nejvýš posledních 1000 záznamů. Když hledaný záznam chybí,
zužte období nebo upřesněte hledání.

## Procesy

**Server → Procesy** vypíše všechny procesy na serveru.

1. Do pole hledání zadejte uživatele, příkaz, doménu webu nebo PID.
2. Seřaďte tabulku podle **CPU** nebo **Paměť**.
3. U procesu zvolte:
   - **Ukončit**: pošle procesu žádost o ukončení (SIGTERM), proces se
     může slušně ukončit,
   - **Natvrdo**: proces ukončí okamžitě (SIGKILL), jeho neuložená data se
     ztratí.

Proces agenta panelu a vlákna jádra ukončit nejde.

::: info Poznámka
Služby spravované systemd (PHP, workery, databáze) se po ukončení obvykle
samy spustí znovu. Takové služby restartujte v **Server → Služby**, workery
webu na detailu webu v tabulce **Procesy**.
:::

### Co zabírá disk

Pod tabulkou procesů je **Co zabírá disk**. Ukazuje velikost složek po
úrovních: kliknutím na složku se dostanete o úroveň níž, tlačítkem
**O úroveň výš** zpět. U velkých složek výpočet chvíli trvá.

## Služby

**Server → Služby** ukazuje všechny systemd služby serveru včetně služeb
webů (PHP, aplikace, workery). U každé vidíte stav a můžete ji
**Spustit**, **Zastavit** nebo **Restartovat**. Službu, která po opakovaných
chybách přestala startovat, znovu rozběhnete akcí **Reset po chybě**.

Tlačítko **Ověřit stav** načte aktuální stav všech služeb ze serveru.

::: warning Pozor
Služby, na kterých běží samotný panel, z panelu zastavit nejde. Zastavení
databázového serveru, proxy nebo pošty ale vyřadí všechny weby, které je
používají.
:::

## Co dělat při vysokém vytížení

**Jeden web bere procesor**
1. V **Vytížení podle webů** najděte web s nejvyšším CPU.
2. Na detailu webu otevřete **Logy**. Typicky jde o bota, který stránky
   prochází, neoptimalizovaný databázový dotaz nebo zacyklený worker.
3. Zacyklený worker restartujte na detailu webu v tabulce **Procesy**.

**Paměť a swap rostou**
- Worker s únikem paměti restartujte (detail webu → **Procesy** →
  **Restartovat**).
- Fronta Laravelu se restartuje sama po hodině běhu, takže únik paměti
  v ní se neprojeví neomezeně.
- Když paměť dochází trvale, přidejte serveru RAM, nebo upravte velikost
  swapu v [Server → Systém](/server/system).

**Disk se plní**
1. V **Vytížení podle webů** seřaďte sloupec **Na disku**.
2. V **Server → Procesy → Co zabírá disk** najděte velké složky.
3. Zkontrolujte zálohy v `/var/backups/wspanel`. Staré zálohy webu smažete
   na jeho záložce **Zálohy**, počet uchovávaných nastavíte v plánu záloh.
4. Staré releasy maže deploy sám podle nastavení **Držet releasů**.

**Procesor čeká na disk (vysoký iowait) nebo hostitel bere čas (steal)**
- Problém není ve webech, ale v disku nebo ve virtualizaci. Kontaktujte
  poskytovatele, nebo přejděte na výkonnější server.

## Související

- [Notifikace](/server/notifications)
- [Procesy a workery](/sites/workers)
- [Systém, balíčky a moduly](/server/system)
- [Řešení problémů](/reference/troubleshooting)

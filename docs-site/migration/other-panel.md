---
description: Přenos webů z cPanelu/WHM, Pleska, DirectAdminu, HestiaCP a ISPConfigu do WSPanelu přes SSH – soubory, databáze, aliasy, klienti i Redis.
---

# Z jiného panelu

Weby ze serveru s **cPanelem/WHM, Pleskem, DirectAdminem, HestiaCP nebo ISPConfigem** přenesete do WSPanelu přes SSH. Nový server panel na starém sám rozpozná, načte z něj seznam webů a zkopíruje je i s databázemi. Na starém serveru nic nemění, jen čte, a weby tam běží dál, dokud nepřepnete DNS.

Takhle přesunete jednotlivé weby i celý server: zvolte všechny weby a zapněte **Účty zdrojového serveru jako klienti**.

## Než začnete

- Na novém serveru [nainstalujte panel](/installation/install).
- Nový server se musí dostat ke starému přes SSH.
- Na starém serveru musí být `rsync` (`apt install rsync` / `dnf install rsync`). Panel na jeho chybění upozorní.
- Nejlépe se přihlaste jako `root`: panel pak přečte databáze přímo. Jiný uživatel stačí, pokud čte soubory webů; databáze pak přenese s údaji z konfigurace webu.
- Moduly, které weby potřebují (třeba PostgreSQL), zapněte na novém serveru v **Server → Moduly**.

## Připojení ke starému serveru

1. Otevřete **Server → Přenos webů → Z jiného serveru (SSH)**. Panel ukáže veřejný klíč tohoto serveru.
2. Na starém serveru ho přidejte do `~/.ssh/authorized_keys` zvoleného uživatele.
3. Zadejte adresu, port a uživatele a zvolte **Prohlédnout server**.
4. **Potvrďte klíč serveru:** porovnejte otisk s výstupem tohoto příkazu na starém serveru:

   ```sh
   ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
   ```

   Dokud ho nepotvrdíte, panel se k serveru nepřihlásí. Potvrzený klíč se pak kontroluje při každém spojení.

## Výběr a přenos webů

Panel vypíše weby, které starý panel spravuje, s jejich složkami, aliasy, verzí PHP a databází. Databázi najde v `wp-config.php`, `.env` nebo konfiguraci Joomly. Web, který v seznamu chybí, přidáte tlačítkem **Přidat web ručně**.

1. Označte weby. Web, který už na novém serveru je, panel označí **už je tady**.
2. Zvolte, jestli chcete:
   - **Účty zdrojového serveru jako klienti:** každý účet (uživatel cPanelu, předplatné Pleska…) se založí jako klient a jeho weby patří jemu. Klient nemá přihlášení do panelu, to mu nastavíte v **Klienti**.
   - **I klíče Redis ze serveru:** zkopíruje všechny klíče Redisu na starém serveru. Zapněte jen tehdy, když patří přenášeným webům, ne sdílenému hostingu více zákazníků.
3. **Přenést vybrané weby.** Kopírují se na pozadí a stránka ukazuje průběh.

## Co se přenese

| | |
|---|---|
| soubory | do nového releasu webu; patří uživateli webu, bez setuid bitů a speciálních souborů |
| databáze | MariaDB/MySQL i PostgreSQL pod názvem klienta tohoto serveru; u WordPressu se `wp-config.php` sám přepíše na novou databázi, u Laravelu se přístup zapíše do `.env` |
| Laravel | celý projekt, `.env` a `storage/` jako sdílené soubory webu |
| PHP | stejná verze jako na zdroji, pokud ji server má, jinak nejnovější |
| aliasy, Redis | aliasy webu, klíče Redis (volitelně) |

V poznámkách přenosu panel vypíše, co musíte dodělat sami:

- **cron** úlohy zdroje: cesty se na novém serveru liší, přidejte je ve webu → **Cron**,
- **workery** Laravelu (fronta, scheduler): zapněte je ve webu → **Workery**,
- **počet poštovních schránek** domény: přeneste je přes [externí schránky](/mail/mailboxes#externi-schranka), nebo je založte znovu,
- jinou verzi PHP, než měl zdroj, a aliasy, které na novém serveru už patří jinému webu.

## Dokončení

1. Zkontrolujte web na novém serveru: doménu dejte do souboru `hosts` na svém počítači s adresou nového serveru.
2. **Synchronizovat znovu** přenese změny, které na starém serveru mezitím vznikly. Udělejte to těsně před přepnutím.
3. Změňte záznamy A/AAAA domény na adresu nového serveru.
4. **Dokončit:** web si vystaví certifikát Let's Encrypt.
5. Až všechno běží, starý server odpojte tlačítkem **Zapomenout server** a jeho klíč odeberte z `authorized_keys`.

## Řešení problémů

### Server se nepodařilo prohlédnout

Ověřte, že se nový server dostane ke starému na zadaný port a že klíč je v `authorized_keys` správného uživatele.

### Web nemá databázi

Panel najde databázi jen v konfiguraci WordPressu, Laravelu (`.env`) a Joomly. Jinou databázi přeneste [zálohou a obnovou](/databases/overview).

## Související

- [Migrace na WSPanel](/migration/overview)
- [Ze serveru bez panelu](/migration/no-panel)
- [Schránky a webmail](/mail/mailboxes)

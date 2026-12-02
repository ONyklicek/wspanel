---
description: Přenos webů z jednoho serveru WSPanel na druhý – automaticky, na pozadí a bez výpadku, i s klientem, databázemi a nastavením.
---

# Přenos mezi servery WSPanel

Weby přenesete ze starého serveru WSPanel na nový automaticky: nový server si je zkopíruje na pozadí i s klientem, databázemi, soubory a nastavením. Web na starém serveru běží dál, dokud ho nepřepnete, a po přepnutí starý server posílá jeho návštěvníky na nový, než se změní DNS. Výpadek trvá jen poslední synchronizaci.

Celý server (všechny weby, poštu a nastavení) přenesete i [zálohou serveru](/server/offsite-backups), přenos webů je pro výběr webů nebo klientů.

## Co se přenese

| Přenese se | Poznámka |
|---|---|
| web a jeho nastavení | režim, verze PHP, nastavení PHP, rozšíření PHP, izolace, aliasy a přesměrování, chráněná oblast (i heslo), pravidla webserveru, SSH klíče, pošta webu, nasazení |
| klient a balíček | najde se podle e-mailu nebo názvu, jinak se založí i s přihlášením klienta do panelu (stejné heslo) |
| soubory | celý domov webu včetně `.env`; při dalších synchronizacích už jen změny |
| databáze MariaDB a PostgreSQL | pod stejnými názvy a se stejným heslem (přenáší se jen jeho hash), takže konfigurace aplikace platí beze změny |
| Valkey/Redis | všechny klíče |
| cron, workery | |

Co se nepřenese a panel na to u přenosu upozorní:

- **MongoDB a databáze na vlastním serveru webu** přeneste zálohou a obnovou.
- **Heslo pro SSH/SFTP** nastavte znovu (klíče fungují).
- **Nasazovací klíč** je na novém serveru nový: přidejte ho do repozitáře, propojení s GitHubem připojte znovu.
- **Indexy Meilisearch, Typesense a OpenSearch** naplňte znovu (u Laravelu `php artisan scout:import`). Zprávy ve frontách RabbitMQ nechte před přepnutím doběhnout.

## Postup

1. **Na starém serveru:** **Server → Přenos webů → Nabídnout přenos**. Zadejte adresu nového serveru. Port přenosu (7444) se otevře jen pro ni a panel ukáže jednorázový kód, platný 24 hodin.
2. **Na novém serveru:** **Server → Přenos webů → Připojit zdrojový server**. Zadejte adresu starého serveru a kód. Spojení je šifrované a obě strany se ověřují certifikáty; kód platí jen jednou.
3. **Přenést weby sem:** zvolte weby. Kopírují se na pozadí a stránka ukazuje, u kterého kroku jsou. Web na novém serveru dostane zatím certifikát z vlastní certifikační autority panelu.
4. Zkontrolujte web na novém serveru (třeba přes záznam v souboru `hosts`). **Synchronizovat znovu** přenese změny ze starého serveru kdykoli znovu.
5. **Přepnout:** starý server na chvíli ukáže stránku údržby, proběhne poslední synchronizace a pak starý server posílá požadavky webu na nový. Certifikát nového serveru přitom ověřuje.
6. Změňte záznamy A/AAAA domény na adresu nového serveru.
7. **Dokončit:** jakmile doména ukazuje na nový server, web si vystaví vlastní certifikát (Let's Encrypt).
8. Na starém serveru web smažte a přenos zrušte (**Zrušit nabídku**), na novém zdroj odpojte.

::: tip Návrat
Po přepnutí jde web vrátit na starý server tlačítkem **Vrátit na zdroj**. Změny udělané mezitím na novém serveru se nevrací.
:::

Když krok selže (třeba starý server chvíli neodpovídá), **Zkusit znovu** pokračuje od kroku, který selhal.

## Z jiného panelu nebo serveru (SSH) {#ssh}

Stejnou stránkou přenesete weby i ze serveru s **cPanelem/WHM, Pleskem, DirectAdminem, HestiaCP, ISPConfigem** nebo ze serveru bez panelu. Nový server se k němu připojí přes SSH a nic na něm nemění, jen čte.

1. **Server → Přenos webů → Z jiného serveru (SSH)**. Panel ukáže klíč tohoto serveru: přidejte ho na starém serveru do `~/.ssh/authorized_keys` uživatele `root` (jiný uživatel stačí, pokud čte soubory webů; databáze pak přenese s údaji z konfigurace webu).
2. Zadejte adresu, port a uživatele a zvolte **Prohlédnout server**.
3. **Potvrďte klíč serveru:** porovnejte otisk s výstupem `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` na starém serveru. Dokud ho nepotvrdíte, panel se k serveru nepřihlásí; potvrzený klíč se pak kontroluje při každém spojení.
4. Panel rozpozná panel serveru a vypíše weby se složkami, aliasy a databází, kterou web používá (najde ji v `wp-config.php`, `.env` nebo konfiguraci Joomly). Na serveru bez panelu přidáte web tlačítkem **Přidat web ručně** (doména a složka s dokumenty; u Laravelu jeho `public`).
5. **Přenést vybrané weby:** volitelně s účty zdrojového serveru jako klienty a s klíči Redis.

Co se přenese:

| | |
|---|---|
| soubory | do nového releasu webu; patří uživateli webu, bez setuid bitů a speciálních souborů |
| databáze | MariaDB/MySQL i PostgreSQL pod názvem klienta tohoto serveru; u WordPressu se `wp-config.php` sám přepíše na novou databázi, u Laravelu se přístup zapíše do `.env` |
| Laravel | celý projekt, `.env` a `storage/` jako sdílené soubory webu |
| aliasy, Redis | aliasy webu, klíče Redis (volitelně) |

Cron úlohy a počet poštovních schránek panel vypíše v poznámkách přenosu: cesty se na novém serveru liší, cron proto přidejte ve webu znovu a poštu přeneste přes [externí schránky](/mail/mailboxes#externi-schranka).

Pak web na novém serveru zkontrolujte, **Synchronizujte znovu**, změňte záznamy A/AAAA a **Dokončete** přenos.

## Weby na serveru, kam instalujete panel (převzetí) {#prevzeti}

Panel jde nainstalovat i na server, kde weby už běží na Apache nebo nginx. Instalátor takový server bez dalšího odmítne, protože by běžící weby zastavil: porty 80 a 443 potřebuje panel. S volbou `--takeover` je ponechá dosavadnímu webovému serveru, dokud weby nepřevezmete:

```bash
sudo ./install --takeover
```

- Apache nebo nginx dál obsluhuje porty 80 a 443 a weby běží beze změny.
- Panel je na portu `8443` (jiný dáte volbou `--panel-port`).
- Weby panelu se dají vyzkoušet na portu `8444`. Porty mění volba `--takeover-ports=8080,8444`.
- Výchozí pool PHP-FPM a Apache zůstanou nainstalované; firewall nechá otevřené FTP a poštovní porty, které server nabízel dosud. Databáze a cache naslouchající na všech adresách (3306, 6379 apod.) zavře a instalátor je vypíše.

Pak v panelu otevřete **Server → Přenos webů**, kde přibyde sekce **Tento server**:

1. **Načíst weby tohoto serveru:** panel najde weby z konfigurace Apache a nginx: domény, aliasy, složky, verzi PHP a databázi z `wp-config.php` nebo `.env`. Stejně jako u [přenosu přes SSH](#ssh) jde web přidat i ručně.
2. **Přenést vybrané weby:**
   - Soubory se zkopírují jako uživatel, kterému patří (nikdy jako root).
   - Databáze dostane vlastní název vedle původní, třeba `blogdb_2`.
   - U WordPressu se `wp-config.php` přepíše na novou databázi.
   - Původní web dál běží beze změny.
3. **Zkontrolujte kopii** na portu `8444`: doménu webu dejte do svého souboru hosts s adresou serveru a otevřete `https://domena:8444`. Kopii můžete kdykoli **Synchronizovat znovu**. Tlačítko **Zkontrolovat weby** zeptá každý web u původního serveru i v panelu a ukáže obě odpovědi vedle sebe (stavový kód a čas odpovědi).
4. **Převzít provoz** proběhne na pozadí po krocích, které stránka ukazuje živě:
   1. **Synchronizace:** weby se zkopírují znovu, zatímco je dál obsluhuje původní server. Poslední synchronizace pak kopíruje jen změny od tohoto okamžiku.
   2. **Kontrola shody:** každý web se zeptá u původního serveru a v panelu. Když kopie odpovídá hůř (chybou serveru, jinou stránkou místo přesměrování, chybějící stránkou), převzetí tady skončí a nic se nezastaví. Původní server se ptá přes HTTPS, pokud jeho certifikát patří k doméně; jinak přes HTTP na portu 80.
   3. **Zastavení původního serveru.** Od tohoto kroku jsou weby nedostupné.
   4. **Poslední synchronizace** změn, takže se nic zapsaného neztratí. Když selže nebo nedoběhne do 30 minut, původní server se sám znovu spustí.
   5. **Převzetí portů 80 a 443.** Když se nepodaří, agent vrátí původní server sám. Weby si vystaví certifikáty.
   6. **Ověření:** weby se zeptají znovu na portu 443. Web, který neodpovídá, panel vypíše jako upozornění; vrácení zpět nechá na vás.

   Po převzetí panel ukáže, jak dlouho byly weby nedostupné. Průběh se ukládá do databáze, takže přežije restart panelu i vymazání cache. Když se krok přeruší (spadne fronta úloh), panel vrátí, co zastavil. Převzetí, které selže nebo uvázne, se objeví v upozorněních.
5. Když něco nefunguje, **Vrátit zpět** pustí původní webový server znovu, s jeho daty. Kopie v panelu zůstanou a převzetí můžete zopakovat.
6. **Dokončit převzetí:** původní webový server zůstane nainstalovaný, ale zastavený a zakázaný; odinstalujte ho, až ho nebudete potřebovat. Port `8444` se ve firewallu zavře.

::: warning Upozornění
- Weby, které do panelu nepřenesete, po převzetí přestanou fungovat. Panel je před převzetím vypíše.
- Instalace odmítne server, který přijímá poštu (port 25) nebo má MySQL místo MariaDB. Poštu nejdřív přesuňte jinam. Databáze přeneste, nebo panel nainstalujte s `--db=postgres` či `--db=none`.
- Kopie zabírá místo na disku vedle originálu, dokud původní data nesmažete.
:::

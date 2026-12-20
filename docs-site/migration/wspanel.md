---
description: Přenos webů z jednoho serveru WSPanel na druhý – automaticky, na pozadí a bez výpadku, i s klientem, databázemi a nastavením.
---

# Z jiného serveru WSPanel

Weby přenesete ze starého serveru WSPanel na nový automaticky: nový server si je zkopíruje na pozadí i s klientem, databázemi, soubory a nastavením. Web na starém serveru běží dál, dokud ho nepřepnete, a po přepnutí starý server posílá jeho návštěvníky na nový, než se změní DNS. Výpadek trvá jen poslední synchronizaci.

Přenos webů je pro výběr webů i pro celý server (zvolte všechny weby). Přesnou kopii celého serveru včetně pošty, DNS a nastavení panelu postaví i [obnova zálohy serveru](/server/offsite-backups#obnova-serveru-po-havarii).

## Než začnete

- Na novém serveru [nainstalujte panel](/installation/install), ideálně ve stejné verzi jako na starém.
- Servery se musí vidět: nový server se připojuje ke starému na port `7444`.
- Moduly, které weby používají (PostgreSQL, Meilisearch, RabbitMQ…), zapněte na novém serveru v **Server → Moduly**. Panel na chybějící modul u přenosu upozorní.

## Co se přenese

| Přenese se | Poznámka |
|---|---|
| web a jeho nastavení | režim, verze PHP, nastavení PHP, rozšíření PHP, izolace, aliasy a přesměrování, chráněná oblast (i heslo), pravidla webserveru, SSH klíče, odesílání pošty webu, nasazení |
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
- **Poštovní schránky a DNS zóny** jsou součástí serveru, ne webu. Schránky převezměte přes [externí schránky](/mail/mailboxes#externi-schranka), nebo přeneste celý server obnovou zálohy.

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

## Řešení problémů

### Krok přenosu selhal

Když krok selže (třeba starý server chvíli neodpovídá), **Zkusit znovu** pokračuje od kroku, který selhal.

### Zdrojový server popsal web ve formátu, kterému panel nerozumí

Servery mají příliš rozdílné verze WSPanelu. [Aktualizujte](/installation/updates) starší z nich.

## Související

- [Migrace na WSPanel](/migration/overview)
- [Zálohy mimo server](/server/offsite-backups)
- [Schránky a webmail](/mail/mailboxes)

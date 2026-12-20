---
description: Jak přejít na WSPanel – z jiného serveru WSPanel, z cPanelu, Pleska a dalších panelů, ze serveru bez panelu nebo převzetím webů na stejném serveru.
---

# Migrace na WSPanel

Na WSPanel přejdete z jiného panelu, ze serveru bez panelu i z jiného serveru WSPanel. Ve všech případech starý server běží dál, dokud kopii nezkontrolujete, a o přepnutí rozhodujete vy.

## Který způsob zvolit

| Odkud | Kam | Postup |
|---|---|---|
| server WSPanel | nový server WSPanel | [Z jiného serveru WSPanel](/migration/wspanel) |
| cPanel/WHM, Plesk, DirectAdmin, HestiaCP, ISPConfig | nový server WSPanel | [Z jiného panelu](/migration/other-panel) |
| server bez panelu (weby nastavené ručně v Apache nebo nginx) | nový server WSPanel | [Ze serveru bez panelu](/migration/no-panel) |
| server bez panelu | **stejný server**, panel se doinstaluje | [Převzetí webů na stejném serveru](/migration/takeover) |
| záloha webu (`cpmove-…tar.gz`, archiv souborů) | web ve WSPanelu | [Import zálohy webu](/migration/backup-import) |

Na přenos z jiného serveru stačí, aby se nový server dostal ke starému přes SSH (nebo u WSPanelu přes port 7444). Nic se na starém serveru neinstaluje ani nemění.

## Přesun celého serveru

Celý server přesunete stejnými nástroji, jen zvolíte všechny weby najednou:

- **Z jiného panelu nebo serveru bez panelu:** panel najde všechny weby serveru a jeho účty založí jako klienty. Označte všechny a přeneste je. Viz [Z jiného panelu](/migration/other-panel).
- **Ze serveru WSPanel:** buď přeneste všechny weby [přenosem webů](/migration/wspanel) (bez výpadku, po webech), nebo celý server obnovte na novém ze [zálohy serveru](/server/offsite-backups#obnova-serveru-po-havarii) (přesná kopie včetně pošty, DNS a nastavení panelu, s výpadkem do přepnutí DNS).

Co se mezi servery přenáší a co ne, shrnuje tabulka:

| | WSPanel → WSPanel | jiný panel / bez panelu |
|---|---|---|
| soubory webů | ano | ano |
| databáze MariaDB/MySQL, PostgreSQL | ano, stejné názvy a hesla | ano, pod novým názvem; WordPress a Laravel se přepíšou samy |
| klienti | ano, i s přihlášením do panelu | volitelně, účty serveru jako klienti (bez přihlášení) |
| aliasy domén | ano | ano |
| Valkey/Redis | ano | volitelně |
| cron | ano | vypíše se, přidáte ho ručně |
| workery | ano | u Laravelu je zapnete ve webu |
| nastavení webu (PHP, pravidla, chráněná oblast, SSH klíče, nasazení) | ano | verze PHP podle zdroje |
| poštovní schránky | ne, viz níže | ne, vypíše se jejich počet |
| DNS zóny, nastavení serveru | jen obnovou zálohy serveru | ne |

## Pošta a DNS

- **Poštovní schránky** založte na novém serveru a zprávy převezměte přes [externí schránky](/mail/mailboxes#externi-schranka). Mezi dvěma servery WSPanel je přenese i obnova zálohy serveru.
- **DNS:** záznamy A/AAAA domén změňte až po kontrole webů na novém serveru. Spravuje-li DNS nový server, viz [DNS](/network/dns).

## Obecný postup

1. Na novém serveru [nainstalujte panel](/installation/install). Při převzetí na stejném serveru s volbou `--takeover`.
2. Přeneste weby. Kopírují se na pozadí a stránka ukazuje živě, u kterého kroku jsou.
3. Zkontrolujte weby na novém serveru: doménu dejte do souboru `hosts` na svém počítači s adresou nového serveru.
4. Těsně před přepnutím je **Synchronizujte znovu**, přenesou se jen změny.
5. Změňte záznamy A/AAAA domén a přenos dokončete. Certifikát Let's Encrypt se vydá sám.

## Související

- [Z jiného panelu](/migration/other-panel)
- [Převzetí webů na stejném serveru](/migration/takeover)
- [Zálohy mimo server](/server/offsite-backups)

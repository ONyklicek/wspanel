---
description: Instalace WSPanelu na server, kde už běží weby na Apache nebo nginx, a jejich převzetí do panelu s kontrolou shody a krátkým výpadkem.
---

# Převzetí webů na stejném serveru

Panel jde nainstalovat i na server, kde weby už běží na Apache nebo nginx bez panelu. Weby běží dál, panel si je zkopíruje vedle, vy kopii zkontrolujete a pak panel převezme provoz s výpadkem jen na poslední synchronizaci. Když něco nesedí, vrátíte vše jedním tlačítkem.

Máte-li k dispozici nový server, je bezpečnější weby přenést tam, viz [Ze serveru bez panelu](/migration/no-panel).

## Než začnete

- Server musí splňovat [požadavky](/installation/requirements), hlavně Debian 13.
- Server nesmí přijímat poštu (port 25). Poštu nejdřív přesuňte jinam.
- Místo MySQL musí běžet MariaDB. Jinak databáze přeneste, nebo panel nainstalujte s `--db=postgres` či `--db=none`.
- Na disku musí být místo na kopii webů vedle originálu.
- Udělejte si zálohu serveru.

## Instalace s převzetím {#instalace}


Server s běžícími weby instalátor bez dalšího odmítne, protože by je zastavil: porty 80 a 443 potřebuje panel. S volbou `--takeover` je ponechá dosavadnímu webovému serveru, dokud weby nepřevezmete:

```bash
sudo ./install --takeover
```

- Apache nebo nginx dál obsluhuje porty 80 a 443 a weby běží beze změny.
- Panel je na portu `8443` (jiný dáte volbou `--panel-port`).
- Weby panelu se dají vyzkoušet na portu `8444`. Porty mění volba `--takeover-ports=8080,8444`.
- Výchozí pool PHP-FPM a Apache zůstanou nainstalované; firewall nechá otevřené FTP a poštovní porty, které server nabízel dosud. Databáze a cache naslouchající na všech adresách (3306, 6379 apod.) zavře a instalátor je vypíše.

## Převzetí webů

V panelu otevřete **Server → Přenos webů**, kde přibyde sekce **Tento server**:

1. **Načíst weby tohoto serveru:** panel najde weby z konfigurace Apache a nginx: domény, aliasy, složky, verzi PHP a databázi z `wp-config.php` nebo `.env`. Stejně jako u [přenosu přes SSH](/migration/no-panel#web-ktery-panel-nenasel) jde web přidat i ručně.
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

::: warning Pozor
Weby, které do panelu nepřenesete, po převzetí přestanou fungovat. Panel je před převzetím vypíše.
:::

## Po převzetí

1. Ve webech doplňte cron a workery, které na serveru běžely, viz [Ze serveru bez panelu](/migration/no-panel#prenos).
2. Až nebudete původní data potřebovat, smažte je. Kopie zabírá místo na disku vedle originálu.
3. Původní webový server odinstalujte.

## Související

- [Migrace na WSPanel](/migration/overview)
- [Instalace](/installation/install)
- [Ze serveru bez panelu](/migration/no-panel)


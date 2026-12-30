---
description: Zrcadlo WSPanelu – dva servery v páru, úplná kopie webů, pošty a databází, automatické přepnutí s plovoucí IP a co přežije výpadek.
---

# Zrcadlo

Zrcadlo spojí dva servery WSPanel do páru pro vysokou dostupnost. **Primár**
obsluhuje weby, **zrcadlo** (standby) drží jeho úplnou kopii a při výpadku
převezme provoz – samo, nebo na váš pokyn. Plánovaně přepnout jde i bez
ztráty dat, třeba kvůli údržbě.

Oba servery jsou obyčejné stroje s Debianem 13, fyzické nebo virtuální (na
Windows ve virtuálním stroji [Hyper-V](/installation/hyper-v)). Musí být ve
stejné síti a vidět na sebe. Zrcadlo spravujete v **Server → Zrcadlo**.

Postup nastavení krok za krokem: [Návod: nastavení zrcadla](/high-availability/mirror-setup).

## Kde se co nastavuje {#kde-se-co-nastavuje}

Všechno je na stránce **Server → Zrcadlo**, v tlačítkách nahoře. Dokud
server nemá roli v zrcadle, stránka nabízí jen **Nastavit jako primár**
a **Připojit jako zrcadlo**. Ostatní tlačítka se objeví hned potom, už na
primáru před připojením zrcadla.

| Tlačítko | Co nastavuje | Kdy |
|---|---|---|
| **Nastavit jako primár** | adresa serveru a zrcadla, IP pro lokální DNS, veřejná IPv4 pro Cloudflare, port, plovoucí IP (nepovinně); ukáže párovací kód | jednou, na prvním serveru |
| **Připojit jako zrcadlo** | adresa primáru, párovací kód, adresa tohoto serveru, rozhraní pro plovoucí IP (adresu převezme z primáru) | jednou, na druhém serveru |
| **Nastavení** | svědci, automatické přepnutí a jeho doba, interval synchronizace, IP pro lokální DNS, veřejná IPv4 pro Cloudflare | na obou serverech stejně |
| **Plovoucí IP** | adresa, kterou drží aktivní server, a síťové rozhraní, viz [Plovoucí IP](#plovouci-ip) | na obou serverech stejně |
| **Windows DNS** | řadič domény, účet a zóny pro přepis záznamů A, viz [Windows DNS](/high-availability/windows-dns) | jen bez plovoucí IP |
| háky | skripty ve `/etc/wspanel/mirror/hooks/promote.d/`, viz [Přístup z internetu](#pristup-z-internetu) | volitelně |

Co je nastavené, ukazuje sekce **Přepnutí** na stejné stránce.

## Každý server má vlastní panel

Podobně jako u virtualizačních platforem jsou oddělené dvě vrstvy správy:

| Vrstva | Co sem patří | Kde ji spravujete |
|---|---|---|
| **Správa serveru** | aktualizace, moduly, služby, síť, samotné zrcadlo, herní servery | v panelu každého serveru, na jeho vlastní doméně (např. `srv1.corp.example` a `srv2.corp.example`); dostupný vždy, i na zrcadle |
| **Správa služby** | weby, databáze, pošta, DNS zóny, klienti, deploy, cron, workery | jen na serveru, který právě obsluhuje weby |

Zrcadlo drží kopii, kterou při každé synchronizaci přepíše. Proto na zrcadle
(i na odstaveném serveru) panel odmítne **každou změnu** webů, databází,
pošty, DNS zón, klientů, deploye, cronu a workerů, včetně jejich záloh.
Smazání databáze na replice by rozbilo replikaci a zapnutý web by spustil
plánovač a fronty souběžně s primárem. Panel zrcadla ukáže správcům pruh
s odkazem na panel aktivního serveru.

Při převzetí si každý server ponechá svou doménu panelu a svou certifikační
autoritu. Převezme jen data a nastavení webů.

**Certifikáty webů** (Let's Encrypt i vlastní) se kopírují i s klíči. Weby
s [interním certifikátem](/network/certificates) mají na obou serverech
společnou autoritu: kořenový certifikát serveru, na kterém jste zrcadlo
nastavili. Počítače, které mu věří, proto po přepnutí nic neinstalují.
Společná autorita se nastaví sama, jakmile oba servery mají stejnou verzi
a obsluhuje server, na kterém zrcadlo vzniklo.

## Co se kopíruje

Kopírují se všechny weby, pošta a databáze. Výjimkou jsou herní servery
(vždy) a weby, které ze zrcadla vyřadíte.

| Vrstva | Jak | Čerstvost |
|---|---|---|
| Stav a konfigurace (panel, weby, certifikáty, DKIM, účty) | šifrovaný archiv jako záloha serveru | každou minutu a hned po změně na primáru |
| Uživatelé a skupiny webů | se stejnými UID a GID | každou minutu |
| Soubory webů | rsync (složky `tmp/` bez obsahu, bez dat Valkey) | každou minutu a hned po deployi |
| Pošta (schránky) | rsync | každou minutu |
| MariaDB | replikace GTID, zrcadlo je jen pro čtení | průběžně (sekundy) |
| PostgreSQL | streaming replikace (hot standby) | průběžně |
| MongoDB | replica set, zrcadlo je skrytý člen jen pro čtení | průběžně |
| Vyhrazené DB servery (MariaDB, PostgreSQL) | replika každého serveru, stejně jako u sdílených | průběžně |
| Valkey / Redis každého webu | replika pod uživatelem webu | průběžně |

Zrcadlo se k primáru připojuje jedním šifrovaným spojením se vzájemným
ověřením (TLS, port 7443), které je na primáru otevřené jen pro adresu
zrcadla. Software, který primár používá (DB enginy, verze PHP a Pythonu,
Valkey, Redis, poštovní hosting, PowerDNS), si zrcadlo doinstaluje samo.
Stejně tak to, co potřebují weby, pošta a zálohy: verze Node, Meilisearch,
Typesense, nástroje pro síťové disky, SMB zálohy a stahování pošty z externích
schránek. OpenSearch a RabbitMQ nainstalujte na zrcadlo sami, jejich data se
nekopírují.

**Tiskárny** se kopírují volitelně: na primáru zapněte **Nastavení → Kopírovat
tiskárny**. Zrcadlo si pak založí stejné [síťové tiskárny](/server/printing) i s
ovladači, převezme jejich změny a po převzetí na nich weby tisknou dál. Stejnojmennou
síťovou tiskárnu zrcadla volba přepíše.

**Ochrana před chybou na primáru.** Když ve složce webů nebo pošty na
primáru chybí víc než polovina toho, co zrcadlo už má (nepřipojený disk,
omylem smazaná data), synchronizace té vrstvy neproběhne a zrcadlo nic
nesmaže. Vrstva hlásí chybu, dokud se data nevrátí.

**Složka `tmp/`** každého webu se kopíruje prázdná, se správným vlastníkem
a právy, takže je po převzetí hned k dispozici. Rozpracovaná nahrávání
a sessions se nekopírují.

::: details Podrobnosti: zápis do repliky MariaDB na zrcadle
MariaDB neumí repliku úplně zamknout, takže root (správce, skript v cronu)
může zapisovat i do databáze na zrcadle. Taková transakce by zastavila
replikaci. Zrcadlo ji pozná, ohlásí a repliku znovu naplní z primáru.
Předchozí obsah se nejdřív uloží do
`/var/backups/wspanel/mirror/mariadb-before-seed-….sql.gz`.
:::

Část **Weby v zrcadle** na stránce Zrcadlo ukazuje po webech, co se kopíruje a
v jakém je to stavu, které workery se spustí po převzetí a které síťové disky
se nekopírují. Názvy databází ukazuje jen panel primáru.

::: details Podrobnosti: co na zrcadle běží
Databáze a Valkey/Redis na zrcadle běží jako repliky primáru. Weby, workery a
naplánované úlohy tam schválně stojí: jinak by se stejná úloha zpracovala
dvakrát a zápisy by se rozešly s primárem. Při převzetí se nejdřív spustí
Valkey/Redis webů, pak workery. Do minuty agent dvakrát zkontroluje, že běží, co
neběží, spustí znovu, a když to nepomůže, ohlásí to v událostech.
:::

## Web mimo zrcadlo

Web, který vysokou dostupnost nepotřebuje (zkušební web, interní nástroj),
můžete ze zrcadla vyřadit:

1. Na obsluhujícím primáru otevřete stránku webu a zvolte akci **Zrcadlo**.
2. Vypněte **Kopírovat na zrcadlo** a uložte.

Web pak **patří tomuto serveru**:

- Jeho soubory a databáze se na zrcadlo nekopírují a dosavadní kopie se tam
  smaže.
- **Při převzetí** ho druhý server jen zaparkuje: v panelu je vidět („Na
  druhém serveru“), ale neběží. Web je do návratu **nedostupný**. Jeho doména
  a porty zůstanou obsazené, takže stejný web nejde založit znovu.
- **Po přepnutí zpět** ho jeho server znovu obsluhuje se vším, co měl.
- Pošta a DNS jeho domény se kopírují dál, protože jsou společné pro server.

Omezení: web mimo zrcadlo může mít jen databáze ve **sdílené MariaDB**,
případně SQLite. PostgreSQL se replikuje celý server najednou a MongoDB
a vyhrazené DB servery se kopírují celé, proto je panel u takového webu
odmítne. Databázi webu mimo zrcadlo nejde sdílet s webem, který se kopíruje.

Vrácení do zrcadla (zapnete **Kopírovat na zrcadlo**) zkopíruje soubory při
další synchronizaci a znovu naplní repliku MariaDB na zrcadle; primár přitom
běží dál. Přehled je na stránce **Server → Zrcadlo** v sekci **Weby mimo
zrcadlo**.

::: tip Doporučení
Když se server, kterému web patří, už nevrátí, smažte web v panelu druhého
serveru. Zmizí jen jeho záznam.
:::

## Herní servery zůstávají na svém serveru

[Herní servery](/games/overview) se **nikdy nekopírují a nikdy
nepřepisují**. Každý server má své, spravuje je ve svém panelu a běží
i na zrcadle nebo na odstaveném serveru.

- Při převzetí si server ponechá své herní servery; herní servery druhého
  serveru se v jeho panelu neobjeví. Stejně tak si nechá modul **Herní
  servery** zapnutý, nebo vypnutý: kde hry nechcete, tam se nezapne.
- Hráči se připojují vlastní adresou serveru, ne plovoucí IP, takže hra
  s přepnutím webů nikam nejde.
- Zálohy her mimo server se v zrcadle ukládají odděleně pro každý server,
  takže se nemíchají.

## Mobilní aplikace patří ke svému serveru {#phones}

Telefon se páruje s panelem **jednoho serveru** a jeho vlastní adresou, ať
je server zrovna primár, nebo zrcadlo. Převzetí na tom nic nemění: server si
ponechá své spárované telefony, jejich notifikace i klíč, kterým se jim
prokazuje. Telefony druhého serveru se v jeho panelu neobjeví.

Spárujte telefon s oběma servery. Po výpadku primáru tak máte v aplikaci
i ten, který weby převzal, a chodí vám jeho notifikace. Uživatel musí mít na
obou serverech stejný e-mail a stejnou roli, jinak o spárované telefony při
převzetí přijde. Přijde o ně i tehdy, když si na druhém serveru mezitím změnil
heslo.

Heslo změněné na jednom serveru platí na druhém až po převzetí. Při podezření,
že ho zná někdo cizí, ho změňte na obou.

## Poštovní server

Když zrcadlo drží i [poštu se schránkami](/mail/mailboxes), musí mít oba
servery **stejné jméno poštovního serveru** (volba `--mail-host=mail.example.com`
při instalaci) a to jméno musí mířit na plovoucí IP. Jinak by se po převzetí
jméno poštovního serveru a jeho certifikát rozešly se záznamem MX
a s nastavením poštovních klientů. Rozdíl ukáže sekce **Nastavení obou
serverů** na stránce Zrcadlo.

## Přepnutí v LAN: plovoucí IP {#plovouci-ip}

Když jsou oba servery ve stejné síti, je nejjednodušší **plovoucí IP**:
jedna volná adresa v LAN (např. `192.0.2.30`), kterou vždy drží server, který
právě obsluhuje weby.

- DNS (Windows DNS, PowerDNS, soubor `hosts`) a přesměrování portů na routeru
  míří **natrvalo na plovoucí IP**. Při přepnutí se nic nepřepisuje, do
  Active Directory se nesahá a nečeká se na TTL.
- O tom, kdo adresu drží, rozhoduje sám WSPanel – žádný další nástroj typu
  keepalived nebo VRRP, který by se s ním mohl rozejít. Adresa se přidá
  k síťovému rozhraní jako druhá adresa a oznámí se v síti (gratuitní ARP).
  Přepínače a klienti se přesunou během jedné až dvou sekund. V Hyper-V
  není potřeba zapínat MAC spoofing.
- Odstavený server a zrcadlo adresu uvolní hned. Po restartu si ji server
  vezme, jen když je aktivní.
- Za provozu server každou půlminutu kontroluje, zda na adresu neodpovídá
  někdo jiný. Odpověď v síti se dá podvrhnout, proto se server kvůli ní sám
  neodstaví: zeptá se druhého serveru přes šifrované spojení zrcadla
  a odstaví se, jen když ten potvrdí, že provoz převzal. Jinak hlásí
  konflikt adres a adresu znovu oznámí.
- Vlastní adresy serverů (např. `192.0.2.10` a `192.0.2.20`) zůstávají.
  Zrcadlo se spojuje přes ně a panel každého serveru běží na nich.

### Nastavení plovoucí IP

Nejjednodušší je zadat ji už při párování: pole **Plovoucí IP** ve formuláři
**Nastavit jako primár**. Zrcadlo ji při připojení převezme samo, na svém
rozhraní v téže síti. Když ji zrcadlo převzít nemůže (není v té síti),
spárování proběhne a panel upozorní, ať ji na zrcadle nastavíte ručně.

Dodatečně, nebo když ji chcete změnit:

1. Vyberte volnou adresu ve stejné síti jako oba servery, **mimo rozsah
   DHCP**, například `192.0.2.30`.
2. Na **primáru** otevřete **Server → Zrcadlo** a nahoře zvolte **Plovoucí
   IP**. Zadejte **Adresu**. **Síťové rozhraní tohoto serveru** nechte
   **podle adresy**, pokud server nemá v té síti víc rozhraní.
3. Totéž udělejte na **zrcadle**, se stejnou adresou.
4. V sekci **Přepnutí** zkontrolujte, že na primáru je adresa **drží tento
   server** a na zrcadle **drží druhý server**.
5. Nasměrujte na plovoucí IP natrvalo DNS záznamy webů (A) a přesměrování
   portů 80 a 443 na routeru.

Panel před uložením ověří, že adresu nedrží jiné zařízení, a když ano,
odmítne ji. Odebrání: **Odebrat plovoucí IP** na obou serverech, předtím
přesměrujte DNS a router na adresu serveru.

Kde servery nejsou ve stejné síti, přepíná se DNS: [Windows
DNS](/high-availability/windows-dns), Cloudflare nebo vlastní skripty (háky).

## Přístup z internetu {#pristup-z-internetu}

| Situace | Řešení |
|---|---|
| **Každý server má vlastní veřejnou IP** | U obou serverů vyplňte **Veřejnou IPv4 (pro Cloudflare)** v nastavení zrcadla. Aktivní server pak každou minutu přepíše A záznamy svých webů v zónách **Cloudflare**, které míří na druhý server, na sebe. Proxy a TTL zůstanou. |
| **Jedna veřejná IP za routerem, s plovoucí IP** | Přesměrujte porty 80 a 443 jednou na plovoucí IP. Při přepnutí se nic nemění. |
| **Jedna veřejná IP za routerem, bez plovoucí IP** | Při přepnutí se musí změnit přesměrování portů. K tomu slouží **háky**, viz níže. |

**Háky** jsou spustitelné soubory roota ve složce
`/etc/wspanel/mirror/hooks/promote.d/`. Spustí se po povýšení serveru na
primár s argumenty:

```sh
promote <id uzlu> <IP v LAN> <veřejná IP>
```

Typicky volají API routeru (například MikroTik nebo OPNsense) a přesměrují
porty na nový primár.

## Scénáře

| Co se stane | Zrcadlo | Primár |
|---|---|---|
| **Primár vypadne** (stroj, síť, napájení) | Po nastavené době, pokud odpovídá svědek, se samo povýší: databáze přijmou zápisy, spustí weby, převezme plovoucí IP, přepne DNS a spustí háky | – |
| **Vypadne jen panel primáru**, weby běží | Nepřepíná (weby primáru odpovídají), hlásí chybu spojení | Weby běží dál |
| **Zrcadlo je odříznuté** (nevidí primár ani svědka) | Nikdy se samo nepovýší | Běží dál |
| **Primár je odříznutý** (nevidí zrcadlo ani svědka) | Po plné době se povýší | Po polovině doby se **sám odstaví**: uvolní plovoucí IP, přestane obsluhovat weby a poštu, databáze přepne jen pro čtení. Když se spojení vrátí a zrcadlo provoz nepřevzalo, vrátí se sám |
| **Servery se nevidí, ale oba vidí svědka** (firewall, vadná VLAN) | Když stroj primáru v síti stále odpovídá, **automaticky se nepovýší**: ohlásí to a rozhodnutí je na správci (**Povýšit na primár**) | Běží dál |
| **Dvě zařízení drží plovoucí IP** | Server, který adresu převzal naposledy, si ji nechá | Starší držitel se zeptá druhého serveru a odstaví se, jen když ten převzetí potvrdí |
| **Servery mají jinou verzi WSPanelu** | Automaticky se nepovýší, ruční povýšení chce potvrzení | – |
| **Replika se právě plní** (po přepnutí zpět, po připojení zpět, po vrácení webu do zrcadla) | Nemá všechna data: automaticky se nepovýší a plánované přepnutí odmítne. Bez primáru jde povýšit ručně, s potvrzením | **Plánované přepnutí** panel nabídne, až je kopie úplná; do té doby ukazuje v části **Přepnutí**, na co se čeká a kolik dat už je zkopírováno |
| **Kopie není v pořádku** (některá vrstva selhala, replika je pozadu) | Plánované přepnutí odmítne a řekne, co chybí | Obsluhuje dál, vůbec se nezastaví |
| **Plánované přepnutí nedoběhne** | Provoz nepřevezme | Zrcadlo ho **hned vrátí do provozu**. Když se s ním nespojí, začne znovu obsluhovat sám do 2 minut |
| **Selhalo jen spojení zrcadla**, web primáru odpovídá | Ruční povýšení odmítne, dokud ho nepotvrdíte: běžely by dva primáry | Běží dál |
| **Starý primár naběhne** po povýšení zrcadla | – | Zůstane odstavený (dozví se o novějším povýšení). Je-li nastavený jako [hlavní](#automaticky-navrat), sám se připojí a vrátí se do provozu. Jinak ho **Připojte zpět jako zrcadlo** |
| **Primár se restartuje**, zrcadlo provoz nepřevzalo | – | Po startu neobsluhuje, dokud zrcadlo nepotvrdí, že je stále zrcadlem (obvykle do sekundy) |
| **Výpadek proudu u obou**, vrátí se jen primár | – | Po startu čeká po dobu přepnutí. Když zrcadlo mlčí, svědek odpovídá a plovoucí IP nikdo nedrží, začne obsluhovat |
| **Údržba primáru** | – | **Plánované přepnutí**: primár přestane přijímat zápisy, zrcadlo ho dožene a převezme provoz **bez ztráty dat**, primár se stane zrcadlem (sám, i když přepnutí spustíte na zrcadle tlačítkem **Povýšit na primár**) |

::: details Podrobnosti: jak se zabrání dvěma primárům
**Epocha** je čítač, který se zvýší s každým povýšením. Zrcadlo ji uloží hned
na začátku povýšení a primár, který o novější epoše uslyší, se odstaví. Těsně
předtím, než nový primár začne obsluhovat, odstavení starému primáru ještě
jednou zopakuje. Dva primáry tak neběží souběžně, ani když se starý primár
vrátí uprostřed povýšení.

**Brána po startu.** Primár, který startuje (restart stroje, pád, výpadek
proudu), neví, jestli zrcadlo mezitím provoz nepřevzalo. Proto po startu
nejdřív neobsluhuje: weby neběží, databáze jsou jen pro čtení (panel ukáže **Tento server je odstavený**
s důvodem, že po startu čeká na potvrzení zrcadla). Obsluhovat začne, jakmile:

- zrcadlo odpoví jako zrcadlo bez novější epochy (běžný restart, do sekundy),
  nebo
- zrcadlo mlčí celou dobu přepnutí, svědek odpovídá a plovoucí IP nikdo
  nedrží (výpadek proudu u obou).

Restart samotné služby panelu (například při aktualizaci) bránou neprochází.
Obsluhující primár navíc každých 5 sekund hlídá, že jeho MariaDB a PostgreSQL
přijímají zápisy, a jinak je vrátí do zápisu a ohlásí to.
:::

### Automatický návrat na hlavní server {#automaticky-navrat}

Hlavní je server, na kterém má provoz běžet. Od verze 1.31.3 je to u nového
zrcadla ten, který jste nastavili jako primár. Změníte ho, nebo návrat
vypnete v **Nastavení → Hlavní server**, stačí na jednom ze serverů. U zrcadla
založeného ve starší verzi ho tam jednou vyberte. Když hlavní server vypadne a zrcadlo
převezme provoz:

1. Po návratu se hlavní server **sám připojí zpět**, ať výpadek trval minutu,
   nebo týden. Co měl jen on, se uloží stranou (viz níže).
2. Doplní si data z druhého serveru.
3. Jakmile je kopie úplná a oba servery jsou nastavenou dobu v pořádku
   (výchozí je 10 minut), provoz se na něj **plánovaně přepne, bez ztráty dat**.
   Weby jsou při tom asi 10–20 sekund nedostupné. Běžící deploy se nepřeruší,
   návrat na něj počká.

Kdy se provoz vrátí, ukazuje stránka Zrcadlo v části **Přepnutí**. Data na
[místním disku](/sites/tools) návrat nezdržují.

Provoz se sám **nevrací**:

- po ručním plánovaném přepnutí (třeba kvůli údržbě),
- po třetím výpadku hlavního serveru za 24 hodin; tehdy se hlavní server ani
  sám nepřipojí zpět (restart nebo vypnutí příkazem se nepočítá),
- po třech nepovedených návratech.

V posledních dvou případech to panel ohlásí. Po kontrole serveru přepněte ručně,
nebo znovu uložte nastavení zrcadla; tím se počet výpadků vynuluje. Volba platí od příštího výpadku.

### Návrat po výpadku

**Připojit zpět jako zrcadlo** udělá z odstaveného serveru zrcadlo nového
primáru. Co měl jen on (zápisy po ztrátě spojení), se nejdřív uloží do
`/var/backups/wspanel/mirror/rejoin-…`: jeho stav včetně databáze panelu,
výpisy MariaDB a soubory a pošta, které první synchronizace přepíše. Data
PostgreSQL zůstanou vedle databázového clusteru jako `….before-rejoin-<čas>`.
Potom můžete plánovaně přepnout zpět.

**Smazané weby se nevracejí:** při povýšení se konfigurace webů, které primár
mezitím smazal, přesune do `/var/backups/wspanel/mirror/stale-sites-…`.
Soubory těch webů zůstanou na místě.

### Když panel zrcadla nejde otevřít

Na zrcadle v příkazové řádce:

```sh
sudo panel-agent -mirror-status     # stav zrcadla, včetně plovoucí IP
sudo panel-agent -mirror-promote    # povýšení na primár
sudo panel-agent -mirror-vip 192.0.2.30   # plovoucí IP (na obou serverech)
sudo panel-agent -mirror-vip off          # odebrání plovoucí IP
```

Plovoucí IP se ověřuje stejně jako v panelu. Rozhraní zvolíte přepínačem
`-mirror-vip-interface eth1`, výchozí je to, v jehož síti adresa je.

S volbou `-mirror-force` povýší i přes jinou verzi WSPanelu nebo neúplnou
kopii, nebo když web primáru ještě odpovídá.

## Co nepřežije výpadek

- Při **neplánovaném** výpadku se ztratí, co primár zapsal a nestihl předat:
  u databází (MariaDB, PostgreSQL, MongoDB i vyhrazených DB serverů) obvykle
  zlomek sekundy, u souborů a pošty nejvýš interval synchronizace (60 s).
- Pošta, která čekala ve frontě primáru k odeslání, na zrcadle není.
  Odesílající servery ji zkusí doručit znovu.
- **Plánované přepnutí** nic neztratí, tam ani zpět. Zrcadlo nejdřív zkopíruje
  všechno, zatímco primár obsluhuje. Pak primár přestane přijímat zápisy, zrcadlo zkopíruje
  zbytek a ověří, že má i poslední zápis. Když se cokoli z toho nepovede,
  k přepnutí nedojde.
- Dokud se replika **MongoDB nebo vyhrazeného DB serveru** plní nebo není
  v pořádku, kopíruje zrcadlo jejich databáze výpisem každých 5 minut
  (vrstva **MongoDB a vyhrazené DB (výpisy)**). Při výpadku v té době použije
  to, co je novější.

::: tip První zapnutí
MongoDB i každý vyhrazený DB server se kvůli replikaci na primáru jednou
restartuje, obvykle na pár sekund. Stane se to při první synchronizaci se
zrcadlem, tedy i po aktualizaci WSPanelu na verzi s touto replikací. Zrcadlo
potřebuje pro vyhrazené servery stejně paměti jako primár, protože na něm
jejich repliky běží.
:::

::: warning Pozor
Zrcadlo zálohy nenahrazuje. Data, která na primáru smažete, se smažou i na
zrcadle. Zálohy serveru a [zálohy mimo server](/server/offsite-backups) běží
dál na aktivním serveru.
:::

## Omezení

- Oba servery musí mít **stejnou verzi WSPanelu**. Panel na rozdíl upozorní
  a automatické přepnutí do té doby neproběhne. Aktualizujte nejdřív
  zrcadlo, pak primár. Panel i aplikace v telefonu to na primáru hlídají:
  dokud má zrcadlo starší verzi, aktualizaci nespustí. V panelu ji lze vynutit
  (**Přesto aktualizovat**). Aktualizace z příkazové řádky se nehlídá.
- **Automatické přepnutí**, jeho doba a plovoucí IP musí být na obou
  serverech stejné. Rozdíl ukáže sekce **Nastavení obou serverů**.
- PostgreSQL musí mít na obou serverech stejnou hlavní verzi (na Debianu 13
  je to 17).
- **Cloudflare:** aktivní server přepisuje jen A záznamy domén svých webů
  a jmen v **Dalších jménech, která následují aktivní server**. Panel
  druhého serveru a jiná jména na jeho adrese zůstanou.
- Plovoucí IP je jen IPv4 a jen v jedné síti (L2) s oběma servery. Jinak se
  provoz přepíná přes DNS (Windows DNS, Cloudflare) a háky. Klienti, kteří
  si záznam drží déle než TTL, se pak na nový primár dostanou později.

## Související

- [Návod: nastavení zrcadla](/high-availability/mirror-setup)
- [Windows DNS](/high-availability/windows-dns)
- [Windows a Hyper-V](/installation/hyper-v)
- [Úložiště záloh](/server/offsite-backups)

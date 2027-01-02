# Roadmapa

Co se ve WSPanelu chystá a v jakém pořadí. Termíny neuvádíme, verze vyjde, až
je vyzkoušená. Pořadí i obsah se mohou změnit. Co už vyšlo, popisují
[vydání](https://github.com/ONyklicek/wspanel/releases).

Stav: **dokončuje se** · **schváleno** (návrh je hotový) · **návrh** (nejdřív se
připraví podrobný návrh a teprve potom se rozhodne)

## 1.33.0 – dokončuje se

Práce s disky, zálohy herního serveru za běhu, starší verze runtimů s koncem
podpory, historie upozornění, hlášení přihlášení přes SSH a bezpečnostní
revize celého panelu. Teď se zkouší jako testovací verze.

## 1.33.x – opravy

Jen opravy chyb a menší zpřísnění, která vzejdou z provozu 1.33.0.

## 1.34.0 – odkazy v proměnných a vlastní workery – schváleno

### Odkazy v proměnných webu

Hodnota v **Prostředí** si údaj ze serveru vezme sama a drží se aktuální:

```
QUEUE_URL=redis://:${{ redis.password | url }}@${{ redis.host }}:${{ redis.port }}/1
CDN_URL=https://${{ site.domain }}/assets
```

- [ ] odkazy na vlastní web, jeho databázi, Redis, poštu, vyhledávání a RabbitMQ
- [ ] po změně hodnoty se přepíše `.env`, obnoví cache konfigurace a šetrně restartují workery
- [ ] staging doplní do odkazů vlastní služby, zrcadlo po převzetí hodnoty svého serveru
- [ ] společné hodnoty pro víc webů jednoho klienta, s výběrem, které weby je smějí číst
- [ ] soubor `.env.wspanel` v repozitáři, použije se při deployi

### Vlastní workery

Dnes jde přidat jen worker z pevného seznamu. Nově půjde nastavit i ten a přidat
vlastní trvale běžící příkaz, třeba `php artisan mqtt:listen` nebo
`node worker.js`, u všech typů webů včetně Node a čistého PHP.

- [ ] nastavení hotových workerů: názvy front (u Symfony transportů), počet procesů, paměť a časový limit
- [ ] vlastní worker: název, příkaz, počet procesů a čas na dokončení práce
- [ ] stejná omezení, log a restart po pádu i po deployi jako u ostatních workerů, i na zrcadle
- [ ] počítá se do limitu workerů v balíčku; klient ho přidá, jen když smí spouštět vlastní příkazy

Vlastní worker nebude přijímat spojení zvenku.

## 1.35.0 – ochrana webů proti útokům – návrh

Volitelný modul. Nejdřív jen hlásí, blokovat začne až po zapnutí.

- [ ] limit požadavků na adresu i síť, blokování skenování webů
- [ ] rozpoznání útoku rozloženého na mnoho adres, jedno souhrnné upozornění
- [ ] režim „Pod útokem“: přísnější limity na omezenou dobu
- [ ] upozornění na zranitelné balíčky serveru (Debian Security Tracker, CISA KEV)

Velký útok, který zahltí linku, server sám nezastaví. To zůstane na
poskytovateli nebo na službě před serverem.

## 1.36.0 – zálohy, soubory na discích a adresy webů – návrh

- [ ] dvě úložiště záloh najednou: rychlá kopie na místním disku a druhá mimo server
- [ ] pravidelná zkouška, že se záloha dá obnovit
- [ ] vlastní veřejná adresa u každého webu (CDN, jiný server, více adres)
- [ ] ověřené weby s více doménami i pro FrankenPHP worker, Node a Python
- [ ] před každým vydáním nasadit i skutečnou aplikaci v Symfony, Nuxtu a Next.js

### Prohlížeč disků a souborů

Web a herní server už své **Soubory** mají. Stejný prohlížeč přibude v **Disky
a úložiště** pro datové disky serveru, třeba pro disk se zálohami nebo čerstvě
připojený disk. Jen pro správce.

- [ ] procházení disku: složky, soubory, velikosti a data změn
- [ ] co na disku zabírá nejvíc místa
- [ ] stažení a nahrání souboru, nová složka, přejmenování, přesun a smazání
- [ ] zápis až po zapnutí u konkrétního disku, každá změna v auditu
- [ ] složky, které používá panel (databáze, pošta, weby, zálohy), označené a chráněné
      před změnou

Systémový disk a nastavení serveru prohlížeč neukáže, ze stejného důvodu, proč
se nechystá webový terminál s právy roota.

## 1.37.0 – podpora MySQL, převod exportem MariaDB ↔ MySQL, čtení ze zrcadla – návrh

Při instalaci půjde zvolit MariaDB (výchozí), nebo MySQL z oficiálního
repozitáře Oracle. PostgreSQL jde přidat k oběma. MySQL jen pro procesory amd64,
pro ARM ji repozitář pro Debian 13 nenabízí.

- [ ] podpora MySQL: volba při instalaci, zálohy, účty a vzdálený přístup
- [ ] převod exportem a nahráním, oběma směry (MariaDB ↔ MySQL): kontrola předem, co převést
      nejde, weby v údržbě, nová hesla rovnou v `.env`, porovnání tabulek
      a počtu řádků, návrat k původním datům
- [ ] zámek zrcadla: server s MySQL a server s MariaDB spárovat nepůjdou, stejně
      jako dvě řady MySQL, které mezi sebou kopírovat neumí. Když se databáze
      začnou lišit až později, kopírování databází se zastaví, automatické
      převzetí se zablokuje a panel to ohlásí. Kopie na druhém serveru zůstane
- [ ] převod serveru v zrcadle až po jeho zrušení, potom nové spárování
- [ ] zrcadlo s MySQL, až po převodu

Databáze, které používají funkce jen jednoho ze serverů, převést nepůjdou. Panel
to řekne dřív, než cokoli zastaví.

### Čtení z databáze na zrcadle

Druhý server má průběžnou kopii databází, ale do výpadku jen čeká. Web z ní půjde
číst, třeba pro reporty, exporty a náročné výpisy. Zapisuje se dál jen na hlavním
serveru.

- [ ] zapnutí u jednotlivého webu, ve výchozím stavu vypnuté; MariaDB, MySQL
      i PostgreSQL
- [ ] druhé připojení k databázi v proměnných webu, s účtem jen pro čtení; která
      data z něj číst, určuje aplikace (Laravel i Symfony to umí)
- [ ] když je kopie pozadu víc, než web povolí, nebo druhý server není dostupný,
      čtení se samo vrátí na hlavní server
- [ ] totéž po převzetí provozu, bez zásahu do webu
- [ ] panel ukáže zpoždění kopie a upozorní, když druhý server nestačí na to, aby
      při výpadku zvládl provoz sám

Kopie bývá o okamžik pozadu. Údaje, které musí být hned aktuální, patří dál na
hlavní server.

## 1.38.0 – weby v Javě (Spring Boot) – návrh

Nový typ webu vedle PHP, Node a Pythonu. Java bude volitelný modul, server bez
ní zůstane beze změny.

- [ ] verze Javy na web, s upozorněním na konec podpory
- [ ] deploy z Gitu (Maven nebo Gradle z repozitáře projektu), nebo hotový `.jar` z CI
- [ ] přepnutí na novou verzi bez výpadku, až když aplikace odpovídá, a návrat k předchozí
- [ ] databáze, Redis a pošta v proměnných, které Spring Boot čte sám
- [ ] limit paměti webu, podle kterého se nastaví i paměť Javy
- [ ] rychlé příkazy, logy a zrcadlo jako u ostatních webů

Jen aplikace se zabudovaným serverem. Samostatný Tomcat a soubory `.war` se
nechystají.

## 2.0.0 – více serverů a přístup odkudkoli – návrh

**Více serverů v jednom panelu.** Weby, databáze a pošta na různých strojích,
správa z jednoho místa.

**WSPanel Connect.** Panel bývá záměrně dostupný jen z místní sítě nebo VPN,
takže mobilní aplikace se k němu zvenku nedostane. Connect je spojí, aniž by se
panel musel zveřejnit:

1. Panel si sám otevře odchozí spojení ke službě Connect. Na serveru ani na
   routeru se neotevírá žádný port.
2. Aplikace se připojí ke stejné službě a ta obě strany propojí.
3. Šifrování vede od telefonu až do panelu. Služba uvidí jen IP adresy, časy
   a objem dat, ne obsah.

Přes Connect půjde jen rozhraní pro spárované telefony, nikdy přihlášení do
panelu. Odebraný telefon ztratí přístup hned. Bude to volitelný modul, ve
výchozím stavu vypnutý, a připojení po místní síti a VPN zůstane beze změny.
Nejdřív vznikne prototyp a bezpečnostní kontrola.

## Mobilní aplikace – návrh

Aplikace pro iOS se zkouší, verze pro Android se připravuje. Obě mají mít stejně
přísná pravidla, proto nejdřív vznikne společný bezpečnostní návrh. Číslo verze
zatím nemá.

### Ověření pravé aplikace (iOS i Android)

- [ ] panel při párování ověří, že jde o pravou, neupravenou aplikaci (Apple App
      Attest, na Androidu potvrzení klíče z bezpečnostního čipu)
- [ ] kontrola se časem zopakuje, telefon, který neprojde, ztratí přístup

### Příprava na Android

- [ ] bezpečnostní návrh: podporované verze Androidu, požadavky na telefon, párování
- [ ] jen telefony se silnou biometrikou (nejvyšší třída Androidu); bez ní se
      telefon nespáruje a panel to při párování ověří
- [ ] citlivou akci potvrdí pokaždé biometrika, samotný PIN nestačí; po přidání
      nového otisku se telefon páruje znovu
- [ ] klíče jen v bezpečnostním čipu, neodemčený telefon s nedávnou bezpečnostní
      opravou
- [ ] zákaz snímků obrazovky a záloh dat aplikace
- [ ] šifrované notifikace, stejně jako na iOS
- [ ] nativní aplikace v Kotlinu, až po schválení návrhu a dokončení zkoušek iOS

## Později

- **Historie vytížení podle webů.** Grafy za 30 dní jsou dnes za celý server, podle
  webů jde vidět jen aktuální zátěž. Nově půjde u každého webu zpětně zjistit
  procesor, paměť, počet procesů a místo na disku, a tedy i kdo server zatížil
  včera v noci.
- **Výkon PHP u každého webu** (režim Classic, PHP-FPM). Počet souběžných procesů
  dnes určuje jen balíček klienta, ostatní weby mají nejvýš 10. Nově půjde u webu
  nastavit:
  - počet souběžných PHP procesů; klient nejvýš tolik, kolik dovolí jeho balíček
  - spouštění podle potřeby (výchozí, šetří paměť), nebo procesy připravené předem
    pro vytížené weby
  - po kolika požadavcích se proces obnoví
  - doporučený počet podle paměti serveru a skutečné spotřeby webu, s varováním,
    když by se procesy všech webů do paměti nevešly
  - upozornění, když web na svůj limit opakovaně naráží
- **Limit procesoru a paměti na web,** aby jeden web ve špičce nezpomalil ostatní.
  Nastaví ho správce u webu nebo v balíčku klienta.
- **Cache celých stránek** přímo ve webserveru, hlavně pro WordPress a obsahové
  weby. Přihlášení návštěvníci a košík ji obejdou.
- **Další hry** v katalogu herních balíčků.
- **Další nástroje pro úlohy v Pythonu** vedle Celery (RQ, Dramatiq).

## Co se nechystá

- Kontejnery (Docker) pro provoz webů a her.
- **Webový terminál s právy roota.** Panel práva roota nemá a agent umí jen pevný
  seznam operací, takže ani ovládnutý panel neznamená ovládnutý server. Terminál
  by tuhle hranici zrušil. Příkazy webu jdou spouštět v jeho **Konzoli** pod
  uživatelem webu, správa serveru jde přes SSH.
- Přeprodejci: role zůstávají správce a klient.
- **MySQL a MariaDB zároveň na jednom serveru.** Jejich balíčky se vylučují;
  podporu MySQL místo MariaDB chystá 1.37.0.

## Jak verze vzniká

Číslování je [sémantické](https://semver.org/lang/cs/): opravy zvyšují poslední
číslo, nové funkce prostřední a nekompatibilní změny první. Každá verze
s novou funkcí vyjde nejdřív jako testovací (`-rc`).

Máte nápad nebo narazíte na chybu? Založte
[issue](https://github.com/ONyklicek/wspanel/issues).

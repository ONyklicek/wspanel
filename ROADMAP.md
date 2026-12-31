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

## 1.34.0 – odkazy v proměnných webu – schváleno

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

## 1.35.0 – ochrana webů proti útokům – návrh

Volitelný modul. Nejdřív jen hlásí, blokovat začne až po zapnutí.

- [ ] limit požadavků na adresu i síť, blokování skenování webů
- [ ] rozpoznání útoku rozloženého na mnoho adres, jedno souhrnné upozornění
- [ ] režim „Pod útokem“: přísnější limity na omezenou dobu
- [ ] upozornění na zranitelné balíčky serveru (Debian Security Tracker, CISA KEV)

Velký útok, který zahltí linku, server sám nezastaví. To zůstane na
poskytovateli nebo na službě před serverem.

## 1.36.0 – zálohy a adresy webů – návrh

- [ ] dvě úložiště záloh najednou: rychlá kopie na místním disku a druhá mimo server
- [ ] pravidelná zkouška, že se záloha dá obnovit
- [ ] vlastní veřejná adresa u každého webu (CDN, jiný server, více adres)
- [ ] ověřené weby s více doménami i pro FrankenPHP worker, Node a Python

## Později

- **Více serverů v jednom panelu:** weby, databáze a pošta na různých strojích.
  Velká změna, počítá se s ní pro 2.0.
- **Další hry** v katalogu herních balíčků.
- **Další nástroje pro úlohy v Pythonu** vedle Celery (RQ, Dramatiq).

## Co se nechystá

- Kontejnery (Docker) pro provoz webů a her.
- Webový terminál s právy roota.
- Přeprodejci: role zůstávají správce a klient.
- MySQL vedle MariaDB.

## Jak verze vzniká

Číslování je [sémantické](https://semver.org/lang/cs/): opravy zvyšují poslední
číslo, nové funkce prostřední a nekompatibilní změny první. Každá verze
s novou funkcí vyjde nejdřív jako testovací (`-rc`).

Máte nápad nebo narazíte na chybu? Založte
[issue](https://github.com/ONyklicek/wspanel/issues).

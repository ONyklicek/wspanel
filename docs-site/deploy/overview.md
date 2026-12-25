---
description: Jak WSPanel nasazuje nové verze aplikací bez výpadku – releasy, sdílené soubory, přepnutí current, kontrola, rollback a vlastní příkazy po deployi.
---

# Jak deploy funguje

Deploy nasadí novou verzi aplikace **bez výpadku**. Panel připraví novou verzi
vedle běžící, a teprve když je hotová a odpovídá, web na ni přepne. Když se
cokoli nepovede, web běží dál na staré verzi.

```
Git / CI ──► releases/20261107T140000Z ──► build ──► přepnutí current ──► kontrola
                                                         │                    │
                                                  web běží dál na        když neodpovídá:
                                                  staré verzi            návrat na předchozí
```

Deploy najdete u každého webu na záložce **Deploy**.

## Tři způsoby, jak dostat kód na server

| Způsob | Kdy se hodí | Kde běží build | Návod |
|---|---|---|---|
| **Git + tlačítko nebo webhook** | běžné weby: push do `main` nasadí novou verzi | na serveru (Composer, npm) | [Deploy z Gitu](/deploy/git), [Napojení na GitHub](/deploy/github) |
| **Release nebo tag** | nasazujete jen vydané verze (`v1.4.0`) | na serveru | [Deploy z Gitu](/deploy/git#automaticky-deploy) |
| **Hotový balík z CI** | build a testy běží v GitHub Actions, na server jde hotový `tar.gz` | v CI | [Releasy a GitHub Actions](/deploy/ci) |

::: tip Doporučení
Web typu **Čisté PHP** (vlastní skripty, WordPress) deploy nepotřebuje. Soubory
stačí nahrát přes SFTP, viz [Soubory, SSH a SFTP](/sites/files).
:::

## Co deploy udělá krok za krokem

Stránka **Deploy** ukazuje kroky pro konkrétní web. Obecně proběhne toto:

1. **Stažení kódu.** Panel stáhne větev, tag nebo commit z Gitu do nového
   adresáře `releases/<čas>`. U balíku z CI ho místo toho jen rozbalí.
2. **Sdílené soubory.** Do releasu se nalinkují soubory, které mají přežít
   každý deploy: `.env` a `storage/` (Laravel), `.env.local` a `var/log`
   (Symfony). Leží v adresáři `shared/`.
3. **Composer.** `composer install --no-dev --optimize-autoloader`, pokud je
   v repozitáři `composer.json`.
4. **Assety.** `npm ci && npm run build`, pokud je volba zapnutá a v repozitáři
   je `package.json`.
5. **Framework.**
   - Laravel: migrace (`migrate --force`), `storage:link`, `optimize`,
   - Symfony: Doctrine migrace, `asset-map:compile`, `cache:warmup`.
6. **Vlastní příkazy**, pokud jste nějaké zadali (viz níže).
7. **Přepnutí.** Odkaz `current` se jednou atomickou operací přepne na nový
   release. PHP-FPM se plynule znovu načte, nebo se vymění proces aplikace.
   Restartují se i workery.
8. **Kontrola.** Panel pošle na web požadavek. Když web vrátí chybu 5xx a máte
   zapnutý automatický rollback, vrátí se předchozí release.
9. **Úklid.** Smažou se starší releasy nad nastavený počet.

Průběh sledujete živě v **Logu** na stránce Deploy. Deploy je hotový, když log
skončí řádkem `✓ deployed`. Každý deploy zůstane v **Historii**.

::: info Poznámka
Když kterýkoli krok selže, web se nepřepne a běží dál na staré verzi. V logu
je přesně vidět, který příkaz selhal a co vypsal.
:::

Každý krok běží pod uživatelem webu, bez práv roota, a smí zapisovat jen do
adresáře svého webu. Celý deploy má limit 30 minut.

### Adresáře webu

| Adresář | Co obsahuje |
|---|---|
| `releases/<čas>` | jednotlivé nasazené verze, nejnovější a několik starších pro rollback |
| `shared/` | soubory společné všem releasům: `.env`, `storage/`, nahrané soubory |
| `current` | odkaz na release, ze kterého web právě běží |

Soubory webu můžete dál upravovat přes SSH nebo SFTP. Změny v releasu ale
příští deploy nahradí novou verzí z Gitu; trvalé změny patří do repozitáře nebo
do `shared/`.

## Nastavení deploye

**Deploy → Nastavení** otevře okno **Nastavení deploye**:

| Volba | Význam |
|---|---|
| **Repozitář** | SSH adresa (`git@github.com:firma/app.git`) nebo veřejné `https://`. Prázdné pole znamená, že se web nasazuje jen z CI. |
| **Větev** | větev, kterou nasazuje tlačítko Deploy a automatický deploy |
| **Spouštět migrace (artisan migrate --force)** | u Symfony **Spouštět Doctrine migrace** |
| **Buildit assety (npm ci + npm run build)** | build frontendu na serveru |
| **Stránka údržby během migrací** | návštěvníci uvidí „Probíhá údržba“ od migrací do chvíle, kdy nový release odpovídá |
| **Stahovat balíčky pokaždé znovu (bez cache)** | Composer, npm a uv si nenechají cache ve složce `tmp` webu; stará se smaže při dalším deployi. Deploy trvá déle a potřebuje dostupné zdroje balíčků. Platí i pro příkazy v konzoli webu, ne pro vlastní práci přes SSH. |
| **Když nový release neodpovídá, vrátit předchozí** | release, který neodpovídá, se nepustí k návštěvníkům; když selže až po přepnutí, web se vrátí na předchozí. Vypnuto: web v režimu Classic se přepne i tak. |
| **Držet releasů** | kolik verzí nechat na disku pro rychlý rollback (2 až 10) |
| **Vlastní příkazy po deployi (artisan)** | u Symfony `bin/console`, viz níže |
| **Konfigurace z deploye má přednost (.env z CI / GitHub Secrets)** | viz [.env z CI](/deploy/ci#env-z-github-secrets) |
| **Předat aplikaci nasazenou verzi (APP_VERSION)** | každý deploy zapíše verzi do `.env` webu, viz [Verze aplikace](#verze-aplikace-app-version) |
| **Produkční OPcache (nekontrolovat změny souborů)** | jen v režimu Classic; rychlejší, ruční úpravy přes SFTP se projeví až po restartu nebo dalším deployi |

## Bez výpadku (zero-downtime)

- **Build vedle běžícího webu.** Composer, npm, migrace, optimalizace a vlastní
  příkazy proběhnou dřív, než se cokoli přepne. Návštěvníci mezitím dostávají
  starou verzi.
- **Zkouška před přepnutím.** Panel nový release nejdřív sám vyzkouší. Když
  neodpovídá nebo vrací chybu 5xx, k návštěvníkům se vůbec nedostane a web běží
  dál na předchozím.
- **Režim Classic (PHP-FPM).** Nové požadavky jdou hned na nový release. PHP
  procesy webu dokončí požadavek, který mají, a skončí; pro nové požadavky se
  spustí nové. FPM se nenačítá znovu, takže na deploy nečeká žádný jiný web
  a ani dlouhý požadavek se neutne.
- **Režim Worker (FrankenPHP / Octane), Node a Python.** Web má dva sloty. Nový
  release naběhne ve volném, a teprve když odpovídá, pošle na něj proxy nové
  požadavky. Starý proces doběhne (nejvýš 5 minut) a skončí. Během přepnutí
  běží oba, počítejte s pamětí pro dva.
- **Soubory předchozího buildu.** Kdo má stránku otevřenou z doby před deployem,
  dostane ještě den její CSS a JavaScript (Laravel s Vite, Symfony, Next.js).
- **Workery (fronty, Horizon, Messenger, Pulse).** Každý release má vlastní
  instanci workeru:
  - nová instance s novým kódem se spustí hned a bere nové úlohy,
  - stará rozdělanou úlohu dokončí **se starým kódem** a novou už nevezme
    (nejvýš hodinu, fronta mezitím nestojí),
  - release, ze kterého stará instance ještě běží, se při úklidu nesmaže.
- **Plánovač a Reverb** se nesmí spustit dvakrát. U nich nejdřív skončí starý
  proces a pak naběhne nový.

::: warning Pozor
Migrace běží před přepnutím, takže chvíli běží starý kód nad novým schématem
databáze. Pište migrace zpětně kompatibilně: sloupec nejdřív přidejte a
odeberte ho až v dalším releasu. Když to nejde, zapněte **Stránka údržby během
migrací**.
:::

## Rollback

1. Na stránce **Deploy** otevřete **Další → Rollback**.
2. Vyberte release, na který se chcete vrátit.
3. Potvrďte. Web se okamžitě přepne zpět, bez nového buildu, a workery se
   vrátí s ním.

::: warning Pozor
Databázové migrace se při rollbacku **nevracejí**. Pokud je potřeba, vraťte je
ručně, například přes SSH příkazem `php artisan migrate:rollback`.
:::

Automatický rollback (volba **Když nový release neodpovídá, vrátit předchozí**)
release, který neodpovídá nebo vrací chybu 5xx, k návštěvníkům vůbec nepustí.
Když selže až po přepnutí, `current` se vrátí na předchozí verzi.

## Hlídání deployů

Panel 30 minut po každém úspěšném deployi porovná web s dvěma hodinami před ním:

- **chyby 5xx:** jaký podíl požadavků skončil chybou serveru,
- **rychlost stránek:** p95 doby odpovědi bez statických souborů,
- **nové chyby:** chyby, které se poprvé objevily právě v novém releasu (záložka [Výkon a chyby → Chyby](/sites/tools#chyby-aplikace)).

Výsledek je u deploye v historii jako štítek **po deployi v pořádku**, **po deployi hůř** nebo **zhoršil web**. Důvody uvidíte po najetí myší nebo v detailu deploye. V grafech Návštěvnosti je každý deploy svislá čára, červená, když web zhoršil. O zhoršení panel dá vědět v [notifikacích](/server/notifications).

Volba **Když deploy výrazně zhorší web, vrátit předchozí release** (Deploy → Nastavení) při výrazném zhoršení vrátí web sám na předchozí release. Výrazné zhoršení znamená výrazně víc chyb 5xx, nebo novou chybu, která se opakuje aspoň desetkrát. Pomalejší stránky samy o sobě rollback nespustí. Při malém provozu (pod 20 požadavků) se nerozhoduje.

## Vlastní příkazy po deployi

V **Nastavení deploye** můžete zadat příkazy konzole aplikace, jeden na řádek.
Úvodní `artisan` nebo `bin/console` psát nemusíte:

```
install:permissions
livewire:publish --assets
```

- Běží po migracích a optimalizaci, před přepnutím na nový release.
- Když některý selže, nový release se nepoužije a web zůstane na staré verzi.
- Jde spustit jen příkazy konzole aplikace s argumenty. Shell ani jiné programy
  spustit nejdou.

## .env aplikace

Konfigurace aplikace je ve sdíleném souboru, společném všem releasům
(`shared/.env`, u Symfony `shared/.env.local`). Upravíte ho v **Deploy →
Další → .env**.

- Hodnoty databáze a pošty (`DB_*`, `MAIL_*`, `MAILER_DSN`) zapisuje panel sám.
- `APP_KEY` (Laravel) a `APP_SECRET` (Symfony) vygeneruje první deploy.
- Chybějící klíče doplní deploy z `.env.example`, viz
  [Deploy z Gitu](/deploy/git#env-z-env-example).
- Změny se u webů v režimu Classic projeví hned (Laravel s `optimize` až po
  dalším deployi nebo restartu), u webů v režimu Worker, Node.js a u workerů
  až po **Restartovat**.

Podrobněji o proměnných: [Proměnné prostředí](/sites/environment).

## Verze aplikace (APP_VERSION)

Aplikace se dozví, která verze je nasazená, když v **Deploy → Nastavení**
zapnete **Předat aplikaci nasazenou verzi (APP_VERSION)**. Každý deploy
(tlačítko, webhook, sledování repozitáře i build z CI) pak zapíše do `.env` webu:

- **tag**, když se nasazuje release nebo tag (`APP_VERSION="v1.4.0"`),
- **zkrácený commit**, když se nasazuje větev (`APP_VERSION="f7037c4"`).

V Laravelu ji zpřístupněte v `config/app.php` a čtěte přes `config('app.version')`:

```php
'version' => env('APP_VERSION', 'dev'),
```

- Platí od dalšího deploye po zapnutí.
- Když deploy selže nebo se web vrátí na starší release, vrátí se i jeho verze.
- Zapnutý přepínač má přednost před `APP_VERSION` z CI a z Prostředí.
- Vypnutím se klíč z `.env` odebere.

Nasazenou verzi ukazuje i **Přehled** webu, bez ohledu na přepínač.

## Řešení problémů

| Hláška v logu | Co s tím |
|---|---|
| **Composer failed** | V logu je výstup Composeru. Nejčastěji chybí rozšíření PHP, nebo neprošel skript `post-install-cmd`. |
| **the new release does not answer: 500** | Aplikace na nové verzi padá. Podívejte se do logů webu (**Logy**). Nejčastěji chybí `APP_KEY` nebo jiná hodnota v `.env`. |
| **Permission denied (publickey)** | Deploy klíč není u repozitáře, viz [Deploy klíč](/deploy/git#deploy-klic). |
| **Deploy nelze spustit** | Web je vypnutý (nejdřív ho zapněte), nebo už běží jiný deploy. |
| Tlačítko **Deploy** je neaktivní | V **Nastavení deploye** chybí repozitář; web se pak nasazuje jen z CI. |

Další problémy s buildem z CI, `public/storage` a FrankenPHP:
[Převod existujícího projektu](/deploy/existing-project#reseni-problemu).

## Související

- [Deploy z Gitu](/deploy/git)
- [Napojení na GitHub](/deploy/github)
- [Releasy a GitHub Actions](/deploy/ci)
- [Procesy a workery](/sites/workers)

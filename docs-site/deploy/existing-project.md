---
description: Průvodce převodem existující aplikace Laravel na WSPanel – web a databáze, build v GitHub Actions, .env, první deploy, první uživatel, workery, FrankenPHP a GitHub.
---

# Převod existujícího projektu

Postup, jak na WSPanel převést skutečnou aplikaci Laravel, která už má vlastní
build v GitHub Actions, privátní Composer balíčky, fronty (Horizon), WebSockety
(Reverb) a plánovač. Postup byl ověřen na produkčním intranetu (Laravel 13,
Livewire 4, Horizon, Reverb, Pulse) v režimu PHP-FPM i FrankenPHP.

Pro jednodušší aplikace bez vlastního CI stačí
[Deploy z Gitu](/deploy/git) nebo [Napojení na GitHub](/deploy/github).

## Přehled

```
GitHub Release ──▶ Action: checkout, composer --no-dev, npm build, .env, tar.gz
                                   │  POST /api/deploy/<id>/artifact (CI token)
                                   ▼
panel: rozbalit → sloučit .env → shared/ → údržba → migrace → storage:link
       → optimize → vlastní příkazy → přepnout current → kontrola → workery
                                   │
                                   ▼
Action čte stav a selže, když deploy selže nebo se vrátí zpět
```

Server nic nestahuje ani nebuildí, takže nepotřebuje přístup k privátním
balíčkům ani Node.js.

::: tip Doporučení
Postupujte po krocích a v tomto pořadí. Do režimu FrankenPHP přecházejte až po
prvním funkčním deployi v PHP-FPM; případné chyby se tak hledají po jedné.
:::

## 1. Web v panelu

1. **Weby → Nový web:** doména, režim **Classic (PHP-FPM)**, framework
   Laravel a verze PHP podle `composer.json`. Viz [Založení webu](/sites/create).
2. **Databáze:** založte databázi webu. Panel zapíše `DB_*` do sdíleného
   `.env`. Viz [Databáze](/databases/overview).
3. **Valkey:** zapněte ho v nastavení webu a zvolte použití pro cache, session
   a fronty. Panel zapíše `REDIS_*`, `CACHE_STORE`, `SESSION_DRIVER`
   a `QUEUE_CONNECTION`. Pro Horizon nastavte politiku, která nic nemaže
   (`noeviction`), a ukládání na disk. Viz [Valkey a Redis](/sites/valkey).
4. **Deploy → Nastavení:**
   - **Repozitář** nechte prázdný: web se nasazuje jen z CI,
   - **Vlastní příkazy po deployi (artisan):** to, co dnes dělá post-deploy
     skript na starém serveru, kromě toho, co panel dělá sám (`migrate
     --force`, `storage:link`, `optimize`). Například `install:permissions`,
   - **Stránka údržby během migrací:** zapněte, když migrace mění schéma, se
     kterým starý kód nepoběží.
5. **Deploy → Další → GitHub Actions / CI → Vytvořit CI token** a uložte ho
   v GitHubu jako secret `WSPANEL_TOKEN`. Nebo to nechte na panelu přes
   [napojení na GitHub](/deploy/github).
6. Workery přidejte **až po prvním deployi** (krok 6). Do té doby není co
   spouštět.

## 2. Build v GitHub Actions

Kompletní workflow je v [Releasy a GitHub Actions](/deploy/ci#kompletni-ukazkovy-workflow-laravel).
U skutečného projektu se osvědčily tyto kroky:

```sh
# Laravel potřebuje adresáře pro package:discover (post-autoload-dump)
mkdir -p storage/framework/{cache,sessions,views} bootstrap/cache

# Privátní Composer repozitář: přihlášení ze secrets, ne z auth.json v repozitáři
composer config http-basic.packages.example.com "$COMPOSER_USER" "$COMPOSER_PASSWORD"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

npm ci || (rm -rf node_modules && npm install)   # npm ci může padat na volitelných závislostech
npm run build

# .env pro produkci: šablona + produkční hodnoty + GitHub vars/secrets
cp .env.example .env    # pak APP_ENV=production, APP_DEBUG=false, APP_URL=…

rm -rf .git .github node_modules tests .idea auth.json
tar --exclude='storage/logs/*' -czf /tmp/build.tar.gz .
```

- **`auth.json` nepatří do repozitáře ani do balíku.** Obsahuje přihlášení
  k privátnímu Composer repozitáři a s balíkem by skončil na serveru.
- **Balení na macOS:** `COPYFILE_DISABLE=1 tar …`, jinak v releasu skončí
  soubory `._*`.
- **Velikost:** běžná aplikace s `vendor/` a buildem má desítky MB. Limit je
  512 MB.
- **`APP_KEY`** do `.env` v CI nedávejte. Panel ho při prvním deployi
  vygeneruje. Přenášíte-li aplikaci se stávajícími daty (šifrovaná pole,
  relace), vložte původní klíč jednou ručně v **Deploy → Další → .env**.
- **`VITE_*` proměnné** (například klíč Reverbu pro Echo) se zapékají do
  JavaScriptu při buildu. Musí být v `.env` už v CI.

## 3. Jak panel zachází s .env

Na serveru je jeden sdílený `.env`, nalinkovaný do každého releasu. `.env`
z balíku se do něj při deployi sloučí:

- klíče, které nastavuje panel (`DB_*`, `MAIL_*`, `REDIS_*`, ovladače zvolené
  u Valkey, Reverb), zůstanou podle panelu,
- všechno ostatní se vezme z balíku,
- s volbou **Konfigurace z deploye má přednost (.env z CI / GitHub Secrets)**
  platí `.env` z balíku celý.

Výsledek uvidíte v **Deploy → Další → .env**. Podrobnosti:
[.env z GitHub Secrets](/deploy/ci#env-z-github-secrets).

## 4. První deploy a co zkontrolovat

Vydejte release (nebo spusťte workflow) a sledujte log v **Historii** na
stránce Deploy. Úspěšný deploy vypadá zhruba takto:

```
==> Unpack artifact
==> .env from the release: 105 values taken into shared/.env; kept as the panel set them: …
==> APP_KEY            none in shared/.env: a new one was generated
==> Link shared files  .env, storage -> shared/
==> Build              skipped: the artifact was built in CI
==> Maintenance page up (migrations)
==> Migrations
==> Storage link
==> Optimize
==> artisan install:permissions
==> current -> releases/…
health: HTTP 302
==> Maintenance page down
```

Kontrolní seznam:

- **`health: HTTP 302`** je v pořádku (přesměrování na přihlášení). Panel
  považuje za funkční každou odpověď kromě 5xx.
- **`public/storage`** je odkaz na `storage/app/public`. Pokud repozitář
  verzuje `public/storage/.gitignore`, je to složka a nahrané veřejné soubory
  by nebyly vidět. Panel takovou složku (obsahuje-li jen soubory začínající
  tečkou) sám nahradí odkazem a v logu to uvede. Soubor z repozitáře přesto
  doporučujeme odebrat.
- **Logy aplikace** (`storage/logs`, přes SFTP nebo v **Logy** u webu) jsou
  bez chyb.
- **Přihlášení:** projděte pár stránek za přihlášením. Na prázdné databázi
  je potřeba první účet (krok 5).

## 5. První uživatel na prázdné databázi

Generické příkazy pro založení uživatele selžou, když tabulka `users` vyžaduje
další sloupce (uživatelské jméno, stav schválení, ověřený e-mail). Spolehlivá
cesta je SSH (viz [Soubory, SSH a SFTP](/sites/files)) a `tinker` v aktuálním
releasu:

```sh
cd ~/current
php artisan tinker --execute '
$u = App\Models\User::forceCreate([
  "name" => "Admin", "email" => "admin@example.com",
  "password" => Hash::make("…"), "email_verified_at" => now(),
]);'
```

Sloupce upravte podle své aplikace. Druhou možností je přenést databázi ze
starého serveru, viz [Přesun z jiného hostingu](/sites/migration).

## 6. Workery

U webu otevřete **Další → Přidat worker** a přidejte, co aplikace používá,
například **Horizon**, **plánovač** a **Reverb** (Pulse se sbírá přes
plánovač). Panel ke každému workeru připraví, co potřebuje: Horizon zapne
Valkey, Reverb dostane port, klíče a cestu `/app` na doméně webu. Viz
[Procesy a workery](/sites/workers).

Co vypadá podezřele, ale je v pořádku:

- **Reverb a Valkey poslouchají na nízkém portu** (třeba 606, 607). Porty webů
  jsou záměrně pod 1024, aby je nemohl obsadit jiný web.
- **Horizon píše „Worker STOPPED Interrupted“.** Při `balance => auto` Horizon
  workery sám přidává a ubírá. Chyba to není, pokud se služba neustále
  nerestartuje (**Server → Služby**).
- **Po deployi běží chvíli dvě instance workeru.** Stará dokončuje rozdělanou
  úlohu, nová už bere nové. Plánovač nikdy dvakrát.

## 7. Přechod na FrankenPHP

V režimu Worker zůstává aplikace v paměti mezi požadavky a odpovídá výrazně
rychleji (u ověřovaného intranetu přihlašovací stránka za ~16 ms místo desítek
ms).

1. **V repozitáři** (jednou):
   ```sh
   composer require laravel/octane
   php artisan octane:install --server=frankenphp
   ```
   Příkaz vytvoří `public/frankenphp-worker.php`, bez kterého web v režimu
   Worker nepoběží.
2. Ověřte, že je kód **worker-safe**: žádný stav ve statických proměnných ani
   singletonech mezi požadavky. Viz dokumentace Laravel Octane.
3. Nasaďte release s Octane ještě v PHP-FPM. Nic se nezmění.
4. U webu otevřete **Nastavení → Běh a PHP → Režim → Worker (FrankenPHP)**.
   Přepnutí proběhne bez výpadku.
5. Další releasy nasazujte jako obvykle. Po deployi panel vymění PHP workery
   FrankenPHP bez výpadku.

Co se tím změní:

- web obsluhuje FrankenPHP s vlastním zabudovaným PHP (jiná minor verze než
  systémové PHP je normální),
- `php` v SSH a v krocích deploye je PHP z FrankenPHP,
- **workery webu (Horizon, fronty, plánovač, Reverb) dál běží na systémovém
  PHP.** Potřebná rozšíření PHP proto musí být nainstalovaná i v systémovém
  PHP. Viz [PHP](/sites/php).

## 8. Napojení na GitHub

Místo ručního kopírování tokenu můžete web napojit na repozitář přes GitHub
API: menu účtu → **Integrace** → **Propojit s GitHubem**, pak u webu
**Deploy → GitHub**. Deploye se pak ukazují přímo v GitHubu (Deployments)
s odkazem na web a log. Postup se snímky obrazovky je v
[Napojení na GitHub](/deploy/github).

Nasazujete-li hotový build z CI, nechte v okně **Napojit na GitHub** zvolenou
kontrolu repozitáře a automatický deploy z Gitu vypněte, aby se release
nenasadil dvakrát.

## Řešení problémů

| Příznak | Příčina | Řešení |
|---|---|---|
| `storage:link` hlásí „link already exists“, nahrané soubory nejsou vidět | repozitář verzuje `public/storage/.gitignore` | panel složku nahradí odkazem; soubor z repozitáře odeberte |
| v releasu jsou soubory `._*` | `tar` na macOS | `COPYFILE_DISABLE=1 tar …` |
| příkaz pro založení uživatele hlásí „Field … doesn't have a default value“ | aplikace má vlastní povinné sloupce | první účet přes `tinker` (krok 5) |
| po přihlášení „Čeká na schválení“ nebo „Potvrďte e-mail“ | pravidla aplikace | nastavte stav účtu a `email_verified_at` (krok 5) |
| web v režimu Worker vrací 502 | chybí `public/frankenphp-worker.php` nebo Octane | krok 7.1 |
| aplikace po prvním deployi vrací 500 | chybí hodnota v `.env` | doplňte ji v **Deploy → Další → .env** a spusťte deploy znovu |

## Související

- [Releasy a GitHub Actions](/deploy/ci)
- [Jak deploy funguje](/deploy/overview)
- [Procesy a workery](/sites/workers)
- [Laravel, Symfony a WordPress](/sites/frameworks)

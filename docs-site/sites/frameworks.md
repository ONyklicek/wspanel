---
description: Co WSPanel nastaví sám pro Čisté PHP a WordPress, Laravel, Symfony a Inertia SSR a co je potřeba udělat v aplikaci.
---

# Laravel, Symfony a WordPress

Pole **Typ aplikace** u webu určuje, jak panel web připraví: adresáře ve
`shared/`, klíče v `.env`, nabízené workery a kroky deploye. Díky tomu se
služby, které panel spouští (databáze, Valkey, pošta, Reverb), vždy shodují
s nastavením aplikace a nic z toho nemusíte psát ručně.

| Typ aplikace | Sdílený `.env` | Sdílené složky | Deploy |
|---|---|---|---|
| **Čisté PHP (bez frameworku)** | `shared/.env` | | není potřeba, soubory nahrajete přes SFTP |
| **Laravel** | `shared/.env` | `storage/` | Composer, npm, migrace, `storage:link`, `optimize` |
| **Symfony** | `shared/.env.local` | `var/log/` | Composer, npm, Doctrine migrace, `asset-map:compile`, `cache:warmup` |

## Aplikace jedním klikem

**Weby → Nová aplikace** založí web, jeho databázi a rovnou i aplikaci:

- **WordPress:** stáhne aktuální verzi z wordpress.org a ověří ji kontrolním
  součtem. `wp-config.php` uloží o úroveň výš než kořen webu (návštěvník se
  k němu nedostane) a doplní do něj přístup k databázi (MariaDB) a náhodné
  klíče. Název webu a účet správce dokončíte ve WordPressu. WordPress se
  aktualizuje sám a soubory zůstávají upravitelné přes SFTP.
- **Laravel / Symfony:** nasadí oficiální kostru (`laravel/laravel`,
  `symfony/skeleton`) jako běžný deploy, s novým `APP_KEY` / `APP_SECRET`.
  Pak v **Deploy → Nastavení** zadejte vlastní repozitář.

Engine a název databáze zvolíte v okně (prázdný název = podle domény).
WordPress má databázi vždy v MariaDB. U Laravelu a Symfony jde založení
databáze vypnout; aplikace pak použije, co má ve svém `.env` (Laravel ve
výchozím stavu SQLite).

## Čisté PHP a WordPress

Pro weby bez frameworku zvolte typ **Čisté PHP (bez frameworku)**. Deploy
z Gitu nepotřebujete, soubory nahrajete přes SFTP:

1. Na detailu webu otevřete **Nastavení → Přístup → SSH / SFTP** a zvolte
   **Jen SFTP**. Vložte veřejný klíč, nebo zvolte **Vygenerovat heslo**.
2. Připojte se SFTP klientem (FileZilla, Cyberduck, WinSCP, `sftp`):
   - server: doména panelu nebo IP serveru, port 22,
   - uživatel: `web_<doména>`,
   - heslo nebo klíč.
3. Nahrajte web do složky `public_html/` a přepište úvodní `index.php`.
4. Databázi založte v **Další → Nová databáze**. Přístupové údaje zapíše panel
   do `~/shared/.env` (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`,
   `DB_PASSWORD`) a najdete je i v **Přístupové údaje** webu. Vložte je do
   konfigurace aplikace.

### Ruční instalace WordPressu

1. Stáhněte a rozbalte WordPress.
2. Obsah složky `wordpress/` nahrajte do `public_html/`.
3. Založte databázi webu a údaje z **Přístupové údaje** vepište do
   `wp-config.php`.
4. Otevřete web a dokončete instalaci.

::: warning Pozor
PHP webu nesmí spouštět příkazy (`exec`, `shell_exec`, `proc_open`…) a vidí
jen adresář svého webu. Pluginy, které to vyžadují, nebudou fungovat
([PHP](/sites/php)).
:::

Přesun hotového webu z cPanelu, jiného panelu nebo serveru bez panelu
popisuje [Migrace na WSPanel](/migration/overview).

## Laravel

### Co panel nastaví sám {#co-panel-nastavi-sam}

| Akce v panelu | Co se zapíše do `.env` |
|---|---|
| první deploy | `APP_KEY`, pokud ve sdíleném `.env` ještě není (pak se drží) |
| nová databáze | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Valkey / Redis | `REDIS_CLIENT=phpredis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT`, `REDIS_PASSWORD`; podle zvoleného použití `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` = `redis` (jinak `database`) |
| worker **Reverb** | `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID/KEY/SECRET` (vygenerované jednou), `REVERB_HOST=127.0.0.1` a port Reverbu, `VITE_REVERB_HOST=<doména>`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https` |
| worker **Horizon** | zapne Valkey webu (nic nemaže, ukládá na disk), `QUEUE_CONNECTION=redis` |
| worker **Pulse** s ingestem z Redisu | zapne Valkey, `PULSE_INGEST_DRIVER=redis` |
| worker **Inertia SSR** | `INERTIA_SSR_URL=http://127.0.0.1:<port>`, `INERTIA_SSR_ENABLED=true` |
| pošta | `MAIL_*` podle režimu pošty (odesílá, nebo zachytává v Mailpitu) |

Klíče, které panel nezná, nechává beze změny. Valkey nejde vypnout, dokud web
má Horizon nebo Pulse s ingestem z Redisu.

### Co udělá deploy

1. Stáhne kód (nebo rozbalí balík z CI) do nového releasu.
2. Nalinkuje `.env` a `storage/` ze `shared/`.
3. `composer install --no-dev --optimize-autoloader`.
4. `npm ci && npm run build`, je-li zapnuto a v repozitáři je `package.json`.
5. `artisan migrate --force`, `storage:link`, `optimize` a vaše vlastní
   příkazy.
6. Přepne `current` na nový release, restartuje PHP a workery a ověří, že web
   odpovídá.

Když repozitář verzuje složku `public/storage` (např. jen
s `.gitignore`), deploy ji nahradí odkazem na `storage/app/public`, aby byly
nahrané veřejné soubory vidět. Podrobně: [Jak deploy funguje](/deploy/overview).

### Reverb

- Prohlížeče se připojují na `wss://<doména>/app/…`. Proxy předá WebSocket
  Reverbu na port, který mu přidělil panel. HTTPS končí na proxy.
- HTTP API Reverbu (`/apps`) zvenku dostupné není: aplikace na něj posílá
  události přímo na serveru.
- `VITE_REVERB_*` se do frontendu dostanou při `npm run build`. Když buildíte
  v CI, musí být v `.env` už tam.

### Více domén

Jedna aplikace Laravel může obsluhovat několik domén přes `Route::domain()`,
viz [Domény a HTTPS](/sites/domains-ssl#jeden-web-na-vice-domenach).

## Symfony

- Konfigurace serveru je v `shared/.env.local`. `.env` v repozitáři zůstává
  šablonou s výchozími hodnotami.
- Panel zapisuje `DATABASE_URL` (databáze), `REDIS_URL` (Valkey webu)
  a `MAILER_DSN` (pošta).
- `APP_SECRET` vygeneruje první deploy.
- Deploy spustí Doctrine migrace (je-li zapnuto), `asset-map:compile`
  a `cache:warmup` v prostředí `prod`. Logy jsou ve sdíleném `var/log/`.
- Workery: **Messenger** (`messenger:consume async`) a **Plánovač**
  (`messenger:consume scheduler_default`), viz
  [Procesy a workery](/sites/workers).
- Režim **Worker (FrankenPHP)** funguje se Symfony 7.4+ přes Symfony Runtime
  ([PHP](/sites/php#frankenphp)).

## Inertia SSR (Laravel s Vue, React nebo Svelte) {#inertia-ssr}

Worker **Inertia SSR** spustí SSR server Inertie vedle PHP webu. Laravel se
k němu obrátí při každém požadavku a stránka přijde vykreslená už ze serveru.

1. Přidejte worker: **Další → Přidat worker → Inertia SSR**.
2. Upravte aplikaci, aby převzala port od panelu. Panel po přidání workeru
   zkontroluje, jestli úpravy máte, a napíše, co chybí:

   `config/inertia.php`:

   ```php
   'ssr' => [
       'enabled' => true,
       'url' => env('INERTIA_SSR_URL', 'http://127.0.0.1:13714'),
   ],
   ```

   `resources/js/ssr.ts` (nebo `.tsx`):

   ```ts
   createServer((page) => createInertiaApp({ /* … */ }),
       Number(process.env.INERTIA_SSR_PORT) || 13714)
   ```

3. Nasaďte. Deploy po `npm run build` spustí i `npm run build:ssr` (skript ze
   starter kitů: `vite build && vite build --ssr`) a worker poběží s bundlem
   `bootstrap/ssr/ssr.js` nového releasu.

::: info Poznámka
Port přidělí panel z chráněného rozsahu, stejně jako u Reverbu. Žádný jiný web
ho nemůže obsadit a podvrhnout vlastní HTML. Výchozí port Inertie (13714) by si
weby na jednom serveru přetahovaly.
:::

## Související

- [Procesy a workery](/sites/workers)
- [Proměnné prostředí](/sites/environment)
- [Jak deploy funguje](/deploy/overview)
- [Převod existujícího projektu](/deploy/existing-project)

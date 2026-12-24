---
description: "Panel WSPanelu v Laravelu: adresáře, komunikace s agentem, dlouhé operace, oprávnění, API a plánovač."
---

# Panel (Laravel)

Panel je aplikace Laravel 13 s UI postaveným na **WireStack** (Livewire 4,
balíčky `nyoncode/wire-*`: tabulky, formuláře, stránky, administrační
rozhraní). Běží jako neprivilegovaný uživatel `panel` a všechno, co potřebuje
roota, žádá od [agenta](/developers/agent).

## Stack

| Co | Verze / volba |
|---|---|
| PHP | `^8.3`, v produkci 8.4 |
| Laravel | 13 |
| UI | WireStack 2.10 (wire-core, wire-forms, wire-table, wire-panels, wire-admin), Livewire 4 |
| přihlášení | Fortify, 2FA (TOTP), passkeys |
| frontend | Vite 8, Tailwind CSS 4, CodeMirror 6, Chart.js 4 |
| databáze | SQLite (`/srv/panel/shared/database.sqlite`) |
| fronta, cache, session | ovladač `database` |
| testy | PHPUnit 13, Pint |

V produkci běží panel ve třech službách: **`panel-web`** (Caddy předává
požadavky do PHP-FPM poolu `[panel]`), **`panel-queue`**
(`artisan queue:work --tries=1 --timeout=3600`) a **`panel-scheduler`**
(`artisan schedule:work`).

## Adresáře

| Adresář | Obsah | Příklad |
|---|---|---|
| `app/Actions/<Oblast>/` | doménová logika, volá agenta; třídy `Manage*` z kontejneru | `Actions/Databases/ManageDatabases.php` |
| `app/Livewire/Pages/` | samostatné stránky WirePanels | `ModulesPage.php`, `HelpPage.php` |
| `app/Livewire/<Oblast>/` | seznamy, detaily a záložky prostředků | `Sites/ViewSite`, `SiteDeploy` |
| `app/Livewire/Concerns/` | sdílené chování stránek | `WatchesAgentTasks`, `TranslatesPageText` |
| `app/Wire/Resources/` | popisy prostředků (tabulka, stránky, hledání) | `DatabaseResource.php` |
| `app/Wire/` | akce, formuláře, relation managery | `Wire/Actions/Action.php` |
| `app/Services/` | integrace: agent, DNS, GitHub, pošta, notifikace, webhooky | `Services/Agent/AgentClient.php` |
| `app/Support/` | statické pomocníky | `Toast`, `Features`, `Limits`, `AgentTasks`, `Handbook` |
| `app/Models/`, `app/Enums/` | Eloquent modely, výčty s `HasLabel`/`HasColor` | `Site`, `UserRole` |
| `app/Http/Controllers/Api/` | REST API v1 | `V1Controller`, `GamesController` |
| `app/Console/Commands/` | příkazy `panel:*` pro plánovač | `panel:sync`, `panel:alerts` |
| `app/Dashboards/` | Přehled a Vytížení | |

UI připojuje `Route::wire('panel')` v `routes/web.php`. REST API se registruje
v `bootstrap/app.php` (soubor `routes/api.php` neexistuje).

## Komunikace s agentem

```php
$out = app(AgentClient::class)->call('site.health', ['domain' => $site->domain]);
```

`AgentClient::call(string $op, array $params = []): array` otevře socket
(`AGENT_SOCKET`, výchozí `/run/panel-agent.sock`), pošle požadavek a vrátí
`output`. Při chybě vyhodí `AgentException`:

- `errorCode` je kód agenta, nebo vlastní kód klienta: `unreachable`
  (spojení do 5 s), `timeout` (300 s, `config/agent.php`), `no_response`,
  `unknown`,
- `getMessage()` je česká hláška z `AgentMessages`, původní anglický text
  je v `$raw`.

Klient je singleton. Testy ho nahrazují mockem, viz [Testování](/developers/testing#panel).

## Dlouhé operace a živé UI

Pravidlo: nic, co může trvat déle než pár sekund, neběží v požadavku
prohlížeče.

| Situace | Nástroj |
|---|---|
| asynchronní operace agenta (vrací `job_id`) | `AgentTasks::start($job, $op, $text, 'Třída@metoda', $subject)` |
| více kroků v panelu (třeba několik operací za sebou) | `AgentTasks::queue($op, $text, Třída::class, 'metoda', $args)` → úloha `RunPanelTask` ve frontě |
| krátké čekání na úlohu v kódu | `app(AgentJobs::class)->await($jobId, 20)` |

Obojí vytvoří model `AgentTask` (`running` → `settling` → `done`/`failed`).
Obsluha `Třída@metoda` se zavolá **právě jednou** po dokončení.

UI se aktualizuje pollingem Livewire, ne broadcastingem:

- `Livewire/TaskIndicator` v horní liště (`wire:poll.3s`, jen když něco běží),
- `WatchesAgentTasks` na stránce prostředku (úlohy daného webu, databáze…),
- po dokončení obě pošlou událost `agent-task-finished`, na kterou stránky
  reagují obnovením dat (`RefreshesWhenTasksEnd`),
- `RunningTasks::has()` řídí spinnery tlačítek,
- plánovač každou minutu volá `AgentTasks::settleAll()` pro úlohy, které
  nikdo nesleduje.

## Oprávnění

- **Role:** `UserRole` = `admin` | `client`.
- **Gates** v `AppServiceProvider::boot`: `admin`, `clients` (správce
  a zapnutý modul), `games`, `game-packages`. Adresář `app/Policies` není.
- **Klienti:** modely s `OwnedByClient` filtruje globální scope podle
  `CurrentClient::id()` a při vytvoření ho doplní. Správce může jednat jako
  klient (`Impersonation`).
- **Limity balíčků:** `Limits::assertCanAdd($client, 'databases')` vyhodí
  `LimitReachedException`.
- **2FA:** `EnsureTwoFactor` podle nastavení `security.require_2fa`
  (`none` | `clients` | `all`).
- **Stránka** deklaruje oprávnění statickou vlastností `$permission`.

## REST API a CLI

- `/api/v1` (`V1Controller`, `GamesController`), autentizace tokenem
  `wspa_…` (`AuthenticateApiToken`; uložen jen hash, příznak zápisu,
  expirace). Limity: `api-v1` 120/min, `ci-deploy` 60/min, `webhooks` 30/min.
- `/api/deploy/{hook}` pro deploy z CI, `/hooks/deploy/{hook}` pro webhooky
  Git hostingu (ověřené podpisem).
- Specifikace: `docs/openapi.yaml` (OpenAPI 3.1). Uživatelská reference:
  [REST API](/reference/api), [CLI](/reference/cli).
- Chyby pod `api/*` se vracejí jako JSON.

Nový endpoint: metoda v kontroléru, route v `bootstrap/app.php`, kontrola
oprávnění a vlastnictví, test v `tests/Feature/ApiV1Test.php`, záznam
v `openapi.yaml` a v referenci API.

## Plánovač

`routes/console.php`, všechny úlohy s `withoutOverlapping`:

| Interval | Úlohy |
|---|---|
| každou minutu | `panel:sync`, `panel:metrics`, dokončení úloh agenta, `panel:alerts`, `panel:mirror-dns`, `panel:monitor` (jen se zapnutým [hlášením do monitoringu](/developers/monitoring)) |
| každých 5 min | `panel:heartbeat` (jen s nastavenou adresou), `panel:traffic`, `panel:dmarc`, expirace XHProf |
| denně | `panel:server-backup` (01:00–04:59, posun podle serveru), `panel:game-backups`, kontrola vydání a runtimů |
| týdně | obnovení geoblokace |

Denní úlohy, které se ptají služeb na internetu, mají posun odvozený
z `app.key`, aby se servery neptaly všechny ve stejnou minutu.

## Moduly a nastavení

- `Support/Features::clients()` a `games()`: hodnota v `Setting`
  (`feature.clients`, `feature.games`) přebíjí `config('panel.*')` z `.env`
  (`PANEL_CLIENTS`, `PANEL_GAMES`, nastavuje instalátor).
- **Server → Moduly** (`ModulesPage`) zapíná moduly a na pozadí instaluje
  runtimy a služby.
- `Models/Setting`: klíč → hodnota JSON (`Setting::get`, `Setting::put`).
- `config/panel.php`: adresa a porty, verze, zdroj vydání, způsob instalace
  (`apt` | `bundle`), `handbook_url`.

## Další vzory

- **Notifikace v UI:** `Toast::success`, `error` (zůstává), `warning`,
  `secret` (zobrazí tajnou hodnotu jednou).
- **Upozornění:** `Services/Notify/Alerts` hledá problémy, `AlertState` si
  pamatuje ohlášené, `Notifier::broadcast()` je pošle e-mailem, do Slacku,
  Discordu, Telegramu nebo ntfy.
- **Audit:** `AuditTable` čte log agenta (`audit.tail`) a skrývá čtecí operace.
- **Dokumentace:** `HelpPage` a `Support/Handbook` vykreslují uživatelskou
  část této příručky přímo v panelu, viz [Psaní dokumentace](/developers/documentation).
- **Překlady:** [Konvence](/developers/conventions#preklady).

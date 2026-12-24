---
description: "Testy WSPanelu: agent, panel, end-to-end v dev serveru, zrcadlo, test vydání a simulace."
---

# Testování

| Úroveň | Příkaz | Doba | Co ověří |
|---|---|---|---|
| agent | `make agent-test` | sekundy | operace proti dry-run executoru, validace, protokol |
| panel | `make panel-test` | ~1 min | UI, API, oprávnění, překlady, příručka |
| obojí | `make test` | ~1 min | totéž, před každým pushnutím |
| end-to-end | `make dev-e2e` | ~10 min | celý stack ve skutečném Debianu |
| zrcadlo | `make mirror-e2e` | ~1 h | vysoká dostupnost, 31 scénářů |
| vydání | `make release-smoke VERSION=…` | 10–15 min | instalace a upgrade balíčku na čistém systému |
| upgrade | `dev/upgrade-under-load.sh` | ~15 min | upgrade a návrat, zatímco weby dostávají požadavky |
| rollback | `dev/restore-panel-db-test.py` | sekundy | databáze panelu se při návratu obnoví, i když ji panel právě používá (Linux, `sudo`; běží v CI) |

## Agent

```sh
cd agent && go vet ./... && go test ./...
```

Testy operací staví na `testEnv(t)` (`internal/ops/site_test.go`): všechny
cesty konfigurace míří do `t.TempDir()`, executor je `DryRun` a porty jsou
v rozsahu 30600–30999.

```go
func TestClientSiteUsesTheClientGroup(t *testing.T) {
	env, dry := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]any{
		"domain": "a.example.com", "framework": "laravel", "php_version": "8.3", "group": "wsc_7",
	}); err != nil {
		t.Fatal(err)
	}
	if !hasCall(dry, "useradd --system --gid wsc_7 --no-create-home") {
		t.Fatalf("site user must get the client's group:\n%s", strings.Join(callLines(dry), "\n"))
	}
	st, _, _ := loadSite(env, "a.example.com")
	if st.Group != "wsc_7" {
		t.Errorf("state: %+v", st)
	}
}
```

- `call(t, env, handler, params)` zavolá handler s parametry jako JSON,
  `code(err)` vrátí kód chyby.
- `hasCall`, `callLines` a `dry.Calls()` ověřují spuštěné příkazy.
- Oblasti mají vlastní prostředí: `dbEnv`, `edgeEnv`, `mailTestEnv`,
  `gameTestEnv`, `backupEnv`, `offsiteEnv` (s `s3test.Fake`, který umí
  simulovat chyby), `pairedMirror` pro zrcadlo.
- `internal/server/server_test.go` testuje skutečný socket.

Testujte i odmítnuté vstupy. Každá operace má aspoň jeden test na neznámý
klíč nebo neplatnou hodnotu.

## Panel

```sh
cd panel && php artisan test --compact
php artisan test --filter=HelpTest     # jeden test
vendor/bin/pint --dirty                # styl změněných souborů
```

PHPUnit (ne Pest), přes 80 souborů. `phpunit.xml` nastavuje SQLite v paměti,
synchronní frontu, zapnuté klienty a češtinu.

Agent se v testech nahrazuje mockem:

```php
$agent = Mockery::mock(AgentClient::class);
$agent->shouldReceive('call')->with('site.enable', ['domain' => 'a.example.com'])->once()->andReturn([]);
$agent->shouldReceive('call')->andReturn([])->byDefault();
$this->app->instance(AgentClient::class, $agent);
```

Pomocníci:

- `tests/Concerns/RunsWireActions`: `tableAction()`, `headerTableAction()`
  otevřou modal akce, vyplní formulář a odešlou ho,
- makro Livewire `assertNotified($text, $type)` ověří notifikaci,
- `tests/Unit/TranslationsTest.php` selže na chybějícím anglickém překladu,
- `tests/Feature/HelpTest.php` vykreslí každou stránku příručky v obou
  jazycích a selže na odkazu nebo kotvě, která nikam nevede.

Testujte oprávnění: klient nesmí vidět ani změnit cizí web, token jen pro
čtení nesmí zapisovat.

## End-to-end

`make dev-e2e` spustí `dev/e2e.sh` v [dev serveru](/developers/environment#dev-server-v-dockeru)
(ten musí běžet a být nainstalovaný). Skript ovládá skutečný panel a agenta
a vypisuje `PASS`/`FAIL` pro každou kontrolu: weby ve všech režimech
a jejich izolace, workery, databáze, deploy a webhooky, SSH a SFTP, poštu
i poštovní hosting, DNS, správce souborů, zálohy včetně falešného S3, klienty
a balíčky, Valkey a Redis, deploy bez výpadku, staging, import z cPanelu,
REST API a CLI a nakonec úklid po smazání.

Deploy bez výpadku měří `dev/zero-downtime.sh` (součást e2e, jde spustit
i samostatně v kontejneru, asi 5 minut): nasazuje weby Classic, Worker, Node
a Python (samotný, Flask, FastAPI) po třech pod stálou zátěží, s 20s požadavky
v běhu a pak s rozbitým releasem.
Žádný požadavek nesmí selhat ani čekat.

## Zrcadlo end-to-end

```sh
make agent-build
make mirror-e2e ARGS="--only=switchover,power-loss --keep"
```

`dev/mirror-e2e/run.sh` postaví dva servery s Debianem 13 nainstalované
přes `install.sh` a třetí stroj, který hraje Windows DNS (stejný protokol
jako `wspanel-dns.ps1`), svědka a klienta v LAN.

- **Scénáře** (`--list`): párování, kopie všech vrstev, plovoucí IP, Windows
  DNS, rozdělená síť, výpadek svědka i zrcadla, kolísající síť, restart
  agenta i stroje, přepnutí a výpadek pod zátěží, výpadek proudu, návrat
  uprostřed povýšení, pět přepnutí za sebou, weby mimo zrcadlo, jiná verze,
  zrušení zrcadla a další.
- **Výchozí stav:** každý scénář začíná z ověřeného stavu (primár obsluhuje,
  drží plovoucí IP, databáze přijímají zápisy, zrcadlo je synchronizované).
- **Monitor** zhruba každou sekundu zapisuje role, držitele plovoucí IP
  a odpovědi webu. Po scénáři ověří, že weby nikdy neobsluhovaly dva servery
  najednou a plovoucí IP nedržely dva stroje, a změří výpadek.
- **Zátěž:** zapisovač ukládá každých 100 ms řádek do MariaDB i PostgreSQL.
  Při plánovaném přepnutí se nesmí ztratit žádný potvrzený zápis.
- **Shoda dat:** kontrolní součty tabulek, stromu souborů, vlastníků a práv.

Volby: `--only=a,b`, `--keep` (kontejnery zůstanou), `--reuse` (nainstalované
servery se uloží jako image; znovu se instaluje jen po změně agenta,
`provision/` nebo `panel/`). Výsledky jsou ve `var/mirror-e2e/<čas>/`:
`junit.xml`, logy instalace, `monitor.tsv` a u neúspěšného scénáře stav obou
serverů, journal agentů, síť, jednotky a DNS. Docker potřebuje aspoň 25 GB
místa.

### Postupný upgrade zrcadla

```sh
dev/mirror-e2e/run.sh --from=1.28.0 --bundle=dist/wspanel-….tar.gz
```

Na oba servery nainstaluje vydanou verzi, spáruje je a upgraduje na balíček
v pořadí z příručky: nejdřív zrcadlo, pak primár (scénář `rolling-upgrade`,
asi 10 minut). Webů PHP-FPM, Worker, Node a Python se přitom bez přestávky
ptá přes plovoucí IP. Žádný nesmí být 3 s bez odpovědi ani vrátit chybu;
povolených je šest spojení na web zavřených při načtení nové konfigurace
edge proxy. Dokud se verze liší, musí změny z primáru dál docházet na
zrcadlo. Žádný zápis potvrzený během upgradu primáru se nesmí ztratit.
Nakonec primár spadne a zrcadlo musí provoz převzít samo.

S `--only=a,b` běží po upgradu i další scénáře. Bez `--from` se scénář
nespouští a ve vydávacím workflow není.

## Test vydání

`dev/release-smoke.sh` nainstaluje bundle na čistý Debian 13 se všemi moduly
a vyzkouší, co dělá správce: služby, panel, web Laravel s workery, doručení
pošty, runtimy, aktualizaci s uloženým nastavením a rollback.

```sh
make release-smoke VERSION=1.20.0-dev
dev/release-smoke.sh --from 1.19.1 dist/wspanel-….tar.gz   # upgrade z vydané verze
dev/release-smoke.sh --apt <adresář s .deb>                  # instalace přes apt
```

Workflow vydání ho pouští čtyřikrát: bundle na amd64 a arm64, apt a upgrade
z předchozího vydání.

### Upgrade pod zátěží

```sh
dev/upgrade-under-load.sh --from 1.28.0 dist/wspanel-….tar.gz
```

Na vydanou verzi nasadí šest webů (PHP-FPM, FrankenPHP worker, Node, Python,
Flask a FastAPI) a bez přestávky se jich ptá. Mezitím proběhne upgrade,
deploy, vadný deploy, `wspanel-rollback`, deploye starou verzí a znovu
upgrade a návrat. Po každém kroku musí každý web odpovídat naposledy
nasazeným releasem. Při upgradu a návratu nesmí být žádné spojení odmítnuté,
žádná odpověď chybová a žádná nesmí trvat 3 s (`MAX_WAIT`). Načtení nové
konfigurace edge proxy zavře několik právě přijatých spojení; na web se
připouštějí čtyři (`MAX_DROPPED`). Workflow vydání ho pouští také.

Jednotky `panel-proxy`, `panel-web` a `panel-static` instaluje
`provision/files/install-unit`: když se změní jen nastavení, které systemd
převezme za běhu (`TimeoutStopSec`, paměťové limity), služba se nerestartuje.

## Simulace

| Skript | Co odehraje |
|---|---|
| `dev/simulate-project-deploy.sh <projekt> --domain … [--franken]` | build libovolného Laravel projektu jako GitHub Action, založení webu a deploy přes CI API, s `--franken` i přechod na FrankenPHP worker |
| `dev/simulate-release-deploy.sh` (v kontejneru) | GitHub Release → build → nahrání artefaktu → PHP-FPM, pak Octane |
| `dev/demo.sh` (`make dev-demo`) | Laravel 13, Symfony Demo a WordPress jako ukázkové weby |

Příklad simulace deploye skutečného projektu:

```sh
make dev-up dev-provision
dev/simulate-project-deploy.sh ~/Projects/intranet \
    --domain intranet.local --workers horizon,scheduler,reverb \
    --commands install:permissions --franken
```

Skript udělá čistý checkout `HEAD`, `composer install --no-dev`,
`npm run build` a `.env` s produkčními hodnotami, v panelu založí web,
databázi, Valkey a CI token, nahraje balík na `/api/deploy/<id>/artifact`
a počká na výsledek. Pak přidá workery a ověří odpověď webu, odkaz
`public/storage` a že žádná služba webu neselhala.

---
description: "Testing WSPanel: the agent, the panel, end to end on the dev server, the mirror, the release test and simulations."
---

# Testing

| Level | Command | Time | What it checks |
|---|---|---|---|
| agent | `make agent-test` | seconds | operations against the dry-run executor, validation, the protocol |
| panel | `make panel-test` | ~1 min | UI, API, permissions, translations, the handbook |
| both | `make test` | ~1 min | the same, before every push |
| end-to-end | `make dev-e2e` | ~10 min | the whole stack on a real Debian |
| mirror | `make mirror-e2e` | ~1 h | high availability, 31 scenarios |
| release | `make release-smoke VERSION=…` | 10–15 min | installing and upgrading a package on a clean system |
| upgrade | `dev/upgrade-under-load.sh` | ~15 min | an upgrade and a rollback while the sites are being asked |
| rollback | `dev/restore-panel-db-test.py` | seconds | a rollback restores the panel's database while the panel is using it (Linux, `sudo`; runs in CI) |

## Agent

```sh
cd agent && go vet ./... && go test ./...
```

Operation tests build on `testEnv(t)` (`internal/ops/site_test.go`): every
configuration path points into `t.TempDir()`, the executor is `DryRun` and
ports are in the range 30600–30999.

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

- `call(t, env, handler, params)` calls a handler with the parameters as
  JSON, `code(err)` returns the error code.
- `hasCall`, `callLines` and `dry.Calls()` check the commands that ran.
- Areas have environments of their own: `dbEnv`, `edgeEnv`, `mailTestEnv`,
  `gameTestEnv`, `backupEnv`, `offsiteEnv` (with `s3test.Fake`, which can
  simulate failures), `pairedMirror` for the mirror.
- `internal/server/server_test.go` tests the real socket.

Test refused input too. Every operation has at least one test for an unknown
key or an invalid value.

## Panel

```sh
cd panel && php artisan test --compact
php artisan test --filter=HelpTest     # one test
vendor/bin/pint --dirty                # style of the changed files
```

PHPUnit (not Pest), over 80 files. `phpunit.xml` sets in-memory SQLite, a
synchronous queue, clients turned on and Czech.

In tests the agent is replaced with a mock:

```php
$agent = Mockery::mock(AgentClient::class);
$agent->shouldReceive('call')->with('site.enable', ['domain' => 'a.example.com'])->once()->andReturn([]);
$agent->shouldReceive('call')->andReturn([])->byDefault();
$this->app->instance(AgentClient::class, $agent);
```

Helpers:

- `tests/Concerns/RunsWireActions`: `tableAction()`, `headerTableAction()`
  open an action's modal, fill in the form and submit it,
- the Livewire macro `assertNotified($text, $type)` checks a notification,
- `tests/Unit/TranslationsTest.php` fails on a missing English translation,
- `tests/Feature/HelpTest.php` renders every handbook page in both languages
  and fails on a link or an anchor that leads nowhere.

Test permissions: a client must not see or change another client's site, and
a read-only token must not write.

## End-to-end

`make dev-e2e` runs `dev/e2e.sh` in the [dev server](/en/developers/environment#dev-server-in-docker)
(it must be running and installed). The script drives the real panel and
agent and prints `PASS`/`FAIL` for each check: sites in every mode and their
isolation, workers, databases, deploys and webhooks, SSH and SFTP, email and
mail hosting, DNS, the file manager, backups including a fake S3, clients and
packages, Valkey and Redis, zero-downtime deploys, staging, import from
cPanel, the REST API and CLI, and finally the clean-up after deletion.

`dev/zero-downtime.sh` measures zero-downtime deploys (part of the e2e run, also
runs on its own in the container, about 5 minutes): it deploys Classic,
Worker, Node and Python sites (plain, Flask, FastAPI), three at a time, under
constant load, with 20 s requests running, and then
a broken release. No request may fail or wait.

## Mirror end-to-end

```sh
make agent-build
make mirror-e2e ARGS="--only=switchover,power-loss --keep"
```

`dev/mirror-e2e/run.sh` builds two Debian 13 servers installed with
`install.sh` and a third machine that plays Windows DNS (the same protocol as
`wspanel-dns.ps1`), the witness and a client on the LAN.

- **Scenarios** (`--list`): pairing, a copy of every layer, the floating IP,
  Windows DNS, a split network, the witness and the mirror going down, a
  flapping network, an agent and a machine restart, switchover and failure
  under load, a power cut, a return in the middle of a promotion, five
  switchovers in a row, sites outside the mirror, a different version,
  removing the mirror and more.
- **Starting state:** every scenario starts from a verified state (the
  primary serves, holds the floating IP, its databases accept writes, the
  mirror is in sync).
- **The monitor** records roughly every second the roles, the holder of the
  floating IP and the sites' answers. After a scenario it checks that the
  sites were never served by two servers at once and the floating IP was
  never held by two machines, and measures the outage.
- **Load:** a writer stores a row in MariaDB and PostgreSQL every 100 ms. No
  confirmed write may be lost in a planned switchover.
- **Data consistency:** checksums of tables, the file tree, owners and
  permissions.

Options: `--only=a,b`, `--keep` (the containers stay), `--reuse` (installed
servers are saved as images; reinstalled only after a change to the agent,
`provision/` or `panel/`). Results are in `var/mirror-e2e/<time>/`:
`junit.xml`, installation logs, `monitor.tsv` and, for a failed scenario, the
state of both servers, the agents' journals, the network, units and DNS.
Docker needs at least 25 GB of space.

### A rolling upgrade of the mirror

```sh
dev/mirror-e2e/run.sh --from=1.28.0 --bundle=dist/wspanel-….tar.gz
```

It installs the published version on both servers, pairs them and upgrades
them to the bundle in the handbook's order: the mirror first, then the primary
(the `rolling-upgrade` scenario, about 10 minutes). Meanwhile it asks PHP-FPM,
Worker, Node and Python sites through the floating IP without a pause. None may
go 3 s without an answer or return an error; six connections per site closed
while the edge proxy loads a new configuration are allowed. While the versions
differ, changes on the primary must still reach the mirror. No write confirmed
during the primary's upgrade may be lost. In the end the primary dies and the
mirror must take over by itself.

With `--only=a,b` other scenarios run after the upgrade too. Without `--from`
the scenario does not run, and the release workflow does not include it.

## Release test

`dev/release-smoke.sh` installs a bundle on a clean Debian 13 with every
module and tries what an administrator does: services, the panel, a Laravel
site with workers, mail delivery, runtimes, an update with the saved settings
and a rollback.

```sh
make release-smoke VERSION=1.20.0-dev
dev/release-smoke.sh --from 1.19.1 dist/wspanel-….tar.gz   # upgrade from a published version
dev/release-smoke.sh --apt <directory with .deb files>      # installation through apt
```

The release workflow runs it four times: the bundle on amd64 and arm64, apt,
and an upgrade from the previous release.

### An upgrade under load

```sh
dev/upgrade-under-load.sh --from 1.28.0 dist/wspanel-….tar.gz
```

It puts six sites (PHP-FPM, FrankenPHP worker, Node, Python, Flask and
FastAPI) on the published version and asks them without a pause. Meanwhile it
upgrades, deploys, deploys a broken release, runs `wspanel-rollback`, deploys
with the old version, and upgrades and goes back once more. After each step
every site must answer with the release deployed last. During an upgrade and a
rollback no connection may be refused, no answer may be an error and none may
take 3 s (`MAX_WAIT`). When the edge proxy loads a new configuration, it closes
a few connections it has just accepted; four per site are allowed
(`MAX_DROPPED`). The release workflow runs it too.

`provision/files/install-unit` installs the units `panel-proxy`, `panel-web`
and `panel-static`: when only settings change that systemd applies to a
running service (`TimeoutStopSec`, memory limits), the service is not
restarted.

## Simulations

| Script | What it plays through |
|---|---|
| `dev/simulate-project-deploy.sh <project> --domain … [--franken]` | builds any Laravel project as a GitHub Action would, creates the site and deploys through the CI API; with `--franken` also the move to a FrankenPHP worker |
| `dev/simulate-release-deploy.sh` (in the container) | GitHub Release → build → artefact upload → PHP-FPM, then Octane |
| `dev/demo.sh` (`make dev-demo`) | Laravel 13, Symfony Demo and WordPress as demo sites |

An example simulation of a real project's deploy:

```sh
make dev-up dev-provision
dev/simulate-project-deploy.sh ~/Projects/intranet \
    --domain intranet.local --workers horizon,scheduler,reverb \
    --commands install:permissions --franken
```

The script makes a clean checkout of `HEAD`, runs `composer install --no-dev`
and `npm run build` and writes a `.env` with production values; in the panel
it creates the site, a database, Valkey and a CI token, uploads the package
to `/api/deploy/<id>/artifact` and waits for the result. Then it adds the
workers and checks the site's answer, the `public/storage` link and that no
service of the site failed.

---
description: "Přehled operací agenta podle oblastí a postup přidání nové operace od handleru po panel."
---

# Operace agenta

Registr operací (`Registry()` v `agent/internal/ops/ops.go`) je úplný seznam
toho, co panel smí na serveru udělat. Má kolem 270 položek ve tvaru
`{jméno, mutující, handler}`. Operace se jmenují `oblast.akce` (`site.create`,
`db.backup`).

::: info Interní rozhraní
Operace agenta nejsou veřejné API. Panel a agent se vydávají vždy spolu,
operaci proto jde přejmenovat nebo změnit, pokud se v tomtéž commitu upraví
i panel. Veřejné rozhraní pro integrace je [REST API](/reference/api).
:::

## Oblasti

| Oblast | Počet | Co pokrývá | Soubory v `internal/ops/` |
|---|---|---|---|
| `site.*` | 42 | založení a smazání webu, režim a verze, PHP, hrana a TLS, soubory, zálohy a obnova, příkazy, limity, mounty, import, provoz | `site.go`, `siteops.go`, `backend.go`, `edge.go`, `files.go`, `sitebackup.go`, `siteexec.go`, `sitemount.go`, `import.go`, `traffic.go`, `staging.go` |
| `deploy.*` | 7 | deploy z Gitu a z artefaktu, historie, rollback | `deploy.go`, `zerodowntime.go` |
| `db.*` | 22 | sdílené databáze, uživatelé, zálohy a plány, vzdálený přístup, vyhrazené instance, kopie | `db.go`, `dbserver.go`, `dbinstance.go`, `dbaccess.go`, `dblinks.go`, `mongodb.go`, `engine.go` |
| `kv.*`, `valkey.*`, `redis.*` | 21 | Valkey a Redis pro weby, prohlížeč klíčů, hromadné operace, migrace | `valkey.go`, `redis.go`, `kvbrowse.go`, `kvbulk.go`, `kvmigrate.go` |
| `mail.*` | 24 | odchozí pošta a DKIM, poštovní hosting, schránky, aliasy, filtry, externí schránky, fronta | `mail.go`, `mailhost.go`, `mailfetch.go` |
| `dns.*` | 9 | zóny a záznamy PowerDNS, sekundární servery, DNSSEC | `dns.go`, `dnsextra.go` |
| `game.*`, `games.*` | 41 | herní servery a katalog balíčků | `games.go`, `gamenative.go`, `gamepkgs.go`, `gamecatalog.go`… |
| `mirror.*` | 18 | zrcadlo a vysoká dostupnost | `mirror*.go`, `windns.go` |
| `sys.*` | 32 | prostředky, metriky, aktualizace, restart, hostname, čas, swap, disky, síť, procesy, spojení SSH, logy | `system.go`, `sys.go`, `updates.go`, `syslog.go`, `procs*.go`, `sshsessions.go`, `updating.go`, `vulns.go` |
| `php.*`, `node.*`, `python.*` | – | instalace a odebrání verzí runtimů, nastavení PHP | `phpversions.go`, `phpsettings.go`, `node.go`, `python.go` |
| `worker.*`, `cron.*`, `service.*` | – | workery, naplánované úlohy, systémové služby | `worker*.go`, `cron.go`, `service.go` |
| `fw.*`, `shield.*`, `fail2ban.*`, `ssl.*`, `ssh.set` | – | firewall, geoblokace, ochrana webů, fail2ban, certifikáty, SSH | `firewall.go`, `geoblock.go`, `shield*.go`, `ssl.go`, `tls.go`, `ssh.go` |
| `offsite.*`, `server.backup*` | – | zálohy mimo server (S3, FTP) a záloha celého serveru | `offsite*.go`, `serverbackup.go`, `serverrestore.go` |
| `env.*`, `client.*`, `panel.*`, `xhprof.*`, `pkg.*` | – | proměnné prostředí, skupiny klientů, adresa a upgrade panelu, profilování, balíčky | `envfile.go`, `envvars.go`, `envrefs.go`, `envshared.go`, `client.go`, `access.go`, `upgrade.go`, `xhprof.go`, `packages.go` |

Operace `job.status` obsluhuje přímo server a v registru není.

## Přidání operace

Příklad: operace `site.set_note`, která uloží poznámku k webu do stavu agenta
(pole `Note` by se přidalo do `siteState` v `sitestate.go`).

### 1. Handler

Do souboru oblasti v `agent/internal/ops/`:

```go
// siteSetNote stores the administrator's note in the site's state.
func siteSetNote(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		Note   string `json:"note"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if len(p.Note) > 2000 {
		return nil, protocol.Invalid("note: at most 2000 bytes")
	}
	st, _, err := loadSite(env, p.Domain) // validates the domain
	if err != nil {
		return nil, err
	}
	st.Note = p.Note
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain}, nil
}
```

Pravidla:

- Parametry vždy přes `decode()`, který odmítne neznámé klíče.
- Každý řetězec, který skončí v cestě, příkazu nebo konfiguraci, projde
  validátorem z `internal/validate` nebo vlastní kontrolou.
- Chyby jako `protocol.Invalid`, `protocol.Conflict`, `protocol.NotFound`;
  ostatní se vrátí jako `op_failed`.
- Příkazy jen přes `env.Exec` a jen binárky z allowlistu. Nová binárka
  patří do `binaries()` v `cmd/panel-agent/main.go` s absolutní cestou
  a komentářem, k čemu se smí použít.
- Soubory přes `env.FS` (atomicky, s vlastníkem a právy).
- Vícekrokovou změnu jde vrátit: registrujte kompenzace přes `undo`.
- Tajný parametr přidejte do redakce v `internal/audit/redact.go`.

### 2. Registrace

```go
{"site.set_note", true, siteSetNote},
```

`true` = mutující, operace se řadí za ostatní mutující. Dlouhá operace patří
navíc do `asyncOps`; pak vrací `job_id` a panel sleduje `job.status`.

### 3. Test

```go
func TestSiteSetNote(t *testing.T) {
	env, _ := testEnv(t)
	if _, err := call(t, env, siteCreate, map[string]any{"domain": "example.com", "framework": "laravel", "php_version": "8.3"}); err != nil {
		t.Fatal(err)
	}

	if _, err := call(t, env, siteSetNote, map[string]any{"domain": "example.com", "note": "x"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, siteSetNote, map[string]any{"domain": "example.com", "extra": 1}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("unknown key accepted: %v", err)
	}
}
```

Testujte i odmítnuté vstupy: neplatnou doménu, neznámý klíč, cestu mimo web.
U operací, které spouštějí příkazy, ověřte `dry.Calls()`.

### 4. Volání z panelu

Doménová třída v `panel/app/Actions/<Oblast>/` dostane `AgentClient`
v konstruktoru:

```php
public function __construct(private readonly AgentClient $agent) {}

/** @throws AgentException */
public function setNote(Site $site, string $note): void
{
    $this->agent->call('site.set_note', ['domain' => $site->domain, 'note' => $note]);
}
```

Asynchronní operaci předejte `AgentTasks::start()`, který úlohu uloží,
zobrazí v horní liště a po dokončení zavolá obsluhu:

```php
$job = $this->agent->call('db.backup', ['engine' => $db->engine, 'name' => $db->name]);

return AgentTasks::start($job, 'db.backup', [
    'title' => __('Záloha databáze :name', ['name' => $db->name]),
    'done' => __('Záloha databáze :name hotová', ['name' => $db->name]),
], self::class.'@backupsChanged', $db);
```

### 5. End-to-end

Pokud operace mění systém způsobem, který jednotkový test nepostihne
(systemd, síť, oprávnění), přidejte kontrolu do `dev/e2e.sh`.

## Operace herních balíčků

| Operace | Parametry | Odpověď |
|---|---|---|
| `games.catalog` | – | `{"<hra>": {"<varianta>": ["verze", …]}, "games": {"<hra>": {name, engine, proto, default_port, min_memory_mb, available, package, flavors}}}` |
| `games.packages` | `catalog` (bool, volitelně) | `{"packages": […], "problems": […], "catalog": […], "catalog_error": "…"}` |
| `games.package_install` | `id` | `{"installed": <balíček>}` |
| `games.package_upload` | `manifest` (JSON manifestu jako řetězec) | `{"installed": <balíček>}` |
| `games.package_remove` | `id` | `{"removed": "<id>"}` |
| `game.ports` | `id` | `{"ports": [{port, proto}], "refused": [{port, proto}]}`; `refused` jsou porty, které podle logu od posledního startu systém odmítl |
| `game.set_ports` | `id`, `ports` (celý seznam `{port, proto}`) | přepíše unitu a firewall; běžící server může nový port otevřít až po restartu |
| `game.options` | `id` | volby hry s enginem `native`: `{"settings": […], "values": {…}, "secrets": {"<klíč>": true}}` |
| `game.set_options` | `id`, `values`, `secrets`, `clear`, `restart` | uloží volby; prázdné tajné ponechá, `clear` je odebere |

`game.create` ukládá ke stavu serveru i protokol portu, aby firewall seděl,
i kdyby balíček později zmizel. Nový herní engine popisuje
[Herní enginy](/developers/game-engines).

## Ruční volání

Na serveru nebo v dev kontejneru, jako root:

```sh
php /opt/wspanel/dev/agent-call.php site.health '{"domain":"example.com"}'
```

Volání jde do auditu jako každé jiné.

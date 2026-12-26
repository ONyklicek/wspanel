---
description: "Agent WSPanelu v Go: balíčky, protokol socketu, asynchronní úlohy, audit, konfigurace a spouštění příkazů."
---

# Agent (Go)

`panel-agent` je jediný proces WSPanelu s právy roota. Panel s ním mluví přes
Unix socket a smí volat jen pojmenované operace z pevného seznamu. Agent je
napsaný v Go 1.25 a používá **jen standardní knihovnu** (`agent/go.mod` nemá
žádné závislosti).

## Balíčky

| Balíček | Úloha |
|---|---|
| `cmd/panel-agent` | démon, jednorázové režimy pro časovače a instalátor, allowlist binárek (`binaries()`) |
| `cmd/wspanel` | CLI nad REST API panelu (ne nad socketem) |
| `cmd/dev-fake-s3` | falešné S3 pro e2e test, nikdy se neinstaluje |
| `internal/server` | socket, kontrola volajícího, zámek, asynchronní úlohy, audit |
| `internal/protocol` | formát požadavku a odpovědi, chybové kódy |
| `internal/ops` | všechny operace (`Registry()`), šablony konfigurací, zrcadlo |
| `internal/executor` | spouštění příkazů: `Real` a `DryRun` |
| `internal/fsx` | atomické zápisy souborů s přesnými právy a vlastníkem |
| `internal/validate` | validátory domén, jmen databází, uživatelů a skupin |
| `internal/config` | `agent.json`: výchozí hodnoty a striktní načtení |
| `internal/audit` | auditní log a redakce tajných hodnot |
| `internal/peercred` | UID volajícího přes `SO_PEERCRED` (Linux) |
| `internal/fileop` | správce souborů pod uživatelem webu (`-fileop`) |
| `internal/s3`, `internal/ftp` | klienti pro zálohy mimo server |

## Protokol socketu

Socket `/run/panel-agent.sock` má práva `0660 root:panel`. Na jedno spojení
jde **jeden požadavek a jedna odpověď**, každý jako jeden řádek JSON
(nejvýš 1 MiB).

```json
{"op": "site.enable", "params": {"domain": "example.com"}}
```

Nepovinné pole `actor` požadavku říká, kdo operaci v panelu vyvolal. Je jen pro
audit: tvrdí ho panel a žádné právo nedává.

```json
{"ok": true, "output": {"domain": "example.com", "enabled": true, "changed": true}, "job_id": null}
```

```json
{"ok": false, "error": {"code": "conflict", "message": "a deploy of example.com is running"}, "job_id": null}
```

| Kód chyby | Význam |
|---|---|
| `bad_request` | požadavek nejde přečíst nebo není platný JSON |
| `unknown_op` | operace není v registru |
| `invalid_params` | neznámý klíč nebo neplatná hodnota parametru |
| `conflict` | operace teď nejde (běží deploy, uzel je záložní v zrcadle…) |
| `not_found` | web, databáze nebo jiný objekt neexistuje |
| `forbidden` | UID volajícího není v `allowed_users` |
| `op_failed` | jakákoli jiná chyba při provádění |

### Časové limity a souběh

| Co | Limit |
|---|---|
| přečtení požadavku | 10 s |
| synchronní operace | 5 min |
| asynchronní úloha | 3 h |
| jeden externí příkaz (výchozí) | 2 min |

Každé spojení má vlastní gorutinu. Operace označené `Mutating` se řadí za
sebou přes jeden globální zámek. Dlouhé úlohy (deploy, obnova, založení
herního serveru) se registrují jako nemutující a zámek (`Env.Mutate`) berou
jen na krátké privilegované kroky. Souběh nad jedním webem hlídá
`claimSite()`: deploy a mazání nebo přepnutí režimu webu se navzájem
vylučují.

### Asynchronní úlohy

Operace v mapě `asyncOps` (`internal/ops/ops.go`) odpoví hned:

```json
{"ok": true, "output": {"job_id": "3f9c0a1b2c3d4e5f", "status": "running"}, "job_id": "3f9c0a1b2c3d4e5f"}
```

Stav zjistí `job.status` s parametrem `id`:
`{id, op, status: running|done|failed, output, error, started, finished}`.
Úlohy žijí jen v paměti agenta, 24 hodin po dokončení; restart agenta je
zapomene. Socket nestreamuje. Průběh dlouhých operací čte panel z logovacích
operací (`deploy.log`, `site.exec_output`).

### Audit

Každá operace se zapíše jako řádek JSON do `/var/log/panel-agent/audit.log`
(0600, rotuje logrotate, 24 měsíců):

```json
{"ts":"2026-11-29T10:14:03Z","op":"db.create","params":{"name":"shop","password":"<redacted 24 bytes sha256:9a1f0c2b7e44>"},"peer_uid":998,"ok":true,"duration_ms":412,"dry_run":false}
```

Klíče `password`, `secret`, `token`, `key` a `private_key` se redigují vždy,
další podle operace (`internal/audit/redact.go`). Asynchronní operace se
zapisují po dokončení. Panel log čte operací `audit.tail`.

## Konfigurace

`/etc/panel-agent/agent.json` (0600) zapisuje instalátor. Načítá se přes
`Defaults()` s `DisallowUnknownFields`: překlep v klíči agenta nespustí.
Zástupný text `{version}` v cestách nahrazuje `ForVersion` (verze PHP).

| Klíč | Výchozí | Význam |
|---|---|---|
| `socket` | `/run/panel-agent.sock` | cesta socketu |
| `socket_group` | `panel` | skupina socketu |
| `allowed_users` | `["panel"]` | kdo smí volat (root vždy) |
| `audit_log` | `/var/log/panel-agent/audit.log` | auditní log |
| `state_dir` | `/var/lib/panel-agent` | stav webů, zrcadla, PKI |
| `sites_root` | `/srv/sites` | domovy webů |
| `php_versions`, `db_engines` | podle instalace | dostupné verze PHP a databázové enginy |
| `protected_ports` | `[22, 80, 443]` | porty, které firewall nikdy nezakáže |
| `dry_run` | `false` | příkazy se jen zapisují |

Úplný seznam (kolem 120 klíčů) je ve struktuře `Config` v
`internal/config/config.go`.

## Režimy příkazové řádky

Bez přepínače běží `panel-agent` jako démon. Další režimy používají časovače
systemd, instalátor a správce:

| Přepínač | Kdo ho volá |
|---|---|
| `-backup engine/name -keep N`, `-site-backup <doména>`, `-mail-fetch all` | časovače záloh a stahování pošty |
| `-server-backup-manifest`, `-server-restore`, `-server-restore-data` | obnova serveru (klíč v `WSPANEL_RECOVERY_KEY`) |
| `-recovery-key`, `-import-recovery-key` | správce, jen jako root |
| `-python-install`, `-php-pin`, `-tune-db` | instalátor |
| `-mirror-promote [-mirror-force]`, `-mirror-status`, `-mirror-vip <adresa\|off> [-mirror-vip-interface <rozhraní>]` | správce (přes běžícího agenta) |
| `-mirror-pipe`, `-mirror-boot-gate`, `-fileop`, `-mount-bind`, `-probe-bind` | interní, volá je agent nebo systemd |
| `-version` | kdokoli |

## Spouštění příkazů

`executor.Executor` má tři metody: `Run`, `RunIO` (stdin a stdout jako
proudy) a `RunLog` (výstup prokládaný do logu). `executor.Real`:

- spustí jen jméno z allowlistu, který mapuje logická jména na absolutní
  cesty (`binaries()`, kolem 75 položek),
- nikdy nepoužije shell, spouští v adresáři `/` s pevným prostředím,
- omezí zachycený výstup na 32 MiB na proud.

```go
res, err := env.Exec.Run(ctx, "systemctl", "reload", "panel-proxy")
```

Pro spuštění pod uživatelem webu se příkaz obalí přes `setpriv`
(`userCreds` v `internal/ops/client.go`).

## Soubory a šablony

- `fsx.WriteFile` zapisuje atomicky (dočasný soubor, `fsync`, práva,
  vlastník, `rename`); `fsx.Within` ověří, že cesta neutekla z kořene.
- Konfigurace se generují ze šablon `text/template` v
  `internal/ops/templates/*.tmpl` s `missingkey=error`.
- Bloky Caddy píše `writeCaddyBlock`: zápis, validace, reload. Při chybě se
  přes zaregistrované `undo` vrátí předchozí soubor.

## Dry-run

S `dry_run: true` agent nevyžaduje Linux ani roota, `executor.DryRun` jen
zaznamenává volání a `fsx` vynechává `chown`. Stejný executor používají testy:

```go
env, dry := testEnv(t)
_, err := call(t, env, siteEnable, map[string]any{"domain": "example.com"})
// dry.Calls() vrací každé volání se jménem, argumenty a stdin
```

Viz [Testování](/developers/testing#agent).

## Kde pokračovat

- [Operace agenta](/developers/agent-operations): přehled oblastí a postup
  přidání nové operace.
- [Zrcadlo uvnitř](/developers/mirror-internals): vysoká dostupnost.
- [Bezpečnostní model](/developers/security-model).

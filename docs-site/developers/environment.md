---
description: "Vývoj WSPanelu na vlastním počítači: dry-run agent, dev server s Debianem v Dockeru a příručka."
---

# Vývojové prostředí

WSPanel jde vyvíjet ve třech úrovních věrnosti. Začněte tou nejlehčí, která
pro vaši změnu stačí.

| Úroveň | Co běží | Kdy ji použít |
|---|---|---|
| [Dry-run na Macu](#dry-run-bez-serveru) | panel lokálně, agent jen loguje příkazy | UI, formuláře, překlady, logika panelu |
| [Dev server v Dockeru](#dev-server-v-dockeru) | celý Debian 13 se systemd a skutečnými službami | operace agenta, instalátor, deploy, pošta, DNS |
| [Zrcadlo ve třech kontejnerech](/developers/testing#zrcadlo-end-to-end) | dva servery, Windows DNS a svědek | vysoká dostupnost |

## Požadavky

- **Go** ve verzi z `agent/go.mod`,
- **PHP 8.4** s Composerem (panel vyžaduje `^8.3`, produkce běží na 8.4),
- **Node.js 22** a npm (assety panelu a příručka),
- **Docker** s aspoň 8 GB RAM pro dev server (pro zrcadlo 25 GB volného disku),
- `make`, `rsync`, `git`.

## Dry-run bez serveru

```sh
make test                       # Go testy agenta + PHPUnit testy panelu
make agent-dry                  # agent na var/agent.sock, příkazy jen loguje
cd panel
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan wire:user           # první administrátor
php artisan serve               # panel proti dry-run agentovi
```

`make agent-dry` spustí agenta s konfigurací `dev/agent.dryrun.json`
a falešným kořenem v `var/dry-root`. Agent přijímá stejné operace jako na
serveru, ale příkazy místo spuštění zapíše do logu. V `panel/.env` nastavte
`AGENT_SOCKET` na absolutní cestu k `var/agent.sock`.

::: tip Fronta a plánovač
Dlouhé operace běží ve frontě. Pro jejich vyzkoušení spusťte vedle
`php artisan serve` i `php artisan queue:work` a `php artisan schedule:work`,
stejně jako to dělají služby `panel-queue` a `panel-scheduler` na serveru.
:::

## Dev server v Dockeru

Kontejner s Debianem 13 má systemd jako PID 1 a chová se jako skutečný server:
PHP-FPM, FrankenPHP, MariaDB, PostgreSQL, Postfix, PowerDNS i Mailpit.
Docker slouží jen k vývoji, produkce běží vždy nativně.

```sh
make dev-up          # sestaví a spustí kontejner
make dev-provision   # install.sh uvnitř (DB=mariadb,postgres PHP=8.3,8.4)
docker compose -f dev/compose.yaml exec devserver bash -c \
  'cd /srv/panel/current && runuser -u panel -- php artisan wire:user'
make dev-demo        # Laravel 13, Symfony Demo a WordPress přes SFTP
make dev-shell       # shell na „serveru“
make dev-logs        # journal agenta a proxy
make dev-down        # smaže kontejner i data
```

`make dev-provision` volá instalátor s `--local-certs`, `--mail=capture`,
`--dns=powerdns` a zapnutými klienty, poštovním hostingem a XHProf. Verze
databází a PHP změníte proměnnými `DB` a `PHP`:
`make dev-provision DB=mariadb PHP=8.4`.

| Služba | Adresa |
|---|---|
| Panel | `https://panel.localhost:8443` |
| Weby | `https://<doména>.localhost:8443` (prohlížeč posílá `*.localhost` na váš počítač) |
| Mailpit | `https://panel.localhost:8443/mailpit/` |
| SSH/SFTP | `sftp -P 2222 web_<doména>@localhost` |

Certifikáty vydává interní CA Caddy, prohlížeč proto jednou zobrazí varování.

### Rychlá iterace

Repozitář je v kontejneru připojený jen pro čtení na `/opt/wspanel`.
Po změně kódu:

| Změna | Příkaz |
|---|---|
| panel (PHP, Blade, CSS) | `dev/sync-panel.sh`: sestaví assety, zkopíruje panel do aktuálního releasu, vyčistí cache a načte FPM |
| agent | `make agent-build` a znovu `make dev-provision` (instalátor je idempotentní) |
| instalátor | `make dev-provision` |

Jednu operaci agenta zavoláte přímo jako root:

```sh
docker compose -f dev/compose.yaml exec devserver \
  php /opt/wspanel/dev/agent-call.php agent.ping
```

### Zapomenuté heslo

```sh
docker compose -f dev/compose.yaml exec devserver bash -c 'cd /srv/panel/current && runuser -u panel -- php artisan tinker \
  --execute "App\\Models\\User::where(\"email\", \"admin@dev.local\")->sole()->forceFill([\"password\" => Hash::make(\"nove-heslo\")])->save();"'
```

### Rozdíly proti skutečnému serveru

- Kontejner má `ip_unprivileged_port_start=0` (výchozí v Dockeru), takže projde
  i to, co na Debianu neprojde: nízké porty pro uživatele webu. Instalátor
  na serveru nastavuje 1024.
- `--allow-unenforced-socket-bind` vypíná kontrolu, kterou jádro v kontejneru
  neumí vynutit. Na serveru se nepoužívá.

## Příručka

```sh
cd docs-site
npm ci
npm run dev      # http://localhost:5173/wspanel/
npm run build    # selže na mrtvém odkazu
```

Pravidla psaní popisuje [Psaní dokumentace](/developers/documentation).

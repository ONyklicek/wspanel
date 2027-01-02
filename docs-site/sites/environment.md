---
description: Proměnné prostředí a tajné hodnoty webu, sdílený soubor .env a přístup Composeru k soukromým balíčkům (auth.json) ve WSPanelu.
---

# Proměnné prostředí

Konfigurace aplikace (klíče API, adresy služeb, přepínače) patří do proměnných
prostředí, ne do kódu. WSPanel je drží ve sdíleném souboru `.env` webu a na
záložce **Prostředí** je spravujete podobně jako *variables* a *secrets*
v GitHubu.

## Kde je `.env`

Každý web má jeden sdílený soubor ve složce `shared/`, který se nalinkuje do
každého releasu:

| Typ aplikace | Soubor |
|---|---|
| Laravel, Čisté PHP, Node, Python | `shared/.env` |
| Symfony | `shared/.env.local` (`.env` v repozitáři zůstává šablonou) |

Protože soubor leží mimo releasy, deploy ho nepřepíše a platí pro všechny
verze aplikace.

## Proměnné a tajné hodnoty

Otevřete detail webu → **Prostředí**.

- **Proměnné** jsou běžné hodnoty (`APP_NAME`, `APP_LOCALE`, adresy služeb).
  Vidíte je i s hodnotou a můžete je upravit nebo smazat.
- **Tajné hodnoty** jsou hesla, klíče API a tokeny. Jdou jen zapsat: panel je
  nikdy nezobrazí, neuloží u sebe a nezapíše do auditu. Změníte je zadáním
  nové hodnoty.

### Přidání proměnné nebo tajné hodnoty

1. Zvolte **Přidat proměnnou**, nebo **Přidat tajnou hodnotu**.
2. Vyplňte **Název** (písmena, číslice a `_`, nezačíná číslicí) a **Hodnotu**
   (jeden řádek).
3. Uložte.
4. Aby aplikace hodnotu uviděla, restartujte web nebo nasaďte novou verzi
   (viz [Kdy se změna projeví](#kdy-se-zmena-projevi)).

::: info Poznámka
Tajná hodnota se zapíše do `.env` na serveru, protože ji aplikace potřebuje
číst. Panel ji jen nikdy nezobrazí. Kdo má k webu přístup přes SFTP nebo SSH,
soubor uvidí celý.
:::

### Proměnné, které spravuje panel

Proměnné, které nastavuje panel sám (databáze, Valkey, pošta, workery), jsou
na záložce jen vyjmenované v části **Spravuje panel (databáze, Valkey, pošta,
workery), tady se nemění**. Mění se spolu s tím, co je nastavuje: novou
databází, zapnutím Valkey, přidáním workeru. Které proměnné to jsou podle typu
aplikace, popisují stránky [Laravel, Symfony a WordPress](/sites/frameworks)
a [Node.js a Python](/sites/node-python).

### Co se stane při deployi

- Co nastavíte v **Prostředí**, deploy **nepřepíše**, ani když repozitář nebo
  CI přinese vlastní `.env`.
- Ostatní řádky souboru (komentáře, ručně přidané proměnné) zůstanou, jak jsou.
- Má-li repozitář `.env.example`, deploy z něj doplní klíče, které v `.env`
  ještě nejsou. Hodnoty, které vypadají jako tajemství (`…KEY`, `…SECRET`,
  `…TOKEN`, `…PASSWORD`…), z repozitáře nepřebírá: ty nastavte v **Prostředí**.
- `.env` z CI balíku se do sdíleného souboru sloučí. Podrobně:
  [Jak deploy funguje](/deploy/overview) a
  [Releasy a GitHub Actions](/deploy/ci).

## Odkazy na údaje ze serveru {#odkazy}

Hodnota si může údaj ze serveru vzít sama. Zapíšete ho do `${{ … }}`:

```
QUEUE_URL=redis://:${{ redis.password | url }}@${{ redis.host }}:${{ redis.port }}/1
CDN_URL=https://${{ site.domain }}/assets
```

V `.env` je skutečná hodnota, v panelu vidíte odkaz. Když se údaj změní (třeba
heslo), panel `.env` přepíše, obnoví cache konfigurace a workery po dokončení
rozdělané úlohy restartuje. Samotnou aplikaci v režimu Worker, Node a Python
restartujte sami.

Ve formuláři proměnné otevřete **Vložit údaj ze serveru**: nabídne jen to, co web
opravdu má.

| Skupina | Údaje |
|---|---|
| `site` | `domain`, `url`, `user`, `home` |
| `server` | `hostname`, `address` (veřejná IPv4 z nastavení panelu) |
| `db` | `host`, `port`, `name`, `user`, `password`, `socket`, `url` (jen kde má aplikace `DATABASE_URL`) |
| `mongodb` | `url`, `name` |
| `redis` | `host`, `port`, `password`, `url` |
| `mail` | `host`, `port`, `user`, `password`, `from` (Laravel a PHP), `url` (Symfony) |
| `meilisearch` | `url`, `key` |
| `typesense` | `url`, `host`, `port`, `key` |
| `opensearch` | `url`, `user`, `password`, `prefix` |
| `rabbitmq` | `host`, `port`, `user`, `password`, `vhost`, `url` |
| `shared` | [společné hodnoty](#spolecne-hodnoty) |

- Heslo uvnitř adresy (URL) pište s filtrem `| url`, který zakóduje zvláštní
  znaky.
- Odkaz s překlepem nebo na vypnutou službu panel neuloží.
- Když službu vypnete později, dialog vyjmenuje proměnné, které na ni odkazují.
  Zůstane jim poslední hodnota a v seznamu je u nich **chybí**.
- Když řádek přepíšete ručně přes SFTP, platí dál odkaz: panel na rozdíl upozorní
  a při příštím zápisu nebo deployi hodnotu vrátí. Chcete-li vlastní hodnotu,
  změňte proměnnou v **Prostředí**.
- Staging převezme odkazy z produkce a doplní do nich svoje služby. Co nemá,
  vypíše po vytvoření.

WordPress čte nastavení z `wp-config.php`, odkazy se ho netýkají.

## Společné hodnoty {#spolecne-hodnoty}

Jeden token pro víc webů zadáte jednou v menu **Společné hodnoty** a v Prostředí
webů na něj odkážete, třeba `${{ shared.SMTP_TOKEN }}`. Po změně se přepíše
u všech webů, které ho používají.

- U každé hodnoty vyberete weby, které ji smějí číst.
- Klient spravuje svoje hodnoty pro svoje weby. Správce svoje pro kterýkoliv web.
  Mají-li stejný název, platí hodnota klienta.
- Používanou hodnotu nejde smazat ani odebrat webu, který na ni odkazuje.

::: warning Pozor
Kdo spravuje web, kterému hodnotu povolíte, si ji v jeho `.env` přečte, i když je
označená jako tajná.
:::

## Soubor `.env.wspanel` v repozitáři {#env-wspanel}

Proměnné a odkazy můžete mít i v repozitáři, v souboru `.env.wspanel` v kořenu
projektu. Použije se při každém deployi:

```
FEATURE_SEARCH=on
SEARCH_URL=${{ meilisearch.url }}
```

- Nepřepíše proměnné, které spravuje panel, ani ty nastavené v **Prostředí**.
- Neplatný řádek nebo odkaz, který nemá hodnotu, deploy zastaví ještě před
  nasazením.
- Když odkaz ze souboru odeberete, poslední hodnota v `.env` zůstane, jen se
  přestane aktualizovat. Panel ji dál nezobrazuje.
- Hesla do něj nepatří, je v repozitáři.

## Kdy se změna projeví {#kdy-se-zmena-projevi}

| Web | Kdy aplikace uvidí novou hodnotu |
|---|---|
| Classic (PHP-FPM) | hned při dalším požadavku |
| Laravel s cache konfigurace | po dalším deployi, nebo po `php artisan config:cache` v **Konzole** |
| Worker (FrankenPHP), Node, Python | po **Restartovat** |
| workery (fronty, Horizon…) | po restartu s volbou **Restartovat i workery (fronty, Horizon, Reverb…)** |

::: tip Doporučení
Deploy Laravelu vytváří cache konfigurace (`optimize`). Po změně v
**Prostředí** proto spusťte v **Konzole** `config:cache` a restartujte web
i s workery.
:::

## Úprava celého souboru

Celý soubor najednou upravíte dvěma způsoby:

- **Deploy → Další → .env** otevře sdílený `.env` v editoru,
- záložka **Soubory** ho otevře ve Správci souborů (složka `shared/`).

Hodnoty databáze a pošty (`DB_*`, `MAIL_*`, `MAILER_DSN`) i tady spravuje
panel. Když soubor mezitím změnil někdo jiný (deploy, SFTP), uložení se
odmítne, aby se jeho změna nepřepsala.

## Composer: soukromé balíčky (auth.json) {#composer-auth-json}

PHP weby mohou instalovat balíčky ze soukromých repozitářů (Private
Packagist, Satis, soukromé repozitáře na GitHubu nebo GitLabu). Přihlašovací
údaje nepatří do repozitáře; zadáte je na záložce **Prostředí** v části
**Composer: přístup k soukromým balíčkům (auth.json)**.

1. Zvolte **Přidat přístup**.
2. Vyberte typ:

   | Typ | Kdy | Vyplňte |
   |---|---|---|
   | **HTTP Basic** | Private Packagist, Satis | hostitel (např. `repo.packagist.com`), jméno (u Private Packagist `token`) a heslo nebo token |
   | **GitHub token** | soukromé repozitáře na GitHubu | hostitel `github.com` a token |
   | **GitLab token** | soukromé repozitáře na GitLabu | hostitel (např. `gitlab.com`) a token |
   | **Bearer token** | jiné repozitáře s tokenem | hostitel a token |

3. **Uložit přístup**.

Každý přístup platí pro jednoho hostitele. Panel údaje zapíše do `auth.json`
webu, který Composer použije při deployi i v SSH
(`~/.config/composer/auth.json`). Soubor patří uživateli webu a čte ho jen on.
Panel pak ukazuje jen hostitele a jméno, hesla a tokeny už ne.

::: warning Pozor
`auth.json` nikdy nedávejte do repozitáře ani do balíku z CI: skončil by na
serveru v releasu. Když buildíte v CI, předejte přihlášení ze secrets, např.
`composer config http-basic.<hostitel> "$USER" "$PASSWORD"`
([Převod existujícího projektu](/deploy/existing-project)).
:::

## Řešení problémů

- **Aplikace nevidí novou hodnotu:** restartujte web, u Laravelu spusťte
  `config:cache`, u workerů restartujte i workery.
- **Proměnnou nejde přidat:** název je obsazený (upravte ji v seznamu), nebo ji
  spravuje panel.
- **Composer při deployi hlásí 401/403:** zkontrolujte hostitele (bez
  `https://`) a platnost tokenu, případně přístup smažte a zadejte znovu.

## Související

- [Laravel, Symfony a WordPress](/sites/frameworks)
- [Jak deploy funguje](/deploy/overview)
- [Releasy a GitHub Actions](/deploy/ci)
- [Soubory, SSH a SFTP](/sites/files)

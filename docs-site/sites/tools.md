---
description: Další nástroje webu ve WSPanelu – konzole a rychlé příkazy, pravidla webserveru, aplikace jedním klikem, síťové disky, návštěvnost a profilování XHProf.
---

# Další nástroje webu

Kromě deploye, souborů a záloh má každý web sadu nástrojů pro každodenní práci: konzoli s rychlými příkazy, vlastní pravidla webserveru, připojení síťových disků, statistiky návštěvnosti a profilování PHP. Patří sem i zakládání aplikací jedním klikem.

## Konzole a rychlé příkazy

Záložka **Konzole** spouští příkazy jako uživatel webu ve složce `current` (aktuální release). Prostředí je stejné jako při deployi: na PATH jsou nástroje webu (`php`, `composer`, `npm` ve verzi webu) a zapisovat jde jen do vlastního webu.

- Výstup se ukazuje průběžně.
- Příkaz smí běžet nejdéle 30 minut.
- **Poslední příkazy**: posledních 30 běhů zůstane i s výstupem.

### Rychlé příkazy

Panel nabízí obvyklé příkazy podle typu webu:

| Typ webu | Rychlé příkazy |
|---|---|
| všechny s Composerem a npm | `composer install --no-dev -o`, `composer dump-autoload -o`, `composer outdated`, `npm ci`, `npm run build` |
| Laravel | `artisan migrate --force`, `optimize`, `optimize:clear`, `config:cache`, `queue:restart`, `storage:link`, `about` |
| Symfony | `cache:clear`, `doctrine:migrations:migrate` |
| Django | `migrate`, `collectstatic`, `check --deploy` |

Migrace se před spuštěním potvrzují, protože mění databázi webu.

### Vlastní příkaz

**Vlastní příkaz** spustí libovolnou příkazovou řádku (`bash -lc`). Správce ho má vždy, klient jen s balíčkem, který povoluje SSH se shellem; přes SSH by měl stejný přístup.

::: info Poznámka
Interaktivní programy, které čtou z klávesnice (třeba `php artisan tinker` bez `--execute`), v konzoli nefungují. Použijte pro ně [SSH](/sites/files#zapnuti-ssh-a-sftp).
:::

## Pravidla webserveru

**Nastavení → Pravidla webserveru** přidá webu vlastní pravidla v syntaxi Caddy, obdobu „dalších direktiv nginx“ v jiných panelech. Pravidla platí v pořadí, jak jsou napsaná, za přístupovými pravidly panelu (heslo, povolené IP adresy) a před aplikací.

```
encode gzip zstd
header /assets/* Cache-Control "public, max-age=31536000, immutable"
redir /stary-clanek /novy-clanek 301
@api path /api/*
header @api X-Robots-Tag "noindex"
request_body {
	max_size 64MB
}
```

| Povoleno | |
|---|---|
| direktivy | `header`, `request_header`, `encode`, `rewrite`, `uri`, `redir`, `respond`, `error`, `abort`, `request_body`, `vars`, `map` |
| bloky | `handle`, `handle_path`, `route` |
| matchery | `path`, `path_regexp`, `header`, `header_regexp`, `method`, `query`, `remote_ip`, `client_ip`, `protocol`, `not`, `host` |

Nepovolené je vše, čím by web sáhl mimo sebe: `reverse_proxy`, práce se soubory (`root`, `file_server`, `{file.*}`), proměnné prostředí, `import` a změna hlaviček `Host` nebo `X-Forwarded-*`. Názvy hlaviček v `request_header` a proměnných ve `vars` pište přímo, bez zástupných `{…}` a `*`; vlastní proměnné webserveru (třeba `client_ip`) ani názvy začínající `wsp_` použít nejdou.

Před nasazením server pravidla zkontroluje. Chybná pravidla se nepoužijí a dál platí předchozí.

### Převod z nginx nebo .htaccess

Vložte stávající pravidla do **Převést z nginx nebo .htaccess** a zvolte **Převést**.

| Zdroj | Co se převede |
|---|---|
| nginx | `return`, `rewrite … permanent/redirect`, `rewrite` (přepis), `add_header`, `expires`, `gzip`, `client_max_body_size`, `deny all`, bloky `location` |
| `.htaccess` | `Redirect`, `RewriteRule` (přesměrování, přepis, `[F]`), `Header set/append/unset`, `Require all denied` |

Pravidla s `RewriteCond` a vše ostatní zůstane jako komentář k ruční úpravě. Front controller (`… index.php`) převádět nemusíte, panel ho řeší sám.

::: tip Doporučení
Na běžná přesměrování, heslo a omezení podle IP použijte raději **Nastavení → Domény a přístup**, viz [Domény a HTTPS](/sites/domains-ssl). Pravidla webserveru nechte na to, co tam nastavit nejde.
:::

## Aplikace jedním klikem

**Weby → Nová aplikace** založí web, jeho databázi a aplikaci najednou:

| Aplikace | Co panel udělá |
|---|---|
| **WordPress** | stáhne aktuální verzi z wordpress.org a ověří ji kontrolním součtem; rozbalí ji pod uživatelem webu, `wp-config.php` dá o úroveň výš než kořen webu (návštěvník se k němu nedostane) a doplní přístup k databázi (MariaDB) a náhodné klíče |
| **Laravel** / **Symfony** | nasadí oficiální kostru (`laravel/laravel`, `symfony/skeleton`) jako běžný deploy, s novým `APP_KEY` / `APP_SECRET` |

V okně zvolíte engine a název databáze (prázdný název = podle domény). WordPress má databázi vždy, v MariaDB. U Laravelu a Symfony jde vypnout (**Založit databázi**); aplikace pak použije, co má ve svém `.env` (Laravel ve výchozím stavu SQLite).

Pak:

- **WordPress**: dokončete instalaci ve WordPressu (název webu, účet správce). Aktualizuje se sám a soubory zůstávají upravitelné přes SFTP.
- **Laravel / Symfony**: v **Deploy → Nastavení** zadejte svůj repozitář, viz [Deploy z Gitu](/deploy/git).

## Disky (NAS, FTP, další disk serveru)

K webu jde připojit vzdálené úložiště a aplikace s ním pracuje jako s běžnou složkou. Disky připojuje jen správce serveru.

| Druh | Co připojí |
|---|---|
| **SMB** | sdílenou složku Windows, NAS (Synology, QNAP) nebo Samby, SMB 1 až 3.1.1 |
| **FTP / FTPS** | FTP server, s explicitním (AUTH TLS) nebo implicitním šifrováním |
| **SFTP** | server přes SSH |
| **Místní disk** | složku na dalším disku tohoto serveru |

### Připojení disku

1. Otevřete detail webu a **Nastavení → Disky → Připojit disk**.
2. Zvolte **Druh** a vyplňte server, uživatele a heslo.
3. U SMB zvolte **Najít sdílené složky**: panel se serveru zeptá, které sdílené složky účet vidí. Vyberte jednu a klikáním se zanořte do podsložek (**↑ o úroveň výš** vrací zpět). U každé složky uvidíte, zda do ní účet smí zapisovat.
4. Zadejte název disku a potvrďte.

Disk se připojí do `/srv/sites/<doména>/mounts/<název>`. Soubory na něm patří uživateli webu: aplikace, workery, naplánované úlohy i SFTP webu je čtou a zapisují jako vlastní. Jiné weby na serveru do disku nevidí.

V Laravelu stačí přidat disk do `config/filesystems.php` s `root` na tuto cestu.

### Místní disk serveru

Pro velká data, která se nemají kopírovat na zrcadlo ani do záloh. Disk musí být naformátovaný a připojený k systému (například do `/mnt/data`, záznamem v `/etc/fstab` s volbou `nofail`). Složka na systémovém disku se odmítne.

1. V **Připojit disk** zvolte **Místní disk** a pak **Procházet disky**: vyberte disk a klikáním se zanořte do složky. Cestu můžete i napsat, například `/mnt/data/web`. Když složka neexistuje, vytvoří se.
2. Jsou-li ve složce už data, zapněte **Předat soubory webu**. Změní se jen jejich vlastník, obsah ne.

Víc webů může používat stejný disk, každý ale musí mít vlastní složku.

Na [zrcadle](/high-availability/mirror) tato data nejsou. Po převzetí web běží dál, jen složka disku je prázdná a zápis do ní selže. Po návratu provozu na tento server se disk připojí sám. Data na něm si **zálohujte zvlášť**.

### Jak se disk chová

- Heslo zná jen server, panel ho neukládá.
- Disk se po restartu serveru připojí znovu. Když připojit nejde, panel ukáže proč (špatné heslo, nedostupný server, neexistující sdílená složka).
- Když disk připojený není, zápis do jeho složky **selže**. Nic se tiše neuloží na lokální disk.
- Správce souborů panelu ukládá na síťový disk rovnou do souboru, takže stačí právo zápisu, právo mazat není třeba.
- U FTP a SFTP se zapisovaný soubor nahraje na server až po zavření. Velké soubory tedy chvíli trvají.
- Disk **není součástí záloh webu** a nepočítá se do místa na disku webu.
- Při smazání webu se disk odpojí; soubory na NAS zůstanou.

::: warning Pozor
Když panel po připojení hlásí „permission denied“, zápis odmítl **server SMB**, ne WSPanel. Dejte účtu právo zápisu: u Windows oprávnění „Změnit“ ve sdílení i v zabezpečení NTFS, u NAS čtení i zápis ke sdílené složce. Pak zvolte **Disky → Připojit znovu**.
:::

## Návštěvnost a dostupnost

Záložka **Návštěvnost** ukazuje za 24 hodin, 7 nebo 30 dní:

- požadavky v čase, přenesená data, chyby 5xx, průměrnou odezvu a podíl robotů,
- nejčastější stránky (bez parametrů v adrese), odkud lidé přišli (cizí weby) a nejaktivnější IP adresy,
- dostupnost v procentech: server kontroluje web každou minutu.

### Rychlost stránek

Sekce **Rychlost stránek** měří, jak dlouho server odpovídá na stránky aplikace. Statické soubory (CSS, JS, obrázky, fonty), odpovědi 304 a WebSockety se nepočítají, protože by výsledek zkreslily.

- **Medián (p50), p95 a p99:** polovina, 95 % a 99 % stránek odpověděla do této doby. Barva ukazuje, jak na tom web je: zelená do 300 ms, oranžová do 1 s, červená nad 1 s. Na p95 záleží víc než na průměru, protože ukazuje, co zažívá ta pomalejší část návštěvníků.
- **Rozložení:** jaký podíl stránek odpověděl do 100 ms, 300 ms, 1 s, 3 s a pomaleji.
- **p95 v čase:** každý sloupec je hodina, nebo den u delšího období. Plná barva ukazuje průměr, světlá část p95. Hodina se špičkou prozradí, kdy web zpomaluje, třeba při noční úloze nebo náporu návštěv.
- **Nejpomalejší stránky:** seřazené podle celkového času, který na nich server strávil, tedy počtu požadavků × průměrné doby. Nahoře je to, co web brzdí nejvíc. Tam se vyplatí začít s optimalizací, třeba [profilováním](#profilovani-xhprof-a-xhgui).

Měří se doba odpovědi serveru. Jak dlouho stránka potom vykresluje obrázky a skripty v prohlížeči návštěvníka, panel neměří.

Statistiky se počítají z access logu webu každých 5 minut. Návštěvnost se drží 90 dní, kontroly dostupnosti 30 dní. Panel z logu neukládá nic dalšího.

Upozornění na nedostupný web nastavíte v [Notifikacích](/server/notifications).

## Vyhledávání (Meilisearch) {#meilisearch}

::: info Poznámka
Meilisearch je volitelný modul. Správce ho nainstaluje (a později aktualizuje) v **Server → Moduly** (**Vyhledávání (Meilisearch)**). Panel stáhne oficiální vydání z GitHubu a ověří ho podle SHA-256.
:::

Každý web, který ho zapne (**Nastavení → Výkon a ladění → Meilisearch**), má vlastní Meilisearch:

- běží pod uživatelem webu, jen na `127.0.0.1` a na portu, který si nikdo jiný na serveru neotevře;
- má vlastní hlavní klíč; bez něj ho nikdo jiný nepoužije;
- data má v adresáři webu (`meilisearch/`), takže se počítají do jeho místa na disku a zálohují se s ním;
- paměť omezuje balíček klienta (**Meilisearch na web (MB, 0 = ne)**).

Adresa a klíč se zapíšou do `.env`: `MEILISEARCH_HOST` a `MEILISEARCH_KEY` pro Laravel Scout (u Laravelu i `SCOUT_DRIVER=meilisearch`), `MEILISEARCH_URL` a `MEILISEARCH_API_KEY` pro Symfony. Při vypnutí můžete indexy smazat, nebo je nechat v adresáři webu pro příští zapnutí.

## Vyhledávání (Typesense) {#typesense}

::: info Poznámka
Typesense je volitelný modul. Správce ho nainstaluje v **Server → Moduly** (**Vyhledávání (Typesense)**). Panel stáhne oficiální vydání z `dl.typesense.org` a ověří ho podle SHA-256, který má WSPanel ke své verzi připnutý; novější Typesense přichází s novější verzí WSPanelu.
:::

Typesense je rychlé vyhledávání s tolerancí překlepů, filtry a fazetami, umí i vektorové hledání. Každý web, který ho zapne (**Nastavení → Výkon a ladění → Typesense**), má vlastní Typesense:

- běží pod uživatelem webu, jen na `127.0.0.1` a na dvou portech, které si nikdo jiný na serveru neotevře;
- má vlastní klíč API; bez něj ho nikdo jiný nepoužije;
- data má v adresáři webu (`typesense/`);
- paměť omezuje balíček klienta (**Typesense na web (MB, 0 = ne)**). Typesense drží indexy v paměti, dejte mu proto víc, než zabírají data webu.

Adresa a klíč se zapíšou do `.env`: `TYPESENSE_HOST`, `TYPESENSE_PORT`, `TYPESENSE_PROTOCOL` a `TYPESENSE_API_KEY` pro Laravel Scout (u Laravelu i `SCOUT_DRIVER=typesense`) a `TYPESENSE_URL` pro Symfony. Při vypnutí můžete kolekce smazat, nebo je nechat v adresáři webu pro příští zapnutí.

## Vyhledávání (OpenSearch) {#opensearch}

::: info Poznámka
OpenSearch je volitelný modul. Správce ho nainstaluje v **Server → Moduly** (**Vyhledávání (OpenSearch)**) z oficiálního repozitáře a zvolí, kolik paměti mu dá. Java si ji drží trvale; pro pár menších webů stačí 1 GB.
:::

OpenSearch je plnotextové vyhledávání kompatibilní s Elasticsearch. Na serveru běží jeden, jen na `127.0.0.1`, a bez jména a hesla neodpoví. Každý web, který ho zapne (**Nastavení → Výkon a ladění → OpenSearch**), dostane:

- vlastního uživatele, který vidí a mění jen indexy začínající jeho prefixem (`<uživatel webu>.`); cizí indexy mu server odmítne;
- údaje v `.env`: `OPENSEARCH_HOST`, `OPENSEARCH_USERNAME`, `OPENSEARCH_PASSWORD` a `OPENSEARCH_INDEX_PREFIX` (u Laravelu i `SCOUT_PREFIX`, takže Scout pojmenuje indexy správně sám).

Balíček klienta určuje, u kolika jeho webů smí být OpenSearch zapnutý (**Weby s OpenSearch (0 = ne)**). Při vypnutí můžete indexy webu smazat; při smazání webu se smažou vždy.

## Fronty zpráv (RabbitMQ) {#rabbitmq}

::: info Poznámka
RabbitMQ je volitelný modul. Správce ho nainstaluje v **Server → Moduly** (**Fronty zpráv (RabbitMQ)**).
:::

Na serveru běží jeden RabbitMQ, jen na `127.0.0.1`, bez výchozího účtu `guest`. Každý web, který ho zapne (**Nastavení → Výkon a ladění → RabbitMQ**), dostane:

- vlastní virtuální host a uživatele, který smí jen do něj, s limitem spojení a front;
- údaje v `.env`: `RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD`, `RABBITMQ_VHOST` a `RABBITMQ_DSN`;
- PHP rozšíření `amqp`, zapnuté jen pro tento web.

Symfony Messenger stačí nastavit `MESSENGER_TRANSPORT_DSN=%env(RABBITMQ_DSN)%`. Laravel potřebuje balíček `vladimir-yuldashev/laravel-queue-rabbitmq`, který čte klíče `RABBITMQ_*`. Vypnutí smaže virtuální host i se zprávami.

## Chyby aplikace {#chyby-aplikace}

Záložka **Výkon a chyby → Chyby** sbírá chyby aplikace z logů, které web už píše, takže aplikace nemusí nic instalovat:

- **log chyb PHP** (`logs/php-error.log`): fatální chyby, nezachycené výjimky a varování. Upozornění a deprecated hlášky se vynechávají.
- **Laravel** (`storage/logs`) a **Symfony** (`var/log`): záznamy úrovně ERROR a vyšší, i s výjimkou a zásobníkem volání.

Stejná chyba je v seznamu jednou, ať nastala kolikrát chce. Panel ji pozná podle typu výjimky a místa ve vašem kódu (bez `vendor/`), ne podle textu, takže `Objednávka 98` a `Objednávka 1234` jsou jedna chyba. U každé je počet výskytů, první a poslední výskyt, release a zásobník volání.

- **Vyřešeno:** chybu skryje. Když se vrátí, panel ji znovu otevře a dá vědět.
- **Ignorovat:** chyba se dál počítá, ale panel o ní nepíše.
- **Smazat:** chyba zmizí ze seznamu. Když se objeví znovu, panel ji ohlásí jako novou.

Víc chyb najednou označíte v seznamu. **Vyřešit vše** a **Smazat vše** platí pro celý web bez ohledu na filtr. Smazat vše vyčistí i graf, ignorované chyby nechá, pokud nezvolíte jinak.

Deploy chyby nemaže ani neřeší: panel by jinak nepoznal, že se opravená chyba vrátila. Otevřená chyba, která se 14 dní neobjeví, se označí jako vyřešená sama.

O nové chybě dá panel vědět v [notifikacích](/server/notifications) (Problémy), nejvýš tři chyby webu najednou. Chyby se čtou každou minutu. Vyřešené a ignorované chyby se mažou po 30 dnech bez výskytu.

Se [zrcadlem](/high-availability/mirror) se chyby sbírají a řeší jen na serveru, na kterém web běží. Druhý server na to v záložce upozorní. Při převzetí provozu se chyby přenesou i s tím, co je vyřešené.

## Průběžné profilování {#prubezne-profilovani}

Záložka **Výkon a chyby → Profilování** ukazuje, kde požadavky webu tráví čas. Profiler Excimer každých pár milisekund zaznamená, kde v kódu požadavek právě je. Zátěž je kolem 1 %, takže na rozdíl od XHProf může běžet trvale i v produkci.

1. Správce nainstaluje rozšíření pro verzi PHP webu: **Server → PHP → Přidat rozšíření**, sada **Průběžné profilování** (`excimer`).
2. V záložce Výkon a chyby → Profilování klikněte na **Nastavit profilování** a zvolte interval, třeba 20 ms. První data se ukážou do pěti minut.

- **Stránky:** koncové body (`GET /orders/{id}`, čísla a identifikátory se slučují) seřazené podle celkového času.
- **Flame graf:** šířka obdélníku je podíl času. Oranžově je váš kód, šedě knihovny (`vendor/`), modře funkce PHP (databáze, síť, soubory). Kliknutím graf přiblížíte.
- **Nejvíc vlastního času:** funkce, ve kterých se čas opravdu tráví.
- **Co narostlo:** funkce, jejichž podíl času se nejvíc zvětšil proti předchozímu stejně dlouhému období. Hodí se po deployi nebo při postupném zpomalování.

Data se drží 7 dní. Profilování a XHProf nemohou u jednoho webu běžet zároveň.

## Trasování požadavků {#trasovani}

Záložka **Výkon a chyby → Trasování** ukazuje, na co požadavky webu čekají: SQL dotazy, volání API (HTTP), Redis a vykreslení šablon. Zbytek je čas samotného PHP. Aplikace nemusí nic instalovat. Panel měří přes rozšíření `opentelemetry`, ale nepotřebuje balíčky OpenTelemetry v `composer.json`.

1. Správce nainstaluje rozšíření pro verzi PHP webu: **Server → PHP → Přidat rozšíření**, sada **Trasování** (`opentelemetry`).
2. V záložce Výkon a chyby → Trasování klikněte na **Nastavit trasování**. Zvolte podíl požadavků, třeba 5 %, a hranici pomalého požadavku, třeba 1 s. Pomalé požadavky se trasují vždy.

- **N+1 dotazy:** panel upozorní, když se stejný dotaz v jednom požadavku opakuje pětkrát a víc. Obvykle chybí eager loading (`with()`) nebo JOIN.
- **Kam jde čas:** průměrný požadavek každé stránky rozdělený na SQL, HTTP, cache, šablony a zbytek PHP.
- **Nejpomalejší SQL dotazy** a **Externí služby (API)**: seřazené podle celkového času.
- **Nejpomalejší požadavky:** kliknutím se ukáže vodopád, tedy co požadavek dělal a kdy.

Ze SQL dotazů se ukládá jen jejich tvar, hodnoty se nahradí `?`. U volání API se ukládá jen služba (`https://api.example.com`), ne cesta ani parametry. Data se drží 7 dní. Trasování a XHProf nemohou u jednoho webu běžet zároveň, s průběžným profilováním ano.

## Diagnostika {#diagnostika}

Záložka **Výkon a chyby → Diagnostika** je u webů v režimu Classic (PHP-FPM). Ukazuje, co web právě dělá a kde ztrácí čas. Nahoře jsou doporučení, když panel v číslech najde problém, například plnou OPcache nebo požadavky čekající na volný worker.

- **PHP-FPM workery:** kolik procesů právě pracuje z povoleného počtu, nejvíc najednou, kolik požadavků čekalo ve frontě a které požadavky právě běží. Obnovuje se každých 15 s. Když se často dosahuje limitu workerů, zvyšte v balíčku klienta limit **Souběžné PHP procesy na web**, nebo zrychlete nejpomalejší stránky.
- **OPcache:** úspěšnost, zaplnění paměti, počet skriptů a restarty. OPcache je společná pro všechny weby na stejné verzi PHP.
- **Pomalé požadavky:** tlačítkem **Pomalé požadavky** nastavíte limit, třeba 3 s. U delšího požadavku PHP-FPM zapíše, kde v kódu právě byl (zásobník volání). Panel záznamy seskupí podle místa ve vašem kódu, tedy bez `vendor/`. Server to skoro nezatíží, může to běžet i trvale.
- **Pomalé SQL dotazy:** dotazy databází webu delší než limit serveru, seskupené podle tvaru dotazu (hodnoty nahrazené `?`) a seřazené podle celkového času. Web si limit nastaví pro své databáze tlačítkem **Pomalé SQL webu**. Výchozí limit pro server nastavuje správce tlačítkem **Pomalé SQL serveru**. MariaDB i PostgreSQL ho převezmou bez restartu. PostgreSQL drží limit u každé databáze zvlášť. MariaDB zaznamenává podle nejnižšího limitu a každá databáze ukazuje jen dotazy nad svým limitem. Zatím platí jen pro sdílené servery, ne pro vyhrazené instance webu.

### Krokování s Xdebugem

Xdebug musí být nainstalovaný pro verzi PHP webu (**Server → PHP → Přidat rozšíření**, sada **Ladění**). Ve výchozím stavu je vypnutý pro všechny weby, takže je nezpomaluje.

Xdebug si režim určuje při startu PHP. Ladící web proto dostane po dobu ladění vlastní PHP-FPM s Xdebugem: stejný pool pod stejným uživatelem, jen v samostatné instanci. Webový server mu posílá požadavky tam. Ostatní weby běží dál na hlavním PHP-FPM, kde je Xdebug vypnutý, takže je ladění vůbec nezpomalí. Po vypnutí nebo vypršení se web vrátí na hlavní PHP-FPM a instance zmizí.

1. V Diagnostice webu klikněte na **Zapnout Xdebug** a zvolte dobu (30 minut až 8 hodin). Po ní se sám vypne.
2. V IDE (PhpStorm, VS Code) zapněte naslouchání na portu 9003.
3. Z počítače s IDE otevřete tunel příkazem, který panel ukáže, například `ssh -N -R /srv/sites/<web>/tmp/xdebug.sock:localhost:9003 <uživatel>@<server>`. Spojení vede přes unixový socket v adresáři webu, takže ho nemůže zachytit žádný jiný uživatel serveru. Web musí mít zapnutý SSH přístup.
4. Ladění spustí jen požadavek s klíčem `XDEBUG_TRIGGER`, který panel ukáže. Použijte rozšíření Xdebug Helper v prohlížeči, parametr v adrese nebo cookie.
5. V IDE namapujte cestu `/srv/sites/<web>/current` na kořen projektu.

## Profilování (XHProf a XHGui)

::: info Poznámka
Profilování je volitelný modul. Zapne ho správce serveru v **Server → Moduly** (**Profilování PHP (XHProf + XHGui)**), nebo při instalaci volbou `--xhprof=yes`.
:::

XHProf změří, kolik času a paměti zabraly jednotlivé funkce aplikace, a XHGui výsledky přehledně ukáže. Profilování funguje u webů v režimu PHP-FPM (classic).

### Zapnutí

1. Otevřete detail webu a **Nastavení → Výkon a ladění → Profilování (XHProf)**.
2. Zapněte **Profilovat požadavky**.
3. Nastavte **Kolik požadavků měřit (%)**. Každý měřený požadavek je několikrát pomalejší; na produkci stačí pár procent.
4. Nastavte **Jak dlouho měřit (hodin)**, nejvýš 168. Potom se profilování samo vypne.
5. Uložte.

### Prohlížení výsledků

**Otevřít XHGui** (v **Nastavení → Výkon a ladění**, na přehledu webu nebo v menu **Další**) otevře `https://<doména>/_wsp_xhgui/` přes jednorázový odkaz z panelu. Odkaz platí 2 minuty a jen jednou. Přihlášení pak drží cookie jen pro tuto doménu a cestu, 8 hodin. Bez odkazu z panelu se k XHGui nikdo nedostane.

### Bezpečnost a dopad

- Rozšíření XHProf se načte jen do PHP webů, které profilování mají zapnuté; ostatní weby neovlivní.
- Profily zůstávají v adresáři webu (`xhgui/`) a vidí je jen ten, kdo vidí web. Proměnné prostředí (hesla z `.env`) se do profilů neukládají.
- XHGui běží na doméně webu pod jeho uživatelem a čte jen jeho profily. K panelu se tak nedostane nic, co web ovládá.
- V režimu FrankenPHP worker profilování nejde: aplikace zůstává v paměti a měřil by se jen její start.

Když modul žádný web nepoužívá, odinstalujete ho v **Nastavení → Výkon a ladění** tlačítkem **Odinstalovat XHProf**.

## Související

- [Soubory, SSH a SFTP](/sites/files)
- [Domény a HTTPS](/sites/domains-ssl)
- [Laravel, Symfony a WordPress](/sites/frameworks)
- [Vytížení a logy](/server/monitoring)

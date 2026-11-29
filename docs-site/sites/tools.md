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

Nepovolené je vše, čím by web sáhl mimo sebe: `reverse_proxy`, práce se soubory (`root`, `file_server`, `{file.*}`), proměnné prostředí, `import` a změna hlaviček `Host` nebo `X-Forwarded-*`.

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

## Síťové disky (NAS, FTP)

K webu jde připojit vzdálené úložiště a aplikace s ním pracuje jako s běžnou složkou. Disky připojuje jen správce serveru.

| Druh | Co připojí |
|---|---|
| **SMB** | sdílenou složku Windows, NAS (Synology, QNAP) nebo Samby, SMB 1 až 3.1.1 |
| **FTP / FTPS** | FTP server, s explicitním (AUTH TLS) nebo implicitním šifrováním |
| **SFTP** | server přes SSH |

### Připojení disku

1. Otevřete detail webu a **Nastavení → Síťové disky → Připojit disk**.
2. Zvolte **Druh** a vyplňte server, uživatele a heslo.
3. U SMB zvolte **Najít sdílené složky**: panel se serveru zeptá, které sdílené složky účet vidí. Vyberte jednu a klikáním se zanořte do podsložek (**↑ o úroveň výš** vrací zpět). U každé složky uvidíte, zda do ní účet smí zapisovat.
4. Zadejte název disku a potvrďte.

Disk se připojí do `/srv/sites/<doména>/mounts/<název>`. Soubory na něm patří uživateli webu: aplikace, workery, naplánované úlohy i SFTP webu je čtou a zapisují jako vlastní. Jiné weby na serveru do disku nevidí.

V Laravelu stačí přidat disk do `config/filesystems.php` s `root` na tuto cestu.

### Jak se disk chová

- Heslo zná jen server, panel ho neukládá.
- Disk se po restartu serveru připojí znovu. Když připojit nejde, panel ukáže proč (špatné heslo, nedostupný server, neexistující sdílená složka).
- Když disk připojený není, zápis do jeho složky **selže**. Nic se tiše neuloží na lokální disk.
- Správce souborů panelu ukládá na síťový disk rovnou do souboru, takže stačí právo zápisu, právo mazat není třeba.
- U FTP a SFTP se zapisovaný soubor nahraje na server až po zavření. Velké soubory tedy chvíli trvají.
- Disk **není součástí záloh webu** a nepočítá se do místa na disku webu.
- Při smazání webu se disk odpojí; soubory na NAS zůstanou.

::: warning Pozor
Když panel po připojení hlásí „permission denied“, zápis odmítl **server SMB**, ne WSPanel. Dejte účtu právo zápisu: u Windows oprávnění „Změnit“ ve sdílení i v zabezpečení NTFS, u NAS čtení i zápis ke sdílené složce. Pak zvolte **Síťové disky → Připojit znovu**.
:::

## Návštěvnost a dostupnost

Záložka **Návštěvnost** ukazuje za 24 hodin, 7 nebo 30 dní:

- požadavky v čase, přenesená data, chyby 5xx, průměrnou odezvu a podíl robotů,
- nejčastější stránky (bez parametrů v adrese), odkud lidé přišli (cizí weby) a nejaktivnější IP adresy,
- dostupnost v procentech: server kontroluje web každou minutu.

Statistiky se počítají z access logu webu každých 5 minut. Návštěvnost se drží 90 dní, kontroly dostupnosti 30 dní. Panel z logu neukládá nic dalšího.

Upozornění na nedostupný web nastavíte v [Notifikacích](/server/notifications).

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

---
description: "Protokol mobilní aplikace WSPanelu: párování QR kódem, podepsané požadavky, potvrzení Face ID, práva telefonu a identita serveru."
---

# Mobilní API

Mobilní aplikace ovládá panel přes `/api/app/v1`. API je součást panelu a je
dostupné jen tam, kde je dostupný panel: v místní síti, nebo přes VPN, kterou
provozuje správce sítě. Modul se zapíná v **Server → Moduly**; vypnutý
odpovídá na všechno 404 bez podpisu.

Od [REST API v1](/reference/api) se liší tím, že nemá tokeny. Každý požadavek
podepisuje klíč, který telefon neopustí. Endpointy popisuje
[openapi-app.yaml](https://github.com/ONyklicek/wspanel/blob/main/docs/openapi-app.yaml).

## Klíče

Všechny klíče jsou ECDSA P-256, podpis je SHA-256 v DER. Veřejný klíč se
posílá jako bod X9.63 (65 bajtů, začíná `0x04`), klíče i podpisy v base64
s doplněním `=`.

| Klíč | Kde je | K čemu |
|---|---|---|
| `public_key` | Secure Enclave, Android Keystore | podpis každého požadavku |
| `confirm_key` | tamtéž, použitelný jen po Face ID nebo otisku | potvrzení nebezpečné akce |
| klíč serveru | panel, šifrovaný (`ServerIdentity`) | podpis každé odpovědi |

**ID serveru** je prvních 32 hexadecimálních znaků SHA-256 bodu jeho klíče.
Aplikace rozlišuje panely podle něj, ne podle adresy. Pro každý panel
a každé párování vytvoří nové klíče.

## Párování

1. Uživatel v panelu zadá heslo, zvolí, co telefon smí, a dostane QR kód
   (platí 5 minut, jednou):
   `wspanel://pair?v=1&u=<adresa>&n=<název>&k=<klíč serveru>&c=<kód>&r=<kořenový certifikát>`.
   `r` (DER v base64url bez `=`) je jen u panelu s certifikátem od vlastní
   autority serveru. Server ho při spojení neposílá; aplikace mu věří jen
   pro tento panel a dál ověřuje název i platnost certifikátu.
2. Telefon vytvoří oba klíče a pošle `POST /pair`. Podepíše ho oběma:
   účel `pair` v `X-WSPanel-Signature`, `pair-confirm`
   v `X-WSPanel-Confirmation`. ID zařízení je v podepsané zprávě prázdné.
3. Aplikace ověří podpis odpovědi a to, že v ní jsou její klíče; jinak
   párování ukončí a žádný kód neukáže. Pak panel i aplikace ukážou stejný šestimístný kód. Uživatel ho v panelu
   potvrdí do 10 minut. Vyfocený QR kód proto nestačí.
4. Aplikace se ptá `GET /session`, dokud `status` není `active`.

Šestimístný kód: SHA-256 řádků `wspanel-app-v1`, `code`, ID serveru,
`public_key`, `confirm_key`, kód z QR, `salt` z odpovědi (oddělené `\n`); první 4 bajty jako
big-endian číslo modulo 1 000 000, doplněné nulami.

## Podpis požadavku

Hlavičky `X-WSPanel-Device`, `X-WSPanel-Time` (Unix, sekundy),
`X-WSPanel-Nonce` (22–64 znaků `A-Za-z0-9_-`, pokaždé nový)
a `X-WSPanel-Signature`. Podepisují se řádky oddělené `\n`, bez nového řádku
na konci:

```text
wspanel-app-v1
request
<server id>
<device id>
<METHOD>
<path?query>
<X-WSPanel-Time>
<X-WSPanel-Nonce>
<sha256(body), hex>
```

- Cesta s dotazem přesně tak, jak se posílá, včetně kódování.
- Čas se smí lišit o 120 sekund. Chyba `clock_skew` nese `server_time`,
  podle kterého si aplikace hodiny srovná.
- Opakovaný požadavek dostane `409 replayed`. Nové odeslání potřebuje nový
  nonce i podpis.
- `multipart/form-data` a přepsání metody se odmítají, podepsat je nejde.
- Tělo má nejvýš 16 MB, větší dostane `413 too_large`.

**Nebezpečná akce** bez potvrzení vrátí `428 confirmation_required`. Aplikace
pošle nový požadavek s `X-WSPanel-Confirmation`: stejná zpráva, na druhém
řádku `confirm`, podepsaná klíčem `confirm_key`. Potvrzení platí jen pro ten
jeden požadavek.

## Podpis odpovědi

Odpověď, včetně chyby, nese `X-WSPanel-Signature` nad řádky
`wspanel-app-v1`, `response`, ID serveru, nonce požadavku, stavový kód,
SHA-256 těla. Aplikace nepodepsané nebo špatně podepsané odpovědi nevěří.
Podpis nenahrazuje TLS: obsah chrání před čtením jen TLS.

## Notifikace

Panel posílá notifikace jen ven, přes **předávací službu** vydavatele aplikace
(jen ten smí mluvit s Applem). Adresu zadá správce v **Server → Moduly**;
výchozí žádná není. Obsah je zašifrovaný klíčem telefonu, služba ani Apple ho
nepřečtou.

1. Aplikace má adresu své služby. Když se shoduje s `push.relay`
   z `GET /session`, zaregistruje u ní token od Applu a dostane
   `registration`, `send_key` a `manage_key`. Pro každý panel zvlášť.
2. Vytvoří náhodný klíč (32 bajtů) a pošle panelu `PUT /session/push`.
   `manage_key` si nechá.
3. Při otevření registraci u služby obnoví. Když je `push.registered` `false`
   nebo `registration` jiná, zaregistruje se znovu.

Služba: `POST /api/push/v1/registrations` (`token` v hex, `environment`
`production` nebo `sandbox`), `PUT` a `DELETE /api/push/v1/registrations/<registration>`
s `Authorization: Bearer <manage_key>`. Panel posílá
`POST /api/push/v1/messages` s `Bearer <send_key>`: `registration`, `id`,
`urgent`, `sealed`. Odpověď `404` a `410` registraci v panelu zruší, po `429`
a `5xx` to panel hodinu zkouší znovu se stejným `id`.

V notifikaci je `r` (registrace) a `s` (`sealed`): base64 z nonce (12 B), šifrovaného
textu a tagu (16 B), AES-256-GCM, přidaná data `wspanel-push-v1\n<device id>`. Uvnitř je JSON
`v`, `id`, `event` (`problems`, `resolved`, `deploys`, `logins`, `test`), `title`, `body`, `at`.

```text
key                bajty 00 01 02 … 1f
device             0198c0de-0000-7000-8000-000000000001
s                  AAAAAAAAAAAAAAAAdZ7D/I8dr598wd1ZfQ6ru4IxOTFEQslCur7S87XRPixuMYPTToLXcPBuFTZg7EVsy2gln1tLZO0E4m8Gf1B8xsVNV26z63LS4rDrpCZALbRtJQapDZ91cQSLLHPOb/yA52F+Nxxv3JkpGAcWrwbfK0nTJknSXmHuv3BLnwlXGa5c3+Ku0Qs9SS5Q9cpyirQMdWl/Re6a+da3IUljVFZewELP/3hJsVOPDQ0KoaKahLsX
title              Problém: app.cz neodpovídá
```

## Kontrolní hodnoty

```text
server key (k)     BGsX0fLhLEJH+Lzm5WOkQPJ3A32BLeszoPShOUXYmMKWT+NC4v4af5uO5+tKfA+eFivOM1drMV7Oy7ZAaDe/UfU=
server id          698bea63dc44a344663ff1429aea1084
public_key         BGsX0fLhLEJH+Lzm5WOkQPJ3A32BLeszoPShOUXYmMKWT+NC4v4af5uO5+tKfA+eFivOM1drMV7Oy7ZAaDe/UfU=
confirm_key        BHzyexiNA09+ilI4AwS1GsPAiWnid/IbNaYLSPxHZpl4B3dVENuO0EApPZrGn3Qw27p9reY86YIpngS3nSJ4c9E=
code               AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
salt               BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB
verification code  176421

device             0198c0de-0000-7000-8000-000000000001
request            GET /api/app/v1/session
time               1798300000
nonce              AAAAAAAAAAAAAAAAAAAAAAAA
sha256(message)    fa12caa684a552849538a5635043092843375a7fc16570e46d5a77c36576607c
```

## Co API umí

| Oblast | Čtení (`read`) | Provoz (`operate`) | Plná správa (`manage`) |
|---|---|---|---|
| Přehled | stav, grafy, úlohy | – | – |
| Weby | seznam, detail, logy, chyby, nastavení | restart, zapnutí, **vypnutí**, stav chyby, vyřešení všech chyb | založení, **smazání**, **smazání chyb**, **režim a verze**, **HTTPS**, **SSH**, **domény a ochrana**, **PHP**, **předání klientovi** |
| Obsah webu | procesy, plánované úlohy | start, restart a reset procesu | čtení souborů a prostředí, **jejich změny**, **workery**, **plánované úlohy**, **zastavení procesu** |
| Deploye | historie, průběh, nastavení | spuštění, **rollback** | klíč pro repozitář, **nastavení** |
| Zálohy webů a databází | seznam | záloha teď | **obnova**, **smazání**, **plán** |
| Databáze | seznam | – | **založení**, **nové heslo**, **smazání** |
| DNS | zóny, záznamy, co webu chybí | – | doplnění chybějících záznamů, **zóny**, **záznamy** |
| Pošta | domény, schránky, aliasy | – | **domény**, **schránky**, **aliasy** |
| Herní servery | stav, hráči, zálohy, nastavení, porty, pluginy | start, stop, restart, hráči (whitelist, vyhození, bany), záloha teď | konzole, hledání pluginů a modpacků, **založení**, **úprava**, **aktualizace**, **nastavení hry**, **porty**, **operátoři**, **pluginy, módy a modpacky**, **obnova**, **smazání** |
| Služby (jen správce) | seznam | start, reload, reset, **restart** | **zastavení** |
| Server (jen správce) | firewall, bany, certifikáty, aktualizace, procesy, spojení a přihlášení SSH | hledání aktualizací | **firewall**, **přístup k panelu**, **blokování zemí**, **aktualizace systému i panelu**, **testovací verze panelu**, **restart serveru**, **název a čas**, **ukončení procesu**, **ukončení spojení SSH** |
| Zrcadlo (jen správce) | role, druhý server, stav kopie, události | synchronizace teď | **přepnutí**, **povýšení**, **připojení zpět**, **obnovení provozu** |
| Disky (jen správce) | disky, co na nich je, doporučení | načtení velikosti | **přesun dat**, **zvětšení**, **připojení**, **příprava (formátování)** |
| Klienti (jen správce) | seznam | – | **založení**, **úprava**, **pozastavení**, **smazání** |

Tučné akce potřebují potvrzení na telefonu. Platí užší z práv telefonu
a uživatele: klient vidí jen své weby a databáze, cizí záznam je `404`.

Dlouhé operace odpoví `202` a `data.task`; průběh je na `GET /tasks/{id}`,
dokud `status` není `done` nebo `failed`. Deploy vrací `data.release` a jeho
výstup se čte po částech podle `offset`. Služba, na které běží panel, se
ovládne hned a `task` je `null`.

**Tajné hodnoty.** Uložená hesla, tokeny a tajné proměnné API nevrací.
Vygenerované heslo (SSH, databáze, schránka) je jen v odpovědi, která ho
vytvořila. Soubory a prostředí webu mohou tajné hodnoty obsahovat, proto je
čte jen telefon s plnou správou.

**Aktualizace panelu.** `POST /server/updates/refresh` hledá balíčky systému
i novou verzi panelu, `POST /server/upgrade` ji nainstaluje. Když
`panel.available` je `null`, řeknou proč `panel.checked_at`, `panel.error`
a `panel.pre_releases`: testovací verze se nabízejí, až když je správce zapne
(`PATCH /server/updates`, `pre_releases`).

**Chyby aplikace.** `POST /sites/{id}/errors/resolve` vyřeší všechny otevřené,
`DELETE /sites/{id}/errors` smaže vybrané (`ids`) nebo všechny (`all`). Umí to
panel s `error_cleanup` ve `features`. V zrcadle chyby drží jen server, na kterém
web běží: na druhém je `errors_elsewhere` v detailu webu `true`, seznam je
prázdný a změna skončí `409`.

**Vyžaduje pozornost.** Položky `attention` z `GET /overview` mají `key`, stálý
druh, který se nepřekládá ani nemění, a `target`, obrazovku, která problém řeší
(`null` = žádná). Posílá je panel s `attention_targets` ve `features`. Položek
stejného druhu může být víc.

| `key` | Co se stalo | `target` |
|---|---|---|
| `service_failed` | služba neběží | `services`, `service` |
| `site_down` | web neodpovídá | `site`, `site_id` |
| `site_failed` | web se nepovedlo založit nebo změnit | `site`, `site_id` |
| `site_off` | web je vypnutý | `site`, `site_id` |
| `certificate_expired`, `certificate_missing`, `certificate_expiring` | certifikát vypršel, chybí, brzy vyprší | `certificates`, `domain`; klientovi `site`, `site_id` |
| `deploy_failed` | deploy selhal nebo se vrátil zpět | `deploys`, `site_id` |
| `backup_failed`, `backup_copy_failed` | poslední záloha selhala, vznikla bez kopie v úložišti | `backups`, `site_id`; `databases`, `database_id`; `game`, `game_id`; záloha serveru `null` |
| `game_crashed` | herní server padá, nebo za posledních 24 hodin spadl a sám se znovu spustil | `game`, `game_id` |
| `panel_update` | nová verze panelu | `updates` |
| `packages_exploited`, `packages_vulnerable` | balíček s chybou, kterou útočníci používají, zranitelné balíčky čekají na aktualizaci | `updates` |
| `site_attack` | útok na web z mnoha adres | `null` |
| `disk_full`, `disk_filling` | disk je zaplněný, brzy se zaplní | `system` |
| `memory_low`, `server_overloaded` | dochází paměť, server je přetížený | `system` |
| `database_public` | databáze je přístupná z celého internetu | `firewall` |
| `server_dns` | DNS jména serveru nesedí | `dns`, `zone`, když zónu spravuje panel, jinak `null` |
| `runtime_eol`, `runtime_expiring`, `runtime_available` | konec podpory běhového prostředí, nová verze PHP | `null` |
| `agent_down` | agent neodpovídá | `null` |

Nový druh se přidává v `App\Support\Attention`, do téhle tabulky a do OpenAPI.

**Zrcadlo.** `server.mirror` ze `/session` říká správci `role` (`none`,
`primary`, `standby`, `fenced`, `unknown`) a `peer`, druhý server. Telefon se
páruje s každým serverem zvlášť; dvojici aplikace pozná podle toho, že
`peer.node_id` jednoho je `node_id` druhého. `GET /server/mirror` vrací
v `actions` jen to, co teď jde: `switchover` na primáru, `promote` a `sync` na
zrcadle, `rejoin` a `unfence` na odstaveném serveru. `promote` posílá `node_id`
serveru a zvlášť povolí každou položku z `overrides`. Převzetím server převezme
i data panelu, proto se jeho výsledek pozná podle `role`, ne podle úlohy.

**Disky.** `GET /server/storage` vrací disky, co na nich leží, kam to jde
přesunout a co s nimi doporučuje panel. Příprava disku ho **naformátuje**: posílá
se název opsaný uživatelem i velikost a sériové číslo z výpisu. Když pod názvem
mezitím je jiný disk, přijde `409`.

**Herní servery** jsou jen se zapnutým modulem (`games` ve `features`), jinak
`403`. `stop` a `restart` potvrzení nechtějí, aplikace se proto před nimi zeptá.
Konzole je až od plné správy: příkazem jde rozdat práva operátora i smazat svět.
Nastavení má pro všechny hry jeden tvar (pole s typem, hodnotou a rozsahem),
převádí ho `App\Support\GameSettingsForm`.

**Soubory** jdou jako čisté tělo `application/octet-stream`, ne JSON, nejvýš
16 MB na soubor. Při úpravě textu aplikace nejdřív načte výpis složky, pak
soubor, a při uložení pošle `modified` z výpisu jako `if_modified`. Když se
soubor mezitím změnil, dostane `409`.

**Jen v panelu** zůstává spárování zrcadla a jeho nastavení, tisk, moduly, vzdálené zálohy,
soubory, SFTP a databáze herních serverů, herní balíčky, přenos webů, staging, externí schránky, IP adresa serveru,
balíčky klientů a jejich limity.

## Nový endpoint

1. Routa v `routes/app-api.php` s `DeviceMay` (`read`, `operate`, `manage`).
   Test `MobileApiTest` hlídá, že ji má každá.
2. Každá změna nastavení, mazání a obnova navíc s `ConfirmedOnDevice`.
   Výjimky vyjmenovává `MobileManagementTest`: nic neberou ani neotevírají,
   jen herní konzole by s potvrzením každého příkazu nešla používat.
3. Oprávnění uživatele přes stejné gates a scope jako v panelu a validace
   vstupu na serveru: formuláře panelu API nechrání.
4. Popis v `docs/openapi-app.yaml`. Shodu s routami hlídá `MobileApiDocsTest`.

Audit agenta u operace uvádí uživatele i telefon (`App\Support\Actor`).

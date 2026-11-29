---
description: Vlastní Valkey nebo Redis 8 pro každý web – zapnutí, nastavení paměti, připojení z aplikace a prohlížeč klíčů s exportem, importem a migrací.
---

# Valkey a Redis

Každý web může mít vlastní key-value server pro cache, fronty a session: **Valkey** (otevřená, plně kompatibilní odnož Redisu), nebo **Redis 8**. Běží jen pro tento web, s vlastním heslem a limitem paměti, a v panelu do něj nahlédnete přes prohlížeč klíčů.

## Valkey, nebo Redis

Který server je na serveru k dispozici, určuje správce serveru při instalaci, později v **Server → Moduly**:

| Volba | Kdy ji zvolit |
|---|---|
| **Valkey** (výchozí) | pro většinu webů: cache, fronty, session; licence BSD, balíček z Debianu |
| **Redis 8** | když aplikace potřebuje moduly JSON, Search, TimeSeries nebo Bloom; oficiální Redis z packages.redis.io |
| **oba** | každý web si vybere sám |

Oba servery mluví stejným protokolem, takže aplikace ani `.env` se při volbě nemění.

::: info Poznámka
Odebrat jde jen server, který žádný web nepoužívá, a vždy zůstane aspoň jeden. Antispam pošty běží na tom, který na serveru je; když ho odeberete, přesune se na druhý a jeho statistiky se začnou učit znovu.
:::

## Zapnutí pro web

1. Otevřete detail webu a **Nastavení → Výkon a ladění → Valkey (Redis)**.
2. Zapněte **Zapnout Valkey / Redis pro tento web**.
3. Pokud jsou na serveru oba, zvolte **Server**.
4. Nastavte **Paměť (MB)**.
5. Zvolte, co dělat, **Když se paměť zaplní** (viz tabulka níže).
6. Rozhodněte, zda **Ukládat data na disk (přežijí restart)**. Pro fronty a session ano, pro čistou cache to není třeba. Data se ukládají do `<web>/valkey/`.
7. U Laravelu a Symfony zaškrtněte v **Aplikace v něm má**, co má aplikace v serveru držet (cache, session, fronty; u Symfony Messenger). Panel podle toho nastaví ovladače v `.env`; nezaškrtnuté vrátí na výchozí (`database`).
8. Uložte.

| Když se paměť zaplní | Vhodné pro |
|---|---|
| **Cache: při zaplnění maže nejdéle nepoužité klíče** | běžnou cache |
| **Cache: při zaplnění maže nejméně používané klíče** | cache s několika velmi častými klíči |
| **Smíšené: maže jen klíče s expirací** | cache a trvalá data v jednom serveru |
| **Data a fronty: nic nemaže, při zaplnění zápis selže** | fronty, session, data, o která nesmíte přijít |

::: warning Pozor
Fronty a session nedávejte do serveru, který při zaplnění maže klíče: přišli byste o úlohy nebo přihlášení uživatelů. Zvolte **Data a fronty: nic nemaže, při zaplnění zápis selže**.
:::

::: warning Pozor
Při přepnutí mezi Valkey a Redisem se uložená data smažou, protože každý server zapisuje jiný formát souboru. Data, o která nechcete přijít, předtím exportujte (viz [Export a import](#export-a-import)).
:::

U klientů omezuje paměť jejich balíček (limit Valkey na web; 0 znamená, že Valkey nemají povolené). Viz [Klienti a balíčky](/clients/overview).

## Připojení z aplikace

Server běží pod uživatelem webu na `127.0.0.1` a vlastním portu (každý web má jiný) a chrání ho heslo. Port je dostupný jen ze serveru, ne z internetu. Bez hesla webu se nepřipojí nikdo jiný a `FLUSHALL` v jednom webu nesmaže data jinému.

Panel zapíše připojení do `.env` webu:

| Typ webu | Proměnné |
|---|---|
| Laravel, Čisté PHP | `REDIS_CLIENT=phpredis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT`, `REDIS_PASSWORD` |
| Symfony | `REDIS_URL=redis://:<heslo>@127.0.0.1:<port>` |
| Node.js, Python | `REDIS_URL` a `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` |

Hodnoty pro ruční nastavení najdete v **Přístupové údaje** webu.

## Údržba

Přehled webu ukazuje obsazenou paměť a počet klíčů. Odtud jde server **Vyprázdnit Valkey** (smaže všechny klíče) nebo **Restartovat Valkey**.

## Prohlížeč klíčů

Záložka **Valkey** u webu ukazuje, co je v serveru uloženo. Je vidět jen u webu se zapnutým Valkey nebo Redisem; z přehledu webu na ni vede tlačítko **Klíče**.

Panel se k serveru webu připojuje sám. Na serveru kvůli tomu neběží žádný další program ani webová aplikace a klient vidí jen servery svých webů.

### Klíče

- Hledejte podle vzoru (`user:*`, `?`, `[ab]`) a typu. Název bez hvězdičky najde přímo daný klíč.
- Klíče se načítají po stránkách (`SCAN`), takže server se hledáním nezablokuje.
- Přepínat jde mezi 16 databázemi. Laravel má cache v databázi 1.
- Jmenné prostory (část názvu před `:`) jdou rozkliknout.

U klíče uvidíte typ, expiraci, obsazenou paměť, kódování a hodnotu:

- string jako text, JSON nebo hex,
- hash, list, set, sorted set a stream po stránkách, u streamu i skupiny konzumentů,
- JSON dokument Redisu 8.

Upravit jde vše: hodnotu, pole, prvky, skóre, záznamy streamu, expiraci i název. Klíč smažete nebo založíte nový (**Nový klíč**). Úprava se odmítne, když se hodnota mezitím změnila, což se u front stává často.

::: info Poznámka
Binární hodnoty (komprimované nebo serializované) prohlížeč jen zobrazí; upravíte je v konzoli. Serializovaná data PHP panel z bezpečnostních důvodů nerozbaluje.
:::

### Přehled

Paměť proti limitu, operace za sekundu a úspěšnost cache s grafy (obnovují se každých 5 s, dokud je stránka otevřená), dále klienti, fragmentace, ukládání na disk, klíče po databázích a nejčastější příkazy.

### Analýza paměti

Běží na pozadí a ukáže největší klíče, paměť podle typu a jmenných prostorů a kolik klíčů nemá expiraci. Hodí se, když server narazí na limit paměti.

### Pomalé dotazy

Záznam pomalých dotazů (`SLOWLOG`), nejnovější nahoře. Záznam jde vyprázdnit.

### Konzole

Příkazy jako ve `valkey-cli`: stejné uvozovky, historie šipkami, <kbd>Tab</kbd> doplní příkaz a pod řádkem se ukáže jeho syntaxe. Každý řádek běží samostatně; více příkazů najednou spustíte přes `EVAL`.

Konzole nespustí:

- příkazy správy serveru (`CONFIG SET`, `MODULE`, `ACL`, replikace, `SHUTDOWN`): k tomu je nastavení webu,
- blokující příkazy (`BLPOP`, `XREAD … BLOCK`),
- odběrové příkazy (`MONITOR`, `SUBSCRIBE`).

Odpověď větší než 32 MB (třeba `KEYS *` nad milionem klíčů) konzole odmítne. Použijte `SCAN` nebo export.

### Hromadná akce

Na pozadí smaže klíče podle vzoru a typu, nastaví jim expiraci nebo ji zruší. Akci potvrzujete, protože se týká všech odpovídajících klíčů a nejde vrátit.

## Export a import

Export i import běží na pozadí. Export se uloží do složky `valkey-export/` v domově webu; stáhnete ho ze záložky nebo přes SFTP.

| Formát exportu | K čemu |
|---|---|
| **JSON Lines** | migrace: vybrané klíče (databáze, vzor, typ) s typy, hodnotami i expiracemi; načte se do Valkey i Redisu jakékoli verze; standardně komprimovaný gzipem (`.jsonl.gz`, asi desetkrát menší) |
| **Snímek RDB** | přesný snímek celého serveru, jako záloha |

Velké klíče se exportují po částech, takže export ani import nedrží celou hodnotu v paměti. Skupiny konzumentů streamů se přenesou bez nepotvrzených zpráv.

Import pozná druh souboru sám:

- export z panelu (i komprimovaný),
- snímek `dump.rdb` z jiného serveru, Valkey i Redis jakékoli verze,
- soubor příkazů, jeden na řádek (jako pro `valkey-cli`; `SELECT` v něm platí).

Soubor nahrajte (do 512 MB) nebo vyberte ze složky `valkey-export/`, kam větší soubory nahrajete přes SFTP. Zvolte, zda import existující klíče přepíše, nebo ponechá. Expirace platí k původnímu okamžiku, takže klíč, který mezitím vypršel, se nezapíše.

::: details Podrobnosti: import snímku RDB
Snímek RDB načte dočasný server spuštěný pod uživatelem webu, jen na socketu ve složce webu, a klíče z něj přejdou po jednom. Snímek z novější verze, než kterou web běží (třeba Redis 8 do webu s Valkey), načte druhý nainstalovaný server. Typ, který cílový server nezná (dokument JSON ve Valkey), import vynechá a ve výsledku ho pojmenuje.
:::

## Migrace

**Migrace** přenese klíče přímo, bez souboru, na pozadí:

- z jiného webu na tomto serveru,
- z jiného serveru, například ze starého hostingu nebo spravovaného Redisu. Zadáte **Adresa serveru**, **Port**, případně **Uživatel (ACL)**, **Heslo** a **Šifrované spojení (TLS)**, i s certifikátem s vlastním podpisem. Zdroj se jen čte.

Klíče jdou do databáze se stejným číslem. Z jiného serveru s WSPanelem přenášejte exportem a importem, protože jeho Valkey poslouchá jen lokálně.

Přenos běží po dávkách: milion klíčů trvá kolem deseti sekund, 500 000 klíčů mezi weby asi 12 s.

## Řešení problémů

### Import nebo migrace hlásí vyhozené klíče

Cílový server během zápisu narazil na limit paměti a klíče vyhazoval; výsledek uvede i jejich počet. Zvyšte **Paměť (MB)** v nastavení webu a přenos zopakujte.

### Úpravy nejdou uložit na záložním uzlu

Na záložním uzlu [zrcadla](/high-availability/mirror) čte prohlížeč repliku, která je jen pro čtení. Prohlížet a dotazovat se jde, úpravy, hromadné akce, import a migrace jen na primáru.

### Co se zapisuje do auditu

Příkazy konzole i úpravy se zapisují do auditu serveru. Hodnoty z úprav a argumenty příkazů v něm jsou skryté, zůstane jen název příkazu.

## Související

- [Laravel, Symfony a WordPress](/sites/frameworks)
- [Procesy a workery](/sites/workers)
- [Proměnné prostředí](/sites/environment)
- [Systém, balíčky a moduly](/server/system)

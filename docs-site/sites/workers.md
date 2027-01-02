---
description: Fronty, Horizon, Reverb, Pulse, plánovač, Messenger, Inertia SSR a Celery jako workery webu ve WSPanelu, jejich ovládání, limity a logy.
---

# Procesy a workery

Worker je dlouho běžící proces aplikace vedle samotného webu: zpracovává
fronty, spouští plánované úlohy nebo obsluhuje WebSockety. WSPanel spouští
každý worker jako systémovou službu pod uživatelem webu, s omezeným
prostředím, a po pádu ho sám znovu spustí.

## Dostupné workery

| Typ aplikace | Worker | Co se spustí |
|---|---|---|
| Laravel | **Fronta** | `artisan queue:work` |
| Laravel | **Horizon** | `artisan horizon` (nahrazuje frontu) |
| Laravel | **Plánovač** | `artisan schedule:work` (náhrada cronu se `schedule:run`) |
| Laravel | **Reverb** (WebSockets) | `artisan reverb:start`, proxy na něj posílá `/app` a `/apps` |
| Laravel | **Pulse – kontroly** | `artisan pulse:check` |
| Laravel | **Pulse – ingest z Redisu** | `artisan pulse:work` (jen s `PULSE_INGEST_DRIVER=redis`) |
| Laravel | **Inertia SSR** | `node bootstrap/ssr/ssr.js` ([Inertia SSR](/sites/frameworks#inertia-ssr)) |
| Symfony | **Messenger** | `messenger:consume async` |
| Symfony | **Plánovač** | `messenger:consume scheduler_default` |
| Django, Flask, FastAPI, Python | **Celery** | Celery worker z `.venv` releasu |
| Django, Flask, FastAPI, Python | **Celery beat** | plánovač úloh Celery ([Node.js a Python](/sites/node-python#python-weby)) |

Trvale běžící příkaz, který v tabulce není, přidáte jako
[vlastní worker](#vlastni-worker). Jednorázové a pravidelné příkazy patří do
naplánovaných úloh ([Další nástroje webu](/sites/tools)).

::: info Poznámka
**Laravel Octane** není worker: je to režim webu **Worker (FrankenPHP)**, viz
[PHP](/sites/php#frankenphp).
:::

## Přidání workeru

1. Na detailu webu zvolte **Další → Přidat worker**.
2. Vyberte worker a potvrďte.

- Před prvním deployem se worker jen zaregistruje a spustí se po nasazení.
- U Laravelu a Symfony můžete workery vybrat už při
  [založení webu](/sites/create#workery-pri-zalozeni).
- Horizon a Pulse s ingestem z Redisu zapnou Valkey webu, pokud ještě neběží.
- Panel ke každému workeru připraví, co potřebuje: Reverb dostane port, klíče
  a cestu `/app` na doméně webu, Inertia SSR port a `INERTIA_SSR_URL`
  ([co panel zapíše do `.env`](/sites/frameworks#co-panel-nastavi-sam)).

## Nastavení fronty, Messengeru a Celery {#nastaveni}

Nastavíte je už při přidání workeru, nebo později v tabulce **Procesy
a workery** akcí **Nastavit**. Prázdné pole = výchozí hodnota.

| Pole | Fronta (Laravel) | Messenger (Symfony) | Celery |
|---|---|---|---|
| **Fronty / Transporty** | `default` | `async` | fronta aplikace |
| **Počet procesů** | 1 | 1 | podle CPU |
| **Paměť (MB)** | 256 | 256 | bez limitu |
| **Nejdelší běh úlohy (s)** | 60 | – | bez limitu |
| **Obnovit proces po (s)** | – | 3600 | – |

- Názvy front oddělte čárkou. Dřívější mají přednost: `high, default`.
- Po uložení procesy dokončí rozdělanou úlohu a naběhnou s novým nastavením.
  Když počet procesů snížíte, má přebývající proces na dokončení 30 sekund.
- Fronta, Messenger a vlastní worker mohou mít až 20 procesů. Každý je v tabulce
  zvlášť (**Fronta**, **Fronta #2**…), má vlastní log a restartuje se sám.
- U Laravelu musí být nejdelší běh úlohy kratší než `retry_after`
  v `config/queue.php`, jinak se dlouhá úloha zpracuje dvakrát.

Počet procesů Horizonu a jeho fronty určuje aplikace v `config/horizon.php`.

## Vlastní worker {#vlastni-worker}

Libovolný trvale běžící příkaz, třeba `php artisan mqtt:listen` nebo
`node worker.js`. Jde přidat u všech typů webů včetně Node a čistého PHP.

1. **Další → Přidat worker**, typ **Vlastní příkaz**.
2. Vyplňte **Název** (malá písmena a číslice) a **Příkaz**.
3. Podle potřeby **Počet procesů** a **Čas na dokončení** (1 až 110 s,
   výchozí 30).

- Příkaz běží v adresáři nasazené verze pod uživatelem webu. `php`, `node`,
  `npm` a `composer` jsou ve verzích webu, u Pythonu platí `.venv` releasu.
- Musí běžet trvale a na popředí. Když skončí, spustí se znovu.
- Na signál SIGTERM má práci dokončit a skončit. Po uplynutí času na dokončení
  se ukončí natvrdo.
- Po deployi se starý proces nejdřív ukončí a pak se spustí nový, nikdy neběží
  oba najednou.
- Spojení zvenku nepřijímá a na pevném portu poslouchat nesmí.
- Hodnoty z `.env` si musí načíst aplikace. Node to udělá s přepínačem:
  `node --env-file=.env worker.js`.
- Klient ho přidá, jen když jeho balíček povoluje SSH s shellem, stejně jako
  vlastní příkazy v **Konzoli**.

::: warning Pozor
Příkaz je vidět v panelu a jeho argumenty v seznamu procesů i ostatním
uživatelům serveru. Hesla a klíče do něj nepište, patří do
[Prostředí](/sites/environment).
:::

## Ovládání

Tabulka **Procesy a workery** na **Přehledu** webu ukazuje živě proces
aplikace, workery a naplánované úlohy webu: stav, jak dlouho běží, paměť
a počet restartů. U každého workeru jsou akce:

| Akce | Co udělá |
|---|---|
| **Spustit** | spustí zastavený worker |
| **Restartovat** | zastaví a znovu spustí worker; rozdělaná úloha doběhne |
| **Zastavit** | zastaví worker, dokud ho znovu nespustíte |
| **Reset po chybě** | vymaže chybový stav (i limit pokusů o start) a službu znovu spustí |
| **Log** | výstup workeru |
| **Nastavit** | fronty, počet procesů a limity ([Nastavení](#nastaveni)), u vlastního workeru příkaz |
| **Odebrat worker** | zastaví worker a odebere ho se všemi procesy |

Přehled workerů všech webů je v menu **Služby**. Odebrat worker
jde i tam.

Všechny workery webu restartujete najednou volbou **Restartovat i workery
(fronty, Horizon, Reverb…)** v **Další → Restartovat**. Hodí se po změně
`.env`.

## Workery a deploy

- Po deployi se workery restartují samy, aby běžely s novým kódem.
- Fronta, Horizon, Messenger, Pulse ingest a Celery nejdřív dokončí
  rozdělanou úlohu. Chvíli proto běží **dvě instance**: stará dokončuje,
  nová už bere nové úlohy. Plánovač nikdy neběží dvakrát.
- V režimu **Worker (FrankenPHP)** běží workery na systémovém PHP CLI (ve
  verzi webu, jinak v nejnovější nainstalované), ne na PHP z FrankenPHP.
  Rozšíření, která workery potřebují, proto musí být nainstalovaná
  i v **Server → PHP**.
- U vypnutého webu workery neběží a po zapnutí se spustí, je-li aplikace
  nasazená.

## Limity

**Balíček klienta** určuje, kolik workerů smí mít všechny weby klienta
dohromady (**Workery**). Každý proces fronty, Messengeru a vlastního workeru
se počítá zvlášť. Viz [Klienti a balíčky](/clients/overview).

Každý worker navíc běží s pojistkami, které chrání ostatní weby na serveru:

- zapisovat smí jen do adresáře svého webu, ostatní systém vidí jen pro čtení
  nebo vůbec,
- proces s únikem paměti se zastaví dřív, než ohrozí server (pojistka kolem
  60 % paměti serveru), a při nedostatku paměti jde z webu jako první,
- nejvýš 2048 procesů a vláken na službu,
- po pádu se restartuje vždy znovu, s pauzou, která roste od 2 do 30 sekund.

Pravidelné recyklování, aby se paměť neztrácela (výchozí hodnoty):

| Worker | Kdy se sám ukončí a znovu spustí |
|---|---|
| Fronta (Laravel) | po hodině nebo po 256 MB paměti; úlohu zkusí nejvýš 3krát |
| Messenger (Symfony) | po hodině nebo po 256 MB paměti |
| Plánovač (Symfony) | po hodině |

Na dokončení rozdělané úlohy při zastavení má fronta, Horizon, Messenger
a Celery 60 sekund, ostatní workery nejvýš 30 sekund.

## Poznámky k jednotlivým workerům

### Horizon

- Horizon zpracovává fronty sám, proto se nepřidává spolu s frontou.
- Potřebuje Valkey webu. Panel ho zapne s nastavením, které nic nemaže
  a ukládá data na disk, a nastaví `QUEUE_CONNECTION=redis`. Valkey pak nejde
  vypnout, dokud web Horizon má ([Valkey a Redis](/sites/valkey)).
- Hláška `Worker STOPPED Interrupted` v logu při `balance => auto` je
  v pořádku: Horizon sám přidává a ubírá procesy. Chyba to je, jen když služba
  stále padá.

### Reverb

- Port přidělí panel. Porty webů jsou záměrně pod 1024 (např. 606): obyčejný
  uživatel na nich poslouchat nemůže a port dostane jen služba daného webu.
- Prohlížeče se připojují na `wss://<doména>/app/…` přes HTTPS webu.
  Aplikace publikuje události přímo na serveru.
- Klíče `REVERB_APP_*` a `VITE_REVERB_*` zapíše panel. Když frontend buildíte
  v CI, musí tam být `VITE_REVERB_*` už při buildu.

### Pulse

- **Pulse – kontroly** (`pulse:check`) sbírá údaje o serveru.
- **Pulse – ingest z Redisu** (`pulse:work`) přidejte, jen když Pulse ukládá
  přes Redis (`PULSE_INGEST_DRIVER=redis`); panel pak zapne Valkey webu.

### Plánovač

Laravel `schedule:work` nahrazuje cron se `schedule:run` každou minutu. Úlohy
v `routes/console.php` (nebo `Kernel`) tedy pracují bez dalšího nastavení.

## Logy

- **Log** u workeru v tabulce **Procesy a workery** ukazuje jeho výstup.
- Na **Přehledu** v části **Logy** je log aplikace (`laravel.log`,
  `prod.log`), chyby PHP a výstup procesu aplikace.

## Řešení problémů

- **Stav „padá a restartuje se“:** proces končí chybou. Otevřete jeho **Log**.
  Nejčastěji chybí hodnota v `.env` nebo služba, kterou aplikace čeká
  (Valkey/Redis). Po opravě použijte **Reset po chybě**.
- **Worker po přidání neběží:** web ještě nemá první deploy, worker se spustí
  po nasazení.
- **Worker zpracovává úlohy starým kódem:** po deployi chvíli dobíhá stará
  instance, to je v pořádku. Pokud stav trvá, worker restartujte.
- **Workery nejde přidat:** balíček klienta má vyčerpaný počet workerů.

## Související

- [Laravel, Symfony a WordPress](/sites/frameworks)
- [Node.js a Python](/sites/node-python)
- [Valkey a Redis](/sites/valkey)
- [Vytížení a logy](/server/monitoring)

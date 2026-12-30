---
description: Weby v Node.js (Nuxt, Next.js, vlastní server.js) a v Pythonu (Django, Flask, FastAPI) ve WSPanelu, jejich spuštění, deploy a konfigurace.
---

# Node.js a Python

Vedle PHP umí WSPanel provozovat aplikace v Node.js a Pythonu. Každá běží jako
vlastní stále běžící proces pod uživatelem webu, na portu, který jí přidělí
panel. Proxy před ní řeší domény, HTTPS, přesměrování a ochranu stejně jako
u PHP webů.

## Node SSR weby

Režim **Node SSR** je pro aplikace, které vykreslují stránky na serveru:
Nuxt, Next.js, nebo vlastní server v `server.js`.

### Založení

1. **Weby → Nový web**, **Režim** **Node SSR**.
2. **Typ aplikace:** **Nuxt**, **Next.js** nebo **Node (server.js)**.
3. **Verze Node:** nabízejí se verze nainstalované na serveru (volí se při
   instalaci serveru, např. 22 a 24).
4. Dokončete založení a nasaďte aplikaci přes **Deploy**
   ([Jak deploy funguje](/deploy/overview)).

### Jak se aplikace spouští

| Typ aplikace | Co se spustí | Co musí release obsahovat |
|---|---|---|
| **Nuxt** | `.output/server/index.mjs` | výstup `nuxt build` |
| **Next.js** | `next start` na přiděleném portu | `node_modules` a výstup `next build` |
| **Node (server.js)** | `server.js` | vlastní server, který poslouchá na `$HOST:$PORT` |

- Proces dostane `NODE_ENV=production`, `HOST=127.0.0.1` a `PORT` (u Nuxtu
  i `NITRO_HOST` a `NITRO_PORT`). Vlastní `server.js` musí poslouchat na
  těchto hodnotách.
- Sdílený `shared/.env` se nalinkuje do releasu jako `.env`. Nuxt a vlastní
  server ho dostanou načtený při startu, Next.js ho čte sám.
- Deploy spustí `npm ci && npm run build`, je-li zapnuto.
- Aplikace obsluhuje i statické soubory sama, pod uživatelem webu.

### Co panel zapíše do `.env`

| Služba | Proměnné |
|---|---|
| databáze | `DATABASE_URL` |
| Valkey webu | `REDIS_URL`, `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` |
| pošta | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS` |

### Změna verze Node

V **Nastavení → Běh a PHP → Verze** zvolte jinou verzi. Proces se restartuje
s novou verzí, web je pár sekund nedostupný. V SSH jsou `node` a `npm` vždy
ve verzi webu.

Další řady LTS (od Node 14) přidáte v **Server → Moduly → Přidat verzi
Node.js**. Řady označené EOL už nedostávají bezpečnostní opravy a nemusí být
bezpečné. Všechny weby jedné verze přepne naráz **Převést weby**.

## Python weby {#python-weby}

::: info Poznámka
Python je volitelný modul a v základní instalaci není. Zapnete ho v **Server →
Moduly → Nainstalovat Python** (nebo při instalaci serveru volbou
`--python=3.13`). Panel stáhne správce Pythonu uv a zvolenou verzi CPythonu.
Další verze (3.8 až 3.15; ty bez bezpečnostní podpory jsou označené EOL) přidáte stejným tlačítkem. Dokud Python není
nainstalovaný, režim Python se při zakládání webu nenabízí.
:::

### Založení

1. **Weby → Nový web**, **Režim** **Python**.
2. **Typ aplikace:** **Django**, **Flask**, **FastAPI** nebo **Python
   (app.py)**.
3. **Verze Pythonu**.
4. **Aplikace (modul:objekt):** co server načte. Prázdné pole znamená
   zvyklost frameworku:
   - Django: projekt se zjistí z `manage.py` při prvním deployi
     (např. `mysite.wsgi:application`),
   - Flask: `app:app`,
   - FastAPI: `main:app`.

   Později hodnotu změníte v **Nastavení → Aplikace Pythonu**.

### Jak se aplikace spouští

- Django a Flask běží pod gunicornem, FastAPI pod uvicornem, vždy
  z virtualenvu releasu (`current/.venv`) na portu, který přidělí panel.
- Typ **Python (app.py)** spouští `app.py`, který musí sám poslouchat na
  `$HOST:$PORT`.

### Deploy

Každý release dostane vlastní virtualenv `.venv` a závislosti do něj nainstaluje
uv pod uživatelem webu:

| V repozitáři je | Co se spustí |
|---|---|
| `uv.lock` | `uv sync --locked --no-dev` |
| `pyproject.toml` | `uv sync --no-dev` |
| `requirements.txt` | `uv pip install -r requirements.txt` |

- Chybí-li v závislostech gunicorn (u FastAPI uvicorn), doinstaluje se.
- **Django:** s volbou **Migrace** se spustí `manage.py migrate`, s volbou
  **Statické soubory** `collectstatic`. To potřebuje `STATIC_ROOT`; statické
  soubory pak servíruje aplikace sama, např. přes WhiteNoise.
- **Flask, FastAPI, Python:** s volbou **Migrace** se spustí
  `alembic upgrade head`, pokud má repozitář `alembic.ini`.
- Přepnutí je bez výpadku: nový release naběhne ve druhém slotu a proxy se
  přepne, až odpovídá.

### Konfigurace

- `shared/.env` se nalinkuje do releasu jako `.env`. Python ho sám nečte:
  použijte `python-dotenv` nebo `django-environ`.
- Panel do něj zapisuje stejné proměnné jako u Node (`DATABASE_URL`,
  `REDIS_URL`…, `SMTP_*`). Vlastní hodnoty spravujete v
  [Proměnné prostředí](/sites/environment).
- Deploy z `.env.example` nahradí vývojové hodnoty produkčními (`DEBUG=False`,
  `FLASK_DEBUG=0`).
- V SSH je příkaz `python` Python z `.venv` běžícího releasu
  (`python manage.py shell`).

### Úlohy na pozadí: Celery

1. Na detailu webu zvolte **Další → Přidat worker**.
2. Přidejte **Celery – worker (úlohy z fronty)** a podle potřeby **Celery beat
   (plánovač úloh)**.

- Oba běží z `.venv` releasu. Po deployi starý worker dokončí rozdělané úlohy
  se starým kódem a nové už bere nový.
- Beat běží vždy jen jeden a jeho stav (`tmp/celerybeat-schedule`) deploy
  nepřepíše.
- Aplikace Celery (`-A`) platí pro všechny Celery workery webu. U Djanga je to
  balíček projektu (jeho `celery.py`), u ostatních ji zadáte (např. `tasks`
  nebo `tasks:celery`).
- Broker (Valkey webu nebo jiný) nastavíte v aplikaci.

Více o workerech: [Procesy a workery](/sites/workers).

### Verze Pythonu

- **Změna verze u webu** (**Nastavení → Běh a PHP → Verze**) platí od
  příštího deploye, protože virtualenv je postavený pro konkrétní verzi. Do té
  doby web běží beze změny.
- **Aktualizovat Python** (**Server → Moduly**) stáhne nejnovější opravné
  vydání (např. 3.13.5 → 3.13.18). Virtualenvy zůstanou, weby na té verzi se
  restartují na nový interpret.
- **Odinstalovat verzi Pythonu** (**Server → Moduly**) jde, jen když na ní
  neběží žádný web. S poslední verzí odejde i uv.

## Řešení problémů

- **Web hlásí 502 hned po deployi:** proces neposlouchá na přiděleném portu.
  Vlastní `server.js` nebo `app.py` musí číst `HOST` a `PORT` z prostředí.
  Výstup procesu najdete na **Přehled → Logy**.
- **Aplikace nevidí hodnoty z `.env`:** u Pythonu je načtěte přes
  `python-dotenv` / `django-environ`. Po změně hodnot web restartujte.
- **Django vrací chybu při `collectstatic`:** chybí `STATIC_ROOT` v nastavení.

## Související

- [Založení webu](/sites/create)
- [Procesy a workery](/sites/workers)
- [Jak deploy funguje](/deploy/overview)
- [Systém, balíčky a moduly](/server/system)

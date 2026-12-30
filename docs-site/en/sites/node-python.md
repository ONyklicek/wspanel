---
description: Node.js sites (Nuxt, Next.js, your own server.js) and Python sites (Django, Flask, FastAPI) in WSPanel, how they run, deploy and are configured.
---

# Node.js and Python

Besides PHP, WSPanel runs Node.js and Python apps. Each one runs as its own
long-running process under the site's user, on a port the panel assigns. The
proxy in front of it handles domains, HTTPS, redirects and protection exactly
as for PHP sites.

## Node SSR sites

The **Node SSR** mode is for apps that render pages on the server: Nuxt,
Next.js, or your own server in `server.js`.

### Creating one

1. **Sites → New site**, **Mode** **Node SSR**.
2. **App type:** **Nuxt**, **Next.js** or **Node (server.js)**.
3. **Node version:** the versions installed on the server are offered (chosen
   when the server is installed, for example 22 and 24).
4. Finish creating the site and deploy the app with **Deploy**
   ([How deployment works](/en/deploy/overview)).

### How the app is started

| App type | What runs | What the release must contain |
|---|---|---|
| **Nuxt** | `.output/server/index.mjs` | the output of `nuxt build` |
| **Next.js** | `next start` on the assigned port | `node_modules` and the output of `next build` |
| **Node (server.js)** | `server.js` | your own server listening on `$HOST:$PORT` |

- The process gets `NODE_ENV=production`, `HOST=127.0.0.1` and `PORT` (for
  Nuxt also `NITRO_HOST` and `NITRO_PORT`). Your own `server.js` must listen on
  these values.
- The shared `shared/.env` is linked into the release as `.env`. Nuxt and your
  own server get it loaded at start-up; Next.js reads it itself.
- A deploy runs `npm ci && npm run build` when enabled.
- The app serves its static files itself, as the site's user.

### What the panel writes to `.env`

| Service | Variables |
|---|---|
| database | `DATABASE_URL` |
| the site's Valkey | `REDIS_URL`, `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` |
| mail | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS` |

### Changing the Node version

Choose another version under **Settings → Runtime and PHP → Version**. The
process restarts on the new version and the site is unavailable for a few
seconds. Over SSH, `node` and `npm` always match the site's version.

Add further LTS lines (from Node 14) under **Server → Modules → Add a Node.js
version**. Lines marked EOL no longer get security fixes and may not be safe.
**Move sites** switches all sites on one version at once.

## Python sites {#python-sites}

::: info
Python is an optional module and is not part of the base installation. Switch
it on under **Server → Modules → Install Python** (or with `--python=3.13`
when installing the server). The panel downloads the uv Python manager and the
chosen CPython version. Add further versions (3.8 to 3.15; those without security support are marked EOL) with the same
button. Until Python is installed, the Python mode is not offered when
creating a site.
:::

### Creating one

1. **Sites → New site**, **Mode** **Python**.
2. **App type:** **Django**, **Flask**, **FastAPI** or **Python (app.py)**.
3. **Python version**.
4. **App (module:object):** what the server loads. An empty field means the
   framework's convention:
   - Django: the project is detected from `manage.py` on the first deploy
     (for example `mysite.wsgi:application`),
   - Flask: `app:app`,
   - FastAPI: `main:app`.

   Change it later under **Settings → Python app**.

### How the app is started

- Django and Flask run under gunicorn, FastAPI under uvicorn, always from the
  release's virtualenv (`current/.venv`) on a port the panel assigns.
- The **Python (app.py)** type runs `app.py`, which must listen on
  `$HOST:$PORT` itself.

### Deploying

Each release gets its own `.venv` virtualenv, and uv installs the dependencies
into it as the site's user:

| The repository has | What runs |
|---|---|
| `uv.lock` | `uv sync --locked --no-dev` |
| `pyproject.toml` | `uv sync --no-dev` |
| `requirements.txt` | `uv pip install -r requirements.txt` |

- If gunicorn (uvicorn for FastAPI) is missing from the dependencies, it is
  added.
- **Django:** with **Migrations**, `manage.py migrate` runs; with **Static
  files**, `collectstatic`. That needs `STATIC_ROOT`; the app then serves the
  static files itself, for example through WhiteNoise.
- **Flask, FastAPI, Python:** with **Migrations**, `alembic upgrade head` runs
  if the repository has an `alembic.ini`.
- The switch causes no downtime: the new release starts in a second slot and
  the proxy switches once it answers.

### Configuration

- `shared/.env` is linked into the release as `.env`. Python does not read it
  by itself: use `python-dotenv` or `django-environ`.
- The panel writes the same variables as for Node (`DATABASE_URL`,
  `REDIS_URL`…, `SMTP_*`). Manage your own values under
  [Environment variables](/en/sites/environment).
- When a deploy fills in keys from `.env.example`, development values are
  replaced with production ones (`DEBUG=False`, `FLASK_DEBUG=0`).
- Over SSH, the `python` command is the running release's `.venv` Python
  (`python manage.py shell`).

### Background tasks: Celery

1. On the site detail, choose **More → Add worker**.
2. Add **Celery – worker (queued tasks)** and, if needed, **Celery beat (task
   scheduler)**.

- Both run from the release's `.venv`. After a deploy, the old worker finishes
  the tasks it holds with the old code while new ones go to the new code.
- Only ever one beat runs, and its state (`tmp/celerybeat-schedule`) is not
  reset by a deploy.
- The Celery app (`-A`) applies to all of the site's Celery workers. For
  Django it is the project package (its `celery.py`); for the others you enter
  it (for example `tasks` or `tasks:celery`).
- Configure the broker (the site's Valkey or another) in the app.

More on workers: [Processes and workers](/en/sites/workers).

### Python versions

- **Changing a site's version** (**Settings → Runtime and PHP → Version**)
  applies from the next deploy, because the virtualenv is built for one
  version. Until then the site runs unchanged.
- **Update Python** (**Server → Modules**) downloads the newest patch release
  (for example 3.13.5 → 3.13.18). Virtualenvs are kept, and the sites on that
  version restart on the new interpreter.
- **Uninstall a Python version** (**Server → Modules**) works only once no
  site runs on it. uv goes with the last version.

## Troubleshooting

- **The site returns 502 right after a deploy:** the process is not listening
  on the assigned port. Your own `server.js` or `app.py` must read `HOST` and
  `PORT` from the environment. The process output is under **Overview →
  Logs**.
- **The app does not see values from `.env`:** in Python, load them with
  `python-dotenv` / `django-environ`. After changing values, restart the site.
- **Django fails on `collectstatic`:** `STATIC_ROOT` is missing from the
  settings.

## Related

- [Creating a site](/en/sites/create)
- [Processes and workers](/en/sites/workers)
- [How deployment works](/en/deploy/overview)
- [System, packages and modules](/en/server/system)

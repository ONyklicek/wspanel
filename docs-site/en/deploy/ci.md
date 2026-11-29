---
description: Deploying to WSPanel from GitHub Releases and GitHub Actions – deploying a tag, uploading a finished build, the CI API, .env from GitHub Secrets and a complete example workflow.
---

# Releases and GitHub Actions

For teams that publish versions through **GitHub Releases** and run their build
and tests in **GitHub Actions** (or another CI). The workflow tells the panel
what to deploy, waits for the result and **fails when the deploy fails or is
rolled back**. In GitHub you see at once that a release did not go live.

## Two variants

| | A) Release → the server deploys the tag | B) Build in CI → a finished package |
|---|---|---|
| What the workflow does | tells the panel “deploy `v1.4.0`” | builds the application and uploads a `tar.gz` |
| Where Composer and npm run | on the server | in GitHub Actions (with caching, tests…) |
| The server needs access to the repository | yes (deploy key) | no |
| The server needs access to private packages | yes | no |
| Repository in Deploy settings | filled in | may stay empty |

In variant B the server fetches and builds nothing. It only unpacks the
package, links the shared files, runs migrations, optimisation and custom
commands, and switches the site.

## Before you start

1. On the **Deploy** page, open **More → GitHub Actions / CI**.
2. Tick **Create a CI token** and click **Save**. The token is shown **only
   once**; the panel keeps only its fingerprint.
3. In GitHub open Settings → Secrets and variables → Actions → New repository
   secret and store the token as `WSPANEL_TOKEN`.

Is the repository [linked to GitHub](/en/deploy/github)? Then just switch on
**Store the CI token in the repository's secrets (WSPANEL_TOKEN)** in the
**Link to GitHub** window, and the panel stores the token in the secrets
itself.

::: info
A CI token belongs to one site only and is separate from the webhook's secret.
In the **GitHub Actions / CI** window you can replace it at any time (**Create a
new token (the old one stops working)**) or revoke it (**Revoke token**).
:::

The **GitHub Actions / CI** window holds both workflows with your site's
address already filled in. Copy one of them into `.github/workflows/deploy.yml`.

## Variant A: a release deploys the tag

When a release is published, the workflow sends its tag to the panel; the
panel fetches it from Git, builds it and deploys it:

```yaml
name: Deploy
on:
  release:
    types: [published]
concurrency: deploy
jobs:
  deploy:
    runs-on: ubuntu-latest
    steps:
      - name: Deploy ${{ github.event.release.tag_name }}
        env:
          URL: https://panel.example.com/api/deploy/<id>
          TOKEN: ${{ secrets.WSPANEL_TOKEN }}
        run: |
          resp=$(curl -sS --fail-with-body -X POST "$URL" -H "Authorization: Bearer $TOKEN" \
            -H 'Content-Type: application/json' -d '{"ref":"${{ github.event.release.tag_name }}"}') || { echo "panel: $resp"; exit 1; }
          status_url=$(echo "$resp" | jq -r .status_url)
          for i in $(seq 120); do
            st=$(curl -sS --fail-with-body "$status_url" -H "Authorization: Bearer $TOKEN") || { echo "panel: $st"; exit 1; }
            s=$(echo "$st" | jq -r .status); echo "deploy: $s"; [ "$s" = success ] && exit 0
            [ "$s" = running ] || { echo "$st" | jq -r '.error // empty'; exit 1; }; sleep 5
          done; exit 1
```

::: tip
This works without a workflow as well: in **Automatic deploy** choose **New
release or tag (webhook)** and set up the webhook in GitHub, see
[Deploying from Git](/en/deploy/git#automatic-deploys). A workflow is useful
when you want to see the deploy's result right in Actions.
:::

No releases? Trigger the workflow by a push to the branch and send the commit:

```yaml
on:
  push:
    branches: [main]
# … in the Deploy step:
#   -d '{"ref":"${{ github.sha }}"}'
```

## Variant B: a finished build from CI

Composer and npm run in Actions and a finished package is uploaded to the
server.

### Site setup

1. In **Deploy → Settings**, leave the **Repository** field empty. Set only
   migrations, custom commands and the maintenance page.
2. The **Deploy** button and automatic deploys from Git are then unavailable;
   the site is deployed from CI only.

If the site is also linked to GitHub (to report deployments), keep **The panel
checks the repository every minute** in the **Link to GitHub** window and
switch **Automatic deploy** off. Otherwise a release would be deployed twice:
once from CI and once from Git.

### A complete example workflow (Laravel)

```yaml
name: Build and deploy
on:
  release:
    types: [published]
concurrency: deploy
jobs:
  deploy:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'

      - uses: actions/setup-node@v4
        with:
          node-version: 24

      # The production .env: public values from vars, secret ones from secrets.
      # It must exist before the build, because VITE_* are baked into the JavaScript.
      - name: .env
        env:
          APP_URL: ${{ vars.APP_URL }}
          VITE_REVERB_APP_KEY: ${{ vars.VITE_REVERB_APP_KEY }}
          STRIPE_SECRET: ${{ secrets.STRIPE_SECRET }}
        run: |
          cat > .env <<EOF
          APP_NAME="My application"
          APP_ENV=production
          APP_DEBUG=false
          APP_URL=$APP_URL
          VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY
          STRIPE_SECRET=$STRIPE_SECRET
          EOF

      - name: Build
        run: |
          mkdir -p storage/framework/{cache,sessions,views} bootstrap/cache
          composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
          npm ci && npm run build

      - name: Package
        run: |
          rm -rf .git .github node_modules tests auth.json
          tar --exclude='storage/logs/*' -czf /tmp/build.tar.gz .

      - name: Deploy
        env:
          URL: https://panel.example.com/api/deploy/<id>/artifact
          TOKEN: ${{ secrets.WSPANEL_TOKEN }}
        run: |
          resp=$(curl -sS --fail-with-body -X POST "$URL" -H "Authorization: Bearer $TOKEN" \
            -F artifact=@/tmp/build.tar.gz -F ref=${{ github.ref_name }} -F commit=${{ github.sha }}) || { echo "panel: $resp"; exit 1; }
          status_url=$(echo "$resp" | jq -r .status_url)
          for i in $(seq 120); do
            st=$(curl -sS --fail-with-body "$status_url" -H "Authorization: Bearer $TOKEN") || { echo "panel: $st"; exit 1; }
            s=$(echo "$st" | jq -r .status); echo "deploy: $s"; [ "$s" = success ] && exit 0
            [ "$s" = running ] || { echo "$st" | jq -r '.error // empty'; exit 1; }; sleep 5
          done; exit 1
```

Copy the address `https://panel.example.com/api/deploy/<id>` from the **GitHub
Actions / CI** window; `<id>` is the site's identifier for CI, not its domain.
For Symfony, Node.js and Python the window offers a build that fits the site's
type.

When you build the package, mind these:

- **Limit:** the package may be up to 512 MB, and up to 4 GB unpacked.
- **`auth.json`** with the login to a private Composer repository does not
  belong in the package. Sign in from secrets in CI
  (`composer config http-basic.<host> "$USER" "$PASSWORD"`) and delete the file
  before packaging.
- **macOS:** when packaging on a Mac (a self-hosted runner), use
  `COPYFILE_DISABLE=1 tar …`, or `._*` files end up in the release.
- **`APP_KEY`** does not go into `.env` in CI. The panel generates it on the
  first deploy and keeps it. Paste your own key (from the old server, say) once
  by hand in **Deploy → More → .env**.
- **Framework caches:** before the first `artisan` command the panel deletes
  `bootstrap/cache/*.php`. Caches built on the CI runner know its paths.

## .env from GitHub Secrets

When the package contains its own `.env`, the panel **merges** it into the
site's shared `.env` during the deploy:

- Values from the package are written. Empty ones are skipped, so an empty
  `APP_KEY` from a template never wipes the real one.
- **By default** the keys the panel set and that must match the server stay as
  the panel set them: the database, mail (`MAIL_*`), the site's Valkey
  (`REDIS_*`), the cache, session and queue drivers chosen at Valkey, and
  Reverb's address and port.
- Reverb's application keys (`REVERB_APP_*`, `VITE_REVERB_*`) and Web Push keys
  (`VAPID_*`, `VITE_VAPID_PUBLIC_KEY`) win from the package, because the
  frontend was built with them in CI. When `.env` does not have them yet, the
  panel generates them as Reverb is switched on.
- **The deploy's configuration wins (.env from CI / GitHub Secrets)** in Deploy
  settings: the package's `.env` applies in full. The panel keeps only the port
  Reverb listens on.

The deploy log says how many values it took and which keys it left to the
panel, for example:

```
==> .env from the release: 105 values taken into shared/.env; kept as the panel set them: …
```

## CI API

Every request sends the header `Authorization: Bearer <CI token>`. The
address starts with `https://<panel>/api/deploy/<id>`.

| Request | Meaning | Response |
|---|---|---|
| `POST /api/deploy/<id>` with JSON `{"ref": "v1.4.0"}` | deploys a tag, branch or commit; without `ref`, the configured branch | `202` `{"release", "status", "status_url"}` |
| `POST /api/deploy/<id>/artifact`, multipart: `artifact` (a `.tar.gz` file), optionally `ref`, `commit` | deploys a finished package | `202` `{"release", "status", "status_url"}` |
| `GET /api/deploy/<id>/<release>` | the deploy's state | `{"release", "status", "ref", "commit", "error", "url"}` |

`status` is `running`, `success`, `failed` or `rolled_back`.

| Code | Meaning |
|---|---|
| `202` | the deploy started |
| `404` | wrong site ID or token |
| `409` | another deploy is running; use `concurrency: deploy` in the workflow |
| `422` | an invalid `ref` or `commit`, or the package is not a `.tar.gz` |

A site accepts at most 60 requests a minute.

::: tip
The CI API stays reachable even when the panel is limited to the internal
network, as long as **Webhooks and the CI API reachable from anywhere (deploys
from GitHub keep working)** stays on in **Security → Firewall → Panel access**.
:::

## Troubleshooting

| Symptom | What to do |
|---|---|
| The workflow ends with `panel: {"error":"a deploy is already running"}` | Another deploy is running. Add `concurrency: deploy`. |
| The workflow ends with 404 | Check the address from the **GitHub Actions / CI** window and the `WSPANEL_TOKEN` secret. After creating a new token, update the secret. |
| `artifact must be a .tar.gz` | Package with `tar -czf`. |
| The release contains `._*` files | You package on macOS: `COPYFILE_DISABLE=1 tar …`. |
| The frontend lacks its keys (`VITE_*`) | The variables must be in `.env` already during `npm run build` in CI. |
| A release was deployed twice | Switch off automatic deploys from Git when you deploy from CI. |

## Related

- [How deployment works](/en/deploy/overview)
- [Connecting GitHub](/en/deploy/github)
- [Bringing an existing project](/en/deploy/existing-project)
- [REST API](/en/reference/api)

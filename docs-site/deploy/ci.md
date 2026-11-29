---
description: Nasazení z GitHub Releases a GitHub Actions do WSPanelu – deploy tagu, nahrání hotového buildu, CI API, .env z GitHub Secrets a kompletní ukázkový workflow.
---

# Releasy a GitHub Actions

Pro týmy, které vydávají verze přes **GitHub Releases** a mají build a testy
v **GitHub Actions** (nebo v jiném CI). Workflow řekne panelu, co nasadit,
počká na výsledek a **selže, když deploy selže nebo se vrátil zpět**. V GitHubu
tak hned vidíte, že release se nenasadil.

## Dvě varianty

| | A) Release → server nasadí tag | B) Build v CI → hotový balík |
|---|---|---|
| Co udělá workflow | pošle panelu „nasaď `v1.4.0`“ | sestaví aplikaci a nahraje `tar.gz` |
| Kde běží Composer a npm | na serveru | v GitHub Actions (s cache, testy…) |
| Potřebuje server přístup k repozitáři | ano (deploy klíč) | ne |
| Potřebuje server přístup k privátním balíčkům | ano | ne |
| Repozitář v Nastavení deploye | vyplněný | může zůstat prázdný |

Ve variantě B server nic nestahuje ani nebuildí. Balík jen rozbalí, nalinkuje
sdílené soubory, spustí migrace, optimalizaci a vlastní příkazy a přepne web.

## Než začnete

1. Na stránce **Deploy** otevřete **Další → GitHub Actions / CI**.
2. Zaškrtněte **Vytvořit CI token** a klikněte na **Uložit**. Token se zobrazí
   **jen jednou**, panel si ukládá jen jeho otisk.
3. V GitHubu otevřete Settings → Secrets and variables → Actions → New
   repository secret a uložte token jako `WSPANEL_TOKEN`.

Máte repozitář [napojený na GitHub](/deploy/github)? Stačí v okně **Napojit na
GitHub** zapnout **Uložit CI token do secretů repozitáře (WSPANEL_TOKEN)** a
panel token do secretů uloží sám.

::: info Poznámka
CI token patří jen jednomu webu a je oddělený od secretu webhooku. V okně
**GitHub Actions / CI** ho můžete kdykoli vyměnit (**Vytvořit nový token
(starý přestane platit)**) nebo zrušit (**Zrušit token**).
:::

Okno **GitHub Actions / CI** obsahuje oba workflow s už doplněnou adresou
vašeho webu. Zkopírujte jeden z nich do `.github/workflows/deploy.yml`.

## Varianta A: release nasadí tag

Workflow při vydání releasu pošle panelu tag, panel ho stáhne z Gitu, sestaví
a nasadí:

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

::: tip Doporučení
Bez workflow to jde také: v **Automatický deploy** zvolte **Nový release nebo
tag (webhook)** a nastavte webhook v GitHubu, viz
[Deploy z Gitu](/deploy/git#automaticky-deploy). Workflow se ale hodí, když
chcete výsledek deploye vidět přímo v Actions.
:::

Nevydáváte releasy? Spouštějte workflow pushem do větve a pošlete commit:

```yaml
on:
  push:
    branches: [main]
# … v kroku Deploy:
#   -d '{"ref":"${{ github.sha }}"}'
```

## Varianta B: hotový build z CI

Composer a npm proběhnou v Actions a na server se nahraje hotový balík.

### Nastavení webu

1. V **Deploy → Nastavení** nechte pole **Repozitář** prázdné. Nastavte jen
   migrace, vlastní příkazy a stránku údržby.
2. Tlačítko **Deploy** a automatický deploy z Gitu pak nejsou dostupné, web se
   nasazuje jen z CI.

Je-li web napojený na GitHub i kvůli hlášení deployů, nechte v okně **Napojit
na GitHub** volbu **Panel se každou minutu podívá do repozitáře** a
**Automatický deploy** vypněte. Jinak by se release nasadil dvakrát: jednou
z CI a jednou z Gitu.

### Kompletní ukázkový workflow (Laravel)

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

      # .env pro produkci: veřejné hodnoty z vars, tajné ze secrets.
      # Musí vzniknout před buildem, protože VITE_* se zapékají do JavaScriptu.
      - name: .env
        env:
          APP_URL: ${{ vars.APP_URL }}
          VITE_REVERB_APP_KEY: ${{ vars.VITE_REVERB_APP_KEY }}
          STRIPE_SECRET: ${{ secrets.STRIPE_SECRET }}
        run: |
          cat > .env <<EOF
          APP_NAME="Moje aplikace"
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

Adresu `https://panel.example.com/api/deploy/<id>` zkopírujte z okna **GitHub
Actions / CI**; `<id>` je identifikátor webu pro CI, ne jeho doména. Pro
Symfony, Node.js a Python nabízí okno build odpovídající typu webu.

Při sestavování balíku dbejte na:

- **Limit:** balík může mít nejvýš 512 MB, po rozbalení nejvýš 4 GB.
- **`auth.json`** s přihlášením k privátnímu Composer repozitáři do balíku
  nepatří. V CI se přihlaste ze secrets
  (`composer config http-basic.<host> "$USER" "$PASSWORD"`) a soubor před
  zabalením smažte.
- **macOS:** balíte-li na Macu (self-hosted runner), použijte
  `COPYFILE_DISABLE=1 tar …`, jinak v releasu skončí soubory `._*`.
- **`APP_KEY`** do `.env` v CI nedávejte. Panel ho při prvním deployi
  vygeneruje a dál drží. Vlastní klíč (třeba ze starého serveru) vložte jednou
  ručně v **Deploy → Další → .env**.
- **Cache frameworku:** před prvním příkazem `artisan` panel smaže
  `bootstrap/cache/*.php`. Cache sestavené na CI runneru znají jeho cesty.

## .env z GitHub Secrets

Když balík obsahuje vlastní `.env`, panel ho při deployi **sloučí** do
sdíleného `.env` webu:

- Hodnoty z balíku se zapíšou. Prázdné se přeskočí, takže prázdný `APP_KEY`
  ze šablony nikdy nesmaže skutečný.
- **Výchozí chování:** klíče, které nastavil panel a které musí sedět se
  serverem, zůstanou podle panelu: databáze, pošta (`MAIL_*`), Valkey webu
  (`REDIS_*`), ovladače cache, session a front zvolené u Valkey, a adresa
  a port Reverbu.
- Klíče aplikace Reverbu (`REVERB_APP_*`, `VITE_REVERB_*`) a Web Push
  (`VAPID_*`, `VITE_VAPID_PUBLIC_KEY`) vyhrávají z balíku, protože frontend je
  s nimi sestavený v CI. Když v `.env` ještě nejsou, vygeneruje je panel se
  zapnutím Reverbu.
- **Konfigurace z deploye má přednost (.env z CI / GitHub Secrets)** v Nastavení
  deploye: platí `.env` z balíku celý. Panel hlídá jen port, na kterém
  poslouchá Reverb.

Log deploye vypíše, kolik hodnot převzal a které klíče ponechal panelu,
například:

```
==> .env from the release: 105 values taken into shared/.env; kept as the panel set them: …
```

## CI API

Všechny požadavky posílají hlavičku `Authorization: Bearer <CI token>`.
Adresa začíná `https://<panel>/api/deploy/<id>`.

| Požadavek | Význam | Odpověď |
|---|---|---|
| `POST /api/deploy/<id>` s JSON `{"ref": "v1.4.0"}` | nasadí tag, větev nebo commit; bez `ref` nastavenou větev | `202` `{"release", "status", "status_url"}` |
| `POST /api/deploy/<id>/artifact`, multipart: `artifact` (soubor `.tar.gz`), volitelně `ref`, `commit` | nasadí hotový balík | `202` `{"release", "status", "status_url"}` |
| `GET /api/deploy/<id>/<release>` | stav deploye | `{"release", "status", "ref", "commit", "error", "url"}` |

`status` je `running`, `success`, `failed`, nebo `rolled_back`.

| Kód | Význam |
|---|---|
| `202` | deploy začal |
| `404` | špatné ID webu nebo token |
| `409` | už běží jiný deploy; ve workflow použijte `concurrency: deploy` |
| `422` | neplatný `ref` nebo `commit`, nebo balík není `.tar.gz` |

Na jeden web lze poslat nejvýš 60 požadavků za minutu.

::: tip Doporučení
CI API je dostupné i tehdy, když je panel omezený na vnitřní síť, pokud
v **Zabezpečení → Firewall → Přístup k panelu** necháte zapnuté **Webhooky
a CI API dostupné odkudkoli (deploy z GitHubu funguje dál)**.
:::

## Řešení problémů

| Příznak | Co s tím |
|---|---|
| Workflow skončí `panel: {"error":"a deploy is already running"}` | Běží jiný deploy. Přidejte `concurrency: deploy`. |
| Workflow skončí 404 | Zkontrolujte adresu z okna **GitHub Actions / CI** a secret `WSPANEL_TOKEN`. Po vytvoření nového tokenu je potřeba secret aktualizovat. |
| `artifact must be a .tar.gz` | Balte příkazem `tar -czf`. |
| V releasu jsou soubory `._*` | Balíte na macOS: `COPYFILE_DISABLE=1 tar …`. |
| Frontend nemá klíče (`VITE_*`) | Proměnné musí být v `.env` už při `npm run build` v CI. |
| Release se nasadil dvakrát | Vypněte automatický deploy z Gitu, když nasazujete z CI. |

## Související

- [Jak deploy funguje](/deploy/overview)
- [Napojení na GitHub](/deploy/github)
- [Převod existujícího projektu](/deploy/existing-project)
- [REST API](/reference/api)

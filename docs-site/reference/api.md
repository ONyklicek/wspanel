---
description: REST API v1 WSPanelu – osobní tokeny, autentizace, přehled endpointů, ukázky s curl, chybové kódy a popis OpenAPI.
---

# REST API

REST API v1 dává skriptům a nástrojům přístup k webům, deployům, databázím,
poště, DNS a herním serverům. Stejné API používá
[příkaz `wspanel`](/reference/cli).

::: info Poznámka
Pro nasazení z GitHub Actions nebo jiného CI je určené samostatné CI API
s tokenem jednoho webu, viz [Releasy a GitHub Actions](/deploy/ci#ci-api).
:::

## Tokeny

Osobní tokeny spravujete v menu účtu (vpravo nahoře) → **API a CLI**.

1. Klikněte na **Nový token**.
2. Zadejte **Název** (například `notebook` nebo `GitHub Actions`), podle kterého
   token později poznáte.
3. Zvolte, zda **Smí i měnit (deploy, restart)**. Bez této volby je token jen
   ke čtení.
4. Zvolte **Platnost**: 30 dní, 90 dní, rok, nebo bez omezení.
5. Token se zobrazí **jen jednou**. Zkopírujte ho a uložte bezpečně; panel si
   ukládá jen jeho otisk.

Token jedná za svého uživatele: klient vidí a mění jen své weby, správce
všechno. Token suspendovaného klienta neplatí. Nepotřebný token zrušíte
tlačítkem **Zneplatnit**; skripty, které ho používají, okamžitě přestanou
fungovat.

::: warning Pozor
Token s právem měnit může spouštět deploye a restartovat aplikace. Dávejte ho
jen tam, kde je to potřeba, a pro čtení (monitoring, přehledy) vytvořte token
jen ke čtení.
:::

## Základy

| | |
|---|---|
| Základní adresa | `https://<panel>/api/v1` |
| Autentizace | hlavička `Authorization: Bearer wspa_…` |
| Formát | JSON v požadavku i odpovědi |
| Limit | 120 požadavků za minutu na token |
| Přístup | když je přístup k panelu omezený na vybrané adresy (**Zabezpečení → Firewall → Přístup k panelu**), platí to i pro API |

Seznamy vrací API v poli `data`:

```json
{
  "data": [
    {
      "domain": "example.com",
      "mode": "classic",
      "framework": "laravel",
      "php_version": "8.4",
      "status": "active",
      "enabled": true,
      "healthy": true,
      "url": "https://example.com"
    }
  ]
}
```

## Endpointy

| Metoda | Cesta | Co dělá |
|---|---|---|
| GET | `/me` | kdo je přihlášený (jméno, e-mail, role, klient) |
| GET | `/sites` | weby |
| GET | `/sites/{doména}` | detail webu (aliasy, databáze, Valkey, poslední kontrola) |
| GET | `/sites/{doména}/deploys` | historie deployů |
| POST | `/sites/{doména}/deploy` | spustí deploy, volitelně `{"ref": "v1.2.3"}`; vrací `release` |
| POST | `/sites/{doména}/restart` | restart aplikace a workerů |
| GET | `/databases` | databáze (název, engine, web) |
| GET | `/mail/domains` | poštovní domény (počet schránek, webmail) |
| GET | `/dns/zones` | DNS zóny (doména, poskytovatel) |
| GET | `/games` | hry, varianty a verze herních serverů |
| GET | `/game-servers` | herní servery |
| GET | `/game-servers/{id}` | jeden herní server |
| GET | `/game-packages` | nainstalované herní balíčky (správce) |
| GET | `/game-packages/catalog` | katalog herních balíčků WSPanelu (správce) |
| POST | `/game-packages` | nahraje vlastní herní balíček, tělo = manifest (správce) |
| POST | `/game-packages/{id}/install` | nainstaluje nebo aktualizuje balíček z katalogu (správce) |
| DELETE | `/game-packages/{id}` | odebere herní balíček (správce) |

Herní endpointy existují jen se zapnutým modulem Herní servery. Manifest
balíčku popisuje [Herní balíčky](/games/packages).

## Příklady

Uložte si token do proměnné:

```sh
export TOKEN=wspa_…
export PANEL=https://panel.example.com
```

Kdo je přihlášený:

```sh
curl -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/me
```

```json
{ "name": "Jana Nováková", "email": "jana@example.com", "role": "admin", "client_id": null }
```

Seznam webů:

```sh
curl -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/sites
```

Spuštění deploye konkrétního tagu:

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"ref":"v1.4.0"}' $PANEL/api/v1/sites/example.com/deploy
```

```json
{ "release": "20261129T101500Z", "status": "running" }
```

Bez těla požadavku se nasadí větev nastavená v **Nastavení deploye**.

Stav deploye najdete v historii podle `release`:

```sh
curl -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/sites/example.com/deploys
```

```json
{
  "data": [
    {
      "id": "20261129T101500Z",
      "status": "success",
      "ref": "v1.4.0",
      "commit": "3f2a9c1…",
      "started": "…",
      "finished": "…",
      "error": null
    }
  ]
}
```

`status` je `running`, `success`, `failed`, nebo `rolled_back`.

Restart aplikace a workerů:

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/sites/example.com/restart
```

## Chyby

Chyby vrací API jako JSON s polem `error`:

```json
{ "error": "this token is read-only" }
```

| Kód | Význam |
|---|---|
| `401` | chybí token, je neznámý, prošlý, nebo patří suspendovanému klientovi |
| `403` | token je jen ke čtení a požadavek něco mění |
| `404` | web neexistuje, nebo patří jinému klientovi (obojí vypadá stejně); u herních endpointů také vypnutý modul nebo chybějící role správce |
| `409` | už běží jiný deploy, nebo herní balíček koliduje s nainstalovaným |
| `422` | neplatný `ref` nebo neplatný manifest herního balíčku |
| `429` | překročený limit 120 požadavků za minutu |
| `502` | operaci na serveru se nepodařilo provést; podrobnosti jsou v `error` |

## OpenAPI

Formální popis API ve formátu OpenAPI 3.1 je v souboru
[openapi.yaml](https://github.com/ONyklicek/wspanel/blob/main/docs/openapi.yaml).
Můžete ho načíst do Postmanu, Insomnie nebo generátoru klientů.

## Související

- [Příkaz wspanel](/reference/cli)
- [Releasy a GitHub Actions](/deploy/ci)
- [Herní balíčky](/games/packages)
- [Bezpečnost](/server/security)

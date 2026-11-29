---
description: WSPanel's REST API v1 – personal tokens, authentication, an overview of the endpoints, curl examples, error codes and the OpenAPI description.
---

# REST API

REST API v1 gives scripts and tools access to sites, deploys, databases, mail,
DNS and game servers. The [`wspanel` command](/en/reference/cli) uses the same
API.

::: info
Deploying from GitHub Actions or another CI uses a separate CI API with a
token for one site, see [Releases and GitHub Actions](/en/deploy/ci#ci-api).
:::

## Tokens

Manage personal tokens in the account menu (top right) → **API and CLI**.

1. Click **New token**.
2. Enter a **Name** (for example `laptop` or `GitHub Actions`) to recognise the
   token by later.
3. Choose whether it **May also change (deploy, restart)**. Without this the
   token is read only.
4. Choose the **Validity**: 30 days, 90 days, a year, or no limit.
5. The token is shown **only once**. Copy it and keep it safe; the panel keeps
   only its fingerprint.

A token acts as its user: a client sees and changes only their own sites, an
administrator everything. A suspended client's token does not work. Revoke a
token you no longer need with **Revoke**; scripts using it stop working at
once.

::: warning
A token that may change things can start deploys and restart applications.
Give it only where it is needed, and create a read-only token for reading
(monitoring, overviews).
:::

## Basics

| | |
|---|---|
| Base URL | `https://<panel>/api/v1` |
| Authentication | the header `Authorization: Bearer wspa_…` |
| Format | JSON in requests and responses |
| Rate limit | 120 requests a minute per token |
| Access | when access to the panel is limited to chosen addresses (**Security → Firewall → Panel access**), the same applies to the API |

Lists come back in a `data` field:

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

## Endpoints

| Method | Path | What it does |
|---|---|---|
| GET | `/me` | who is signed in (name, e-mail, role, client) |
| GET | `/sites` | sites |
| GET | `/sites/{domain}` | one site (aliases, databases, Valkey, last health check) |
| GET | `/sites/{domain}/deploys` | deploy history |
| POST | `/sites/{domain}/deploy` | starts a deploy, optionally `{"ref": "v1.2.3"}`; returns `release` |
| POST | `/sites/{domain}/restart` | restarts the application and its workers |
| GET | `/databases` | databases (name, engine, site) |
| GET | `/mail/domains` | mail domains (number of mailboxes, webmail) |
| GET | `/dns/zones` | DNS zones (domain, provider) |
| GET | `/games` | games, their variants and versions for game servers |
| GET | `/game-servers` | game servers |
| GET | `/game-servers/{id}` | one game server |
| GET | `/game-packages` | installed game packages (administrators) |
| GET | `/game-packages/catalog` | WSPanel's catalogue of game packages (administrators) |
| POST | `/game-packages` | uploads your own game package; the body is the manifest (administrators) |
| POST | `/game-packages/{id}/install` | installs or updates a package from the catalogue (administrators) |
| DELETE | `/game-packages/{id}` | removes a game package (administrators) |

The game endpoints exist only with the game servers module turned on. The
package manifest is described in [Game packages](/en/games/packages).

## Examples

Keep the token in a variable:

```sh
export TOKEN=wspa_…
export PANEL=https://panel.example.com
```

Who is signed in:

```sh
curl -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/me
```

```json
{ "name": "Jane Smith", "email": "jane@example.com", "role": "admin", "client_id": null }
```

The list of sites:

```sh
curl -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/sites
```

Deploying a particular tag:

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"ref":"v1.4.0"}' $PANEL/api/v1/sites/example.com/deploy
```

```json
{ "release": "20261129T101500Z", "status": "running" }
```

Without a request body, the branch set in **Deploy settings** is deployed.

Find the deploy's state in the history by its `release`:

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

`status` is `running`, `success`, `failed` or `rolled_back`.

Restarting the application and its workers:

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" $PANEL/api/v1/sites/example.com/restart
```

## Errors

Errors come back as JSON with an `error` field:

```json
{ "error": "this token is read-only" }
```

| Code | Meaning |
|---|---|
| `401` | the token is missing, unknown, expired, or belongs to a suspended client |
| `403` | the token is read only and the request changes something |
| `404` | the site does not exist or belongs to another client (both look the same); for game endpoints also a module that is off or a missing administrator role |
| `409` | another deploy is running, or a game package clashes with an installed one |
| `422` | an invalid `ref`, or an invalid game package manifest |
| `429` | the limit of 120 requests a minute was exceeded |
| `502` | the operation could not be carried out on the server; details are in `error` |

## OpenAPI

A formal description of the API in OpenAPI 3.1 is in
[openapi.yaml](https://github.com/ONyklicek/wspanel/blob/main/docs/openapi.yaml).
Load it into Postman, Insomnia or a client generator.

## Related

- [The wspanel command](/en/reference/cli)
- [Releases and GitHub Actions](/en/deploy/ci)
- [Game packages](/en/games/packages)
- [Security](/en/server/security)

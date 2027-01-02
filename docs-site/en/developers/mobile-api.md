---
description: "The protocol of the WSPanel mobile app: pairing with a QR code, signed requests, Face ID confirmation, what a phone may do and the server's identity."
---

# Mobile API

The mobile app runs the panel through `/api/app/v1`. The API is part of the
panel and reachable only where the panel is: in the local network, or over a
VPN run by whoever manages the network. The module is switched on in
**Server → Modules**; while off, everything answers 404, unsigned.

Unlike [REST API v1](/en/reference/api) it has no tokens. Every request is
signed by a key that never leaves the phone. The endpoints are described in
[openapi-app.yaml](https://github.com/ONyklicek/wspanel/blob/main/docs/openapi-app.yaml).

## Keys

All keys are ECDSA P-256, a signature is SHA-256 in DER. A public key travels
as the X9.63 point (65 bytes, starting with `0x04`); keys and signatures are
in base64 with `=` padding.

| Key | Where it is | What for |
|---|---|---|
| `public_key` | Secure Enclave, Android Keystore | signs every request |
| `confirm_key` | the same, usable only after Face ID or a fingerprint | confirms a dangerous action |
| the server's key | the panel, encrypted (`ServerIdentity`) | signs every answer |

The **server id** is the first 32 hexadecimal characters of the SHA-256 of its
key's point. The app tells panels apart by it, not by address. It makes new
keys for every panel and every pairing.

## Pairing

1. The user enters their password in the panel, chooses what the phone may do
   and gets a QR code (good for 5 minutes, once):
   `wspanel://pair?v=1&u=<address>&n=<name>&k=<server key>&c=<code>&r=<root certificate>`.
   `r` (DER in base64url without `=`) is there only when the panel's
   certificate is from the server's own authority. The server does not send it
   when connecting; the app trusts it for this panel only and still checks the
   certificate's name and validity.
2. The phone makes both keys and sends `POST /pair`, signed with both: purpose
   `pair` in `X-WSPanel-Signature`, `pair-confirm` in
   `X-WSPanel-Confirmation`. The device id in the signed message is empty.
3. The app checks the answer's signature and that it carries its own keys;
   otherwise it ends the pairing and shows no code. Then the panel and the app show the same six-digit code. The user confirms it in
   the panel within 10 minutes. A photographed QR code is therefore not enough.
4. The app asks `GET /session` until `status` is `active`.

The six-digit code: SHA-256 of the lines `wspanel-app-v1`, `code`, server id,
`public_key`, `confirm_key`, the code from the QR, `salt` from the answer (joined with `\n`); the first
4 bytes as a big-endian number modulo 1,000,000, padded with zeros.

## Signing a request

Headers `X-WSPanel-Device`, `X-WSPanel-Time` (Unix, seconds),
`X-WSPanel-Nonce` (22–64 characters of `A-Za-z0-9_-`, new every time) and
`X-WSPanel-Signature`. What is signed are lines joined with `\n`, with no
newline at the end:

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

- The path and query exactly as sent, encoding included.
- The time may be 120 seconds off. The `clock_skew` error carries
  `server_time` for the app to correct itself by.
- A repeated request gets `409 replayed`. Sending again needs a new nonce and
  signature.
- `multipart/form-data` and method overrides are refused: they cannot be signed.
- A body has at most 16 MB; a larger one gets `413 too_large`.

A **dangerous action** without a confirmation answers
`428 confirmation_required`. The app sends a new request with
`X-WSPanel-Confirmation`: the same message with `confirm` on the second line,
signed with `confirm_key`. It is good for that one request only.

## Signing an answer

An answer, errors included, carries `X-WSPanel-Signature` over the lines
`wspanel-app-v1`, `response`, server id, the request's nonce, status code,
SHA-256 of the body. The app does not trust an answer without it or with a
wrong one. It does not replace TLS: only TLS keeps the content from being read.

## Notifications

The panel only sends notifications out, through a **relay** of the app's
publisher (nobody else may talk to Apple). The administrator enters its address
in **Server → Modules**; there is no default. The content is encrypted with the
phone's key: neither the relay nor Apple can read it.

1. The app knows its relay's address. When it equals `push.relay` from
   `GET /session`, the app registers Apple's token there and gets
   `registration`, `send_key` and `manage_key`. Separately for every panel.
2. It makes a random key (32 bytes) and sends the panel `PUT /session/push`.
   It keeps `manage_key` to itself.
3. When opened, it renews the registration at the relay. When
   `push.registered` is `false` or `registration` differs, it registers anew.

The relay: `POST /api/push/v1/registrations` (`token` in hex, `environment`
`production` or `sandbox`), `PUT` and `DELETE /api/push/v1/registrations/<registration>`
with `Authorization: Bearer <manage_key>`. The panel sends
`POST /api/push/v1/messages` with `Bearer <send_key>`: `registration`, `id`,
`urgent`, `sealed`. A `404` or `410` drops the registration in the panel; after
`429` and `5xx` the panel tries again for an hour with the same `id`.

The notification carries `r` (the registration) and `s` (`sealed`): base64 of
the nonce (12 B), ciphertext and tag (16 B), AES-256-GCM, additional data
`wspanel-push-v1\n<device id>`. Inside is JSON: `v`, `id`, `event` (`problems`,
`resolved`, `deploys`, `logins`, `test`), `title`, `body`, `at`.

```text
key                bytes 00 01 02 … 1f
device             0198c0de-0000-7000-8000-000000000001
s                  AAAAAAAAAAAAAAAAdZ7D/I8dr598wd1ZfQ6ru4IxOTFEQslCur7S87XRPixuMYPTToLXcPBuFTZg7EVsy2gln1tLZO0E4m8Gf1B8xsVNV26z63LS4rDrpCZALbRtJQapDZ91cQSLLHPOb/yA52F+Nxxv3JkpGAcWrwbfK0nTJknSXmHuv3BLnwlXGa5c3+Ku0Qs9SS5Q9cpyirQMdWl/Re6a+da3IUljVFZewELP/3hJsVOPDQ0KoaKahLsX
title              Problém: app.cz neodpovídá
```

## Test values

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

## What the API can do

| Area | Read (`read`) | Operate (`operate`) | Full management (`manage`) |
|---|---|---|---|
| Overview | state, charts, tasks | – | – |
| Sites | list, detail, logs, errors, settings | restart, switch on, **switch off**, state of an error, resolve all errors | create, **delete**, **delete errors**, **mode and version**, **HTTPS**, **SSH**, **domains and protection**, **PHP**, **hand over to a client** |
| Inside a site | processes, scheduled jobs | start, restart and reset a process | read files and the environment, **change them**, **workers**, **scheduled jobs**, **stop a process** |
| Deploys | history, progress, settings | start, **rollback** | the repository key, **settings** |
| Backups of sites and databases | list | back up now | **restore**, **delete**, **schedule** |
| Databases | list | – | **create**, **new password**, **delete** |
| DNS | zones, records, what a site lacks | – | add missing records, **zones**, **records** |
| Mail | domains, mailboxes, aliases | – | **domains**, **mailboxes**, **aliases** |
| Game servers | state, players, backups, settings, ports, plugins | start, stop, restart, players (whitelist, kick, bans), back up now | console, search plugins and modpacks, **create**, **change**, **upgrade**, **game settings**, **ports**, **operators**, **plugins, mods and modpacks**, **restore**, **delete** |
| Services (administrator only) | list | start, reload, reset, **restart** | **stop** |
| Server (administrator only) | firewall, bans, certificates, updates, processes, SSH connections and sign-ins | look for updates | **firewall**, **access to the panel**, **blocked countries**, **system and panel updates**, **release candidates of the panel**, **server restart**, **name and time**, **end a process**, **end an SSH connection** |
| Mirror (administrator only) | role, the other server, state of the copy, events | synchronize now | **switch over**, **promote**, **rejoin**, **serve again** |
| Disks (administrator only) | disks, what is on them, advice | read their size again | **move data**, **enlarge**, **connect**, **prepare (format)** |
| Clients (administrator only) | list | – | **create**, **change**, **suspend**, **delete** |

Actions in bold need a confirmation on the phone. The narrower of the phone's
and the user's permissions applies: a client sees only its own sites and
databases, anything else is a `404`.

Long operations answer `202` with `data.task`; `GET /tasks/{id}` says how it
goes until `status` is `done` or `failed`. A deploy returns `data.release` and
its output is read in parts by `offset`. A service the panel runs on is
controlled at once and `task` is `null`.

**Secrets.** The API never returns stored passwords, tokens or secret
variables. A generated password (SSH, a database, a mailbox) is only in the
answer that made it. A site's files and environment may hold secrets, so only
a phone with full management reads them.

**Updating the panel.** `POST /server/updates/refresh` looks for the system's
packages and for a new version of the panel, `POST /server/upgrade` installs it.
When `panel.available` is `null`, `panel.checked_at`, `panel.error` and
`panel.pre_releases` say why: release candidates are offered only after the
administrator switches them on (`PATCH /server/updates`, `pre_releases`).

**Application errors.** `POST /sites/{id}/errors/resolve` resolves every open
one, `DELETE /sites/{id}/errors` deletes the chosen ones (`ids`) or all (`all`).
A panel with `error_cleanup` in `features` can do it. In a mirror only the server
the site runs on keeps the errors: on the other one `errors_elsewhere` in the
site's detail is `true`, the list is empty and a change ends with a `409`.

**Needs attention.** The `attention` items of `GET /overview` have a `key`, the
kind, which is never translated nor renamed, and a `target`, the screen that
deals with it (`null` = none). A panel with `attention_targets` in `features`
sends them. Several items may be of the same kind.

| `key` | What happened | `target` |
|---|---|---|
| `service_failed` | a service does not run | `services`, `service` |
| `site_down` | a site does not answer | `site`, `site_id` |
| `site_failed` | a site could not be created or changed | `site`, `site_id` |
| `site_off` | a site is switched off | `site`, `site_id` |
| `certificate_expired`, `certificate_missing`, `certificate_expiring` | a certificate expired, is missing, expires soon | `certificates`, `domain`; for a client `site`, `site_id` |
| `deploy_failed` | a deploy failed or was rolled back | `deploys`, `site_id` |
| `backup_failed`, `backup_copy_failed` | the last backup failed, was made without its copy in the storage | `backups`, `site_id`; `databases`, `database_id`; `game`, `game_id`; the server's `null` |
| `game_crashed` | a game server keeps crashing, or crashed in the last 24 hours and started again by itself | `game`, `game_id` |
| `panel_update` | a new version of the panel | `updates` |
| `packages_exploited`, `packages_vulnerable` | a package with a hole attackers use, vulnerable packages wait for their updates | `updates` |
| `site_attack` | an attack on a site from many addresses | `null` |
| `disk_full`, `disk_filling` | a disk is full, will be full soon | `system` |
| `memory_low`, `server_overloaded` | memory runs out, the server is overloaded | `system` |
| `database_public` | a database is reachable from the whole internet | `firewall` |
| `server_dns` | the DNS of the server's names is wrong | `dns`, `zone` when the panel manages the zone, otherwise `null` |
| `runtime_eol`, `runtime_expiring`, `runtime_available` | a runtime is out of support or soon will be, a new PHP is out | `null` |
| `agent_down` | the agent does not answer | `null` |

A new kind goes into `App\Support\Attention`, this table and OpenAPI.

**Mirror.** `server.mirror` from `/session` tells an administrator the `role`
(`none`, `primary`, `standby`, `fenced`, `unknown`) and the `peer`, the other
server. A phone is paired with each server on its own; the app knows a pair by
one's `peer.node_id` being the other's `node_id`. `GET /server/mirror` lists in
`actions` only what can be done now: `switchover` on the primary, `promote` and
`sync` on the standby, `rejoin` and `unfence` on a fenced server. `promote`
sends the server's `node_id` and allows each item of `overrides` on its own. A
server that takes over takes the panel's data over too, so the `role` says how
it ended, not the task.

**Disks.** `GET /server/storage` returns the disks, what is on them, where it
can be moved and what the panel advises. Preparing a disk **formats** it: the
name typed by the person is sent with the size and the serial number listed.
When another disk has that name meanwhile, the answer is `409`.

**Game servers** are there only with their module on (`games` in `features`),
otherwise `403`. `stop` and `restart` need no confirmation, so the app asks
before it sends them. The console needs full management: a command can make
somebody an operator or delete the world. The settings have one shape for every
game (fields with a type, a value and a range), made by
`App\Support\GameSettingsForm`.

**Files** travel as a plain `application/octet-stream` body, not JSON, at most
16 MB each. To edit a text the app first reads the folder's listing, then the
file, and saves with `modified` from the listing as `if_modified`. If the file
has changed since, the answer is `409`.

**Only in the panel** remain pairing a mirror and its settings, printing,
modules, off-site backups, the files, SFTP and databases of game servers, game
packages, site transfers, staging, external mailboxes, the server's IP address, client packages and their limits.

## A new endpoint

1. A route in `routes/app-api.php` with `DeviceMay` (`read`, `operate`,
   `manage`). `MobileApiTest` checks that every one has it.
2. Every change of settings, deleting and restoring also with
   `ConfirmedOnDevice`. `MobileManagementTest` lists the exceptions: they take
   nothing away and open nothing, but for the game console, which would be of
   no use with a confirmation of every command.
3. The user's permissions through the same gates and scopes as in the panel,
   and input validated on the server: the panel's forms do not protect the API.
4. Its description in `docs/openapi-app.yaml`; `MobileApiDocsTest` checks that
   it matches the routes.

The agent's audit log names the user and the phone of an operation
(`App\Support\Actor`).

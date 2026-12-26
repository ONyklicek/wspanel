---
description: "WSPanel's trust boundaries and the rules every change to the agent and the panel must keep."
---

# Security model

WSPanel manages the server as root, but most of its code has no root at all.
This page describes the trust boundaries and the rules every change must keep.
Security from the server administrator's point of view is in the handbook's
[Security](/en/server/security) page.

## Trust boundaries

| Boundary | Who is outside | What holds it |
|---|---|---|
| internet → edge | anyone | `panel-proxy` as an unprivileged user, TLS, panel access restriction (`--panel-allow`), fail2ban |
| browser → panel | a signed-in user | Fortify, 2FA and passkeys, gates, the client global scope |
| API → panel | a token holder | `wspa_…` token stored only as a hash, write flag, expiry, rate limit |
| phone → panel | a paired phone | every request signed with a Secure Enclave key, nonce, what the phone may do, Face ID for dangerous actions ([Mobile API](/en/developers/mobile-api)) |
| panel → agent | the `panel` process | socket 0660 `root:panel`, UID check, operation whitelist, validation |
| agent → system | – | binary allowlist with absolute paths, no shell, fixed environment |
| site → site | user `web_<domain>` | its own user and group, `/srv/sites` mode 0751, loopback port restrictions |

The panel is designed as an **untrusted client of the agent**. Whoever takes
over the `panel` process can call only the operations the UI could call, and
only with parameters that pass the agent's validation.

## Rules for the agent

- **No generic "run a command" operation.** There is none and there never will
  be. Every capability is a named operation with its own parameter schema. The
  exception, `site.exec`, runs a command only as the site user, never as root.
- **Strict decoding.** `decode()` rejects unknown keys. Domain, database, user
  and group names go through the validators in `agent/internal/validate`.
- **No shell.** `executor.Real` runs only allowlisted binaries
  (`binaries()` in `agent/cmd/panel-agent/main.go`) by absolute path, in the
  directory `/`, with a fixed `PATH`, `LANG` and `HOME`. Output is capped at
  32 MiB per stream.
- **Site files are handled as the site user.** The file manager re-runs the
  agent in `-fileop` mode as the site user. That mode works through an
  `os.Root` over the site's home directory with `O_NOFOLLOW` and refuses to run
  as root. Other reads by root inside a site's space use `O_NOFOLLOW`, and bind
  mounts walk the path one directory at a time (`Openat`).
- **Atomic writes.** `fsx.WriteFile` writes through a temporary file, `fsync`
  and `rename`, with the right owner and mode. A Caddy configuration is
  validated after writing; on failure the previous file comes back.
- **Its own state.** Worker commands, ports and site modes come from the
  agent's state in `/var/lib/panel-agent`, not from the panel's parameters.
- **No lock-out.** The firewall never blocks the ports in `protected_ports`
  (22, 80, 443), and the panel's units can be restarted but not stopped.

## Rules for the panel

- **Permissions on the server side.** Every Livewire action and every API
  endpoint checks permission again; hiding a button in the UI is not enough.
- **Clients see only their own.** Models with `OwnedByClient` are filtered by a
  global scope on the current client. A query without the scope
  (`withoutGlobalScopes`) needs its reason written in a comment.
- **Secret values** (database passwords, tokens, DKIM keys) are shown only once
  (`Toast::secret`) and replaced by a fingerprint in the agent's audit log
  (`agent/internal/audit/redact.go`). A new operation with a secret parameter
  must add it to the redaction.
- **No `exec` in PHP.** The panel's pool has `exec`, `proc_open` and similar
  functions disabled and `open_basedir` set. Anything that needs a process
  belongs in the agent.

## Supply chain

- Releases carry `SHA256SUMS` signed with the repository key and a build
  provenance attestation (`actions/attest-build-provenance`). From 1.7.1 on,
  `get.sh` refuses an unsigned release.
- The apt repository and the game catalogue are signed with the same key
  (`provision/files/wspanel-archive-keyring.asc`); the agent verifies the
  catalogue with `gpgv`.
- Third-party software is downloaded only with a verified checksum
  (`gh_release_get` in `install.sh`) or from its maintainer's apt repository
  with a pinned key.

## Reporting a vulnerability

Do not report a vulnerability in a public issue. Write to the repository's
maintainer privately (the contact is on their GitHub profile) and describe the
affected version, the steps to reproduce it and the impact. The fix is released
as a patch version, and the release notes say who is affected.

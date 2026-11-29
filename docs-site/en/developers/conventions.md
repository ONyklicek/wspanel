---
description: "Repository layout, code style, translations, commits, pull requests and compatibility."
---

# Conventions and contributing

## Repository layout

```
agent/        Go agent (panel-agent), the wspanel CLI, a test S3
  cmd/          binaries: panel-agent, wspanel, dev-fake-s3
  internal/     ops (operations), server, protocol, executor, fsx, validate,
                config, audit, peercred, fileop, s3
panel/        Laravel 13 + WireStack: UI, REST API, scheduler
provision/    install.sh, modules, .deb builds, apt repository, systemd units
  files/        units, Caddy and nginx templates, man pages, Windows scripts
dev/          dev container, e2e tests, mirror e2e, deploy and release simulations
docs-site/    the handbook (VitePress): the user part and this developer part
docs/         openapi.yaml (the REST API specification)
games/        game package catalogue (games/catalog/*.json)
.github/      workflows: ci, release, apt, docs
```

## Code style

| Part | Tool | CI check |
|---|---|---|
| Go | `gofmt`, `go vet` | `gofmt -l` must be empty; `go vet` for linux/amd64 and arm64 |
| PHP | Laravel Pint (`panel/pint.json`, preset `laravel`) | `vendor/bin/pint --test` |
| Bash | `set -euo pipefail` | `bash -n` for `provision/*.sh` and `dev/*.sh` |
| handbook | VitePress | the build fails on a dead link |

Before pushing, run:

```sh
make test
(cd panel && vendor/bin/pint --dirty)
```

### In general

- **Comments and identifiers in English**, UI text in Czech (see
  [Translations](#translations)). A comment explains *why*, not *what*.
- **No dependencies in the agent.** `agent/go.mod` has no `require`; a new
  dependency needs a strong reason. The agent runs as root.
- **Small, named operations** rather than generic ones. A new server
  capability is a new agent operation with its own validation
  ([Agent operations](/en/developers/agent-operations)).
- **A light base.** A new runtime or service is an optional module: an
  installer flag and a card in **Server → Modules**, not part of every
  installation.
- **Long operations in the background.** Anything that may take more than a
  few seconds runs as an asynchronous agent operation or a queued job, and the
  UI shows its progress without a page reload.

## Translations

Panel text is written **in Czech** and wrapped in `__('…')`; the Czech text is
also the key. The English translation is in `panel/lang/en.json`.

- Add every new sentence to `en.json` too (British English: *organisation*,
  *licence*, *colour*). `tests/Unit/TranslationsTest.php` fails when a key used
  in `app/` or `resources/views` has no translation.
- Variables as placeholders: `__('Web :domain smazán', ['domain' => $d])`,
  never by concatenating strings.
- Labels in constants are translated where they are used: `__($label)` or
  `App\Support\Lang::values($array)`.
- Czech plurals (1 / 2–4 / 5+) through `Lang::count()`, not `trans_choice`.
- The agent's error messages are in English; `App\Services\Agent\AgentMessages`
  turns them into Czech.

## Commits

- The subject in English, at most about 72 characters, in the form
  `Area: what changed` (`Installer: …`, `Mirror: …`, `Docs: …`).
- A blank line after the subject, then the body: what changed from the user's
  or administrator's point of view, why, and what would surprise a reader.
  Lines up to 76 characters.
- One commit = one logical change, with its tests and documentation.
- Commit bodies become the release's list of changes (the bundle's `CHANGES`,
  `changelog.gz` in the `.deb` packages, the GitHub release notes), so write
  them for readers outside the project.

## Pull requests

1. A branch from `main`, one pull request per topic.
2. Tests for a new feature and for a bug fix (a test that fails without the fix).
3. A change users will see comes with the handbook updated in both languages.
4. A REST API change comes with `docs/openapi.yaml` and the
   [API reference](/en/reference/api) updated.
5. CI must pass: agent, panel, script syntax and, for a change in
   `docs-site/`, the handbook build.

## Compatibility

Versions follow [semantic versioning](/en/developers/releases#version-numbers).
A breaking change is:

- a removed or changed REST API endpoint or CLI command,
- a changed game package format,
- an upgrade that needs the administrator to do something by hand.

Agent operations are not a public API (the panel and the agent are released
together), but `install.sh` must be able to upgrade a server from any supported
version.

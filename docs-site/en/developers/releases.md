---
description: "Version numbers, CI workflows, cutting a release, the apt repository and WSPanel's signing key."
---

# CI and releases

## Version numbers

Versions follow [semantic versioning](https://semver.org/). Before a release,
go through the commits since the last tag (`git log v1.19.1..HEAD`) and pick
the number by the most significant change:

| Change since the last release | Version | Example |
|---|---|---|
| bug fixes only | patch | 1.3.0 → 1.3.1 |
| a new, backwards-compatible feature (a page, an API endpoint, a module, a game variant) | minor | 1.3.1 → 1.4.0 |
| an incompatible change (a removed or changed API endpoint, the game package format, a manual step at upgrade) | major | 1.4.0 → 2.0.0 |

A pre-release (`v1.4.0-rc1`) only when someone is to try it before the
release. The version number lives only in the Git tag. From there it reaches
the agent (ldflags `ops.Version`), the `VERSION` file in the bundle,
`PANEL_VERSION` in the panel's `.env` and the version of the `.deb` packages.
There is no CHANGELOG file: the list of changes is built from the commit
bodies (see [Commits](/en/developers/conventions#commits)).

## Workflows

| Workflow | Triggered by | What it does |
|---|---|---|
| `ci.yml` | a push to `main`, a pull request | agent (gofmt, `go vet` amd64 + arm64, tests), panel (Pint, asset build, tests), `bash -n` of the scripts |
| `release.yml` | a `v*` tag, manually with a version number | the CI checks, build, release test, publishing, apt |
| `apt.yml` | after a release, manually with a tag | the apt repository and the game catalogue on GitHub Pages |
| `docs.yml` | a change in `docs-site/`, manually | builds the handbook and, on `main`, publishes it on GitHub Pages |

`apt.yml` and `docs.yml` share the `apt-repository` concurrency group, so the
`gh-pages` branch is never written twice at once.

## Releasing

```sh
git tag v1.20.0 && git push origin v1.20.0     # v1.20.0-rc1 = a pre-release
```

`release.yml` then:

1. **Checks:** runs `ci.yml`.
2. **Build** for amd64 and arm64: checks the version format, runs
   `bundle.sh`, builds the `.deb` packages and checks them with
   `lintian --fail-on error`.
3. **Release test** four times (`dev/release-smoke.sh`): the bundle on amd64,
   the bundle on arm64, installation through apt and an upgrade from the
   previous release.
4. **Publishing** (tags only): `get.sh` from its template, `SHA256SUMS` signed
   with the key from the `APT_SIGNING_KEY` secret (`SHA256SUMS.asc`), build
   provenance (`actions/attest-build-provenance`) for the tarballs, the
   packages and `get.sh`, notes from the commits since the previous release
   and `gh release create`. A tag with a hyphen is published as a
   pre-release.
5. **Apt:** `apt.yml`.

A manual run (**Actions → Release → Run workflow** with a version number)
builds and tests the packages but does not release them. Locally the same:
`make release-smoke VERSION=<version>`.

## Apt repository

`provision/apt-repo.sh` maintains the repository in the `apt/` folder of the
`gh-pages` branch:

| Channel (suite) | Contents |
|---|---|
| `1.19`, `1.20`… | a version line; the newest 2 versions (`APT_KEEP`) |
| `1.20-pre` | the line's pre-releases; once the release is out, only that |
| `stable`, `pre` | the newest release and the newest pre-release |

A server gets the fixes of its line through apt; it moves to a new line with
the `wspanel-update` command. Older versions stay in the GitHub releases, so
the site on Pages does not grow. The newest `wspanel-archive-keyring.deb` is
at a fixed address, `…/apt/wspanel-archive-keyring.deb` (the first step of an
installation through apt).

## Signing key

The apt indexes, `SHA256SUMS` and the game catalogue are signed with the key
from `APT_SIGNING_KEY`. Servers trust it by the public key in
`provision/files/wspanel-archive-keyring.asc`
(fingerprint `51525652EBC466696C479E9DEECED19A06101F1F`).

Rotating the key without an outage:

1. Generate a new pair.
2. Release a version where `wspanel-archive-keyring.asc` contains **both**
   keys, the old one first (signing continues with the old one). Servers get
   it through apt in the `wspanel-archive-keyring` package.
3. In the next version put the new key first, set it as `APT_SIGNING_KEY`
   and remove the old one.

## Third-party software

- **From its maintainers' packages, never repackaged.** FrankenPHP and its
  PHP come from `pkg.henderkes.com` (versions and key fingerprints in
  `install.sh`: `FRANKENPHP_PHP`, `FRANKENPHP_KEY_FPR`). Its
  `frankenphp.service` is masked, extensions are `php-zts-*`, and after they
  are updated a dpkg trigger of the `wspanel-agent` package restarts the
  services that run on them.
- **Downloads in the installer where there is no package** (fnm, Mailpit,
  Adminer): through `gh_release_get` in `install.sh` (the release link, on
  failure the same through the API), always with a checksum verified.

## Verifying a downloaded release

```sh
sha256sum -c SHA256SUMS --ignore-missing
gh attestation verify wspanel-1.20.0-linux-amd64.tar.gz --repo ONyklicek/wspanel
```

`get.sh` verifies the `SHA256SUMS.asc` signature itself, against the key
embedded at release.

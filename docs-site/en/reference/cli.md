---
description: The wspanel command – installing it on Linux and macOS, signing in with a token, and common commands for sites, deploys, databases, mail, DNS and game servers.
---

# The wspanel command

`wspanel` is the command line for WSPanel. It drives the panel through the
[REST API](/en/reference/api) with a personal token, so it works on the server
and on your own computer alike, and fits scripts and CI.

## Installing

### On the WSPanel server

The command is installed on the server together with the panel as
`/usr/bin/wspanel` and is updated with it. There is nothing else to install.

### On another Linux computer

The command is a single self-contained file with no dependencies. You find it
in the release archive `wspanel-<version>-linux-<arch>.tar.gz` on the
[releases](https://github.com/ONyklicek/wspanel/releases) page, in the `bin/`
directory:

```sh
tar -xzf wspanel-<version>-linux-amd64.tar.gz wspanel/bin/wspanel-linux-amd64
sudo install -m 0755 wspanel/bin/wspanel-linux-amd64 /usr/local/bin/wspanel
```

For ARM processors, use the archive and file with `arm64`. You can just as well
copy `/usr/bin/wspanel` from the server when the computer has the same
architecture.

### On macOS

On macOS, build the command from source. You need Go 1.25 or newer:

```sh
git clone https://github.com/ONyklicek/wspanel.git
cd wspanel/agent
go build -trimpath -o wspanel ./cmd/wspanel
sudo install -m 0755 wspanel /usr/local/bin/wspanel
```

Check the installation:

```sh
wspanel help
```

## Signing in

1. In the panel, create a personal token in the account menu → **API and CLI**,
   see [REST API → Tokens](/en/reference/api#tokens). For deploys and restarts,
   choose **May also change (deploy, restart)**.
2. Sign in with the panel's address and the token:

```sh
wspanel login https://panel.example.com wspa_…
```

```
Signed in as jane@example.com (admin). Saved to /home/jane/.config/wspanel/config.json
```

The panel's address must start with `https://`. The login is saved to
`config.json` in your user configuration directory (on Linux
`~/.config/wspanel/`), readable only by you.

### Signing in from CI and scripts

The environment variables `WSPANEL_URL` and `WSPANEL_TOKEN` take precedence
over the saved login, so CI does not need `wspanel login`:

```sh
export WSPANEL_URL=https://panel.example.com
export WSPANEL_TOKEN=wspa_…
wspanel sites
```

## Commands

| Command | What it does |
|---|---|
| `wspanel login <url> <token>` | saves the panel's address and a token |
| `wspanel whoami` | who is signed in |
| `wspanel sites` | the list of sites |
| `wspanel site <domain>` | one site |
| `wspanel deploy <domain> [ref] [--wait]` | starts a deploy (a tag, branch or commit) |
| `wspanel deploys <domain>` | deploy history |
| `wspanel restart <domain>` | restarts the application and its workers |
| `wspanel databases` | databases |
| `wspanel mail` | mail domains |
| `wspanel dns` | DNS zones |
| `wspanel games` | games and variants game servers can run |
| `wspanel game-servers` | game servers |
| `wspanel game-packages` | installed game packages (administrators) |
| `wspanel game-catalog` | WSPanel's catalogue of game packages (administrators) |
| `wspanel game-package upload <manifest.json>` | uploads your own game package (administrators) |
| `wspanel game-package install <id>` | installs or updates a package from the catalogue (administrators) |
| `wspanel game-package remove <id>` | removes a game package (administrators) |
| `wspanel help` | help |

The `--json` option prints the API's answer as it came, instead of a table.

## Examples

The list of sites:

```sh
wspanel sites
```

```
DOMAIN        MODE     FRAMEWORK  STATUS  HEALTHY  URL
example.com   classic  laravel    active  yes      https://example.com
shop.example  worker   laravel    active  yes      https://shop.example
```

Deploying a tag and waiting for the result:

```sh
wspanel deploy example.com v1.4.0 --wait
```

```
deploy started: 20261129T101500Z
deployed 20261129T101500Z
```

With `--wait` the command waits until the deploy ends (for up to 30 minutes).
When the deploy fails or is rolled back, it exits with an error and a non-zero
exit code, which makes it suitable for scripts. Without `ref`, the branch set
in **Deploy settings** is deployed.

Deploy history:

```sh
wspanel deploys example.com
```

Restarting the application after editing `.env` by hand:

```sh
wspanel restart example.com
```

Processing the JSON output, for example with `jq`:

```sh
wspanel sites --json | jq -r '.data[] | select(.healthy == false) | .domain'
```

## Troubleshooting

| Message | What to do |
|---|---|
| `not signed in` | Run `wspanel login`, or set `WSPANEL_URL` and `WSPANEL_TOKEN`. |
| `the panel URL must be https://…` | Enter the panel's address including `https://`. |
| `unauthenticated (HTTP 401)` | The token is invalid, expired or revoked. Create a new one. |
| `this token is read-only (HTTP 403)` | Deploys and restarts need a token with **May also change (deploy, restart)**. |
| `a deploy is already running (HTTP 409)` | Wait for the previous deploy to finish. |
| HTTP 404 for a site | The site does not exist, or your account has no access to it. |

## Related

- [REST API](/en/reference/api)
- [How deployment works](/en/deploy/overview)
- [Releases and GitHub Actions](/en/deploy/ci)

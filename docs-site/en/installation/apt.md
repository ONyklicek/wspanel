---
description: Installing WSPanel from its apt repository – adding the repository, checking the key, installing, switching a server installed with one command, and .deb files.
---

# Installing through apt

You can install the whole of WSPanel from its apt repository. You then
manage its updates like any other system package. The result is the same as
with the [one-command installation](/en/installation/install).

## Before you start

- The server meets the [Requirements](/en/installation/requirements): a
  clean Debian 13, amd64 or arm64.
- You are signed in as a user with `sudo` (or as root; then leave `sudo`
  out).

## Steps

1. **Tools** that a minimal Debian may lack:

   ```sh
   sudo apt update
   sudo apt install -y curl gnupg ca-certificates
   ```

2. **The repository.** The `wspanel-archive-keyring` package adds the key,
   the apt source and automatic fixes in one go:

   ```sh
   cd "$(mktemp -d)"
   curl -fLO https://onyklicek.github.io/wspanel/apt/wspanel-archive-keyring.deb
   sudo env WSPANEL_CHANNEL=stable apt install ./wspanel-archive-keyring.deb
   gpg --show-keys /usr/share/keyrings/wspanel-archive-keyring.asc
   ```

   The output must contain the fingerprint:

   ```
   51525652EBC466696C479E9DEECED19A06101F1F
   ```

3. **Check the repository.** The `Candidate:` line shows the version that
   will be installed:

   ```sh
   sudo apt update
   apt policy wspanel
   ```

4. **Install and run the wizard** (the same one as with the one-command
   installation):

   ```sh
   sudo apt install wspanel
   sudo wspanel-install
   ```

   Unattended: `sudo wspanel-install --yes --panel-domain=…` with the same
   options as the [unattended installation](/en/installation/install#unattended-installation).

5. **Check:**

   ```sh
   dpkg-query -W 'wspanel*'
   systemctl status panel-agent --no-pager | head -3
   ```

::: danger
If step 2 shows a different fingerprint, the key does not belong to
WSPanel. Remove the package at once (`sudo apt purge
wspanel-archive-keyring`) and go no further.
:::

Installing the packages alone does not set up the system yet. Databases,
the web server, mail and configuration are created by `wspanel-install`.

## Packages

| Package | Contents |
|---|---|
| `wspanel` | the installer and the panel, the `wspanel-install` and `wspanel-update` commands |
| `wspanel-agent` | the agent (the only part with root privileges) and the `wspanel` command for the REST API |
| `wspanel-archive-keyring` | the key and source of WSPanel's apt repository, fixes in automatic updates |

## Switching to apt

A server installed with one command already has the repository. It can
switch to apt management at any time with `sudo apt install wspanel`.

## Updating

```sh
sudo wspanel-update
```

The command installs the newest packages and uses the existing settings. See
[Updating the panel](/en/installation/updates).

## Other methods

::: details The repository by hand, without the keyring package
```sh
sudo install -d -m 0755 /etc/apt/keyrings
curl -fsSL https://onyklicek.github.io/wspanel/apt/wspanel-archive-keyring.asc \
  | sudo tee /etc/apt/keyrings/wspanel.asc > /dev/null
gpg --show-keys /etc/apt/keyrings/wspanel.asc      # fingerprint as above
printf '%s\n' 'Types: deb' 'URIs: https://onyklicek.github.io/wspanel/apt' \
  'Suites: stable' 'Components: main' 'Signed-By: /etc/apt/keyrings/wspanel.asc' \
  | sudo tee /etc/apt/sources.list.d/wspanel.sources > /dev/null
```

`apt install wspanel` still installs the `wspanel-archive-keyring` package
(`wspanel` depends on it), which switches the source to its own key.
:::

::: details Install from downloaded .deb files (no repository)
For a specific version, or a server that cannot reach GitHub Pages. The
files are attached to every release on the
[Releases](https://github.com/ONyklicek/wspanel/releases) page.

```sh
V=1.18.0                            # the version without "v"
ARCH=$(dpkg --print-architecture)   # amd64 or arm64
BASE=https://github.com/ONyklicek/wspanel/releases/download/v$V
cd "$(mktemp -d)"
curl -fLO "$BASE/wspanel_${V}_all.deb"
curl -fLO "$BASE/wspanel-agent_${V}_$ARCH.deb"
curl -fLO "$BASE/wspanel-archive-keyring_${V}_all.deb"
curl -fLO "$BASE/SHA256SUMS"
sha256sum -c SHA256SUMS --ignore-missing          # all three files: OK
sudo apt install ./wspanel_${V}_all.deb ./wspanel-agent_${V}_$ARCH.deb \
  ./wspanel-archive-keyring_${V}_all.deb
sudo wspanel-install
```

`apt install ./file.deb` also installs the dependencies from Debian. The
`wspanel-archive-keyring` package adds WSPanel's apt repository for fixes.
If you do not want that, hold the packages:
`sudo apt-mark hold 'wspanel*'`.
:::

## Related

- [Installing](/en/installation/install)
- [After installation](/en/installation/first-steps)
- [Updating the panel](/en/installation/updates)

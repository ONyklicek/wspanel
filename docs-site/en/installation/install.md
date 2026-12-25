---
description: Installing WSPanel on Debian 13 with one command, through apt or unattended, and choosing the panel's address.
---

# Installing

You install WSPanel on a clean Debian 13 with one command. A wizard asks
for the panel's address, databases, PHP versions and modules, then sets up
the whole server. The installation takes 5 to 15 minutes.

## Before you start

- The server meets the [Requirements](/en/installation/requirements):
  Debian 13, amd64 or arm64, at least 2 GB of RAM and 20 GB of disk.
- The panel's domain (e.g. `panel.example.com`) has an A record pointing
  to the server. Without a domain, the panel can run on an IP address too;
  see [Panel address](#panel-address).
- You are signed in as root, or as a user with `sudo`.

## Install with one command

The recommended way. On the server, run:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

Before installing, the `get.sh` script checks:

1. that it runs as root, on Debian 13, on amd64 or arm64,
2. that the release's checksums (`SHA256SUMS`) are signed by WSPanel's
   key,
3. that the downloaded release bundle matches its checksum. It refuses a
   forged or damaged bundle.

It then unpacks the bundle into `/var/lib/wspanel-installer/<version>/`
and starts the wizard.

On a server that already has WSPanel, the same command upgrades the
panel. See [Updating the panel](/en/installation/updates).

::: details A specific version or a release candidate
A specific version:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo env WSPANEL_VERSION=1.18.0 bash
```

The newest release candidate, when it is newer than the latest stable
release:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo env WSPANEL_VERSION=pre bash
```

Release candidates bring new features sooner but may contain bugs. Install
stable releases on production servers.
:::

::: details Review the script before running it
If you prefer not to run a script straight from the internet, download it,
read it and run it yourself:

```sh
curl -fsSLO https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh
less get.sh
sudo bash get.sh
```

[GitHub CLI](https://cli.github.com) verifies where the script came from:
the command confirms that a workflow of WSPanel's repository built the
file on GitHub.

```sh
gh attestation verify get.sh --repo ONyklicek/wspanel
```
:::

## The setup wizard

The wizard runs in the terminal. Use the arrow keys, the space bar (to
select in a list) and Enter. It asks, in turn:

| Question | Options |
|---|---|
| **Where will the panel be?** | on a domain with Let's Encrypt, on an IP address and port, on a domain with a port of its own, or on an internal network without internet (see [Panel address](#panel-address)) |
| **Is the server behind NAT?** | the public IP address and forwarded ports; the panel uses them to suggest DNS records and show the right addresses for connecting |
| **SSH port and how administrators sign in** | with a password and a key (default), or with a key only; it offers to forbid root sign-in entirely only when another administrator with `sudo` has a key |
| **Database servers** | MariaDB, PostgreSQL; add others (MongoDB too) later in the panel |
| **PHP versions** | 8.2, 8.3, 8.4, 8.5 |
| **Node.js** | 22, 24 (for Nuxt and Next.js sites) |
| **Python** | 3.12, 3.13, 3.14 (for Django, Flask and FastAPI sites) |
| **Modules** | clients and packages, game servers, mail with mailboxes, DNS server, PHP profiling |
| **Server for cache, queues and sessions** | Valkey, Redis 8, or both (each site chooses) |
| **Mail from sites** | send it, or catch it in Mailpit (a development server) |
| **Restrict access to the panel?** | only from chosen addresses or networks (VPN, office); sites stay public |
| **First administrator** | name, e-mail and password (at least 12 characters; empty generates one) |

At the end, the wizard shows a summary and starts installing only once you
confirm. When it finishes, it prints the panel's address and the sign-in
details.

::: warning
A generated administrator password is shown only once. Save it before you
close the window. You can change it later in your profile.
:::

::: tip
Not sure what to pick? You can add modules, database servers, PHP and
Python versions, and Valkey or Redis at any time later in
**Server → Modules** and **Server → PHP**. That keeps the server light,
with only what you really need.
:::

## What the installation sets up

- **The web server** FrankenPHP (from its official packages) as the entry
  proxy with automatic certificates, and **PHP-FPM** in the chosen
  versions.
- **Database servers** as chosen, and **Valkey** or **Redis 8**.
- **Node.js**, **Composer** and **Git** for builds during deploys.
- **Mail:** Postfix for outgoing mail with DKIM, and Mailpit; with
  mailboxes also incoming mail, webmail and spam filtering.
- **phpMyAdmin and Adminer** at `https://<panel>/dbtools/`.
- **SSH** with fail2ban, which blocks repeated failed sign-in attempts.
- **A firewall** (UFW) that allows SSH, HTTP, HTTPS and the ports of the
  modules you switch on.
- **WSPanel's agent** from the `wspanel-agent` package, and **WSPanel's
  apt repository**, which delivers fixes.

## Unattended installation

For automation (Ansible, cloud-init, your own scripts), pass the choices
as options. `--yes` turns off every question:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- --yes \
  --panel-domain=panel.example.com --acme-email=admin@example.com \
  --db=mariadb --php=8.3,8.4 --mail-hosting=yes --clients=yes \
  --admin-email=admin@example.com
```

The administrator's password is generated and printed at the end of the
installation.

| Option | Default | Meaning |
|---|---|---|
| `--yes` | | asks nothing; missing options take their defaults |
| `--panel-domain=` | | the panel's domain; required unless you give `--panel-port` |
| `--panel-port=` | `443` | the panel's port, e.g. `8443` |
| `--acme-email=` | `admin@<panel>` | the e-mail address for Let's Encrypt; none by default for a panel on an internal network |
| `--local-certs` | | the panel's certificate from the server's own certificate authority (a panel on an internal network); each site has its own setting, and sites on public domains get Let's Encrypt |
| `--admin-name=`, `--admin-email=` | | the panel's first administrator |
| `--db=` | `none` | `mariadb`, `postgres`, `mariadb,postgres` or `none` |
| `--php=` | `8.4` | PHP-FPM versions, e.g. `8.3,8.4` |
| `--node=` | `22,24` | Node.js versions; `none` = only for building the panel |
| `--python=` | `none` | Python versions, e.g. `3.13` |
| `--kv=` | `valkey` | `valkey`, `redis` or `both` |
| `--clients=` | `no` | `yes` = clients and packages |
| `--mail-hosting=` | `no` | `yes` = mailboxes, webmail and spam filtering |
| `--mail-host=` | the panel's domain | the mail server's name, e.g. `mail.example.com` |
| `--mail=` | `send` | the default mail mode of sites: `send` or `capture` (Mailpit) |
| `--dns=` | `none` | `powerdns` = the server is authoritative DNS for the panel's zones |
| `--games=` | `no` | `yes` = game servers |
| `--xhprof=` | `no` | `yes` = PHP profiling (XHProf + XHGui) |
| `--ssh-port=` | `22` | the SSH port |
| `--ssh-password=` | `no` | `yes` = administrators can also sign in with a password; `no` = key only |
| `--ssh-key=` | | a public key for root, e.g. `"ssh-ed25519 AAAA… comment"` |
| `--no-root-ssh` | | forbids root sign-in over SSH; refused when no other administrator with `sudo` has a key |
| `--panel-allow=` | public | the panel only from these addresses, e.g. `10.8.0.0/24,203.0.113.7` |
| `--public-ipv4=`, `--public-ipv6=` | detected | public addresses for the suggested DNS records (a server behind NAT) |
| `--public-https-port=`, `--public-ssh-port=` | `443`, `22` | the ports as the internet sees them, when a router forwards different ones |
| `--takeover` | | a server whose sites already run on Apache or nginx: they keep running until the panel takes them over, see [Takeover](/en/migration/takeover) |
| `--takeover-ports=` | `8080,8444` | the panel's HTTP and HTTPS ports until the takeover |

::: info
With `--ssh-password=no` the installer never locks you out: without a key,
root keeps password sign-in if it had it before the installation.
:::

## Panel address

The panel does not need a subdomain of its own:

| Option | Options to pass | The panel is at |
|---|---|---|
| its own subdomain | `--panel-domain=panel.example.com` | `https://panel.example.com` with Let's Encrypt |
| a port on a site's domain | `--panel-domain=example.com --panel-port=8443` | `https://example.com:8443`; the site `example.com` keeps running on 443 |
| an IP address and port only | `--panel-port=8443` | `https://<server IP>:8443` with a certificate from the server's own certificate authority |
| an internal network | `--panel-domain=panel.company.lan --local-certs` | `https://panel.company.lan` with a certificate from the server's own certificate authority |

The installer opens the panel's port in the firewall and protects it so
that you cannot lock yourself out of the panel.

With the server's own certificate authority, the browser does not trust
the certificate at first. Download the root certificate from
**Network → SSL → Root certificate** and install it once on the computers
that open the panel and the sites.
[Certificates](/en/network/certificates) shows how on Windows, macOS and
Linux.

::: warning
Browsers send cookies by domain, not by port. A site on the same domain as
the panel therefore also receives the panel's sign-in cookie. That is why
only an administrator's site you trust may run on the panel's domain, and
clients cannot add it even as an alias. If you host other people's sites,
give the panel a subdomain of its own or an IP address.
:::

## Install through apt

You can also install the whole of WSPanel from its apt repository. You
then manage its updates like any other system package. Run the commands
on a clean Debian 13 as a user with `sudo` (or as root without `sudo`).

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
   options as the [unattended installation](#unattended-installation).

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

| Package | Contents |
|---|---|
| `wspanel` | the installer and the panel, the `wspanel-install` and `wspanel-update` commands |
| `wspanel-agent` | the agent (the only part with root privileges) and the `wspanel` command for the REST API |
| `wspanel-archive-keyring` | the key and source of WSPanel's apt repository, fixes in automatic updates |

A server installed with one command already has the repository. It can
switch to apt management at any time with `sudo apt install wspanel`.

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

::: details Manual installation from the release archive
The release archive contains the installer, the panel and the agent.
Download it, verify it and run the installer yourself:

```sh
V=1.18.0
ARCH=$(dpkg --print-architecture)
curl -fLO https://github.com/ONyklicek/wspanel/releases/download/v$V/wspanel-$V-linux-$ARCH.tar.gz
curl -fLO https://github.com/ONyklicek/wspanel/releases/download/v$V/SHA256SUMS
sha256sum -c SHA256SUMS --ignore-missing          # must print: OK
gh attestation verify wspanel-$V-linux-$ARCH.tar.gz --repo ONyklicek/wspanel   # optional
tar -xzf wspanel-$V-linux-$ARCH.tar.gz && cd wspanel && sudo ./install
```

`./install` takes the same options as `get.sh`, `--yes` included.
:::

::: details Releases from a private repository (your own fork)
For a fork of WSPanel in a private repository, `get.sh` needs a GitHub
token. Create a *fine-grained* token for that repository only, with the
*Contents: Read-only* permission (GitHub → Settings → Developer settings →
Personal access tokens):

```sh
gh release download --repo <owner>/<repository> --pattern get.sh
sudo env WSPANEL_TOKEN=github_pat_… bash get.sh
```

The server does not store the token anywhere. For the panel to see new
versions in the private repository, put the token in `PANEL_RELEASE_TOKEN`
in `/srv/panel/shared/.env`.
:::

## Restoring onto a new server

If a server has failed and you have its nightly backup, the installer
restores it onto a new clean Debian 13, with all sites, databases and
mail:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo bash -s -- --restore=/root/server-20261109T021800Z.wspbak
```

The installer asks for the recovery key. [Off-site backups](/en/server/offsite-backups)
describes the whole procedure.

## Troubleshooting

| Message | What to do |
|---|---|
| `Debian 13 (trixie) required` | the server runs another system; reinstall it with Debian 13 |
| `unsupported architecture` | WSPanel supports only amd64 and arm64 |
| `… does not match the release's SHA256SUMS` | the downloaded file is damaged or forged; run the command again, and report it if the error persists |
| `sqv or gpgv is needed` | install a verification tool: `sudo apt install sqv` |
| the panel has no certificate after installation | the panel's domain does not point to the server, or port 80 or 443 is not reachable from the internet; see [Certificates](/en/network/certificates) |

[Troubleshooting](/en/reference/troubleshooting) covers more problems.

## Related

- [Requirements](/en/installation/requirements)
- [After installation](/en/installation/first-steps)
- [Updating the panel](/en/installation/updates)
- [Windows and Hyper-V](/en/installation/hyper-v)

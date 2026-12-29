---
description: How to update WSPanel – from the panel, by command, through apt, automatic fixes, release candidates, postponing fixes and going back to the previous version.
---

# Updating the panel

WSPanel upgrades without losing data: accounts, sites, databases and
settings are not deleted, and the installer reuses the choices the server
was installed with. The panel is unavailable for a few minutes during an
upgrade, sites for only a few seconds.

This page covers upgrading WSPanel itself. System updates (Debian
packages, the kernel, restarting the server) are covered in
[Security](/en/server/security).

## How you hear about a new version

Every 6 hours, the panel checks WSPanel's releases on GitHub. When GitHub
does not answer, it tries again in an hour. When it finds a newer version, it:

- shows it on the **Overview** and in **Security → Updates**,
- sends the administrators one notification (channels with the **New
  problem** event).

The panel never installs a new version by itself. You decide when to
upgrade.

## Upgrade from the panel

1. Open **Security → Updates**.
2. Next to the new release, click **Upgrade to** *version* and confirm.
3. The page shows the progress with the upgrade's live output. The panel
   restarts during the upgrade, and the page reloads by itself when it is
   done.

Before the upgrade, the panel's state is saved so that you can go back to
it (see [Going back to the previous version](#going-back-to-the-previous-version)).
If the upgrade fails, the panel keeps running on the previous version.

## Upgrade from the command line

On the server, as root, run the same command as for installing:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

The wizard sees that WSPanel is already on the server and offers an
**upgrade with the current settings**, or going through the questions
again. Without questions:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- --yes
```

Upgrade a server managed through apt (with the `wspanel` package) with:

```sh
sudo wspanel-update          # the newest stable release
sudo wspanel-update --yes    # without the wizard's questions
```

`wspanel-update` installs the newest packages and runs the wizard, which
reuses the current settings. The panel also shows the command in
**Security → Updates** under **Upgrade from the command line**.

::: tip
Before a bigger upgrade, check that there is a recent server backup in
**Server → Backup storage**, and read the release notes on the
[Releases](https://github.com/ONyklicek/wspanel/releases) page.
:::

## Fixes through apt

WSPanel's agent (and, for an apt installation, the `wspanel` package too)
is installed as a package from WSPanel's apt repository. The repository
has a channel for each line of versions:

| Channel | What it brings |
|---|---|
| `1.18` | fixes of the 1.18 line (1.18.0, 1.18.1, 1.18.2…) |
| `1.18-pre` | the same, plus release candidates of the 1.18 line |

A server follows the channel of the line it has installed. `apt upgrade`
and automatic updates therefore bring it only **fixes of the same line**.
You move to a higher line (from 1.18 to 1.19) with an upgrade from the
panel, `get.sh` or `wspanel-update`, so that the agent and the panel are
always from the same line.

To check for and install fixes by hand:

```sh
sudo apt update
apt list --upgradable 2>/dev/null | grep wspanel
sudo apt install --only-upgrade wspanel-agent
```

The agent restarts by itself after its package is updated. The panel is
without the agent for a few seconds; sites keep running.

::: info
On a server managed through apt, `apt upgrade` also brings a new
`wspanel` package. The new panel version takes effect only after
`sudo wspanel-install --yes`. Apt reminds you after the update.
:::

### Automatic fixes

In **Security → Updates**, switch on **Automatic security updates**.
WSPanel's fixes are then installed daily together with Debian's security
updates.

### Postponing fixes

To stop fixes for a while, hold the package at its current version:

```sh
sudo apt-mark hold wspanel-agent     # apt will not update it
sudo apt-mark unhold wspanel-agent   # it will again
```

All WSPanel packages at once: `sudo apt-mark hold 'wspanel*'`. The agent
is then updated only with the installer.

## Release candidates

By default, the panel offers only stable releases. Release candidates
(e.g. `1.19.0-rc1`) bring new features sooner but may contain bugs.

Switch them on in **Security → Updates**, at **Release candidates:**, with
**Offer release candidates**. Switch back with **Stable only**.

From the command line:

```sh
sudo wspanel-update --pre                                     # through apt
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo env WSPANEL_VERSION=pre bash                         # with one command
```

A server on a release candidate is offered the next stable release when
this option is off.

::: warning
Install only stable releases on production servers.
:::

## Going back to the previous version

If an upgrade fails or the new version does not suit you, take the server
back to the version before the last upgrade:

```sh
sudo wspanel-rollback
```

Before every upgrade, the installer saves a snapshot of the panel's state
(its database, settings and chosen modules; it keeps the last three). The
command restores the panel's database and settings from the snapshot and
installs the previous version with the same choices. The sites keep running
meanwhile; the panel shows a maintenance page.

::: warning
Sites, their data and databases stay as they are. What changed in the
panel after the upgrade (new sites, accounts, settings) is not in the
snapshot, so it is missing from the panel after going back.
:::

If an installation does not finish, the installer prints this command for
you.

## Upgrading with a mirror

Both servers of a mirror must run the same WSPanel version. While they
differ, the panel warns about it and automatic failover does not happen.

1. Upgrade the **mirror** first.
2. Then upgrade the **primary**.

See [Mirror](/en/high-availability/mirror).

## Checking the version

```sh
dpkg-query -W 'wspanel*'            # installed packages and versions
panel-agent -version                # the agent's version
apt-cache policy wspanel-agent      # where it updates from (the channel)
```

**Security → Updates** also shows the panel's version at **This server:**.

## Troubleshooting

| Message or state | What to do |
|---|---|
| **The upgrade to** *version* **failed** | the panel keeps running on the previous version; the progress is shown in **Security → Updates**. Run the upgrade from the command line to see the full output, or go back with `sudo wspanel-rollback`. |
| the panel says the server was not installed from a release | the server was built from source and does not check for new versions; upgrade it once with `get.sh` |
| `apt update` reports an error for WSPanel's repository | the repository is temporarily unavailable; installation and upgrades do not fail because of it, apt just skips it |
| the two sides of a mirror run different versions | upgrade the server with the older version |

## Related

- [Installing](/en/installation/install)
- [Security](/en/server/security)
- [Backup storage](/en/server/offsite-backups)
- [The wspanel command](/en/reference/cli)

---
description: The file manager in the panel, the code editor and access to a site's files over SSH and SFTP.
---

# Files, SSH and SFTP

There are two ways to a site's files: right in the panel on the **Files** tab, or with your own program over SFTP and SSH. A site's files are always yours: the panel never locks them and you can edit them at any time.

Every site has its own system user `web_<domain>` (for example `web_example_com`). The panel's file manager and SSH/SFTP sign-ins both work as this user and see only its site.

## File manager

Open the site and its **Files** tab. The file manager works only inside the site's home folder `/srv/sites/<domain>`; it cannot get anywhere else, not even through symbolic links or `..`.

It can:

- browse folders (**Up** takes you one level higher),
- **Upload** files, several at once, up to 512 MB each,
- **Download** a file,
- create a **New file** and a **New folder**,
- **Rename / move**,
- change **Permissions** (octal, e.g. `644` for files and `755` for folders),
- **Delete** a file, or a folder with all its content,
- **Pack into a zip** the selected files and **Unpack here** a `.zip` archive.

### Code editor

Open a file by clicking it (or **Edit**). The editor behaves like an IDE:

- syntax highlighting for PHP, JavaScript, CSS, HTML, JSON, YAML, Markdown, SQL, `.env` and more,
- line numbers, code folding, multiple cursors,
- find and replace (<kbd>Ctrl</kbd>/<kbd>⌘</kbd> + <kbd>F</kbd>),
- the **Format** button (<kbd>Shift</kbd> + <kbd>Alt</kbd> + <kbd>F</kbd>) tidies the code: PHP to the PSR-12 style, plus JavaScript, CSS, HTML, JSON, YAML and Markdown.

You can edit files up to 2 MB and save up to 900 kB. Larger files and big transfers are easier over SFTP.

::: info
When someone else has changed the file in the meantime (a deploy, an SFTP upload), the panel refuses to save so their change is not overwritten. Open the file again and repeat your edit.
:::

### Editing .env

The **Edit .env** button (for Symfony **Edit .env.local**) opens the site's shared configuration in the `shared` folder. It applies to every release. The app and its workers read it after the site restarts. For a tidier way to manage variables, see [Environment variables](/en/sites/environment).

## Where changes belong

The app runs from the `current` folder, a link to the current release. Each deploy creates a new release and switches `current` to it.

| What you change | Where it belongs |
|---|---|
| the app's code | in Git; it reaches the server with a deploy |
| `.env`, uploaded files, `storage` | in the `shared` folder; survives every deploy |
| a quick fix on the server | in `current`, but the next deploy overwrites it |

::: tip
Treat edits in `current` as temporary. Anything that should stay belongs in the repository. [How deployment works](/en/deploy/overview) explains releases.
:::

The site folder:

```
/srv/sites/example.com/
  current -> releases/<release>   # the running version
  public_html -> current/public   # Plain PHP only: upload here over SFTP
  releases/                       # the individual releases
  shared/
    .env                          # configuration (Symfony: .env.local)
    storage/                      # Laravel: uploads, cache, logs
  logs/php-error.log              # PHP errors
  tmp/                            # temporary files, sessions
```

Only `current/public/` is reachable from the internet (`current/` for Node and Python sites). Visitors cannot open anything outside it.

::: warning
With the production OPcache setting, a change to PHP files takes effect only after the site restarts (**More → Restart**).
:::

## Turning on SSH and SFTP

Access is off by default. To turn it on:

1. Open the site and go to **Settings → Access → SSH / SFTP** (or **More → SSH / SFTP** on the site overview).
2. In **Access**, choose a level (see the table below).
3. In **Password**, choose how password sign-in works.
4. Paste your public keys into **Public keys**, one per line.
5. Save. If you chose **Generate password**, the panel shows it now. Copy it: you will not see it again.

| Access | What it allows |
|---|---|
| **Off** | no sign-in (default) |
| **SFTP only** | file transfer without a shell; for uploading a site and managing files |
| **SSH + SFTP** | a shell with `php` and `node` in the site's versions, `composer`, `npm`, `git`, `mc` and `nano` |

| Password | Meaning |
|---|---|
| **No password (keys only)** | sign-in with a key only |
| **Generate password** / **Generate a new one** | the panel creates a password and shows it once; it does not store it |
| **Enter your own** | your own password, at least 12 characters |
| **Keep the current one** | the password does not change |
| **Remove (keys only)** | the password is removed; key sign-in stays |

You can have a key and a password at the same time. A key is safer.

::: info
Changing the settings ends the site's running SSH sessions. For clients, their package decides whether they may have a shell; see [Clients and packages](/en/clients/overview).
:::

### Creating a key

If you do not have an SSH key yet, create one on your computer (Linux, macOS and Windows 10 or later):

```sh
ssh-keygen -t ed25519 -C "name@computer"
```

Paste the public part into the panel: the content of `~/.ssh/id_ed25519.pub`. It looks like this:

```
ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA… name@computer
```

Never send the private key (`id_ed25519` without an extension) to anyone and never paste it into the panel.

## Connecting

The exact command for your site is on the site overview under **Access**, ready to copy. It looks like this:

```sh
sftp -P 22 web_example_com@panel.example.com
ssh  -p 22 web_example_com@panel.example.com
```

For repeated use, add an entry to `~/.ssh/config`:

```ini
Host example
    HostName panel.example.com
    Port 22
    User web_example_com
    IdentityFile ~/.ssh/id_ed25519
```

Then `ssh example` or `sftp example` is enough.

### Graphical programs

Set up FileZilla, WinSCP, Cyberduck and similar programs like this:

| Field | Value |
|---|---|
| Protocol | SFTP (not FTP) |
| Host | the address shown under **Access** |
| Port | 22 (or the port shown under **Access**) |
| User | `web_<domain>` |
| Authentication | password, or the private key file |

::: tip
WinSCP and FileZilla read an OpenSSH private key directly. If a program asks for the `.ppk` format, PuTTYgen converts it.
:::

### Where you land

After signing in you are in the site folder:

- `public_html/` (Plain PHP) or `current/public/`: public files,
- `shared/.env`: configuration and credentials,
- `logs/`: PHP errors.

## Deliberate restrictions

A site account is kept apart from the rest of the server:

- Port forwarding and tunnels are not allowed. A site account cannot reach the databases or other sites.
- Only the panel manages keys. A user cannot add a key from the shell; add it under **Public keys**.
- Repeated failed sign-ins block the IP address: 5 attempts, then 1 hour. Blocked addresses are listed under [Security](/en/server/security).
- The panel does not audit what a user does in the shell.

## Server administrator sign-in (root)

How the server administrator (root) signs in was chosen during installation:

- **password and key** (the wizard's default),
- **key only**. The wizard offers this only once root (or another administrator with `sudo`) has an SSH key; otherwise it asks for one first.

A non-interactive installation without an administrator key allows nothing extra. A root password stays only if the server already had one before the installation (typically a VPS with a password from the provider). A server where root could not sign in with a password stays key-only, and the installation warns about it at the end.

To change the choice, run the installation again:

```sh
sudo wspanel-install --yes --ssh-password=yes   # password and key
sudo wspanel-install --yes --ssh-password=no    # key only
```

## Troubleshooting

### Cannot sign in as root with a password

The server accepts only a key from administrators; the SSH client reports `Authentication that can continue: publickey`. Sign in through your provider's VPS console and either add a key:

```sh
mkdir -p /root/.ssh && chmod 700 /root/.ssh
echo 'ssh-ed25519 AAAA… your-key' >> /root/.ssh/authorized_keys
chmod 600 /root/.ssh/authorized_keys
```

or allow the password: run `wspanel-install` and choose *password and key* for SSH (non-interactively `sudo wspanel-install --yes --ssh-password=yes`).

### The connection suddenly stopped working

You have probably entered a wrong password several times and your IP address is blocked for an hour. Wait, or unblock the address under [Security](/en/server/security).

### A file change does not show on the site

- You edited a file in `current` and a deploy has since replaced it with a new release.
- PHP keeps the old version in OPcache: restart the site.

## Related

- [Environment variables](/en/sites/environment)
- [How deployment works](/en/deploy/overview)
- [Backups and restore](/en/sites/backups)
- [Security](/en/server/security)

---
description: Preparing a domain controller so the WSPanel mirror can rewrite A records in Windows DNS after a failover – by script or by hand, without touching Active Directory.
---

# Windows DNS

When the mirror cannot use a floating IP, it rewrites the sites' A records in
**Windows DNS** to the new primary's address after a takeover. This page
describes how to prepare the domain controller for that. When to use Windows
DNS is explained in
[Guide: setting up a mirror](/en/high-availability/mirror-setup#windows-dns).

The panel connects over **OpenSSH on the domain controller** to a dedicated
account that may run only one script, `wspanel-dns.ps1`. That script changes
**only A/AAAA records**, only in the zones you allow, and deletes nothing
else. CNAME records are left alone.

Prepare the domain controller with the `Install-WSPanelDns.ps1` script, or by
hand following this page. The result is the same, and both ways are designed
**not to disturb Active Directory**.

## What changes on the domain controller

| Change | Effect on AD |
|---|---|
| The Windows feature **OpenSSH Server** and the `sshd` service | none; no restart, port 22 only for the two servers |
| The user **`wspanel-dns`** (member of Domain Users only) | an ordinary domain account whose password nobody knows |
| The account's permissions on the **zone object** in AD | only the chosen zones; not the DNS server, not other zones, not `_msdcs` |
| The account's permissions in the **WMI namespace `root\MicrosoftDNS`** | DNS management through PowerShell; not the namespace's security |
| The folder `C:\ProgramData\WSPanel` (script, zones, keys) | none |
| A `Match User` block in `C:\ProgramData\ssh\sshd_config` | applies to the `wspanel-dns` account only |

**Unchanged:** the AD schema, Group Policy (GPO), the Domain Admins and
DnsAdmins groups and other privileged groups, the DNS server's settings,
other zones, replication. The domain controller does not restart.

::: warning
- Do not add the account to **DnsAdmins** or **Domain Admins** unless you
  have to (see [When delegation is not enough](#when-delegation-is-not-enough)).
- Do not grant permissions on **the whole DNS server** (DNS Manager →
  server → Security). That is almost the same as DnsAdmins.
- Do not open port 22 to the whole network or to the internet.
- Do not allow the account to sign in with a password.
:::

## Before you start

1. Check that the zones are **stored in Active Directory**: DNS Manager →
   zone → Properties → Type: "Active Directory-Integrated". Only for such
   zones can rights be granted on a single zone.
2. On **each** mirror server, open **Server → Mirror → Windows DNS** and fill in
   **Windows server (DNS)**, **SSH port** `22`, **Account**
   `wspanel-dns@corp.example` and **Zones**. The panel shows **This server's
   public key**. Copy the keys of both servers.
3. Copy `wspanel-dns.ps1` and `Install-WSPanelDns.ps1` to the domain
   controller. You find them in the WSPanel release bundle and in the sources
   on GitHub, folder `provision/files/windows/`.

The examples below use the domain `CORP` (`corp.example`), the domain
controller `dc1` (`192.0.2.5`) and the mirror servers `192.0.2.10` and
`192.0.2.20`.

## By script

On the domain controller, in PowerShell **as a domain administrator**:

```powershell
.\Install-WSPanelDns.ps1 -Account 'CORP\wspanel-dns' -Zones corp.example `
    -AllowFrom 192.0.2.10, 192.0.2.20 `
    -PublicKey 'ssh-ed25519 AAAA… wspanel-node-…', 'ssh-ed25519 AAAA… wspanel-node-…'
```

| Parameter | Meaning |
|---|---|
| `-Account` | the domain account for the panel; the script creates it if it does not exist |
| `-Zones` | the zones the panel may change |
| `-AllowFrom` | the mirror servers' addresses; port 22 is opened to them only |
| `-PublicKey` | the public keys of both servers from the panel |
| `-UseDnsAdmins` | only when delegating rights is not enough, see [below](#when-delegation-is-not-enough) |

The script performs all the manual steps below and can be run again, for
example with a new key or another zone. At the end it prints the host key
fingerprint. Continue with [Verification](#verification).

## By hand

### 1. OpenSSH Server

1. Settings → System → Optional features → Add a feature → **OpenSSH
   Server**. On Windows Server 2025 it is already installed, only turned off.
   The same in PowerShell:

   ```powershell
   Get-WindowsCapability -Online -Name 'OpenSSH.Server*' | Add-WindowsCapability -Online
   ```

2. Set the `sshd` service (OpenSSH SSH Server) to start **Automatically** and
   start it:

   ```powershell
   Set-Service sshd -StartupType Automatic; Start-Service sshd
   ```

3. The installation creates the firewall rule "OpenSSH SSH Server (sshd)" for
   **all addresses**. Restrict it to the two servers (Windows Defender
   Firewall with Advanced Security → Inbound Rules → the rule → Scope →
   Remote IP address), or:

   ```powershell
   Set-NetFirewallRule -Name 'OpenSSH-Server-In-TCP' -RemoteAddress 192.0.2.10, 192.0.2.20
   ```

   If you also use SSH to the controller from somewhere else, add that address
   too.

### 2. The account

In **Active Directory Users and Computers** → Users → New → User:

- **User logon name:** `wspanel-dns`.
- **Password:** long and random (40 characters); do not write it down. The
  account signs in with a key only.
- Tick **Password never expires**, untick **User must change password at
  next logon**.
- **Member Of:** Domain Users only, nothing else.
- **Description:** `WSPanel mirror: A/AAAA records over SSH (wspanel-dns.ps1 only)`.

### 3. Rights on the zone

In **DNS Manager** → Forward Lookup Zones → **`corp.example`** (not the
server, not `_msdcs.corp.example`) → Properties → **Security** → Add →
`wspanel-dns` → **Advanced** → the `wspanel-dns` entry → Edit:

- **Applies to:** This object and all descendant objects.
- **Allow:** Read, Write, Create all child objects, Delete all child objects.

Repeat for every other zone the panel should manage.

### 4. Rights in WMI

The PowerShell DNS cmdlets work through the DNS server's WMI namespace.

In `wmimgmt.msc` → **WMI Control (Local)** → Properties → **Security** →
Root → **MicrosoftDNS** → Security → Add → `wspanel-dns`:

- **Allow:** Execute Methods, Provider Write, Enable Account, Remote Enable.
- **Do not tick** Full Write, Edit Security or Read Security.
- Advanced → the `wspanel-dns` entry → Applies to: **This namespace and
  subnamespaces**.

### 5. Script, zones and keys

1. Create the folder **`C:\ProgramData\WSPanel`** and put into it:
   - `wspanel-dns.ps1`, unchanged,
   - **`dns.json`** with the zones (in lower case):

     ```json
     { "zones": ["corp.example"], "server": "localhost" }
     ```

   - **`authorized_keys`** with the public keys of both servers, one per
     line.
2. Set the permissions. OpenSSH reads the key file only when nobody but
   SYSTEM and Administrators may change it. In PowerShell as administrator:

   ```powershell
   $d = 'C:\ProgramData\WSPanel'
   foreach ($f in $d, "$d\authorized_keys", "$d\wspanel-dns.ps1", "$d\dns.json") {
       icacls $f /inheritance:r /grant 'SYSTEM:(OI)(CI)F' /grant 'Administrators:(OI)(CI)F' /grant 'wspanel-dns:(OI)(CI)RX'
   }
   ```

::: warning
Save `authorized_keys` as **ANSI/ASCII without a BOM** (in Notepad: Save as →
Encoding: ANSI). With a BOM or in UTF-16, `sshd` cannot read it and sign-in
fails.
:::

### 6. sshd configuration

Add to **`C:\ProgramData\ssh\sshd_config`** (Notepad run as administrator),
**at the very end** of the file, after any `Match Group administrators`
block:

```
# BEGIN WSPanel mirror DNS
Match User wspanel-dns,corp\wspanel-dns,wspanel-dns@corp.example
    AuthorizedKeysFile __PROGRAMDATA__/WSPanel/authorized_keys
    PasswordAuthentication no
    AllowTcpForwarding no
    AllowAgentForwarding no
    PermitTTY no
    X11Forwarding no
    ForceCommand powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "C:\ProgramData\WSPanel\wspanel-dns.ps1"
# END WSPanel mirror DNS
```

The block applies only to the `wspanel-dns` account; other users and
administrators sign in as before. `ForceCommand` makes sure that whatever the
account sends, only `wspanel-dns.ps1` runs.

Check the configuration and restart the service:

```powershell
& 'C:\Windows\System32\OpenSSH\sshd.exe' -t     # no output = OK
Restart-Service sshd
```

### 7. Host key fingerprint

Print the fingerprint you will compare in the panel in the next step:

```powershell
& 'C:\Windows\System32\OpenSSH\ssh-keygen.exe' -l -f 'C:\ProgramData\ssh\ssh_host_ed25519_key.pub'
```

## Verification

On **each** mirror server, in **Server → Mirror → Windows DNS**:

1. **Verify the Windows host:** the panel shows the domain controller's host
   key fingerprint. It must match the output of step 7 (or of the script).
2. **Test Windows DNS:** the panel reads the zones and changes nothing. The
   result **Windows DNS answers** means everything is ready.

::: warning
If the fingerprint differs, do not go on: remove the settings with
**Remove Windows DNS**. Someone may be impersonating the domain controller.
Find out first where the answer came from.
:::

## When delegation is not enough

If **Test Windows DNS** reports **access denied**, rights on the zone and in
WMI are not enough in your domain. The only way then is the **DnsAdmins**
group: run the script again with `-UseDnsAdmins`, or add `wspanel-dns` to
DnsAdmins by hand (Active Directory Users and Computers → Users → DnsAdmins
→ Members).

::: warning
A member of DnsAdmins can make the DNS service load a library, which means
running code as SYSTEM on the domain controller. The account cannot do that
over SSH (it may only run `wspanel-dns.ps1`), but protect **the private keys
of both servers** as you would access to the domain controller. On the
servers only root can read them.
:::

## Removal

Everything can be undone without any effect on AD:

1. On **each** mirror server, open **Server → Mirror** and choose
   **Remove Windows DNS**. The server stops writing records and forgets the
   connection and the host fingerprint. Records already in the zones stay.
1. Delete the block between `# BEGIN WSPanel mirror DNS` and
   `# END WSPanel mirror DNS` from `sshd_config` and run
   `Restart-Service sshd`.
2. Delete the folder `C:\ProgramData\WSPanel`.
3. Delete the `wspanel-dns` account. Its rights on the zones and in WMI go
   with it.
4. If you do not need OpenSSH Server for anything else: Optional features →
   OpenSSH Server → Uninstall.

## Related

- [Guide: setting up a mirror](/en/high-availability/mirror-setup)
- [Mirror](/en/high-availability/mirror)
- [Windows and Hyper-V](/en/installation/hyper-v)
- [DNS](/en/network/dns)

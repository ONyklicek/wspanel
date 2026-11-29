---
description: Running WSPanel on Windows in a Debian 13 Hyper-V virtual machine, by script or by hand, including a host that is a domain controller.
---

# Windows and Hyper-V

On Windows, you run WSPanel in a **Hyper-V virtual machine** with Debian
13. It is a full Linux server with its own kernel, so everything works as
on a physical server:

- **complete separation from Windows:** a site in the virtual machine can
  reach Windows only over the network, like any other computer on the LAN,
- **enforced port rules for sites** and **disk quotas for clients**,
- **its own IP address on the LAN:** no ports shared with Windows (a
  domain controller keeps 22, 53, 88, 389, 445…) and no NAT,
- updates, backups and restore as on any server.

This is the only supported way on Windows. Docker and WSL are not
supported.

## Before you start

- **Windows Server** with the Hyper-V role, or **Windows 10/11 Pro or
  Enterprise**.
- A processor with virtualisation support, switched on in the BIOS or
  UEFI.
- Free memory and disk for the virtual machine: we recommend 4 GB of RAM,
  2 processors and 80 GB of disk, more depending on the number of sites.
  See [Requirements](/en/installation/requirements).
- A free fixed IP address on the LAN for the virtual machine (outside the
  DHCP range, or a DHCP reservation).

You create the virtual machine [with a script](#install-with-a-script) or
[by hand in Hyper-V Manager](#manual-installation-hyper-v-manager). The
result is the same.

::: warning
If the host is a **domain controller**, read
[Hyper-V on a domain controller](#hyper-v-on-a-domain-controller) first.
Installing the Hyper-V role restarts the domain controller, and the new
network setup can briefly interrupt the network.
:::

## Install with a script

The `New-WSPanelVM.ps1` script is in every release archive
(`wspanel/provision/files/windows/`) and in
[WSPanel's repository](https://github.com/ONyklicek/wspanel/tree/main/provision/files/windows).
You can run it again safely.

1. Start PowerShell **as administrator** and, in the script's folder,
   run:

   ```powershell
   .\New-WSPanelVM.ps1 -Name WSPanel -MemoryGB 4 -Cpus 2 -DiskGB 80
   ```

2. If Hyper-V was not on yet, the script switches it on and asks for a
   restart. After the restart, run the script again.
3. The script then:
   - creates an external virtual switch on the LAN network adapter (the
     Windows network drops for a few seconds),
   - downloads the Debian 13 installation image (netinst) and checks it
     against Debian's checksums,
   - creates a generation 2 virtual machine with Secure Boot, fixed
     memory, starting together with Windows and without automatic
     checkpoints,
   - warns when the virtual machine's disk would sit on the same disk as
     the Active Directory database,
   - starts the virtual machine and opens its console.
4. Continue with [installing Debian and WSPanel](#installing-debian-and-wspanel).

| Parameter | Default | Meaning |
|---|---|---|
| `-Name` | `WSPanel` | the virtual machine's name |
| `-MemoryGB` | `4` | fixed memory |
| `-Cpus` | `2` | number of processors |
| `-DiskGB` | `80` | disk size |
| `-Path` | Hyper-V's default folder | where to store the virtual machine, e.g. `D:\Hyper-V` |
| `-NetAdapter` | the adapter with the default route | the LAN network adapter (`Get-NetAdapter` lists them) |
| `-Dedicated` | | the adapter is for the virtual machine alone and the script leaves the Windows network untouched; needs `-NetAdapter` |
| `-SwitchName` | `WSPanel LAN` | the virtual switch's name |

::: tip
If the computer has two network adapters, give the second one to the
virtual machine alone: `-NetAdapter 'Ethernet 2' -Dedicated`. The Windows
network then does not change at all.
:::

::: details The script does not run because of the execution policy
By default, PowerShell does not run scripts downloaded from the internet.
Allow them for the current window only:

```powershell
Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass
Unblock-File .\New-WSPanelVM.ps1
```
:::

## Manual installation (Hyper-V Manager)

### 1. The Hyper-V role

- **Windows Server:** Server Manager → Add Roles and Features →
  **Hyper-V**. Do **not** create a virtual switch or migration in the
  wizard; you do that in the next step.
- **Windows 10/11:** Control Panel → Programs → Turn Windows features on
  or off → **Hyper-V**.

A restart follows.

### 2. The virtual switch

In Hyper-V Manager, open **Virtual Switch Manager** → New virtual network
switch → **External**:

- **Name:** `WSPanel LAN`.
- **External network:** the LAN network adapter.
- **Allow management operating system to share this network adapter:**
  - **off** when the virtual machine has a network adapter of its own
    (recommended). The Windows network does not change.
  - **on** when the computer has only one adapter. The Windows network
    drops for a few seconds and its address moves to the new
    "vEthernet (WSPanel LAN)" adapter. On a domain controller, then do the
    [check after creating the switch](#check-after-creating-the-switch).

### 3. The virtual machine

Hyper-V Manager → New → **Virtual Machine**:

| Wizard step | Setting |
|---|---|
| Name and Location | `WSPanel`; stored on a data disk (e.g. `D:\Hyper-V`), not on the disk with the AD database |
| Generation | **Generation 2** |
| Memory | 4096 MB (depending on the sites), **Use Dynamic Memory off** |
| Networking | `WSPanel LAN` |
| Virtual Hard Disk | new, 80 GB (depending on the sites) |
| Installation Options | Install from bootable image: Debian 13 netinst (`debian-13.*-amd64-netinst.iso` from debian.org) |

Then, in the virtual machine's **Settings**:

- **Security:** Enable Secure Boot, template **Microsoft UEFI Certificate
  Authority**. Debian does not boot with the "Microsoft Windows" template.
- **Processor:** 2 or more.
- **Checkpoints:** Production checkpoints, and switch **off** "Use
  automatic checkpoints".
- **Automatic Start Action:** Always start, **startup delay 30–60 s**, so
  that the host's network, AD and DNS come up first.
- **Automatic Stop Action:** **Shut down the guest operating system**, so
  that the databases stop cleanly when Windows shuts down.
- **Integration Services:** all on.

Use fixed memory because databases size themselves by how much memory
they see.

Start the virtual machine (**Start**) and open its console (**Connect**).

## Installing Debian and WSPanel

1. **Install Debian in the console:**
   - Network: a **fixed address** outside the DHCP range (or a DHCP
     reservation), the gateway, and as the DNS server the **domain
     controller's IP**, so that the virtual machine knows your internal
     zones.
   - *Domain name*: your domain, for example `company.local`. The virtual
     machine does **not** join the domain; this is only the name suffix.
   - In *Software selection*, keep only **SSH server** and **standard
     system utilities**.
2. After the installation, remove the installation image (in PowerShell on
   the host):

   ```powershell
   Get-VMDvdDrive -VMName WSPanel | Remove-VMDvdDrive
   ```

3. **Install WSPanel in the virtual machine** as on any server:

   ```sh
   curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
   ```

   For the panel's address, choose **on an internal network** if the panel
   will not be reachable from the internet. Details in
   [Installing](/en/installation/install).
4. Optionally: in DNS Manager, create an A record for the virtual machine,
   for example `wspanel.company.local`.

## Hyper-V on a domain controller

Microsoft supports this combination but recommends that a domain
controller is not also a virtual machine host. A separate Windows host is
better. When there is no other way, follow the steps below and neither AD
nor DNS is affected.

### What does not change in AD

Do **not join the virtual machine to the domain**, and do not give it the
DNS, DHCP or domain controller role. To AD it is an ordinary computer on
the network: no computer account is created for it, and the schema, Group
Policy (GPO) and replication do not change.

### Before installing

- **Restart:** installing the Hyper-V role restarts the domain controller.
  Schedule it outside working hours. If it is the only domain controller,
  sign-in and DNS on the LAN stop working during the restart.
- **Backup:** take a System State backup of the domain controller (Windows
  Server Backup → System State).
- **A second domain controller** with DNS is recommended anyway. Clients
  then do not notice restarts and outages of the first one.

### Disk

The AD database (`NTDS.dit`), SYSVOL and logs usually sit on `C:`. If the
virtual machine's disk grows and fills `C:`, **AD stops**. Therefore:

- store the virtual machine on **another disk** (e.g. `D:\Hyper-V`) and
  make it the default too: Hyper-V Settings → Virtual Hard Disks and
  Virtual Machines,
- or use a fixed-size disk, which does not grow.

To see where the AD database is:

```powershell
Get-ItemProperty HKLM:\SYSTEM\CurrentControlSet\Services\NTDS\Parameters | Select 'DSA Database file'
```

### Memory

A virtual machine's fixed memory is taken from the host. Leave the domain
controller **at least 4 GB** of free memory, otherwise AD and DNS become
slow. The virtual machines' memory together must therefore be at least
4 GB less than the host's memory.

### Network

- The safest is a **network adapter of its own for the virtual machine**,
  with "Allow management operating system to share this network adapter"
  off. The domain controller's network stays untouched.
- With a single adapter, create the switch outside working hours and then
  do the check below.
- Change nothing else on the domain controller's adapter: not the address,
  DNS, VLAN or teaming. In Hyper-V, NIC teaming on the switch's adapter is
  replaced by "Switch Embedded Teaming", which is a separate change to
  make only with a plan.

### Check after creating the switch

Only with a shared adapter, in PowerShell as administrator:

```powershell
ipconfig /all            # vEthernet (WSPanel LAN): the same fixed IP, mask, gateway and DNS as before
ipconfig /registerdns    # the domain controller registers its records again
dcdiag /test:dns /v      # the domain controller's DNS is fine
nltest /dsgetdc:company.local
```

In **DNS Manager** → the server → Properties → **Interfaces**: if "Only
the following IP addresses" is set, check that the server's IP address is
ticked. It may be missing after the move to the new adapter. Then, from
another computer on the LAN, check `nslookup company.local <domain
controller IP>`.

If anything is wrong, delete the switch (Virtual Switch Manager →
Remove). The address returns to the original adapter.

### Antivirus

Microsoft Defender on Windows Server excludes virtual machine files from
scanning by itself once the Hyper-V role is installed. Configure **any
other antivirus** as Microsoft recommends: exclude the virtual machine and
disk folders (`*.vhdx`, `*.avhdx`) and the `vmms.exe` and `vmwp.exe`
processes. Scanning the disk of a running virtual machine slows it down
and can damage it.

## A mirror in Hyper-V

Set up a second server as a mirror with
[Guide: setting up a mirror](/en/high-availability/mirror-setup). The
mirror's address is the **virtual machine's own IP address** on the LAN,
not the address of Windows.

To switch records in **Windows DNS**, enter the domain controller's IP,
port 22 and the account meant for WSPanel, for example
`wspanel-dns@company.local`, in the panel.
[Windows DNS](/en/high-availability/windows-dns) describes how to prepare
the domain controller.

## Recommendations

- **Do not use checkpoints instead of backups.** A snapshot of a running
  database is not a backup, and taking the virtual machine back to an
  older checkpoint would not match the mirror. Back up with the server
  backup and off-server copies; see [Off-site backups](/en/server/offsite-backups).
- **Size memory and processors** for your sites. A mirror needs the same
  as the primary server, because after a failover it carries all the
  traffic.

## Related

- [Requirements](/en/installation/requirements)
- [Installing](/en/installation/install)
- [Mirror](/en/high-availability/mirror)
- [Windows DNS](/en/high-availability/windows-dns)

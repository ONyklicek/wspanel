---
description: Provoz WSPanelu na Windows ve virtuálním stroji Hyper-V s Debianem 13, skriptem i ručně, včetně hostitele s řadičem domény.
---

# Windows a Hyper-V

Na Windows provozujete WSPanel ve **virtuálním stroji Hyper-V** s Debianem
13. Je to plnohodnotný linuxový server s vlastním jádrem, takže platí vše
jako na fyzickém serveru:

- **úplné oddělení od Windows:** web ve virtuálním stroji se k Windows
  dostane jen přes síť, jako kterýkoli jiný počítač v LAN,
- **vynucená pravidla portů webů** a **diskové kvóty klientů**,
- **vlastní IP adresa v LAN:** žádné sdílení portů s Windows (řadič domény
  si drží 22, 53, 88, 389, 445…) a žádný NAT,
- aktualizace, zálohy a obnova jako na každém serveru.

Na Windows je to jediná podporovaná varianta. Docker ani WSL podporované
nejsou.

## Než začnete

- **Windows Server** s rolí Hyper-V, nebo **Windows 10/11 Pro či
  Enterprise**.
- Procesor s podporou virtualizace, zapnutou v BIOSu nebo UEFI.
- Volná paměť a disk pro virtuální stroj: doporučujeme 4 GB RAM, 2
  procesory a 80 GB disku, podle počtu webů víc. Viz
  [Požadavky](/installation/requirements).
- Volná pevná IP adresa v LAN pro virtuální stroj (mimo rozsah DHCP, nebo
  rezervace v DHCP).

Virtuální stroj vytvoříte [skriptem](#instalace-skriptem), nebo
[ručně v Hyper-V Manageru](#rucni-instalace-hyper-v-manager). Výsledek je
stejný.

::: warning Pozor
Pokud je hostitelem **řadič domény**, přečtěte si nejdřív
[Hyper-V na řadiči domény](#hyper-v-na-radici-domeny). Instalace role
Hyper-V řadič domény restartuje a nové síťové nastavení může na chvíli
přerušit síť.
:::

## Instalace skriptem

Skript `New-WSPanelVM.ps1` je v archivu každého vydání
(`wspanel/provision/files/windows/`) a v
[repozitáři WSPanelu](https://github.com/ONyklicek/wspanel/tree/main/provision/files/windows).
Dá se spustit opakovaně.

1. Spusťte PowerShell **jako správce** a ve složce se skriptem zadejte:

   ```powershell
   .\New-WSPanelVM.ps1 -Name WSPanel -MemoryGB 4 -Cpus 2 -DiskGB 80
   ```

2. Pokud Hyper-V ještě nebyl zapnutý, skript ho zapne a požádá
   o restart. Po restartu spusťte skript znovu.
3. Skript pak:
   - vytvoří externí virtuální přepínač na síťové kartě do LAN (síť Windows
     při tom na pár sekund vypadne),
   - stáhne instalační obraz Debianu 13 (netinst) a ověří ho proti
     kontrolním součtům Debianu,
   - vytvoří virtuální stroj generace 2 se Secure Boot, s pevnou pamětí,
     spouštěním spolu s Windows a bez automatických checkpointů,
   - upozorní, když by disk virtuálního stroje ležel na stejném disku jako
     databáze Active Directory,
   - virtuální stroj spustí a otevře jeho konzoli.
4. Pokračujte [instalací Debianu a WSPanelu](#instalace-debianu-a-wspanelu).

| Parametr | Výchozí | Význam |
|---|---|---|
| `-Name` | `WSPanel` | název virtuálního stroje |
| `-MemoryGB` | `4` | pevná paměť |
| `-Cpus` | `2` | počet procesorů |
| `-DiskGB` | `80` | velikost disku |
| `-Path` | výchozí složka Hyper-V | kam virtuální stroj uložit, např. `D:\Hyper-V` |
| `-NetAdapter` | karta s výchozí cestou | síťová karta do LAN (seznam ukáže `Get-NetAdapter`) |
| `-Dedicated` | | karta bude jen pro virtuální stroj a síti Windows se skript nedotkne; vyžaduje `-NetAdapter` |
| `-SwitchName` | `WSPanel LAN` | název virtuálního přepínače |

::: tip Doporučení
Má-li počítač dvě síťové karty, použijte druhou jen pro virtuální stroj:
`-NetAdapter 'Ethernet 2' -Dedicated`. Síť Windows se pak nezmění vůbec.
:::

::: details Skript se nespustí kvůli zásadám spouštění
PowerShell ve výchozím stavu nespouští skripty stažené z internetu.
Povolte je jen pro aktuální okno:

```powershell
Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass
Unblock-File .\New-WSPanelVM.ps1
```
:::

## Ruční instalace (Hyper-V Manager)

### 1. Role Hyper-V

- **Windows Server:** Server Manager → Add Roles and Features →
  **Hyper-V**. Virtuální přepínač ani migraci v průvodci
  **nevytvářejte**, uděláte je v dalším kroku.
- **Windows 10/11:** Ovládací panely → Programy → Zapnout nebo vypnout
  funkce systému Windows → **Hyper-V**.

Následuje restart.

### 2. Virtuální přepínač

V Hyper-V Manageru otevřete **Virtual Switch Manager** → New virtual
network switch → **External**:

- **Name:** `WSPanel LAN`.
- **External network:** síťová karta do LAN.
- **Allow management operating system to share this network adapter:**
  - **vypnuto**, když má virtuální stroj samostatnou síťovou kartu
    (doporučeno). Síť Windows se nezmění.
  - **zapnuto**, když má počítač jen jednu kartu. Síť Windows na pár
    sekund vypadne a její adresa se přesune na nový adaptér „vEthernet
    (WSPanel LAN)“. Na řadiči domény pak proveďte
    [kontrolu po vytvoření přepínače](#kontrola-po-vytvoreni-prepinace).

### 3. Virtuální stroj

Hyper-V Manager → New → **Virtual Machine**:

| Krok průvodce | Nastavení |
|---|---|
| Name and Location | `WSPanel`; umístění na datovém disku (např. `D:\Hyper-V`), ne na disku s databází AD |
| Generation | **Generation 2** |
| Memory | 4096 MB (podle webů), **Use Dynamic Memory vypnuto** |
| Networking | `WSPanel LAN` |
| Virtual Hard Disk | nový, 80 GB (podle webů) |
| Installation Options | Install from bootable image: Debian 13 netinst (`debian-13.*-amd64-netinst.iso` z debian.org) |

Pak v **Settings** virtuálního stroje nastavte:

- **Security:** Enable Secure Boot, šablona **Microsoft UEFI Certificate
  Authority**. Se šablonou „Microsoft Windows“ Debian nenastartuje.
- **Processor:** 2 a více.
- **Checkpoints:** Production checkpoints a **vypnout** „Use automatic
  checkpoints“.
- **Automatic Start Action:** Always start, **startup delay 30–60 s**,
  aby se napřed rozběhla síť, AD a DNS hostitele.
- **Automatic Stop Action:** **Shut down the guest operating system**,
  aby se databáze při vypnutí Windows ukončily čistě.
- **Integration Services:** vše zapnuté.

Pevnou paměť nastavte proto, že databáze se řídí tím, kolik paměti vidí.

Virtuální stroj spusťte (**Start**) a otevřete jeho konzoli (**Connect**).

## Instalace Debianu a WSPanelu

1. **V konzoli nainstalujte Debian:**
   - Síť: **pevná adresa** mimo rozsah DHCP (nebo rezervace v DHCP),
     brána a jako DNS server **IP řadiče domény**, aby virtuální stroj znal
     vaše interní zóny.
   - Doména (*domain name*): vaše doména, třeba `firma.local`. Virtuální
     stroj se do domény **nepřipojuje**, jde jen o příponu jmen.
   - V kroku *Software selection* nechte jen **SSH server** a **standard
     system utilities**.
2. Po instalaci vyjměte instalační obraz (v PowerShellu na hostiteli):

   ```powershell
   Get-VMDvdDrive -VMName WSPanel | Remove-VMDvdDrive
   ```

3. **Ve virtuálním stroji nainstalujte WSPanel** jako na každém serveru:

   ```sh
   curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
   ```

   V průvodci zvolte u adresy panelu **ve vnitřní síti**, pokud panel
   nebude dostupný z internetu. Podrobnosti v [Instalaci](/installation/install).
4. Volitelně: v DNS Manageru založte pro virtuální stroj záznam A, třeba
   `wspanel.firma.local`.

## Hyper-V na řadiči domény

Microsoft tuto kombinaci podporuje, ale doporučuje, aby řadič domény
nebyl zároveň hostitelem virtuálních strojů. Lepší je samostatný Windows
hostitel. Když to jinak nejde, dodržte následující a AD ani DNS to
nenaruší.

### Co se v AD nemění

Virtuální stroj **nepřipojujte do domény** a nedávejte mu roli DNS, DHCP
ani řadiče domény. Pro AD je to obyčejný počítač v síti: nezakládá se pro
něj účet počítače, nemění se schéma, zásady skupiny (GPO) ani replikace.

### Před instalací

- **Restart:** instalace role Hyper-V řadič domény restartuje. Naplánujte
  ji mimo pracovní dobu. Je-li řadič domény jediný, nebude po dobu
  restartu v LAN fungovat přihlašování ani DNS.
- **Záloha:** udělejte zálohu stavu systému řadiče domény (Windows Server
  Backup → System State).
- **Druhý řadič domény** s DNS doporučujeme tak jako tak. Restarty
  a výpadky prvního pak klienti nepoznají.

### Disk

Databáze AD (`NTDS.dit`), SYSVOL a logy leží obvykle na `C:`. Když disk
virtuálního stroje roste a zaplní `C:`, **AD se zastaví**. Proto:

- ukládejte virtuální stroj na **jiný disk** (např. `D:\Hyper-V`)
  a nastavte ho i jako výchozí: Hyper-V Settings → Virtual Hard Disks
  a Virtual Machines,
- nebo použijte disk pevné velikosti (*fixed size*), který už neroste.

Kde je databáze AD, ukáže:

```powershell
Get-ItemProperty HKLM:\SYSTEM\CurrentControlSet\Services\NTDS\Parameters | Select 'DSA Database file'
```

### Paměť

Pevná paměť virtuálního stroje se odečte od hostitele. Řadiči domény
nechte **alespoň 4 GB** volné paměti, jinak budou AD a DNS pomalé. Součet
paměti virtuálních strojů tedy musí být alespoň o 4 GB menší než paměť
hostitele.

### Síť

- Nejbezpečnější je **samostatná síťová karta pro virtuální stroj**
  s vypnutým „Allow management operating system to share this network
  adapter“. Síť řadiče domény zůstane netknutá.
- Při jediné kartě vytvořte přepínač mimo pracovní dobu a pak proveďte
  kontrolu níže.
- Na kartě řadiče domény neměňte nic dalšího: adresu, DNS, VLAN ani
  teaming. NIC teaming na kartě přepínače nahrazuje v Hyper-V „Switch
  Embedded Teaming“, a to je samostatná změna, kterou dělejte jen
  s plánem.

### Kontrola po vytvoření přepínače

Jen při sdílené kartě, v PowerShellu jako správce:

```powershell
ipconfig /all            # vEthernet (WSPanel LAN): stejná pevná IP, maska, brána a DNS jako dřív
ipconfig /registerdns    # řadič domény znovu zaregistruje své záznamy
dcdiag /test:dns /v      # DNS řadiče domény v pořádku
nltest /dsgetdc:firma.local
```

V **DNS Manageru** → server → Properties → **Interfaces**: je-li nastaveno
„Only the following IP addresses“, zkontrolujte, že je IP adresa serveru
zaškrtnutá. Po přesunu na nový adaptér může chybět. Pak z jiného počítače
v LAN ověřte `nslookup firma.local <IP řadiče domény>`.

Kdyby něco nesedělo, přepínač smažte (Virtual Switch Manager → Remove).
Adresa se vrátí na původní kartu.

### Antivir

Microsoft Defender na Windows Serveru po instalaci role Hyper-V sám vyloučí
soubory virtuálních strojů ze skenování. **Jiný antivir** nastavte podle
doporučení Microsoftu: vyloučit složky virtuálních strojů a disků
(`*.vhdx`, `*.avhdx`) a procesy `vmms.exe` a `vmwp.exe`. Skenování disku
běžícího virtuálního stroje ho zpomaluje a může ho poškodit.

## Zrcadlo v Hyper-V

Druhý server jako zrcadlo nastavíte podle
[Návodu: nastavení zrcadla](/high-availability/mirror-setup). Adresou
zrcadla je **vlastní IP adresa virtuálního stroje** v LAN, ne adresa
Windows.

Pro přepínání záznamů ve **Windows DNS** zadáte v panelu jako server IP
řadiče domény, port 22 a účet určený pro WSPanel, například
`wspanel-dns@firma.local`. Přípravu řadiče domény popisuje
[Windows DNS](/high-availability/windows-dns).

## Doporučení

- **Checkpointy nepoužívejte místo záloh.** Snímek běžící databáze není
  záloha a návrat virtuálního stroje na starší checkpoint by nesouhlasil se
  zrcadlem. Zálohujte zálohou serveru a kopiemi mimo server, viz
  [Zálohy mimo server](/server/offsite-backups).
- **Paměť a procesory** nastavte podle webů. Zrcadlo potřebuje totéž co
  primární server, protože po převzetí ponese celý provoz.

## Související

- [Požadavky](/installation/requirements)
- [Instalace](/installation/install)
- [Zrcadlo](/high-availability/mirror)
- [Windows DNS](/high-availability/windows-dns)

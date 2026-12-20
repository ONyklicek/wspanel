---
description: Příprava řadiče domény, aby zrcadlo WSPanelu mohlo po přepnutí přepsat záznamy A ve Windows DNS – skriptem nebo ručně, bez zásahu do Active Directory.
---

# Windows DNS

Když zrcadlo nemůže použít plovoucí IP, přepíše po převzetí provozu záznamy
A webů ve **Windows DNS** na adresu nového primáru. Tato stránka popisuje,
jak k tomu připravit řadič domény. Kdy Windows DNS použít, vysvětluje
[Návod: nastavení zrcadla](/high-availability/mirror-setup#windows-dns).

Panel se připojuje přes **OpenSSH na řadiči domény** k vlastnímu účtu, který
smí spustit jen jeden skript, `wspanel-dns.ps1`. Ten mění **jen záznamy
A/AAAA**, jen ve vámi povolených zónách, a nic jiného nemaže. Záznamy CNAME
nechá být.

Řadič domény připravíte skriptem `Install-WSPanelDns.ps1`, nebo ručně podle
této stránky. Výsledek je stejný a obě cesty jsou navržené tak, aby
**nenarušily Active Directory**.

## Co se na řadiči domény změní

| Změna | Dopad na AD |
|---|---|
| Funkce Windows **OpenSSH Server** a služba `sshd` | žádný; bez restartu, port 22 jen pro oba servery |
| Uživatel **`wspanel-dns`** (jen člen Domain Users) | běžný doménový účet, jehož heslo nikdo nezná |
| Oprávnění účtu na **objektu zóny** v AD | jen vybrané zóny; ne server DNS, ne jiné zóny, ne `_msdcs` |
| Oprávnění účtu ve jmenném prostoru **WMI `root\MicrosoftDNS`** | správa DNS přes PowerShell; ne zabezpečení jmenného prostoru |
| Složka `C:\ProgramData\WSPanel` (skript, zóny, klíče) | žádný |
| Blok `Match User` v `C:\ProgramData\ssh\sshd_config` | platí jen pro účet `wspanel-dns` |

**Nemění se:** schéma AD, zásady skupiny (GPO), skupiny Domain Admins,
DnsAdmins ani jiné privilegované skupiny, nastavení serveru DNS, ostatní
zóny, replikace. Řadič domény se nerestartuje.

::: warning Pozor
- Nedávejte účet do **DnsAdmins** ani **Domain Admins**, pokud to není
  nutné (viz [Když delegace nestačí](#kdyz-delegace-nestaci)).
- Nepřidávejte oprávnění na **celý server DNS** (DNS Manager → server →
  Security). To je skoro totéž co DnsAdmins.
- Neotevírejte port 22 celé síti ani do internetu.
- Nepovolujte účtu přihlášení heslem.
:::

## Než začnete

1. Ověřte, že zóny jsou **uložené v Active Directory**: DNS Manager →
   zóna → Properties → Type: „Active Directory-Integrated“. Jen u takových
   zón jde dát práva na jednu zónu.
2. Na **každém** serveru zrcadla otevřete **Server → Zrcadlo → Windows DNS**
   a vyplňte **Windows server (DNS)**, **Port SSH** `22`, **Účet**
   `wspanel-dns@corp.example` a **Zóny**. Panel ukáže **veřejný klíč
   tohoto serveru**. Zkopírujte si klíče obou serverů.
3. Přeneste na řadič domény soubory `wspanel-dns.ps1`
   a `Install-WSPanelDns.ps1`. Najdete je v balíčku vydání WSPanelu i ve
   zdrojích na GitHubu, ve složce `provision/files/windows/`.

Příklady níže používají doménu `CORP` (`corp.example`), řadič domény `dc1`
(`192.0.2.5`) a servery zrcadla `192.0.2.10` a `192.0.2.20`.

## Příprava skriptem

Na řadiči domény v PowerShellu **jako správce domény**:

```powershell
.\Install-WSPanelDns.ps1 -Account 'CORP\wspanel-dns' -Zones corp.example `
    -AllowFrom 192.0.2.10, 192.0.2.20 `
    -PublicKey 'ssh-ed25519 AAAA… wspanel-node-…', 'ssh-ed25519 AAAA… wspanel-node-…'
```

| Parametr | Význam |
|---|---|
| `-Account` | doménový účet pro panel; skript ho založí, když neexistuje |
| `-Zones` | zóny, které smí panel měnit |
| `-AllowFrom` | adresy serverů zrcadla; jen pro ně se otevře port 22 |
| `-PublicKey` | veřejné klíče obou serverů z panelu |
| `-UseDnsAdmins` | jen když delegace práv nestačí, viz [níže](#kdyz-delegace-nestaci) |

Skript provede všechny ruční kroky níže a dá se spustit opakovaně, třeba
s novým klíčem nebo další zónou. Na konci vypíše otisk klíče hostitele.
Pokračujte [ověřením](#overeni).

## Ruční příprava

### 1. OpenSSH Server

1. Nastavení → Systém → Volitelné funkce → Přidat funkci → **OpenSSH
   Server**. Na Windows Serveru 2025 je už nainstalovaný, jen vypnutý.
   V PowerShellu totéž:

   ```powershell
   Get-WindowsCapability -Online -Name 'OpenSSH.Server*' | Add-WindowsCapability -Online
   ```

2. Službu `sshd` (OpenSSH SSH Server) nastavte na spouštění
   **Automaticky** a spusťte ji:

   ```powershell
   Set-Service sshd -StartupType Automatic; Start-Service sshd
   ```

3. Instalace vytvoří pravidlo brány firewall „OpenSSH SSH Server (sshd)“ pro
   **všechny adresy**. Omezte ho na oba servery (Windows Defender Firewall
   s pokročilým zabezpečením → Příchozí pravidla → pravidlo → Obor →
   Vzdálená IP adresa), nebo:

   ```powershell
   Set-NetFirewallRule -Name 'OpenSSH-Server-In-TCP' -RemoteAddress 192.0.2.10, 192.0.2.20
   ```

   Pokud SSH na řadič používáte i odjinud, přidejte i tu adresu.

### 2. Účet

V **Active Directory Users and Computers** → Users → New → User:

- **User logon name:** `wspanel-dns`.
- **Heslo:** dlouhé náhodné (40 znaků), nikam ho nezapisujte. Účet se
  přihlašuje jen klíčem.
- Zaškrtněte **Password never expires**, odškrtněte **User must change
  password at next logon**.
- **Member Of:** jen Domain Users, nic dalšího.
- **Description:** `WSPanel mirror: A/AAAA records over SSH (wspanel-dns.ps1 only)`.

### 3. Práva na zónu

V **DNS Manager** → Forward Lookup Zones → **`corp.example`** (ne server, ne
`_msdcs.corp.example`) → Properties → **Security** → Add → `wspanel-dns` →
**Advanced** → položka `wspanel-dns` → Edit:

- **Applies to:** This object and all descendant objects.
- **Allow:** Read, Write, Create all child objects, Delete all child objects.

Totéž opakujte pro každou další zónu, kterou má panel spravovat.

### 4. Práva ve WMI

Rutiny PowerShellu pro DNS pracují přes jmenný prostor WMI serveru DNS.

V `wmimgmt.msc` → **WMI Control (Local)** → Properties → **Security** →
Root → **MicrosoftDNS** → Security → Add → `wspanel-dns`:

- **Allow:** Execute Methods, Provider Write, Enable Account, Remote Enable.
- **Nezaškrtávejte** Full Write, Edit Security ani Read Security.
- Advanced → položka `wspanel-dns` → Applies to: **This namespace and
  subnamespaces**.

### 5. Skript, zóny a klíče

1. Vytvořte složku **`C:\ProgramData\WSPanel`** a vložte do ní:
   - `wspanel-dns.ps1` beze změny,
   - **`dns.json`** se zónami (malými písmeny):

     ```json
     { "zones": ["corp.example"], "server": "localhost" }
     ```

   - **`authorized_keys`** s veřejnými klíči obou serverů, každým na jednom
     řádku.
2. Nastavte oprávnění. OpenSSH přečte soubor s klíči, jen když ho smějí
   měnit výhradně SYSTEM a Administrators. V PowerShellu jako správce:

   ```powershell
   $d = 'C:\ProgramData\WSPanel'
   foreach ($f in $d, "$d\authorized_keys", "$d\wspanel-dns.ps1", "$d\dns.json") {
       icacls $f /inheritance:r /grant 'SYSTEM:(OI)(CI)F' /grant 'Administrators:(OI)(CI)F' /grant 'wspanel-dns:(OI)(CI)RX'
   }
   ```

::: warning Pozor
Soubor `authorized_keys` uložte jako **ANSI/ASCII bez BOM** (v Poznámkovém
bloku Uložit jako → Kódování: ANSI). S BOM nebo v UTF-16 ho `sshd` nepřečte
a přihlášení selže.
:::

### 6. Konfigurace sshd

Do **`C:\ProgramData\ssh\sshd_config`** (Poznámkový blok spuštěný jako
správce) přidejte **na úplný konec** souboru, za případný blok
`Match Group administrators`:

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

Blok platí jen pro účet `wspanel-dns`; ostatní uživatelé a správci se
přihlašují jako dřív. `ForceCommand` zajistí, že ať účet pošle cokoli,
spustí se jen `wspanel-dns.ps1`.

Zkontrolujte konfiguraci a restartujte službu:

```powershell
& 'C:\Windows\System32\OpenSSH\sshd.exe' -t     # nic nevypíše = v pořádku
Restart-Service sshd
```

### 7. Otisk klíče hostitele

Vypište otisk, který v dalším kroku porovnáte v panelu:

```powershell
& 'C:\Windows\System32\OpenSSH\ssh-keygen.exe' -l -f 'C:\ProgramData\ssh\ssh_host_ed25519_key.pub'
```

## Ověření {#overeni}

Na **každém** serveru zrcadla v **Server → Zrcadlo → Windows DNS**:

1. **Ověřit hostitele Windows:** panel ukáže otisk klíče řadiče domény.
   Musí se shodovat s výpisem z kroku 7 (nebo ze skriptu).
2. **Vyzkoušet Windows DNS:** panel přečte zóny a nic nezmění. Výsledek
   **Windows DNS odpovídá** znamená, že je vše připravené.

::: warning Pozor
Když se otisk liší, dál nepokračujte a nastavení odeberte tlačítkem
**Odebrat Windows DNS**. Někdo se možná vydává za řadič domény. Nejdřív
zjistěte, odkud odpověď přišla.
:::

## Když delegace nestačí {#kdyz-delegace-nestaci}

Když **Vyzkoušet Windows DNS** hlásí **odepřený přístup** (Access denied),
nestačí ve vaší doméně práva na zónu a WMI. Jedinou cestou je pak skupina
**DnsAdmins**: spusťte skript znovu s `-UseDnsAdmins`, nebo ručně přidejte
`wspanel-dns` do DnsAdmins (Active Directory Users and Computers → Users →
DnsAdmins → Members).

::: warning Pozor
Člen DnsAdmins umí přimět službu DNS načíst knihovnu, tedy spustit kód jako
SYSTEM na řadiči domény. Přes SSH to účet nezmůže (smí spustit jen
`wspanel-dns.ps1`), ale **soukromé klíče obou serverů** pak chraňte stejně
jako přístup k řadiči domény. Na serverech je čte jen root.
:::

## Odebrání

Vše se dá vrátit bez dopadu na AD:

1. Na **každém** serveru zrcadla otevřete **Server → Zrcadlo** a zvolte
   **Odebrat Windows DNS**. Server přestane zapisovat záznamy a zapomene
   připojení i otisk hostitele. Záznamy, které už v zónách jsou, zůstanou.
1. Z `sshd_config` smažte blok mezi `# BEGIN WSPanel mirror DNS` a
   `# END WSPanel mirror DNS` a spusťte `Restart-Service sshd`.
2. Smažte složku `C:\ProgramData\WSPanel`.
3. Smažte účet `wspanel-dns`. S ním zmizí i jeho práva na zónách a ve WMI.
4. Pokud OpenSSH Server nepotřebujete k ničemu jinému: Volitelné funkce →
   OpenSSH Server → Odinstalovat.

## Související

- [Návod: nastavení zrcadla](/high-availability/mirror-setup)
- [Zrcadlo](/high-availability/mirror)
- [Windows a Hyper-V](/installation/hyper-v)
- [DNS](/network/dns)

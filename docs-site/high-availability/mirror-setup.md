---
description: Návod krok za krokem – zrcadlo WSPanelu s Linux primárem, zrcadlem ve virtuálním stroji Hyper-V, plovoucí IP nebo Windows DNS a automatickým přepnutím.
---

# Návod: nastavení zrcadla

Tento návod postaví nejčastější sestavu vysoké dostupnosti: primár na
Linux serveru, zrcadlo ve virtuálním stroji Hyper-V na Windows Serveru,
DNS ve Windows a Active Directory a přepínání přes plovoucí IP. Jak zrcadlo
funguje a co kopíruje, popisuje stránka [Zrcadlo](/high-availability/mirror).

Příklad, ze kterého návod vychází (adresy a jména nahraďte svými):

| Role | Jméno | Adresa |
|---|---|---|
| Primár, Debian 13 | `srv1` | `192.0.2.10` |
| Windows Server: řadič domény, Windows DNS, Hyper-V | `dc1` | `192.0.2.5` |
| Zrcadlo, Debian 13 ve VM na `dc1` | `srv2` | `192.0.2.20` |
| Brána LAN | | `192.0.2.1` |
| Doména AD a zóna DNS | `corp.example` | |
| Panel primáru / zrcadla | `srv1.corp.example` / `srv2.corp.example` | vlastní adresy serverů |
| Plovoucí IP (weby) | | `192.0.2.30` |

## Než začnete

- Zóna `corp.example` je **uložená v Active Directory** (Active
  Directory-Integrated) a klienti v LAN používají jako DNS řadič domény
  (v doméně běžné, nastavuje to DHCP).
- Oba servery mají **pevné adresy**: nastavené v Debianu, nebo rezervované
  v DHCP.
- Na obou poběží **stejná verze WSPanelu** a stejné databázové enginy.
- Každý server má **vlastní doménu panelu** (`srv1.corp.example`
  a `srv2.corp.example`) s A záznamem na svou vlastní adresu.
- Plovoucí IP `192.0.2.30` je volná a leží **mimo rozsah DHCP**. Domény webů
  budou v DNS mířit na ni.

## 1. Nainstalujte primár

Na `srv1` nainstalujte WSPanel běžným postupem
([Instalace](/installation/install)), například:

```sh
curl -fsSL https://github.com/onyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- \
  --yes --panel-domain=srv1.corp.example --local-certs --db=mariadb,postgres --admin-email=admin@corp.example
```

Volba `--local-certs` je potřeba, protože interní doména nedostane
certifikát od Let's Encrypt. Panel a weby dostanou certifikát od vlastní
certifikační autority panelu. Weby, které mají jít i do internetu, dostanou
veřejný certifikát, jakmile mají veřejnou doménu.

::: tip Doporučení
Když zrcadlo ponese i poštu se schránkami, zadejte už teď na obou serverech
stejné jméno poštovního serveru, např. `--mail-host=mail.example.com`. To
jméno pak musí v DNS mířit na plovoucí IP.
:::

## 2. Vytvořte virtuální stroj pro zrcadlo

Na Windows hostiteli v PowerShellu spuštěném jako správce:

```powershell
.\New-WSPanelVM.ps1 -Name srv2 -MemoryGB 4 -Cpus 2 -DiskGB 80 -Path D:\Hyper-V
```

Skript `New-WSPanelVM.ps1` najdete v balíčku vydání WSPanelu i ve zdrojích
na GitHubu (složka `provision/files/windows/`). VM můžete vytvořit i ručně
v Hyper-V Manageru. Oba postupy a co dodržet, když je hostitelem řadič
domény (umístění disku, pevná paměť, síť), popisuje stránka
[Windows a Hyper-V](/installation/hyper-v).

::: tip Doporučení
Paměť a procesory dejte zrcadlu stejné jako primáru. Po převzetí ponese celý
provoz.
:::

## 3. Nainstalujte WSPanel do VM

1. V konzoli VM nainstalujte Debian 13 jen se „SSH server“ a „standard
   system utilities“ a s adresou `192.0.2.20`.
2. Ve VM nainstalujte WSPanel **se stejnými volbami jako primár, jen
   s vlastní doménou panelu**:

   ```sh
   curl -fsSL https://github.com/onyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- \
     --yes --panel-domain=srv2.corp.example --local-certs --db=mariadb,postgres --admin-email=admin@corp.example
   ```

3. Na zrcadle **nezakládejte žádný web**. Všechno přijde z primáru.

S `--local-certs` má každý server vlastní certifikační autoritu (po převzetí
zrcadlo používá autoritu primáru). Kořenové certifikáty **obou** serverů
proto rozdejte klientům, nejlépe zásadou skupiny (GPO → Důvěryhodné
kořenové certifikační autority).

## 4. Spárujte servery

1. V panelu **primáru** (`https://srv1.corp.example`) otevřete
   **Server → Zrcadlo** a zvolte **Nastavit jako primár**:
   - **Adresa tohoto serveru (jak ho uvidí zrcadlo):** `192.0.2.10`,
   - **Adresa zrcadla (odkud se bude připojovat):** `192.0.2.20`,
   - **Plovoucí IP (nepovinné):** `192.0.2.30`, volná adresa v LAN mimo
     rozsah DHCP (viz [krok 6](#plovouci-ip)).

   Panel ukáže **párovací kód**. Platí hodinu a jen jednou; nový získáte
   tlačítkem **Nový párovací kód**.
2. V panelu **zrcadla** (`https://srv2.corp.example`) otevřete
   **Server → Zrcadlo** a zvolte **Připojit jako zrcadlo**:
   - **Adresa primáru:** `192.0.2.10`,
   - **Párovací kód:** kód z primáru,
   - **Adresa tohoto serveru (jak ho uvidí primár):** `192.0.2.20`.

   Plovoucí IP zrcadlo převezme z primáru samo. **Rozhraní pro plovoucí IP**
   vyberte jen tehdy, když má server v té síti víc rozhraní.
3. Počkejte na první synchronizaci. Na zrcadle musí být v tabulce **Kopie**
   všechny vrstvy **v pořádku**. Jak dlouho to trvá, závisí na velikosti
   webů a databází.

::: info Poznámka
U VM v Hyper-V je adresou zrcadla **vlastní IP virtuálního stroje** v LAN,
nikoli adresa Windows hostitele.
:::

## 5. Nastavte svědky a automatické přepnutí

Po spárování má stránka **Server → Zrcadlo** nahoře další tlačítka:
**Nastavení**, **Plovoucí IP** a **Windows DNS**. Přehled je v [Kde se co
nastavuje](/high-availability/mirror#kde-se-co-nastavuje).

Na **obou** serverech otevřete **Server → Zrcadlo → Nastavení**:

| Pole | Hodnota | Proč |
|---|---|---|
| **Svědci** | `192.0.2.1` (ping na bránu) a `192.0.2.5:53` (DNS řadiče domény přes TCP) | Zrcadlo se samo povýší jen tehdy, když primár neodpovídá a většina svědků ano. Odříznuté zrcadlo se tak nikdy nepovýší. |
| **Automatické přepnutí** | zapnuto | bez něj povyšujete ručně |
| **Přepnout po (s)** | `60` | jak dlouho musí primár mlčet |

::: warning Pozor
Automatické přepnutí a jeho doba musí být na obou serverech stejné. Rozdíl
ukáže sekce **Nastavení obou serverů**.
:::

## 6. Nastavte plovoucí IP {#plovouci-ip}

1. Pokud jste plovoucí IP zadali při párování (krok 4), je nastavená na obou
   serverech a tento bod přeskočte. Jinak na **obou** serverech otevřete
   **Server → Zrcadlo → Plovoucí IP**:
   - **Adresa:** `192.0.2.30`,
   - **Síťové rozhraní tohoto serveru:** **podle adresy (rozhraní, v jehož
     síti je)**.

   Bez panelu to jde i z příkazové řádky, na každém serveru:
   `sudo panel-agent -mirror-vip 192.0.2.30`.
2. Zkontrolujte sekci **Přepnutí** na stránce **Server → Zrcadlo**: na primáru je adresa **drží tento
   server**, na zrcadle **drží druhý server**.
3. Ve Windows DNS jednou ručně nasměrujte domény webů na plovoucí IP, např.
   záznam A `intranet.corp.example → 192.0.2.30`.
4. Pokud mají být weby dostupné z internetu, nastavte na routeru
   přesměrování portů 80 a 443 na `192.0.2.30`.

S plovoucí IP se při přepnutí v DNS nic nemění. Krok 7 přeskočte.

## 7. Alternativa: Windows DNS místo plovoucí IP {#windows-dns}

Tento krok potřebujete jen tehdy, když plovoucí IP použít nejde (servery
jsou v různých sítích). Aktivní server pak drží A záznamy svých webů v zóně
`corp.example` na své vlastní adrese: na `192.0.2.10`, po převzetí na
`192.0.2.20`. Klienti v LAN chodí na nový primár do uplynutí TTL (60 s).

::: info Poznámka
Je-li plovoucí IP nastavená, panel do Windows DNS zapisuje ji, takže se
záznamy při přepnutí nemění.
:::

1. Na **každém** serveru otevřete **Server → Zrcadlo → Windows DNS** a vyplňte:
   - **Windows server (DNS):** `192.0.2.5`, **Port SSH:** `22`,
   - **Účet:** `wspanel-dns@corp.example`,
   - **Zóny:** `corp.example`,
   - **Další jména, která následují aktivní server:** jen jména, která mají
     přecházet s aktivním serverem (domény panelů sem nepatří, každý má
     svou adresu).

   Panel ukáže **veřejný klíč tohoto serveru**. Zkopírujte si klíče obou
   serverů.
2. Připravte řadič domény podle stránky [Windows DNS](/high-availability/windows-dns).
   Nejrychleji skriptem, na `dc1` jako správce domény:

   ```powershell
   .\Install-WSPanelDns.ps1 -Account 'CORP\wspanel-dns' -Zones corp.example `
       -AllowFrom 192.0.2.10, 192.0.2.20 `
       -PublicKey 'ssh-ed25519 AAAA… wspanel-node-…', 'ssh-ed25519 AAAA… wspanel-node-…'
   ```

   Skript zapne OpenSSH Server jen pro oba servery, založí účet s přihlášením
   jen klíčem, dá mu práva jen na vybranou zónu a dovolí mu spustit jediný
   skript, který mění jen záznamy A/AAAA. Na konci vypíše otisk klíče
   hostitele.
3. Na každém serveru zvolte **Ověřit hostitele Windows** (porovnejte otisk
   s výpisem skriptu) a pak **Vyzkoušet Windows DNS**.

VM v Hyper-V je pro řadič domény obyčejný stroj v síti a k Windows DNS se
připojuje přes OpenSSH stejně jako primár.

## 8. Nastavte notifikace

Panel zrcadla má až do povýšení vlastní databázi. **Notifikace** (e-mail,
Slack, ntfy…) proto nastavte na **obou** serverech
([Notifikace](/server/notifications)). Hlášení „Primár neodpovídá“ a chyby
kopií posílá zrcadlo.

## 9. Vyzkoušejte to

### Plánované přepnutí

1. V panelu primáru zvolte **Server → Zrcadlo → Plánované přepnutí**. Zrcadlo
   převezme provoz bez ztráty dat a `srv1` se stane jeho zrcadlem.
2. Ověřte weby z počítače v LAN:
   - s plovoucí IP běží dál na `192.0.2.30` a na `srv2` ukazuje
     **Server → Zrcadlo → Přepnutí** stav **drží tento server**,
   - s Windows DNS vrátí `nslookup intranet.corp.example` adresu `192.0.2.20`.
3. Stejným tlačítkem v panelu `srv2` přepněte zpět.

### Výpadek

Zkoušku dělejte v klidné době.

1. Vypněte `srv1`. Zrcadlo se po 60 sekundách samo povýší, převezme
   plovoucí IP (nebo přepne DNS) a spustí weby.
2. Zapněte `srv1`. Sám se odstaví, protože se dozví o novějším povýšení.
3. V jeho panelu zvolte **Připojit zpět jako zrcadlo**.
4. Až se dosynchronizuje (vrstvy v **Kopie** jsou **v pořádku**), přepněte
   plánovaně zpět.

## Provoz

- **Aktualizace:** nejdřív zrcadlo, pak primár. Panel upozorní, když se
  verze liší; do té doby automatické přepnutí neproběhne.
- **Zálohy** běží dál na aktivním serveru (záloha serveru, kopie mimo
  server). Zrcadlo zálohy nenahrazuje: smazaná data smaže i na zrcadle.
- **Checkpointy Hyper-V** nepoužívejte místo záloh. Vrácení VM na starší
  checkpoint by se zrcadlem nesouhlasilo (povýšení, replikace).
- **Řadič domény jako jediný bod selhání:** když vypadne `dc1`, nefunguje
  DNS v LAN ani zrcadlo ve VM. Primár běží dál, ale klienti ho bez DNS
  nenajdou. Řešením je druhý řadič domény s DNS, který je v AD doporučený
  tak jako tak. Zóna v AD se replikuje, takže Windows DNS může pak mířit na
  kterýkoli z nich.
- **Kód webů na řadiči domény:** VM v Hyper-V je od Windows izolovaná
  (vlastní jádro, k řadiči domény jen po síti). Lepší je ale samostatný
  Windows hostitel pro VM, zvlášť když weby nejsou vaše.

## Řešení problémů

| Příznak | Co zkontrolovat |
|---|---|
| Vrstva v **Kopie** hlásí chybu | spojení mezi servery na portu 7443, volné místo na zrcadle; u souborů a pošty, zda na primáru nechybí data (zrcadlo pak synchronizaci záměrně zastaví) |
| Plovoucí IP nejde uložit | adresu drží jiné zařízení v LAN; zvolte jinou, mimo rozsah DHCP |
| Zrcadlo se při výpadku nepovýšilo | jsou nastavení **Svědci** a odpovídají? Mají oba servery stejnou verzi WSPanelu? Neplní se zrovna replika? |
| **Vyzkoušet Windows DNS** hlásí odepřený přístup | viz [Když delegace nestačí](/high-availability/windows-dns#kdyz-delegace-nestaci) |
| Panel zrcadla nejde otevřít | na zrcadle `sudo panel-agent -mirror-status`, povýšení `sudo panel-agent -mirror-promote` |

## Související

- [Zrcadlo](/high-availability/mirror)
- [Windows DNS](/high-availability/windows-dns)
- [Windows a Hyper-V](/installation/hyper-v)
- [Notifikace](/server/notifications)

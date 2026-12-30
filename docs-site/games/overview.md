---
description: Herní servery ve WSPanelu – Minecraft, Factorio a Counter-Strike 2 nativně na vašem serveru, s konzolí, hráči, zálohami a limity paměti.
---

# Herní servery

WSPanel spustí na stejném serveru jako weby i herní servery: Minecraft Java,
Factorio a Counter-Strike 2. Každý běží nativně jako vlastní systémová služba
s pevným limitem paměti a procesoru, s konzolí, správou hráčů a nočními
zálohami přímo v panelu.

::: info Volitelný modul
Herní servery zapnete při instalaci volbou `--games=yes`, nebo později
v **Server → Moduly**. Dokud modul nezapnete, na server se nic neinstaluje.
Java a samotný server hry se stáhnou až s prvním herním serverem.
:::

## Podporované hry

| Hra | Varianty | Výchozí port |
|---|---|---|
| Minecraft Java | **Paper** (pluginy, lepší výkon), **Vanilla** (oficiální server), **Fabric**, **Forge** a **NeoForge** (módy, modpacky); s balíčkem z katalogu i **Folia** (vícevláknový server pro velké světy) | 25565/tcp |
| Factorio | stabilní vydání (jen procesory x86-64) | 34197/udp |
| Counter-Strike 2 | balíček z Katalogu WSPanelu; stahuje se ze Steamu, jen x86-64, asi 60 GB na disku, nejméně 4 GB paměti | 28015/udp |

Které hry a varianty jdou spustit, určují **herní balíčky** v
**Server → Herní balíčky**. Minecraft a Factorio jsou vestavěné, Folia
a Counter-Strike 2 se instalují z podepsaného Katalogu WSPanelu a další hru
nebo variantu můžete přidat vlastním balíčkem. Postup popisuje stránka
[Herní balíčky](/games/packages).

## Založení serveru

1. Otevřete **Hosting → Herní servery → Nový server**.
2. Vyplňte název a zvolte **Hru**, **Variantu** a **Verzi**.
3. Nechte prázdný **Port** (panel vezme výchozí port hry, nebo další volný),
   nebo zadejte vlastní.
4. Nastavte **Paměť (MB)** a **Procesor** (v procentech jednoho jádra,
   0 = bez omezení, 200 = dvě jádra).
5. U Minecraftu odsouhlaste licenční podmínky (EULA). Bez souhlasu se server
   nespustí.
6. Potvrďte. Instalace běží na pozadí a panel mezitím normálně funguje.

Minecraft si napoprvé vygeneruje svět, což trvá minutu až dvě. Hráči se
připojují na adresu, kterou ukazuje stránka serveru: doména panelu a port.
Výchozí port Minecraftu se v adrese nepíše.

### Verze a stahování

- Seznam verzí přichází přímo od vydavatele hry (PaperMC, Mojang, Wube,
  Steam).
- Minecraft starší než 1.20.5 v nabídce není: potřebuje Javu 17, kterou
  Debian 13 nemá. Javu 21 nebo 25 (podle verze hry) panel doinstaluje sám.
- Každé stažení se ověřuje otiskem, který zveřejnil vydavatel. Soubor
  s jiným otiskem panel odmítne.
- **Fabric, Forge a NeoForge** se instalují svým oficiálním instalátorem:
  Fabric s nejnovějším stabilním loaderem, Forge s doporučeným sestavením
  pro danou verzi Minecraftu (jinak nejnovějším), NeoForge s nejnovějším
  stabilním sestavením. Instalátor stahuje knihovny, trvá to pár minut.
- **Counter-Strike 2** má jedinou verzi, „nejnovější“. Instalace stáhne
  aktuální build ze Steamu (kolem 60 GB, podle připojení i desítky minut).
  Na stránce serveru pak uvidíte číslo buildu.

::: tip Doporučení: Create
Create 6 je jen pro NeoForge s Minecraftem 1.21.1. Založte server ve variantě
NeoForge s verzí 1.21.1 a Create nainstalujte v záložce **Módy**, nebo rovnou
jako modpack z Modrinthu.
:::

### Porty

Port se při založení otevře ve firewallu a při smazání serveru se zase
zavře. Pravidlo, které jste pro ten port měli už předtím, panel nechá být.

Herní servery používají porty 20000 až 40000, kromě 27000–27999 (vyhrazeno
pro RCON) a portů známých služeb. Proto Counter-Strike 2 začíná na portu
28015 místo obvyklého 27015.

### Další porty pro pluginy a módy

Některé pluginy a módy otevírají vlastní port: webová mapa (BlueMap,
Dynmap), hlasový chat (Simple Voice Chat) nebo server resource packu. Herní
server smí otevřít jen porty, které má povolené, jinak plugin v logu ohlásí
`Operation not permitted`. Samotné pravidlo ve firewallu nestačí.

1. Na stránce serveru klikněte na **Další porty**.
2. Přidejte port a protokol, které má plugin v nastavení (webové mapy
   používají TCP, hlasový chat obvykle UDP).
3. Nechte zapnuté **Běžící server hned restartovat** a potvrďte.

Panel port povolí serveru a otevře ho ve firewallu. Když ho odeberete nebo
server smažete, zase ho zavře; vaše vlastní pravidlo pro ten port nechá být.

Když systém nějakému pluginu port odmítne, panel to pozná z logu a na stránce
serveru nabídne **Povolit a restartovat**. Port i protokol odhaduje z textu
chyby, před potvrzením je proto zkontrolujte.

Administrátor může povolit port od 1025 výš kromě portů panelu a známých
služeb, klient jen z rozsahu herních portů. Jeden server může mít nejvýš 20
dalších portů.

### Paměť a procesor

U Minecraftu je **Paměť** velikost haldy Javy. Na pár hráčů stačí 2048 MB,
s pluginy a více hráči počítejte se 4096 MB a víc. Proces dostane navíc
rezervu pro samotnou Javu.

**Weby mají přednost.** Herní servery dostanou jen RAM, kterou nechají weby,
databáze a panel:

- Výchozí rezerva pro weby je čtvrtina RAM, nejméně 1,5 GB. Na serveru
  s 8 GB RAM tak zbývá hrám zhruba 6 GB.
- Jeden herní server smí mít celý tento rozpočet, spustí se ale jen tehdy,
  když se vejde vedle serverů, které už běží. Jinak panel vypíše, které
  servery běží a kolik zabírají, a jeden z nich je potřeba zastavit.
- Server, který se po instalaci nevejde, se nainstaluje, ale nespustí.
- Když se hrám paměť přesto nedostává, jádro zastaví hru, ne web. Server,
  který spadne pro nedostatek paměti, se znovu spustí s prodlevou, která
  roste až na 5 minut.

Rozdělení výkonu nastavíte v **Herní servery → Zdroje** (jen správce):

| Volba | Význam |
|---|---|
| **Rezerva RAM pro weby** | **Automaticky** (čtvrtina RAM, aspoň 1,5 GB), nebo **Vlastní** počet GB |
| **Přednost u procesoru a disku** | **Weby mají přednost** (hry dostanou výkon, který weby zrovna nepotřebují, doporučeno), **Vyrovnané**, **Hry mají přednost** |
| **Strop CPU pro všechny hry (jádra)** | kolik jader smějí hry dohromady použít, 0 = bez stropu |

Změny platí hned, i pro běžící servery.

## Stránka serveru

Seznam serverů ukazuje u každého živě, jestli běží, kolik hráčů je online
(a kdo) a kolik paměti bere. Spustit, zastavit a restartovat jde přímo
z řádku.

### Stav

Stav se obnovuje sám: běží (a jak dlouho), spouští se, zastavuje se,
zastaveno, spadl. Minecraft a Factorio jsou „spouští se“, dokud nenačtou svět
a neodpoví jejich konzole.

Dále uvidíte hráče online se jmény, zatížení procesoru (100 % = jedno jádro),
paměť proti nastavenému limitu, adresu pro hráče s tlačítkem pro zkopírování
a počet automatických restartů po pádu. Tlačítka **Spustit**, **Zastavit**
a **Restartovat**; zastavený server zůstane zastavený i po restartu celého
serveru.

### Konzole

**Konzole** ukazuje log serveru živě a v něm odeslané příkazy s odpověďmi.
Příkazy hry panel posílá přes RCON, například:

- Minecraft: `list`, `say Ahoj`, `op Jméno`, `whitelist add Jméno`,
- Factorio: `/players`, `/promote Jméno`.

Časté příkazy jsou připravené pod polem, šipkami ↑ ↓ se vrátíte k odeslaným.
Varování jsou žlutě, chyby červeně, příchody a odchody hráčů zeleně.

### Nastavení hry

- **Minecraft:** formulář nad `server.properties` po skupinách (hra, hráči
  a přístup, svět, výkon a síť, resource pack) s rozsahy hodnot. Volby,
  které panel nezná (novější verze), upravíte jako text. **Uložit
  a restartovat** změny rovnou uplatní. PvP, spawnování příšer a podobné
  volby jsou od verze 1.21.9 herní pravidla: v konzoli např.
  `gamerule pvp false`.
- **Factorio:** formulář nad `server-settings.json`: název, popis, štítky,
  počet hráčů, viditelnost (veřejný seznam, LAN), ověřování hráčů, kdo smí
  příkazy, pozastavení, automatické ukládání a další. Účet factorio.com
  (jméno a token) a heslo ke hře se jen zadávají, panel je nikdy nezobrazí.
- **Counter-Strike 2:** mapa, počet hráčů, heslo a Steam token (GSLT). Bez
  tokenu server není ve veřejném seznamu. Vlastní `server.cfg` a složka
  `addons/` (Metamod, pluginy) jsou v datech serveru a patří do záloh.

Port a RCON spravuje panel, ostatní nastavení hry zůstává na vás. Název,
paměť a procesor změníte tlačítkem **Upravit**; běžící server se kvůli nim
restartuje.

### Hráči

U Minecraftu spravujete v záložce **Hráči** whitelist (zapnout, přidat,
odebrat), operátory, bany hráčů i IP adres a vyhození. Změny jdou do konzole
běžícího serveru a platí hned; seznamy jsou vidět i u zastaveného serveru.

### Pluginy a módy

Záložka **Pluginy a módy** hledá v oficiálních katalozích a instaluje jedním
tlačítkem, i s povinnými závislostmi.

| Varianta | Odkud | Kam |
|---|---|---|
| Paper | **Modrinth** a **Hangar** (PaperMC), jen verze pro Minecraft serveru | pluginy |
| Folia | jen Modrinth a jen pluginy, které Folii podporují | pluginy |
| Fabric, Forge, NeoForge | Modrinth, módy pro daný loader a verzi | módy; hráči potřebují stejné módy u sebe |
| Factorio | mod portál mods.factorio.com, potřebuje účet factorio.com v nastavení serveru | módy |

- Soubor se stahuje jen z úložiště katalogu a ověřuje otiskem, který katalog
  zveřejňuje. Plugin, který katalog jen odkazuje jinam, panel neinstaluje;
  nahrát ho jde ručně v **Soubory**.
- **Zkontrolovat aktualizace** najde novější verze. Přednost má stabilní
  verze před vývojovou.
- Pluginy se načtou po restartu (tlačítko **Restartovat teď**). Factorio
  nový mód při startu zapne samo.

**Modpack z Modrinthu** (Fabric, Forge, NeoForge) nainstaluje celý balík
módů i s jejich nastavením. Nabízí jen packy pro loader a verzi serveru.
Každý soubor packu se stahuje jen z povolených úložišť a ověřuje otiskem.
Server se na dobu instalace zastaví a pak zase spustí. Nová verze nebo jiný
pack odebere, co přinesl předchozí; svět a ručně nahrané módy zůstanou.

### Databáze

Herní server může používat databázi MariaDB (LuckPerms, CoreProtect,
obchod…) a sdílet ji s webem stejného vlastníka:

1. V záložce **Databáze** zvolte **Připojit databázi** (databázi webu),
   nebo **Nová databáze** (počítá se do balíčku klienta).
2. Volitelně **Sdílet s webem**: web dostane do `.env` vlastní přihlášení
   pod zvolenou předponou (výchozí `GAME_DB_HOST`, `GAME_DB_PORT`,
   `GAME_DB_DATABASE`, `GAME_DB_USERNAME`, `GAME_DB_PASSWORD`). Jeho vlastní
   `DB_*` zůstanou.
3. Přihlášení pro herní server zadejte do nastavení pluginu.

Herní server i web mají každý vlastní přihlášení jen k té jedné databázi.
Databázi na vyhrazeném serveru webu sdílet nejde. Se smazáním herního
serveru, webu nebo databáze zmizí i jejich přihlášení.

### Soubory a SFTP

- **Soubory:** správce souborů nad složkou serveru, stejně jako u webů:
  úpravy konfigurací (`server.properties`, `bukkit.yml`, nastavení pluginů),
  nahrávání, stahování a rozbalování archivů. Změny platí po restartu
  serveru.
- **SFTP** (tlačítko v záhlaví): přenos souborů do složky serveru jako jeho
  uživatel, jen SFTP, nikdy shell. Přihlásit se jde klíčem (bezpečnější)
  a/nebo heslem; vygenerované heslo se ukáže jen jednou. Příkaz
  pro přihlášení ukáže stránka, například:

  ```sh
  sftp -P 22 wsg_12@example.com
  ```

  Změna přístupu ukončí otevřené SFTP relace, běžící hru ne.

### Zálohy

- Data serveru (svět, nastavení, pluginy či módy) se zálohují každou noc
  mezi 4. a 5. hodinou a kdykoli tlačítkem **Zálohovat teď**.
- Běžící Minecraft před zálohou uloží svět a po dobu zálohy neukládá.
- **Folia** se také zálohuje za běhu a hráči zůstanou připojení. Sama příkaz
  k uložení světa nemá, panel jí proto přidá malý plugin `WSPanelSave.jar`,
  který před zálohou uloží svět i hráče. Načte se při startu serveru: Folii
  založenou před touto verzí panelu jednou restartujte. Potřebuje Minecraft
  1.21 nebo novější. Když svět uložit nejde, panel u zálohy napíše, že v ní
  může chybět posledních několik minut hry.
- Volba **Při záloze server zastavit** (tlačítko **Upravit**) server před
  každou zálohou, i tou noční, zastaví a hned po zabalení dat zase spustí. Je
  u všech her, ve výchozím stavu je vypnutá a obvykle není potřeba.
- Na serveru se uchovává posledních 10 záloh. Se zapnutými
  [zálohami mimo server](/server/offsite-backups) se každá záloha zkopíruje
  i tam; kopii, která zůstala jen mimo server, vrátí tlačítko **Stáhnout
  zpět**.

::: warning Pozor
Obnova ze zálohy přepíše současná data serveru. Server se na chvíli zastaví,
současná data se odloží stranou a smažou se až po úspěšném rozbalení zálohy.
:::

### Aktualizace

Tlačítko **Aktualizovat**:

- **Paper** stáhne nejnovější sestavení zvolené verze, nebo novější verzi.
- **Factorio** se aktualizuje na nejnovější stabilní vydání, mapa zůstane.
- **Counter-Strike 2** stáhne ze Steamu jen změněné soubory.

::: warning Pozor
Svět převedený na novější verzi Minecraftu už na starší vrátit nejde.
Před aktualizací vždy zálohujte.
:::

## Bezpečnost

- Každý server běží jako vlastní systémový uživatel (`wsg_<id>`) v omezené
  službě: zapisovat smí jen do své složky, otevřít jen svůj port, má pevný
  limit paměti (a procesoru, je-li nastavený).
- RCON poslouchá jen lokálně a připojit se k němu smí jen panel. Pokus
  kohokoli jiného, například uživatele webu na stejném serveru, firewall
  odmítne. Heslo RCON panel nikdy neukazuje.
- Server hry pochází jen od jeho vydavatele a ověřuje se otiskem.

## Klienti

Se zapnutým modulem [Klienti a balíčky](/clients/overview) může herní server
patřit klientovi. Klient pak vidí a ovládá jen své servery. Balíček
v **Hosting → Klienti → Balíčky** omezuje počet herních serverů, jejich
celkovou paměť a procesor na server. S limitem procesoru má klientův server
vždy kvótu. U klienta platí i limit SSH/SFTP z jeho balíčku.

## Obnova na nový server

Záloha celého serveru ([Úložiště záloh](/server/offsite-backups)) nese
nastavení herních serverů, jejich data jsou ve vlastních zálohách. Obnova
na novém serveru (`install --restore`) postaví každý herní server znovu:

1. doinstaluje Javu nebo SteamCMD a stáhne stejnou verzi hry,
2. nahraje nejnovější zálohu jeho dat,
3. otevře port ve firewallu a server spustí, pokud běžel i na starém serveru.

Zálohy dat se berou z úložiště mimo server, nebo z kopie lokálních záloh
starého serveru (složky `wspanel` a `wspanel-games` vedle sebe ve složce
předané v `--backups`). Server bez zálohy dat začne s novým světem; zpráva
o obnově to uvede.

::: info Poznámka
Hra z vlastního balíčku musí být na novém serveru nainstalovaná dřív, než
obnovu spustíte. Jinak obnova napíše, který balíček chybí.
:::

## Co zatím neumí

- Terraria, Valheim a další hry nejsou vestavěné ani v katalogu. Hru, jejíž
  dedikovaný server je na Steamu s anonymním přihlášením, ale můžete přidat
  [vlastním balíčkem](/games/packages).
- Quilt pro Minecraft.
- Server z vlastního souboru nebo adresy (vlastní JAR). Soubory serveru ale
  můžete po instalaci změnit přes **Soubory** nebo SFTP.

## Související

- [Herní balíčky](/games/packages)
- [Klienti a balíčky](/clients/overview)
- [Úložiště záloh](/server/offsite-backups)
- [Systém, balíčky a moduly](/server/system)

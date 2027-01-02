---
description: Kopie záloh mimo server (S3, R2, B2, Wasabi, MinIO, FTP, SMB/NAS) nebo na další místní disk, noční šifrovaná záloha serveru a obnova celého serveru po havárii.
---

# Úložiště záloh

Zálohy na serveru neochrání před ztrátou serveru nebo disku. Když nastavíte úložiště mimo server, každá nová záloha webu i databáze se tam hned nahraje, podepsaná, aby ji nikdo nemohl podvrhnout. Spolu s noční zálohou serveru z nich pak jedním příkazem postavíte celý server znovu.

Stránku najdete v **Server → Úložiště záloh**. Nastavit ji může jen správce serveru.

## Než začnete

Připravte si úložiště nebo účet určený **jen pro zálohy**. Zálohy obsahují `.env` a data webů, tedy i hesla k databázím.

::: tip Doporučení
Použijte soukromý bucket s klíčem, který smí jen do něj. Pokud to úložiště umí, zapněte šifrování a verzování na jeho straně: verzování ochrání zálohy i před smazáním nebo přepsáním.
:::

## Nastavení úložiště

1. Otevřete **Server → Úložiště záloh** a zvolte **Nastavit úložiště** (později **Upravit úložiště**).
2. Zapněte **Kopírovat nové zálohy do úložiště**.
3. Zvolte **Typ úložiště** a vyplňte jeho údaje (viz níže).
4. Volitelně zadejte **Složka**: hodí se, když jedno úložiště sdílí víc serverů.
5. Nastavte **Uchovávat kopie (dní)**.
6. Zvolte **Otestovat a uložit**.

Panel nejdřív zkusí do úložiště zapsat, přečíst a smazat zkušební soubor. Uloží se jen funkční nastavení.

### S3 a kompatibilní úložiště

Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, MinIO, Hetzner Object Storage a další.

| Pole | Význam |
|---|---|
| **Poskytovatel** | předvyplní adresu a region; upravte je podle svého účtu |
| **Adresa (endpoint)** | např. `https://s3.eu-central-1.amazonaws.com` |
| **Region** | např. `eu-central-1`, u R2 `auto` |
| **Bucket** | název bucketu |
| **Adresovat bucket v cestě (path-style)** | zapnuto pro většinu S3 kompatibilních úložišť, u Amazonu S3 vypnuto |
| **Access key**, **Secret key** | přístupový klíč k bucketu |

### FTP a FTPS

| Pole | Význam |
|---|---|
| **Server**, **Port** | adresa serveru; prázdný port = výchozí |
| **Šifrování** | FTPS s explicitním TLS (port 21), FTPS s implicitním TLS (port 990), nebo bez šifrování |
| **Otisk certifikátu (SHA-256)** | jen pro NAS s vlastním certifikátem |
| **Uživatel**, **Heslo** | přihlašovací údaje |

NAS s vlastním (self-signed) certifikátem: při testu panel ukáže otisk certifikátu. Ověřte ho (například v administraci NASu) a vložte do pole **Otisk certifikátu (SHA-256)**. Panel pak bude věřit právě tomuto certifikátu.

::: warning Pozor
**Bez šifrování** pošle heslo i zálohy (včetně `.env` webů) sítí čitelně. Volte ho jen pro důvěryhodnou vnitřní síť.
:::

### SMB (NAS, Windows, Hetzner Storage Box)

| Pole | Význam |
|---|---|
| **Server** | např. `nas.example.com` nebo `192.168.1.10` |
| **Sdílená složka** | název sdílené složky |
| **Uživatel**, **Heslo** | účet s právem zápisu |
| **Doména / pracovní skupina** | nepovinné, např. `WORKGROUP` |
| **Vyžadovat šifrování SMB3** | doporučeno; vypněte jen pro starší NAS bez podpory šifrování |

Sdílenou složku nemusíte znát předem: vyplňte server, uživatele a heslo a zvolte **Najít sdílené složky**. Pak se klikáním zanořujete do podsložek (**↑ o úroveň výš** vrací zpět) a u každé složky uvidíte, zda do ní účet smí zapisovat.

### Místní disk

Další disk tohoto serveru. Hodí se, když nemáte NAS ani vzdálené úložiště, nebo pro rychlou obnovu velkých záloh.

::: warning Pozor
Místní disk ochrání před selháním systémového disku a před nechtěným smazáním. **Neochrání** před ztrátou, krádeží, požárem ani napadením celého serveru. Důležitá data mějte i mimo něj.
:::

Disk musí být naformátovaný (ext4, XFS nebo Btrfs) a připojený k systému, například do `/mnt/data` záznamem v `/etc/fstab` s volbou `nofail`.

1. Zvolte typ **Místní disk** a pak **Procházet disky**. Panel nabídne připojené datové disky a volné místo na nich.
2. Vyberte disk a klikáním se zanořte do složky. Novou složku připište na konec cesty, například `/mnt/data/zalohy`, vytvoří se.

- Složka na systémovém disku ani složka připojená k webu se nepřijme. Složku se zálohami naopak nejde připojit k webu.
- Složka i složky nad ní musí patřit uživateli root a nikdo jiný do nich nesmí zapisovat. Kopie čte jen root.
- **Když disk není připojený, kopie skončí chybou.** Na systémový disk se nic neuloží.
- Místo na disku hlídejte: zálohy se mažou podle **Uchovávat kopie (dní)**, ne podle volného místa.

### Uložená hesla

Hesla a klíče k úložišti zná jen server, panel je zpět nedostane a do auditu se nezapisují. Při úpravě nechte pole hesla prázdné a heslo zůstane, ale jen pokud neměníte server, port, účet, šifrování, otisk ani sdílenou složku. Jinak heslo zadejte znovu.

## Druhé úložiště

Zálohy můžou jít do dvou úložišť najednou: na další disk serveru, odkud je obnova rychlá, a mimo server, kde přežijí i jeho ztrátu. Tlačítko **Přidat druhé úložiště** se objeví, když máte nastavené první.

- Jedno úložiště je vždy místní disk a druhé mimo server. Dvě vzdálená úložiště najednou nastavit nejdou.
- Každé má vlastní **Uchovávat kopie (dní)**. Na místním disku můžete nechávat kopie třeba týden a mimo server tři měsíce.
- Když jedno úložiště selže, kopie do druhého se nahraje a panel chybu ohlásí.

## Jak kopie fungují

- Každá nová záloha webu i databáze, ruční i plánovaná, se hned nahraje do úložiště.
- Kopie leží v `<složka>/sites/<doména>/…` a `<složka>/db/<engine>/<databáze>/…`.
- Kopie starší než nastavený počet dní se mažou; nejnovější kopie zůstává vždy.
- Zálohy pořízené těsně před obnovou se nenahrávají.
- Když nahrání selže, místní záloha zůstává a plánovaná záloha skončí chybou, aby to bylo vidět.

Starší zálohu nahrajete nebo zálohu z úložiště stáhnete zpět na záložce **Zálohy** u webu, viz [Zálohy a obnova](/sites/backups#zalohy-mimo-server).

## Zkoušky obnovy

Záloha, kterou nikdo nezkusil obnovit, nemusí jít obnovit. Panel to proto jednou za měsíc zkusí u každého webu sám: v noci obnoví jeho nejnovější zálohu vedle webu, zkontroluje ji a zase smaže.

- Soubory rozbalí do dočasné složky a databáze nahraje do dočasných databází. Web běží dál a nic se v něm nemění.
- Ověří, že se rozbalilo všechno, a spočítá tabulky v databázích.
- Zkouší zálohu uloženou na serveru. Kopie v úložištích panel takto nezkouší, při stahování ale ověřuje jejich podpis.
- Když zkouška selže, objeví se to v Přehledu a v [notifikacích](/server/notifications).

Zkoušky zapnete a vypnete tlačítkem na stránce **Úložiště záloh**. Jeden web vyzkoušíte kdykoli na jeho záložce [Zálohy](/sites/backups#zkouska-obnovy). Na chvíli to zabere na disku tolik místa jako celý web.

## Podepsané zálohy a klíč pro obnovu

Ke každé kopii v úložišti se ukládá podpis (`<soubor>.sig`), vytvořený klíčem, který zná jen tento server. Podpis zahrnuje i web nebo databázi a název zálohy, takže zálohu jednoho webu nejde vydávat za zálohu jiného.

Zpět na server se stáhne jen kopie s platným podpisem. Kdo má přístup k úložišti, tedy nemůže podstrčit pozměněnou zálohu, která by se pak obnovila.

Stejný **klíč pro obnovu** šifruje i noční zálohu serveru. Bez něj server po havárii obnovit nejde.

### Uložení klíče

Panel klíč nezobrazí, protože záloha serveru obsahuje i to, co panel číst nesmí (klíče certifikátů, DKIM, přístupy k poště). Vypíšete ho na serveru jako root:

```sh
sudo panel-agent -recovery-key
```

Tlačítko **Klíč pro obnovu** na stránce **Úložiště záloh** vám tento příkaz připomene.

::: danger Nevratné
Klíč si uložte bezpečně **mimo server**, například do správce hesel. Když server i klíč ztratíte, zálohu serveru už nikdo neotevře. Kdo naopak klíč zná, dokáže podepsat podvrženou zálohu: chraňte ho jako heslo roota.
:::

### Zálohy jiného serveru

Na novém serveru nahrajete klíč starého serveru (na standardní vstup) a jeho zálohy půjde ověřit:

```sh
sudo panel-agent -import-recovery-key < klic.txt
```

Kopii bez platného podpisu stáhnete jen výslovně volbou **Přijmout i kopii bez platného podpisu**. Použijte ji, jen když záloze věříte: kdokoli s přístupem k úložišti ji mohl změnit.

## Záloha serveru

Každou noc, a kdykoli tlačítkem **Zálohovat server teď**, vznikne záloha serveru. Obsahuje:

- stav panelu a agenta (databáze panelu a jeho konfigurace),
- konfiguraci, kterou WSPanel vytvořil: služby webů, PHP pooly, nastavení proxy, SSH klíče, poštu (domény, schránky, aliasy), DKIM klíče, certifikáty a vlastní certifikační autoritu, DNS zóny,
- uživatele webů a skupiny klientů a účty databází (uživatele MariaDB, role PostgreSQL),
- volby instalace.

Záloha serveru je **zašifrovaná** (AES-256-GCM) klíčem pro obnovu. Na serveru leží v `/var/backups/wspanel/server`, uchovává se posledních 7. Vedle ní vznikne záloha pošty každé domény (`/var/backups/wspanel/mail/<doména>`, poslední 3).

S úložištěm mimo server se obojí nahraje i tam (`server/`, `mail/<doména>/`), podepsané jako ostatní zálohy.

::: warning Pozor
Data webů a jejich databáze záloha serveru neobsahuje, ty jsou ve vlastních zálohách. Pro úplnou obnovu nastavte u každého webu [plánované zálohy](/sites/backups#plan-zaloh) **s databázemi**.
:::

## Obnova serveru po havárii

Obnova postaví na novém serveru celý původní server: weby, databáze, poštu, DNS i panel.

### Co potřebujete

- čistý Debian 13 se **stejnou doménou panelu**,
- nejnovější zálohu serveru `server/server-….wspbak` stažený z úložiště,
- klíč pro obnovu starého serveru,
- instalátor **stejné nebo novější** verze WSPanelu.

Záloha se obnovuje jen na **prázdný** server.

### Postup

1. Nahrajte zálohu serveru na nový server, například do `/root/`.
2. Spusťte instalaci s obnovou:

   ```sh
   curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
     | sudo bash -s -- --restore=/root/server-20261109T021800Z.wspbak
   ```

   Z rozbaleného vydání `sudo ./install --restore=…`, z balíčku apt `sudo wspanel-install --restore=…`.
3. Zadejte klíč pro obnovu. Neinteraktivně ho instalátor převezme z proměnné `WSPANEL_RECOVERY_KEY`.
4. Počkejte na dokončení. Instalátor:
   1. nainstaluje WSPanel se stejnými volbami jako starý server,
   2. obnoví ze zálohy serveru uživatele, konfiguraci, panel, DNS a účty databází,
   3. z úložiště mimo server stáhne nejnovější zálohu každého webu (soubory i jeho databáze), každé další databáze, pošty každé domény a dat každého herního serveru, jen s platným podpisem, a obnoví je; herní servery postaví znovu.
5. Projděte log `/var/log/wspanel-restore.log`. Na konci instalace se dozvíte, pokud se některou část obnovit nepovedlo.
6. Přepněte DNS záznamy (A/AAAA) na nový server. Certifikáty Let's Encrypt si server obnoví sám.

### Bez úložiště mimo server

Pokud úložiště mimo server nemáte, přeneste celý adresář `/var/backups/wspanel` starého serveru (třeba z kopie disku) a přidejte k instalaci `--backups=<složka>`:

```sh
sudo ./install --restore=/root/server-20261109T021800Z.wspbak --backups=/root/wspanel-backups
```

Zálohy herních serverů (`/var/backups/wspanel-games`) položte vedle něj.

## Řešení problémů

### Úložiště nejde uložit

Panel uloží jen nastavení, se kterým test zápisu, čtení a smazání projde. Zkontrolujte údaje a práva účtu. U SMB ověřte, že účet smí do sdílené složky zapisovat; u FTPS s vlastním certifikátem doplňte jeho otisk.

### Obnova hlásí novější verzi zálohy

Záloha pochází z novější verze WSPanelu, než je instalátor. Použijte instalátor stejné nebo novější verze.

### Obnova odmítla server

Na serveru už jsou weby. Zálohu serveru obnovíte jen na nový, prázdný server.

## Související

- [Zálohy a obnova](/sites/backups)
- [Instalace](/installation/install)
- [Herní servery](/games/overview)
- [Příkaz wspanel](/reference/cli)

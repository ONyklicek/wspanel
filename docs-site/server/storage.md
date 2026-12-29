---
description: Přehled disků serveru, co na nich leží, přesun záloh, databází a pošty na jiný disk a rezerva místa, kterou zálohy nechávají volnou.
---

# Disky a úložiště

Stránka **Server → Disky a úložiště** ukazuje disky serveru, volné místo a co na kterém disku leží. Otevřít ji může jen správce serveru.

## Doporučení a odhad zaplnění

Když na disku dochází místo nebo je malý a jinde je volno, stránka nahoře poradí, co kam přesunout. Tlačítko **Přesunout…** otevře přesun s předvyplněnou volbou, sám panel nic nepřesune. Databáze z SSD na pevný disk nedoporučí.

Panel také sleduje, jak disky rostou, a odhadne, za kolik dní se zaplní. Potřebuje k tomu aspoň týden měření, počítá s posledními dvěma týdny a jednorázové nahrání velkých dat ani zálohy, které se pravidelně mažou, za růst nepovažuje. Když do zaplnění zbývá 14 dní nebo méně, upozorní na to Přehled i [notifikace](/server/notifications). Náhlé zaplnění během několika hodin odhad nezachytí, na to je upozornění na disk zaplněný z 90 %.

## Kam se ukládají data na novém serveru

Instalátor Debianu umí disk rozdělit na oddíly. Oddělený `/var` je pak malý (u 500GB disku asi 13 GB) a většina místa zůstane v `/home` nebo `/srv`. WSPanel to při instalaci pozná a databáze, poštu, zálohy i weby uloží rovnou tam, kde je místo, do složky `wspanel-data`. Nemusíte nic nastavovat a cesty zůstávají stejné, například `/var/lib/mysql`.

Data zůstanou na výchozím místě, když má jejich disk aspoň 100 GB nebo když by se jinde nezískalo aspoň 10 GB a dvojnásobek volného místa. Disky pod `/mnt` a `/media` instalátor sám nepoužije a databáze z SSD nedá na pevný disk.

Jiné místo určíte při instalaci volbou [`--storage`](/installation/install#instalace-bez-otazek).

## Přesun dat na jiný disk

Na běžícím serveru můžete na jiný disk přesunout zálohy, databáze (MariaDB, PostgreSQL, MongoDB i vyhrazené databázové servery) a poštu:

1. Zvolte **Přesunout data**.
2. Vyberte **Co** a **Kam**.
3. Potvrďte tlačítkem **Přesunout**.

Kopírování běží na pozadí a vše mezitím funguje dál. Každý soubor se po zkopírování ověří a původní se smažou až nakonec. Na konci přijde krátké přepnutí:

| Co | Co se při přepnutí děje |
| --- | --- |
| Zálohy | nová záloha počká, až přepnutí skončí |
| Databáze | zastaví se, než se dokopírují poslední změny; weby, které ji používají, a případně i panel do té doby nepojedou |
| Pošta | schránky jsou chvíli nedostupné, příchozí pošta počká ve frontě a doručí se potom |

Zastavení databáze trvá obvykle desítky sekund. U velkých databází to může být i několik minut, protože se znovu kopíruje každý soubor, do kterého se během přesunu zapisovalo. Vyberte proto klidnou dobu.

Když cokoli selže, data zůstanou na původním místě. Platí to i tehdy, když se databáze nebo pošta z nového disku nespustí: panel vrátí původní data a službu spustí s nimi.

Cesta k datům se nezmění: nová složka ve `wspanel-data` na vybraném disku se připojí na původní místo řádkem v `/etc/fstab`. Stejným tlačítkem data vrátíte na **Výchozí místo**.

Vybrat jde disk se souborovým systémem ext4, ext3, xfs, btrfs nebo zfs, který se připojuje i po restartu. Prázdný disk nejdřív [připravte](#novy-disk). Databáze nedávejte z SSD na pevný disk, zpomalily by se.

::: warning Přesun není kopie
Zálohy na jiném disku téhož serveru neochrání před jeho ztrátou. Kopie mimo server nastavíte v [Úložišti záloh](/server/offsite-backups).
:::

## Nový disk

Prázdný disk, který jste do serveru přidali, připraví panel za vás:

1. U disku zvolte **Připravit…**.
2. Zkontrolujte velikost, model a sériové číslo a určete složku, například `/data`.
3. Opište název disku a potvrďte **Naformátovat a připojit**.

Celý disk se naformátuje na ext4 a připojí řádkem v `/etc/fstab`, takže zůstane připojený i po restartu. Původní `/etc/fstab` panel uloží vedle. Potom na disk můžete přesunout data.

Formátování nejde vrátit. Panel proto odmítne disk, na kterém najde oddíly, souborový systém, RAID, LVM nebo neznámá data, který něco používá nebo který podle SMART selhává. Velký disk nečte celý, trvalo by to hodiny: projde začátek, konec a tisíce vzorků po celé ploše, takže malý zbytek dat může minout. Připravujte proto jen disk, o kterém víte, že z něj nic nepotřebujete.

Starý disk, ze kterého nic nepotřebujete, povolíte volbou **Smazat i neznámá data**. Disk s oddíly nebo souborovým systémem panel nenaformátuje nikdy, vyčistěte ho nejdřív sami.

## Disk, na kterém už jsou data

Disk se zálohou nebo z jiného serveru připojíte bez formátování:

1. U disku zvolte **Připojit…**.
2. Zkontrolujte název, velikost a sériové číslo a určete novou nebo prázdnou složku, například `/data`.
3. Potvrďte tlačítkem **Připojit**.

Na disku se nic nesmaže a zůstane připojený i po restartu (řádek v `/etc/fstab` podle UUID). Pokud nebyl naposledy čistě odpojený, systém při připojení opraví jeho souborový systém. Když se připojení nepodaří, panel svoje změny vrátí.

Připojit jde ext4, ext3, ext2, XFS, btrfs, NTFS, exFAT a FAT. Data serveru se dají přesunout jen na disk se souborovým systémem Linuxu. Disk v RAIDu, LVM nebo zašifrovaný panel ukáže, ale nejdřív ho zpřístupněte ve správě serveru. Nenabídne disk, který už je v `/etc/fstab`, ani oddíly menší než 1 GB.

## Zvětšení disku

Když poskytovatel VPS nebo správce virtualizace disk zvětší, oddíl a souborový systém zůstanou původně velké. Panel to pozná, ukáže u disku nevyužité místo a zvětší je za provozu:

1. Udělejte si zálohu nebo snapshot serveru.
2. U disku zvolte **Zvětšit…**. Pokud se nevyužité místo neukazuje, zkuste nejdřív **Načíst velikost disků**.
3. U LVM určete, kolik GB přidat. Zbytek zůstane ve skupině pro další svazky.
4. Potvrďte tlačítkem **Zvětšit**.

Nic se nezastaví a data zůstanou, kde jsou. Zvětšení nejde vrátit, zmenšovat panel neumí. Původní tabulku oddílů panel uloží do `/var/lib/panel-agent/partitions`, a kdyby se změnila jinak, než měla, vrátí ji.

Zvětšit jde ext4, ext3 a XFS na oddílu, na celém disku nebo v LVM. Panel zabere jen místo hned za oddílem. Oddíly nemaže ani neposouvá, takže když je v cestě jiný oddíl, například swap, jen to oznámí. Softwarový RAID, šifrované disky, btrfs a ZFS zvětšete jejich vlastními nástroji.

## Když dochází místo

Zálohy nechávají na disku volnou rezervu: desetinu jeho velikosti, nejvýš 10 GB. Záloha, která by se podle velikosti té předchozí nevešla, se nespustí, a záloha, která disk nečekaně zaplňuje, se zastaví. Plný disk by jinak zastavil i databáze.

## Když se disk odpojí

Nové zálohy se do návratu disku nevytvoří a databáze ani pošta z něj se nespustí. Stránka na to upozorní. Bez toho by zálohy potichu plnily systémový disk a pošta by začala s prázdnými schránkami. V [zrcadle](/high-availability/mirror) má každý server vlastní nastavení.

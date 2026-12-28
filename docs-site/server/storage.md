---
description: Přehled disků serveru, co na nich leží, přesun záloh na jiný disk a rezerva místa, kterou zálohy nechávají volnou.
---

# Disky a úložiště

Stránka **Server → Disky a úložiště** ukazuje disky serveru, volné místo a co na kterém disku leží. Otevřít ji může jen správce serveru.

## Kam se ukládají data na novém serveru

Instalátor Debianu umí disk rozdělit na oddíly. Oddělený `/var` je pak malý (u 500GB disku asi 13 GB) a většina místa zůstane v `/home` nebo `/srv`. WSPanel to při instalaci pozná a databáze, poštu, zálohy i weby uloží rovnou tam, kde je místo, do složky `wspanel-data`. Nemusíte nic nastavovat a cesty zůstávají stejné, například `/var/lib/mysql`.

Data zůstanou na výchozím místě, když má jejich disk aspoň 100 GB nebo když by se jinde nezískalo aspoň 10 GB a dvojnásobek volného místa. Disky pod `/mnt` a `/media` instalátor sám nepoužije a databáze z SSD nedá na pevný disk.

Jiné místo určíte při instalaci volbou [`--storage`](/installation/install#instalace-bez-otazek).

## Přesun záloh na jiný disk

Zálohy jsou ve výchozím stavu ve `/var/backups`, často na stejném disku jako databáze. Když je `/var` malý, přesuňte je jinam:

1. Zvolte **Přesunout zálohy**.
2. Vyberte **Co** (zálohy webů, databází, pošty a serveru, nebo zálohy herních serverů) a **Kam**.
3. Potvrďte tlačítkem **Přesunout**.

Přesun běží na pozadí a zálohování mezitím funguje dál, počká jen na krátké přepnutí. Každý soubor se po zkopírování ověří a původní se smažou až nakonec. Když cokoli selže, zálohy zůstanou na původním místě.

Cesta k zálohám se nezmění: nová složka ve `wspanel-data` na vybraném disku se připojí na původní místo řádkem v `/etc/fstab`. Stejným tlačítkem zálohy vrátíte na **Výchozí místo**.

Vybrat jde disk se souborovým systémem ext4, ext3, xfs, btrfs nebo zfs, který se připojuje i po restartu. Prázdný disk panel jen ukáže, naformátovat a připojit ho musíte sami.

::: warning Přesun není kopie
Zálohy na jiném disku téhož serveru neochrání před jeho ztrátou. Kopie mimo server nastavíte v [Úložišti záloh](/server/offsite-backups).
:::

## Když dochází místo

Zálohy nechávají na disku volnou rezervu: desetinu jeho velikosti, nejvýš 10 GB. Záloha, která by se podle velikosti té předchozí nevešla, se nespustí, a záloha, která disk nečekaně zaplňuje, se zastaví. Plný disk by jinak zastavil i databáze.

## Když se disk odpojí

Nové zálohy se do návratu disku nevytvoří a stránka na to upozorní. Bez toho by se potichu ukládaly zpět na systémový disk. V [zrcadle](/high-availability/mirror) má každý server vlastní nastavení.

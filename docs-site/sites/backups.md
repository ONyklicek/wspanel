---
description: Zálohy webu v WSPanelu – co obsahují, plán automatických záloh, stažení a bezpečná obnova souborů i databází.
---

# Zálohy a obnova

Záloha webu uloží celý web do jednoho archivu: kód, data, konfiguraci i databáze. Pořídíte ji jedním tlačítkem nebo podle plánu a obnovíte ji bez rizika, že přijdete o současný stav.

## Co záloha obsahuje

Záloha je jeden archiv `<doména>-<čas>.tar.gz` a obsahuje:

- aktuální release, tedy kód tak, jak právě běží,
- složku `shared`: `.env`, nahrané soubory, `storage`,
- dumpy databází webu (MariaDB i PostgreSQL),
- soupis obsahu archivu (`manifest.json`).

Zálohy leží na serveru v `/var/backups/wspanel/sites/<doména>/`. Archiv je běžný `tar.gz`, takže ho rozbalíte i ručně.

::: info Poznámka
Síťové disky připojené k webu (NAS, FTP) do zálohy nepatří a nepočítají se ani do místa na disku webu.
:::

## Ruční záloha

1. Otevřete detail webu a záložku **Zálohy**.
2. Zvolte **Zálohovat nyní**.
3. Rozhodněte, zda zálohovat i databáze (**Včetně databází webu**), a potvrďte.

Velký web se zálohuje na pozadí. Záloha se v seznamu objeví sama, stránku není třeba obnovovat.

## Plán záloh

1. Na záložce **Zálohy** otevřete **Plán záloh**.
2. Zvolte, jak často zálohovat: denně, nebo týdně (v neděli). Záloha běží kolem 2:30.
3. Nastavte, kolik posledních záloh uchovat (**Uchovat posledních**).
4. Zvolte, zda zálohovat i databáze, a uložte.

Po každé automatické záloze se starší zálohy nad nastavený počet smažou.

::: tip Doporučení
Pro úplnou obnovu serveru po havárii potřebuje každý web plánované zálohy **s databázemi**. Viz [Úložiště záloh](/server/offsite-backups).
:::

## Stažení zálohy

V seznamu záloh zvolte u zálohy **Stáhnout**. Stáhne se celý archiv `tar.gz`.

::: warning Pozor
Archiv obsahuje `.env` webu s hesly k databázím a dalším službám. Uchovávejte ho stejně bezpečně jako přístupové údaje.
:::

## Obnova

1. Na záložce **Zálohy** zvolte u zálohy **Obnovit ze zálohy**. Otevře se okno **Obnovit zálohu z …**.
2. Zvolte, co obnovit: **Obnovit soubory (release a shared)**, **Obnovit databáze**, nebo obojí.
3. Pro potvrzení napište doménu webu a potvrďte.

Obnova běží na pozadí a nic nezničí:

1. Nejdřív se uloží záloha současného stavu. V seznamu ji najdete jako *Před obnovou*.
2. Soubory se obnoví jako **nový release** a web se na něj přepne. Původní release zůstává; vrátíte se na něj v **Deploy → Rollback**.
3. Současná složka `shared` zůstane vedle jako `shared.before-restore-<čas>`. Až ji nebudete potřebovat, smažte ji ve správci souborů.
4. Databáze se přepíšou obsahem zálohy. Databáze, které už na serveru nejsou, se vynechají.

Obnova sahá jen na databáze, které k webu v panelu patří, ať archiv obsahuje cokoli.

::: warning Pozor
Obnova databází přepíše jejich současný obsah. Data zapsaná od pořízení zálohy najdete jen v záloze *Před obnovou*.
:::

## Zálohy mimo server

Zálohy webu leží na stejném disku jako web. Proti ztrátě celého serveru nastavte správce serveru [zálohy mimo server](/server/offsite-backups). Pak se každá nová záloha hned nahraje i do vzdáleného úložiště a na záložce **Zálohy** přibudou:

| Prvek | Význam |
|---|---|
| sloupec **V úložišti** | zda je kopie zálohy i v úložišti |
| **Nahrát do úložiště** | nahraje starší zálohu, která tam ještě není |
| **Jen v úložišti** | záloha, která už na serveru není, jen v úložišti |
| **Stáhnout na server** | stáhne zálohu z úložiště zpět; pak ji obnovíte jako každou jinou |

Zálohy pořízené před obnovou (*Před obnovou*) se mimo server nenahrávají. Smazání zálohy na serveru kopii v úložišti neodstraní.

## Zkouška obnovy

Tlačítko **Vyzkoušet obnovu** obnoví nejnovější zálohu vedle webu, zkontroluje ji a smaže. Web běží dál beze změny. Výsledek poslední zkoušky je nad tabulkou záloh. Jednou za měsíc zkoušku spouští i panel sám, viz [Zkoušky obnovy](/server/offsite-backups#zkousky-obnovy).

## Co se stane se zálohami při smazání webu

Zálohy zůstanou na serveru i po smazání webu, smaže se jen jejich plán. O data tedy nepřijdete ani omylem smazaným webem.

## Řešení problémů

### Plánovaná záloha skončila chybou

Když selže nahrání do úložiště mimo server, místní záloha zůstává a plánovaná záloha skončí chybou, aby to bylo vidět. Ověřte nastavení úložiště v **Server → Úložiště záloh** a zálohu nahrajte znovu tlačítkem **Nahrát do úložiště**.

### Záloha mimo server se nedá stáhnout

Panel stáhne zpět jen kopii s platným podpisem. Pokud jde o zálohu jiného serveru, postupujte podle [Zálohy mimo server](/server/offsite-backups#podepsane-zalohy-a-klic-pro-obnovu).

## Související

- [Úložiště záloh](/server/offsite-backups)
- [Databáze](/databases/overview)
- [Jak deploy funguje](/deploy/overview)
- [Soubory, SSH a SFTP](/sites/files)

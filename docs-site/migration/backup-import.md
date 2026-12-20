---
description: Přesun webu z jiného hostingu do WSPanelu – import zálohy z cPanelu nebo archivu souborů včetně databází.
---

# Import zálohy webu

Web z jiného hostingu, třeba WordPress z cPanelu, přenesete importem zálohy. Hodí se, když k původnímu serveru nemáte přístup přes SSH, jen zálohu. S přístupem přes SSH je pohodlnější [přenos z jiného panelu](/migration/other-panel): přenese více webů najednou a umí je před přepnutím znovu synchronizovat. Panel rozbalí soubory do nového webu, každou databázi ze zálohy nahraje do nové databáze a WordPressu rovnou nastaví přístup k ní.

Import je určený pro weby typu **Čisté PHP** (WordPress, vlastní skripty). Laravel a Symfony přenesete deployem z Gitu, viz [Převod existujícího projektu](/deploy/existing-project).

## Než začnete

Připravte si jednu z těchto záloh:

| Záloha | Kde ji získáte |
|---|---|
| plná záloha cPanelu `cpmove-<účet>.tar.gz` | cPanel → Backup → Full Backup |
| archiv souborů webu `.tar.gz` | se složkou `public_html/` nebo `public/`, nebo přímo obsah webu |

Na novém serveru:

- založte web typu Čisté PHP se stejnou doménou, viz [Založení webu](/sites/create),
- zapněte u webu SFTP, viz [Soubory, SSH a SFTP](/sites/files#zapnuti-ssh-a-sftp).

## Import webu

1. Přes SFTP nahrajte zálohu do složky `tmp/` webu.
2. Otevřete detail webu a **Nastavení → Staging a přesun**.
3. Zvolte **Importovat web (cPanel, archiv)**.
4. Do pole **Soubor v tmp/** zadejte název souboru, například `cpmove-jan.tar.gz`, a potvrďte.

Import běží na pozadí. Co udělá:

- rozbalí soubory do webu pod jeho systémovým uživatelem,
- každý dump databáze ze zálohy (`mysql/*.sql`) nahraje do nové databáze webu (MariaDB),
- najde-li v záloze WordPress, nastaví v jeho `wp-config.php` přístup k nové databázi.

::: tip Doporučení
Po importu otevřete web přes dočasnou adresu nebo úpravu souboru `hosts` na svém počítači a vše vyzkoušejte. DNS přepněte až potom.
:::

## Po importu

1. Zkontrolujte web, přihlášení do administrace a nahrané soubory.
2. Pokud aplikace odkazuje na staré přístupové údaje mimo `wp-config.php`, upravte je. Údaje k nové databázi najdete v **Přístupové údaje** webu.
3. Smažte zálohu ze složky `tmp/`, už ji nepotřebujete.
4. Přepněte DNS záznamy domény (A/AAAA) na nový server. Certifikát se vydá sám, jakmile doména na server míří.

## Pošta

Poštu ze zálohy panel nepřenáší. Schránky založte v **Pošta → Schránky** a zprávy přeneste poštovním programem nebo nástrojem `imapsync`. Viz [Schránky a webmail](/mail/mailboxes).

## Řešení problémů

### Import nenašel soubor

Soubor musí ležet přímo ve složce `tmp/` webu a do pole se zadává jen jeho název, bez cesty.

### Po přesunu web ukazuje chybu databáze

Aplikace nejspíš čte přístup k databázi z jiného souboru než `wp-config.php`. Doplňte údaje z **Přístupové údaje** ručně ve správci souborů.

## Související

- [Migrace na WSPanel](/migration/overview)

- [Založení webu](/sites/create)
- [Soubory, SSH a SFTP](/sites/files)
- [Databáze](/databases/overview)
- [Převod existujícího projektu](/deploy/existing-project)

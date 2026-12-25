---
description: Od čistého serveru s Debianem 13 k prvnímu webu s HTTPS zhruba za 15 minut.
---

# Rychlý start

Tento návod vás provede od čistého serveru k prvnímu webu na internetu
s certifikátem HTTPS. Zabere zhruba 15 minut, z toho většinu běží
instalace sama.

Každý krok odkazuje na podrobnou stránku. Pokud něco ve vašem prostředí
vypadá jinak (vnitřní síť, server za NATem, Windows), začněte tam.

## Než začnete

Budete potřebovat:

- **Server s čistým Debianem 13** (amd64 nebo arm64), alespoň 2 GB RAM
  a 20 GB disku, a přístup jako root nebo uživatel se `sudo`.
- **Doménu pro panel**, například `panel.example.com`, se záznamem A
  (případně AAAA) na IP adresu serveru.
- **Doménu pro web**, například `example.com`. Záznam A můžete nastavit
  hned, nebo až po založení webu.
- **Otevřené porty** 22, 80 a 443.

Podrobnosti najdete v [Požadavcích](/installation/requirements).

::: tip Doporučení
Záznam A pro doménu panelu nastavte jako první. Než se server nainstaluje,
DNS se rozšíří a panel rovnou dostane certifikát Let's Encrypt.
:::

## 1. Nainstalujte WSPanel

Přihlaste se na server přes SSH a spusťte:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

Skript ověří, že jde o Debian 13, stáhne nejnovější vydání, zkontroluje
jeho podpis a spustí průvodce. V průvodci se ovládá šipkami, mezerníkem
a klávesou Enter.

Pro první web stačí tyto odpovědi:

| Otázka | Co zvolit |
|---|---|
| Kde bude panel? | **Na doméně**, zadejte `panel.example.com` a e-mail pro Let's Encrypt |
| Databázové servery | **MariaDB** (pro WordPress a většinu PHP aplikací) |
| Verze PHP, Node, Python | ponechte výchozí |
| Moduly | zatím žádné, doinstalovat je jde kdykoli později |
| První správce | jméno, e-mail a heslo (prázdné heslo se vygeneruje) |

Před instalací průvodce ukáže souhrn. Instalace pak trvá 5 až 15 minut
a na konci vypíše adresu panelu a přihlašovací údaje.

::: warning Pozor
Vygenerované heslo se ukáže jen jednou. Uložte si ho do správce hesel
dřív, než okno zavřete.
:::

Všechny otázky a volby popisuje stránka [Instalace](/installation/install).
Pokud chcete WSPanel spravovat jako balíček systému, použijte
[Instalaci přes apt](/installation/apt).

## 2. Přihlaste se a zapněte dvoufázové přihlášení

1. Otevřete `https://panel.example.com` a přihlaste se e-mailem a heslem
   správce.
2. V menu účtu vpravo nahoře otevřete svůj profil.
3. Zapněte **Dvoufázové přihlášení**: naskenujte kód aplikací v telefonu
   (Google Authenticator, Aegis, 1Password…) a uložte si záložní kódy.

Účet správce smí na serveru všechno. Druhý faktor ho ochrání, i když heslo
unikne.

## 3. Založte web

1. Otevřete **Hosting → Weby** a klikněte na **Nový web**.
2. Zadejte **Doménu**, například `example.com`.
3. Zvolte **Režim** a **Typ aplikace**:
   - obyčejný PHP web nebo vlastní skripty: **Classic (PHP-FPM)**
     a **Čisté PHP (bez frameworku)**,
   - aplikace v Laravelu nebo Symfony: **Classic (PHP-FPM)** a příslušný
     framework,
   - Nuxt nebo Next.js: **Node SSR**.
4. U **Databáze** nechte zapnuté **Založit databázi**, pokud ji aplikace
   potřebuje. Přístupové údaje panel zapíše rovnou do `.env` webu.
5. V části **DNS a pošta** zvolte **DNS spravuji jinde (u registrátora)**,
   pokud doménu spravujete u registrátora.
6. Web vytvořte. Otevře se jeho detail a web už odpovídá úvodní stránkou.

::: tip Doporučení
Chcete WordPress? Místo **Nový web** zvolte **Nová aplikace → WordPress**.
Panel založí web i databázi a stáhne aktuální WordPress, zbytek dokončíte
v jeho instalaci.
:::

Všechny volby formuláře popisuje [Založení webu](/sites/create).

## 4. Nasměrujte doménu na server

Na detailu webu otevřete záložku **DNS**. Ukáže, jaké záznamy doména
potřebuje, a u každého, jestli ho veřejné DNS už má:

1. U registrátora nastavte záznam **A** (a **AAAA**, pokud má server IPv6)
   pro `example.com` na adresu serveru.
2. Počkejte, až se záznam rozšíří. Obvykle to trvá několik minut.
3. Jakmile doména míří na server, server sám vydá certifikát Let's Encrypt
   a web poběží přes HTTPS. Stav certifikátu najdete v **Síť → SSL**.

Pokud DNS spravuje přímo WSPanel nebo Cloudflare, panel záznamy zapíše
sám. Viz [Domény a HTTPS](/sites/domains-ssl) a [DNS](/network/dns).

## 5. Dostaňte na web obsah

Zvolte jednu z cest:

- **Nahrát soubory:** na detailu webu otevřete záložku **Soubory**
  a soubory nahrajte do složky webu. Větší přenosy jsou pohodlnější přes
  SFTP, viz [Soubory, SSH a SFTP](/sites/files).
- **Deploy z Gitu:** v záložce **Deploy** otevřete **Nastavení**, zadejte
  **Repozitář** a **Větev** a klikněte na **Deploy**. U soukromého
  repozitáře přidejte k repozitáři **Deploy klíč** jen pro čtení. Viz
  [Deploy z Gitu](/deploy/git), u GitHubu jednodušeji
  [Napojení na GitHub](/deploy/github).

Deploy postaví nový release vedle běžícího a přepne web až po úspěšném
buildu. Když build selže, web běží dál beze změny.

## Hotovo. Co dál

Na **Přehledu** najdete seznam **Dokončení nastavení serveru**. Projděte
ho, než na server pustíte ostrý provoz:

- [Notifikace](/server/notifications), abyste se dozvěděli, když web spadne,
- [Zálohy mimo server](/server/offsite-backups), aby data přežila i ztrátu
  serveru,
- [Po instalaci](/installation/first-steps) s celým postupem.

## Související

- [Základní pojmy](/guide/concepts)
- [Orientace v panelu](/guide/panel-tour)
- [Jak deploy funguje](/deploy/overview)
- [Řešení problémů](/reference/troubleshooting)

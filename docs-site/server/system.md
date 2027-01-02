---
description: Nastavení serveru ve WSPanelu – název, časové pásmo, NTP, swap, veřejná adresa, síť a zdraví disků, balíčky Debianu a volitelné moduly.
---

# Systém, balíčky a moduly

Tři stránky v menu **Server** spravují samotný stroj: **Systém** jeho
základní nastavení, **Balíčky** software z repozitářů Debianu a **Moduly**
volitelné části panelu. Všechny jsou jen pro správce.

## Systém

**Server → Systém** ukazuje a mění základní nastavení serveru.

### Název a čas

- **Název serveru** (hostname). Panel ho zapíše i do `/etc/hosts` a na
  cloudových serverech zařídí, aby ho systém po restartu nepřepsal zpět.
- **Časové pásmo**. Podle něj běží naplánované úlohy, plán záloh
  a naplánovaný restart.
- **Synchronizace času (NTP)**: zapnutí a stav (zda čas sedí). Když na
  serveru chybí služba pro synchronizaci, panel ji doinstaluje. Změna běží
  na pozadí.

::: tip Doporučení
Synchronizaci času nechte zapnutou. Nepřesný čas rozbije dvoufázové
přihlášení, certifikáty i podpisy webhooků.
:::

### Swap

Swap je místo na disku, kam systém odkládá paměť, když RAM nestačí.

1. Zadejte **Velikost swapového souboru (MB)**: 0 (bez swapu) nebo 256 až
   65 536 MB.
2. Volitelně upravte **Swappiness** (jak ochotně systém paměť odkládá).
3. Uložte. Změna běží na pozadí.

Swap, který nevytvořil panel (třeba oddíl od poskytovatele), stránka jen
ukáže a nemění ho.

### Veřejná adresa

**Veřejná adresa** (IPv4, volitelně IPv6) je adresa, na kterou míří všechny
DNS záznamy, které panel navrhuje pro weby, poštu a nameservery. Je to jen
výchozí návrh pro weby na tomto serveru a sama nic nepřesměruje. U webu, který
jde přes jiný server, proxy nebo CDN, nechte v DNS jejich adresu; panel u něj
pak hlásí, že záznam nesedí, a to je v pořádku.

Server ve vnitřní síti (za NATem) nemá veřejnou adresu na svém rozhraní.
Panel proto zjistí, z jaké adresy ho vidí internet, upozorní, když záznamy
míří na vnitřní adresu, a nabídne tlačítko **Použít …** s veřejnou adresou
routeru.

Za NATem pak na routeru přesměrujte na server tyto porty:

| Služba | Porty |
|---|---|
| Weby | 80, 443 |
| Pošta | 25, 465, 587, 993 |
| DNS server | 53 |

Adresa patří jen tomuto serveru (zrcadlo má svou) a aktualizace panelu ji
nepřepíše.

Kontrola **DNS serveru** ověří, že záznamy serveru (nameservery, pošta)
míří správně. Ve vnitřní síti s vlastním DNS (třeba Windows DNS) se za
správnou považuje i LAN adresa tohoto serveru.

### Síť

Rozhraní, adresy, výchozí brána a DNS servery. Stránka ukazuje, jestli má
server adresu **pevnou**, nebo **z DHCP**.

Adresa z DHCP se může po restartu serveru nebo výměně routeru změnit. Server
pak nejde najít: přesměrování portů, DNS i druhý server zrcadla míří na
původní adresu.

**Pevná adresa:**

1. Zvolte **Nastavit … jako pevnou**. Server si nechá adresu, kterou má teď.
   Jinou adresu, bránu nebo DNS servery nastavíte tlačítkem **IP serveru**
   nahoře.
2. Potvrďte. Síť na pár sekund vypadne.
3. V routeru vyjměte adresu z rozsahu DHCP, aby ji nedostalo jiné zařízení.

Chybná změna server neodřízne: když nová adresa nebo brána nefunguje, nebo
když se na ní panel do dvou minut neozve, vrátí se původní nastavení samo.
Vrátí se i po restartu uprostřed změny. Když změníte adresu, na které máte
panel otevřený, otevřete ho do dvou minut na té nové, v **Server → Systém**.

V [zrcadle](/high-availability/mirror) má každý server svou pevnou adresu
a k nim je jedna plovoucí. Nastavit jde jen adresa, na které tento server
hledá ten druhý, nebo ta, kterou má teď. Když server adresu z DHCP ztratil,
stránka na to upozorní a formulář nabídne tu správnou.

Panel umí síť spravovanou `ifupdown` (běžná instalace Debianu),
NetworkManagerem a `systemd-networkd`. U jiné, nebo u adresy, kterou pevně
nastavil poskytovatel, řekne, proč ji změnit nejde. IPv6 se nemění.

### Zdraví disků (SMART)

Stav disků, teplota, přemapované sektory a opotřebení SSD. Sledování se
instaluje až tlačítkem **Nainstalovat**; pak systém hlídá disky i na pozadí
a závady hlásí poštou rootovi.

::: info Poznámka
Virtuální servery stav SMART obvykle nehlásí. To je v pořádku: fyzické
disky hlídá poskytovatel.
:::

## Balíčky {#packages}

**Server → Balíčky** instaluje další software z repozitářů Debianu, třeba
`htop` nebo `ncdu`.

**Instalace balíčku:**

1. V části **Najít a nainstalovat** zadejte název nebo popis a zvolte
   **Hledat**.
2. U balíčku zvolte **Nainstalovat**.
3. Panel ukáže, co přesně se nainstaluje. Potvrďte.

**Podržení verze:** u nainstalovaného balíčku zvolte **Podržet**.
Aktualizace systému ho pak přeskočí. Tlačítko **Uvolnit** podržení zruší.

**Odebrání:** u balíčku zvolte **Odebrat**. Panel ukáže, co se odebere.
Odebrat jde jen balíček, který nepotřebuje systém ani panel, a to ani
nepřímo: když by se s ním odebralo něco, na čem závisí PHP, databáze,
pošta, SSH nebo panel, panel odebrání odmítne.

Seznam nainstalovaných balíčků jde filtrovat podle názvu. Volba **Jen
nainstalované ručně a podržené** skryje balíčky, které přišly se systémem
nebo jako závislosti.

Aktualizace balíčků najdete v
[Zabezpečení → Aktualizace](/server/security#updates).

## Moduly

Základní instalace WSPanelu je lehká. Funkce, které nepotřebuje každý,
jsou **volitelné moduly**: zapnete je při instalaci, nebo kdykoli později
v **Server → Moduly**. Software modulu se na server dostane až ve chvíli,
kdy ho zapnete.

| Modul | Co přidá |
|---|---|
| **Klienti a balíčky** | hosting pro víc klientů s limity, viz [Klienti a balíčky](/clients/overview) |
| **Pošta: schránky (IMAP, POP3, antispam)** | příjem pošty, schránky, webmail a antispam, viz [Schránky a webmail](/mail/mailboxes) |
| **DNS server (PowerDNS)** | DNS zóny přímo na serveru, viz [DNS](/network/dns) |
| **Valkey / Redis (cache, fronty, session)** | vlastní instance Valkey nebo Redis 8 pro weby, viz [Valkey a Redis](/sites/valkey) |
| **Python (Django, Flask, FastAPI)** | weby v Pythonu, viz [Node.js a Python](/sites/node-python) |
| **Ochrana webů** | pozná útoky, skenování a zkoušení hesel a umí je blokovat, viz [Ochrana webů](/server/security#site-protection) |
| **Profilování PHP (XHProf + XHGui)** | měření, kolik času a paměti zabraly funkce aplikace |
| **Herní servery** | servery Minecraftu a Factoria, viz [Herní servery](/games/overview) |
| **Tisk (CUPS)** | tisk z webů a tiskový server kanceláře, viz [Tisk (CUPS)](/server/printing) |

Databázové enginy (MariaDB, PostgreSQL, MongoDB) se přidávají v
**Hosting → Databáze → Servery**, viz [Databáze](/databases/overview).

### Zapnutí modulu

1. Otevřete **Server → Moduly**.
2. U modulu zvolte tlačítko pro instalaci nebo zapnutí (například
   **Nainstalovat DNS server**, **Zapnout klienty a balíčky**).
3. Potvrďte. Okno popíše, co se nainstaluje a které porty se otevřou.

Instalace běží na pozadí a trvá od několika vteřin po pár minut. Panel
mezitím můžete dál používat; stav vidíte v panelu průběžně a po dokončení
přijde oznámení. Po zapnutí přibudou v menu nové položky.

### Odebrání modulu

Modul jde odebrat, jen když ho nic nepoužívá:

| Modul | Podmínka odebrání |
|---|---|
| Klienti a balíčky | nejsou žádní klienti |
| Pošta: schránky | nezbývá žádná poštovní doména; weby dál odesílají poštu |
| DNS server | na serveru nezbývá žádná DNS zóna; zóny v Cloudflare zůstanou |
| Valkey, Redis 8 | žádný web ho nepoužívá a druhý zůstane nainstalovaný |
| Python (verze) | na verzi neběží žádný web |
| Profilování PHP | žádný web nemá profilování zapnuté |
| Herní servery | nejsou žádné herní servery |

Když podmínka neplatí, panel odebrání odmítne a řekne proč.

::: info Poznámka
Databázové enginy jdou jen přidat, ne odebrat: odinstalace by smazala
databáze webů.
:::

## PHP

Verze PHP, jejich rozšíření a FrankenPHP spravuje **Server → PHP**. Vše
o ní najdete na stránce [PHP](/sites/php).

## Související

- [Vytížení a logy](/server/monitoring)
- [Bezpečnost](/server/security)
- [PHP](/sites/php)
- [Klienti a balíčky](/clients/overview)

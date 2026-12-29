---
description: Jak aktualizovat WSPanel – z panelu, příkazem, přes apt, automatické opravy, testovací verze, odložení oprav a návrat na předchozí verzi.
---

# Aktualizace panelu

WSPanel se aktualizuje bez ztráty dat: účty, weby, databáze ani nastavení
se nemažou a instalátor použije volby, se kterými byl server
nainstalovaný. Panel je při aktualizaci pár minut nedostupný, weby jen na
několik sekund.

Tato stránka popisuje aktualizace samotného WSPanelu. Aktualizace systému
(balíčky Debianu, jádro, restart serveru) popisuje
[Bezpečnost](/server/security).

## Jak se dozvíte o nové verzi

Panel se každých 6 hodin podívá do vydání WSPanelu na GitHubu. Když GitHub
neodpoví, zkusí to za hodinu znovu. Když najde novější verzi:

- ukáže ji na **Přehledu** a v **Zabezpečení → Aktualizace**,
- pošle správcům jednu notifikaci (kanály s událostí **Nový problém**).

Panel sám novou verzi neinstaluje. Kdy aktualizovat, rozhodujete vy.

## Aktualizace z panelu

1. Otevřete **Zabezpečení → Aktualizace**.
2. U nového vydání klikněte na **Aktualizovat na** *verze* a potvrďte.
3. Stránka ukazuje průběh i živý výpis aktualizace. Panel se během
   aktualizace restartuje a po dokončení se stránka obnoví sama.

Před aktualizací se uloží stav panelu, ke kterému se můžete vrátit (viz
[Návrat na předchozí verzi](#navrat-na-predchozi-verzi)). Když se
aktualizace nepovede, panel běží dál na předchozí verzi.

## Aktualizace z příkazové řádky

Na serveru jako root spusťte stejný příkaz jako při instalaci:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash
```

Průvodce pozná, že WSPanel už na serveru je, a nabídne **aktualizaci se
stávajícím nastavením**, nebo nové projití otázek. Bez otázek:

```sh
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash -s -- --yes
```

Server spravovaný přes apt (s balíčkem `wspanel`) aktualizujte příkazem:

```sh
sudo wspanel-update          # nejnovější stabilní verze
sudo wspanel-update --yes    # bez otázek průvodce
```

`wspanel-update` nainstaluje nejnovější balíčky a spustí průvodce, který
použije stávající nastavení. Příkaz ukazuje i panel v **Zabezpečení →
Aktualizace** pod **Aktualizace z příkazové řádky**.

::: tip Doporučení
Před větší aktualizací zkontrolujte, že je čerstvá záloha serveru
v **Server → Úložiště záloh**, a přečtěte si poznámky k vydání na
stránce [Releases](https://github.com/ONyklicek/wspanel/releases).
:::

## Opravy přes apt

Agent WSPanelu (a u instalace přes apt i balíček `wspanel`) se instaluje
jako balíček z apt repozitáře WSPanelu. Repozitář má pro každou řadu verzí
vlastní kanál:

| Kanál | Co přináší |
|---|---|
| `1.18` | opravy řady 1.18 (1.18.0, 1.18.1, 1.18.2…) |
| `1.18-pre` | totéž i s testovacími verzemi řady 1.18 |

Server sleduje kanál řady, kterou má nainstalovanou. `apt upgrade`
a automatické aktualizace mu tak přinesou jen **opravy téže řady**. Na
vyšší řadu (z 1.18 na 1.19) se přechází aktualizací z panelu, příkazem
`get.sh` nebo `wspanel-update`, aby agent a panel byly vždy ze stejné
řady.

Ruční kontrola a instalace oprav:

```sh
sudo apt update
apt list --upgradable 2>/dev/null | grep wspanel
sudo apt install --only-upgrade wspanel-agent
```

Agent se po aktualizaci balíčku restartuje sám. Panel je pár sekund bez
agenta, weby běží dál.

::: info Poznámka
U serveru spravovaného přes apt přinese `apt upgrade` i nový balíček
`wspanel`. Novou verzi panelu ale použije až `sudo wspanel-install --yes`.
Apt vám to po aktualizaci připomene.
:::

### Automatické opravy

V **Zabezpečení → Aktualizace** zapněte **Automatické bezpečnostní
aktualizace**. Opravy WSPanelu se pak instalují každý den spolu
s bezpečnostními aktualizacemi Debianu.

### Odložení oprav

Chcete-li opravy na čas zastavit, podržte balíček ve stávající verzi:

```sh
sudo apt-mark hold wspanel-agent     # apt ho nebude aktualizovat
sudo apt-mark unhold wspanel-agent   # zase ano
```

Všechny balíčky WSPanelu najednou: `sudo apt-mark hold 'wspanel*'`.
Agent se pak aktualizuje jen s instalátorem.

## Testovací verze

Panel ve výchozím stavu nabízí jen stabilní verze. Testovací verze
(release candidates, např. `1.19.0-rc1`) přinášejí nové funkce dřív, ale
mohou obsahovat chyby.

Zapnete je v **Zabezpečení → Aktualizace** u **Testovací verze (release
candidates):** tlačítkem **Nabízet i testovací**. Zpět přepnete tlačítkem
**Jen stabilní**.

Z příkazové řádky:

```sh
sudo wspanel-update --pre                                     # přes apt
curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh \
  | sudo env WSPANEL_VERSION=pre bash                         # jedním příkazem
```

Server na testovací verzi dostane bez této volby nabídku nejbližší
stabilní verze.

::: warning Pozor
Na produkční server instalujte jen stabilní verze.
:::

## Návrat na předchozí verzi

Když se aktualizace nepovede nebo vám nová verze nevyhovuje, vraťte server
na verzi před poslední aktualizací:

```sh
sudo wspanel-rollback
```

Před každou aktualizací instalátor uloží snímek stavu panelu (jeho
databázi, nastavení a zvolené moduly; drží poslední tři). Příkaz vrátí
databázi a nastavení panelu ze snímku a nainstaluje předchozí verzi se
stejnými volbami. Weby mezitím běží dál, panel ukazuje stránku údržby.

::: warning Pozor
Weby, jejich data a databáze zůstanou, jak jsou. Co se v panelu změnilo
po aktualizaci (nové weby, účty, nastavení), snímek nezná, takže po
návratu v panelu chybí.
:::

Když se instalace nedokončí, instalátor tento příkaz rovnou vypíše.

## Aktualizace se zrcadlem

Oba servery zrcadla musí mít stejnou verzi WSPanelu. Dokud se liší, panel
na to upozorní a automatické převzetí provozu neproběhne.

1. Aktualizujte nejdřív **zrcadlo**.
2. Pak aktualizujte **primár**.

Viz [Zrcadlo](/high-availability/mirror).

## Kontrola verze

```sh
dpkg-query -W 'wspanel*'            # nainstalované balíčky a verze
panel-agent -version                # verze agenta
apt-cache policy wspanel-agent      # odkud se aktualizuje (kanál)
```

Verzi panelu ukazuje také **Zabezpečení → Aktualizace** u **Tento
server:**.

## Řešení problémů

| Hlášení nebo stav | Co dělat |
|---|---|
| **Aktualizace na** *verze* **se nepodařila** | panel běží dál na předchozí verzi; průběh je vidět na stránce **Zabezpečení → Aktualizace**. Spusťte aktualizaci z příkazové řádky, kde uvidíte celý výstup, nebo se vraťte příkazem `sudo wspanel-rollback`. |
| panel hlásí, že server nebyl nainstalován z vydání | server je sestavený ze zdrojových kódů a nové verze nekontroluje; aktualizujte ho jednou příkazem `get.sh` |
| `apt update` hlásí chybu repozitáře WSPanelu | repozitář je dočasně nedostupný; instalace ani aktualizace kvůli tomu nespadne, apt ho jen vynechá |
| obě strany zrcadla mají různé verze | aktualizujte server se starší verzí |

## Související

- [Instalace](/installation/install)
- [Bezpečnost](/server/security)
- [Úložiště záloh](/server/offsite-backups)
- [Příkaz wspanel](/reference/cli)

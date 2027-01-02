---
description: Jak je WSPanel zabezpečený, jak omezit přístup k panelu, blokovat země, spravovat firewall a fail2ban, vynutit dvoufázové přihlášení, aktualizovat systém a číst audit.
---

# Bezpečnost

WSPanel je postavený tak, aby napadení jednoho webu, ani samotného panelu,
neznamenalo napadení serveru nebo ostatních webů. Tato stránka vysvětluje,
jak toho dosahuje, a popisuje nástroje, kterými zabezpečení řídíte vy.

Bezpečnostní nástroje jsou v menu **Zabezpečení** a jsou jen pro správce.

## Bezpečnostní model v kostce

**Panel nemá práva roota.** Webové rozhraní běží jako neprivilegovaný
uživatel. Všechno, co vyžaduje práva správce systému (založit web,
restartovat službu, vydat certifikát), za něj dělá **agent**: malá služba,
která umí jen pevný seznam operací. Každý požadavek si ověří, neznámé
parametry odmítne a příkazy nikdy nespouští přes shell. I kdyby útočník
ovládl panel, nemůže agenta přimět k ničemu mimo tento seznam.

**Změny se ověřují a vracejí.** Před každým načtením nové konfigurace
(PHP, webserver) ji agent zkontroluje. Když kontrola selže, provedené
kroky vrátí zpět a web běží dál jako dřív.

**Každá operace je zapsaná.** Co agent na serveru udělal, najdete
v [auditu](#audit).

**Hrubé limity aplikací.** Aplikace a workery webů smí dohromady použít
nejvýš 60 % paměti serveru (od 50 % je systém brzdí) a omezený počet
procesů. Jeden rozbitý web tak server nevyčerpá. Při nedostatku paměti
přijdou na řadu dřív než webserver a databáze.

## Izolace webů

Každý web je oddělený od ostatních:

- **Vlastní systémový uživatel** `web_<doména>` a vlastní adresář, do
  kterého ostatní weby nevidí.
- **PHP** smí jen do adresáře svého webu, má vlastní dočasné soubory
  a sessions a nemá funkce pro spouštění příkazů.
- **Workery, aplikace v Node a Pythonu a kroky deploye** běží v izolovaném
  prostředí: zapisovat smí jen do svého webu, nemohou získat vyšší práva
  a nevidí konfiguraci panelu.
- **Webserver nevydá cizí soubory.** Odkaz (symlink) na soubor jiného webu
  se nevydá, takže web přes něj nezíská třeba konfiguraci jiného webu.
  PHP soubory a skryté soubory (začínající tečkou) webserver jako statické
  nevydá nikdy.
- **SSH a SFTP** nedovolí tunely ani přesměrování portů, klíče spravuje
  jen panel a hádání hesel hlídá fail2ban. Viz
  [Soubory, SSH a SFTP](/sites/files).
- **Databáze** má každá svého uživatele s právy jen na ni. Dočasný přístup
  přes phpMyAdmin nebo Adminer platí 30 minut a jen pro jednu databázi.
  I obnova databáze ze zálohy běží s právy jen k databázi webu.
- **Pošta:** web smí odesílat jen za svou doménu.

### Porty aplikací

Vlastní servery webů (aplikace v Node a Pythonu, Reverb, Valkey webu)
poslouchají jen uvnitř serveru. Připojit se k nim smí jen vstupní proxy,
agent a uživatel daného webu. Shell jiného webu tak neobejde heslo, IP
omezení ani režim údržby webu.

Node a Reverb dostávají porty pod 1024, které může obsadit jen služba
s výslovným oprávněním. Restartující se aplikace tak o svůj port nepřijde
ve prospěch jiného webu. Agent si při startu ověří, že systém tato pravidla
skutečně vynucuje; když ne, weby v Node a Reverb odmítne spustit.

## Přístup k panelu jen z vybraných adres {#panel-access}

Weby mohou být veřejné a panel přitom dostupný jen z kanceláře nebo VPN.

1. Otevřete **Zabezpečení → Firewall → Přístup k panelu**.
2. Do **Povolené adresy a sítě** zadejte adresy nebo sítě, například
   `203.0.113.7` nebo `10.8.0.0/24`. Prázdné pole znamená odkudkoli.
3. Rozhodněte, zda mají zůstat **Webhooky a CI API dostupné odkudkoli
   (deploy z GitHubu funguje dál)**.
4. Uložte.

Ostatním adresám panel odpovídá jako neexistující stránka (404). Weby to
neovlivní. Omezení platí i pro Mailpit, phpMyAdmin a Adminer, protože běží
pod doménou panelu.

- Panel odmítne uložit seznam, který nezahrnuje adresu, ze které ho právě
  používáte.
- Ze serveru samotného (`127.0.0.1`) je panel dostupný vždy.
- Když webhooky vypnete, GitHub nemůže deploy spustit sám. Použijte
  automatický deploy kontrolou repozitáře, který spojení zvenku nepotřebuje,
  viz [Napojení na GitHub](/deploy/github).
- Panel, na který GitHub nedosáhne, může přijímat webhooky přes doménu
  webu: GitHub pak volá jen jednu podepsanou adresu webu, nic jiného z panelu
  přes domény webů dostupné není.

Totéž jde nastavit už při instalaci volbou `--panel-allow=10.8.0.0/24,203.0.113.7`.

::: warning Pozor
Když se z panelu zamknete (změnila se vám adresa), otevřete ho přes SSH
tunel:

```sh
ssh -L 8443:127.0.0.1:443 root@<server>
```

a v prohlížeči `https://<doména panelu>:8443`. Tam seznam adres opravte.
Omezení zruší i nové spuštění instalátoru s volbou `--panel-allow=any`.
:::

## Blokování zemí

**Zabezpečení → Firewall → Blokování zemí** zahodí nová spojení z adres
vybraných zemí. Seznamy adres se obnovují každý týden.

1. V **Blokované země** vyberte země.
2. V **Co blokovat** zvolte:
   - **Jen správu serveru (SSH, panel na vlastním portu)**: weby a pošta
     zůstanou dostupné odkudkoli,
   - **Celý server včetně webů a pošty**.
3. Uložte.

Vaše adresa v okamžiku uložení a adresy z **Přístupu k panelu** se
neblokují nikdy. Pravidla platí i po restartu serveru.

::: info Poznámka
Panel, který sdílí port 443 s weby, volba „jen správu serveru“ nechrání;
k tomu slouží **Přístup k panelu**. Rozpoznání země podle IP adresy není
dokonalé a VPN ho obejde. Berte ho jako síto proti hromadným útokům, ne
jako zámek.
:::

## Firewall

**Zabezpečení → Firewall** ukazuje pravidla firewallu (UFW) a jeho stav.

1. Zvolte **Přidat pravidlo**.
2. Zadejte **Port**, **Protokol** a **Odkud (IP nebo síť)**; prázdné pole
   znamená odkudkoli.
3. Zvolte **Povolit** nebo **Zakázat** a uložte.

Když port povolujete odkudkoli, panel ukáže, co na něm právě běží. Pokud
program běží jako root nebo odpovídá po nešifrovaném HTTP, chce otevření
potvrdit. Bezpečnější je vyplnit **Odkud**, nebo port nechat zavřený a
připojovat se SSH tunelem.

Porty SSH, 80 a 443 z panelu zakázat ani smazat nejde, abyste neodřízli
weby ani sebe. Porty pošty a DNS otevírá panel sám, když příslušný modul
nainstalujete. **Ověřit stav** načte aktuální pravidla ze serveru.

Databáze ve výchozím stavu z internetu dostupné nejsou. Jak je otevřít
jen pro vybrané adresy a s šifrováním, popisuje
[Servery a vzdálený přístup](/databases/remote-access).

## Ochrana webů {#site-protection}

Volitelná část panelu (**Zabezpečení → Ochrana webů**). Každých pár sekund
čte záznamy o požadavcích na weby a pozná:

| Co | Výchozí limit za minutu |
| --- | --- |
| příliš mnoho požadavků z jedné adresy | 1200, síť (/24, u IPv6 /48) pětkrát tolik |
| skenování: různé adresy, které na webu nejsou | 40; typické cíle jako `/.env` se počítají pětkrát |
| zkoušení hesel: odeslání na `/login`, `/wp-login.php` a podobné | 15 |
| útok z mnoha adres na celý web | 3000 a pětkrát víc, než je běžné, aspoň z 50 adres |

Obrázky, styly a skripty se počítají desetinou.

### Zapnutí

1. Stiskněte **Zapnout**. Ochrana zatím **jen hlásí** a nikoho neblokuje.
2. Po několika dnech si projděte **Poslední události**. Když v nich je
   někdo, kdo tam nepatří (velká kancelář za jednou adresou, monitoring),
   přidejte ho do **Limity a výjimky → Nikdy neblokovat**, nebo limit zvyšte.
3. U webu zvolte **Blokuje**.

Zablokovaná adresa se na čas nedostane na žádný web serveru: firewall jí
zavře porty 80 a 443, SSH zůstává. Poprvé na 15 minut, při každém návratu
do jednoho dne na čtyřnásobek, nejvýš na den. Odblokovat ji jde hned.

Nikdy se neblokuje místní síť, adresy s přístupem do panelu a skutečné
vyhledávače (Google, Bing, Seznam a další, ověřené podle jména adresy).

### Režim Pod útokem

Na hodinu zpřísní limity na čtvrtinu a blokuje i na webu, který jinak jen
hlásí. Pak se sám vypne. O útoku z mnoha adres přijde jedno upozornění
a druhé, až skončí.

### Co ochrana neumí

- Velký útok, který zahltí linku, server sám nezastaví. Pomůže poskytovatel
  nebo služba před serverem.
- Web za Cloudflare: požadavky přicházejí z jejích adres, proto se jen hlásí
  a blokovat je potřeba tam. Vlastní proxy před serverem přidejte mezi výjimky,
  jinak by se zablokovala celá.
- Přihlášení, které aplikace odesílá na jinou adresu (třeba přes Livewire),
  nepozná. Omezte ho v aplikaci.

Kdybyste si zablokovali vlastní adresu, počkejte, nebo na serveru přes SSH
spusťte `sudo nft delete table inet wspanel_shield`. Pravidla se vrátí
s dalším zablokováním, adresu proto hned přidejte mezi výjimky.

## Fail2ban

Fail2ban zablokuje adresu, ze které se někdo opakovaně neúspěšně přihlašuje
k SSH, poště nebo databázím.

**Zabezpečení → Fail2ban** ukazuje adresy, které jsou **Teď zablokované**,
i to, co fail2ban hlídá. Omylem zablokovanou adresu (třeba vlastní, po
několika chybných heslech) uvolníte tlačítkem **Odblokovat**.

## Přihlášení přes SSH {#ssh}

**Zabezpečení → SSH** ukazuje, kdo je teď k serveru připojený, a přihlášení za
posledních 24 hodin: účet, adresu a zda přišel s klíčem (jeho otisk), nebo
s heslem. Jsou tu i účty webů (SFTP a SSH), ty mají u sebe název webu.

**Ukončit** spojení odpojí a zastaví i to, co v něm běží. Přihlásit se ale jde
znovu. Chcete-li tomu zabránit, odeberte klíč, změňte heslo nebo adresu
zakažte ve [firewallu](#firewall).

**Upozornění** na nové přihlášení zapnete v **Účet → Notifikace**, u kanálu
zaškrtněte **Přihlášení na server (SSH)**. Přijde do minuty. Hlásí se jen účty
serveru, ne účty webů, a stejný účet ze stejné adresy se stejným klíčem znovu
až po hodině bez přihlášení. V zrcadle hlídá každý server sám sebe.

## Změna hesla

Nové heslo odhlásí účet ve všech ostatních prohlížečích, odebere připojené
telefony a zneplatní API tokeny; skriptům vytvořte nové. Vytvoření API
tokenu a změnu vlastního e-mailu potvrzujete heslem.

## Dvoufázové přihlášení

Dvoufázové přihlášení chrání účet i při uniklém hesle: kromě hesla chce
kód z aplikace v telefonu.

**Zapnutí pro vlastní účet:** v profilu (menu účtu vpravo nahoře) zvolte
**Zapnout dvoufázové přihlášení**, přidejte účet do ověřovací aplikace
v telefonu a uložte si záložní kódy pro případ ztráty telefonu.

**Vynucení pro ostatní:**

1. Otevřete **Server → Moduly → Dvoufázové přihlášení**.
2. V **Vyžadovat** zvolte **Nikoho**, **Klienty**, nebo **Všechny (i správce)**.
3. Uložte.

Uživatel, který dvoufázové přihlášení nemá, se po přihlášení dostane jen do
profilu, kde si ho nastaví.

::: tip Doporučení
Zapněte si dvoufázové přihlášení hned po instalaci. Je to první bod
kontrolního seznamu na **Přehledu**.
:::

## Aktualizace systému a restart {#updates}

**Zabezpečení → Aktualizace** ukáže balíčky systému k aktualizaci
(bezpečnostní zvlášť) a zda server čeká na restart kvůli novému jádru nebo
knihovnám.

- **Nainstalovat bezpečnostní** nainstaluje jen bezpečnostní aktualizace,
  **Nainstalovat vše** všechny. Jednotlivé balíčky můžete také zaškrtnout
  a aktualizovat zvlášť.
- Během instalace stránka ukazuje živý výpis apt. Po dokončení ho najdete
  pod **Výstup poslední aktualizace** (den po aktualizaci).
- **Automatické bezpečnostní aktualizace** je nainstalují samy každý den.
- Konfigurační soubory, které panel upravil, aktualizace nepřepíše.

**Restart serveru:**

1. Zvolte **Restartovat server**.
2. Vyberte **Za minutu**, nebo **V určený čas (např. v noci)**.

Naplánovaný restart stránka ukazuje i s tlačítkem **Zrušit restart**.
**Automatický restart** restartuje server sám v nastavený čas, ale jen když
automatické aktualizace přinesly něco, co se projeví až po restartu.

Na stejné stránce panel ukazuje i novou verzi WSPanelu, viz
[Aktualizace panelu](/installation/updates). Balíčky, které chcete
podržet ve stávající verzi, spravujete v
[Server → Balíčky](/server/system#packages).

::: warning Pozor
Restart serveru na chvíli vypne všechny weby, poštu i databáze. Plánujte ho
na dobu s nejmenší návštěvností.
:::

### Zranitelné balíčky {#vulnerable-packages}

Jednou denně panel porovná nainstalované balíčky se seznamem bezpečnostních
chyb Debianu a s katalogem CISA, který vede chyby zneužívané při útocích. Oba
seznamy stáhne celé, o serveru nikam nic neposílá. Výsledek je
v **Zabezpečení → Aktualizace → Zranitelné balíčky**.

Upozornění přijde hned, když balíček má chybu, kterou už útočníci používají,
a jinak až když oprava čeká na instalaci déle než den a půl. Panel sám nic
neinstaluje, o to se starají automatické bezpečnostní aktualizace nebo vy.
Kontrola umí jen Debian. Verze z jiných repozitářů (PHP, MariaDB) posuzuje
podle čísla verze, u nich může výjimečně hlásit i chybu, která je opravená.

## Audit {#audit}

**Zabezpečení → Audit** ukazuje posledních 500 operací, které panel požádal
agenta provést: kterou operaci, kdy, s jakými parametry a s jakým výsledkem. Citlivé hodnoty (obsah
`.env`, hesla, klíče, tokeny) se do auditu nezapisují.

U operace je i to, kdo ji vyvolal: uživatel, případně jeho API token nebo
telefon. Bez uživatele jsou úlohy, které panel spouští sám.

Celý log je na serveru v `/var/log/panel-agent/audit.log`. Archivuje se
měsíčně (nebo po 100 MB) a uchovává se 24 starších souborů.

::: info Poznámka
Práce přes SSH obchází panel, a proto se do auditu nezapisuje. Proto panel
u webu ukazuje, že má SSH zapnuté.
:::

## Související

- [Systém, balíčky a moduly](/server/system)
- [Soubory, SSH a SFTP](/sites/files)
- [Servery a vzdálený přístup](/databases/remote-access)
- [Aktualizace panelu](/installation/updates)

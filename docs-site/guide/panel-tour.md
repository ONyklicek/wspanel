---
description: Kde co v panelu WSPanel najdete – mapa menu, vyhledávání, přepnutí jazyka a rozdíl mezi správcem a klientem.
---

# Orientace v panelu

Panel má vlevo menu rozdělené do skupin podle toho, čeho se týkají:
hosting, pošta, síť, server, zabezpečení a váš účet. Tato stránka ukazuje,
co kde najdete.

## Mapa menu

| Menu | Co tam je |
|---|---|
| **Přehled** | u nového serveru seznam **Dokončení nastavení serveru**, dále co **Vyžaduje pozornost** (spadlé služby, neodpovídající weby, certifikáty, chyby deploye, selhané zálohy, pády herních serverů, plný disk), zátěž serveru a poslední deploye |
| **Hosting → Klienti** | klienti, jejich balíčky a limity, spotřeba, pozastavení, přihlášení jako klient |
| **Hosting → Weby** | seznam webů; detail webu se stavem, procesy, logy a akcemi a se záložkami **Deploy**, **Soubory**, **Zálohy**, **DNS** a dalšími |
| **Hosting → Databáze** | databáze, jejich zálohy, phpMyAdmin a Adminer |
| **Hosting → Databáze → Servery** | databázové servery, heslo správce databáze, přístup k databázím z internetu |
| **Hosting → Herní servery** | servery Minecraftu a Factoria: konzole, hráči, zálohy, aktualizace |
| **Hosting → Naplánované úlohy** | naplánované úlohy (cron) všech webů |
| **Pošta → Domény a schránky** | poštovní domény, schránky, aliasy, přesměrování, webmail, antispam, doručitelnost a limity odesílání |
| **Pošta → Odesílání z webů** | odesílání nebo zachytávání v Mailpitu, DKIM, SPF a DMARC, relay, fronta a log pošty |
| **Síť → DNS** | zóny na tomto serveru nebo v Cloudflare, záznamy, kontrola, sekundární DNS, DNSSEC |
| **Síť → SSL** | certifikáty všech domén a jejich stav, kořenový certifikát interní certifikační autority |
| **Server → Vytížení** | CPU, paměť, disky a síť živě i v grafech za 30 dní, vytížení podle webů |
| **Server → Logy** | záznamy služeb serveru (pošta, proxy a certifikáty, SSH, fail2ban, DNS, agent) s filtrem a živým sledováním |
| **Server → Procesy** | všechny procesy s hledáním a ukončením, co zabírá disk po složkách |
| **Server → Služby** | služby systemd včetně workerů webů: spuštění, zastavení, restart |
| **Server → Systém** | název serveru, časové pásmo, NTP, swap, síť, veřejná adresa, zdraví disků (SMART) |
| **Server → Balíčky** | hledání a instalace balíčků Debianu, podržení verze, odebrání |
| **Server → PHP** | verze PHP, rozšíření, doinstalování další verze, FrankenPHP |
| **Server → Úložiště záloh** | kopie záloh do S3, na FTP(S), SMB (NAS) nebo další disk, noční záloha serveru, klíč pro obnovu |
| **Server → Moduly** | doinstalování a odebrání modulů, databázových serverů, Valkey a Redisu; politika dvoufázového přihlášení |
| **Server → Zrcadlo** | druhý server jako zrcadlo, stav replikace, přepnutí |
| **Server → Uživatelé** | účty panelu |
| **Zabezpečení → Firewall** | pravidla firewallu, přístup k panelu z vybraných adres, blokování zemí |
| **Zabezpečení → Fail2ban** | zablokované adresy a jejich odblokování |
| **Zabezpečení → SSH** | kdo je připojený přes SSH, ukončení spojení, poslední přihlášení |
| **Zabezpečení → Aktualizace** | aktualizace WSPanelu, balíčky k aktualizaci (bezpečnostní zvlášť), automatické aktualizace, restart serveru |
| **Zabezpečení → Audit** | co přesně a kdy agent na serveru udělal |
| **Účet → Integrace** | propojení s GitHubem, připojené účty a organizace |
| **Účet → API a CLI** | API tokeny pro skripty a příkaz `wspanel` |
| **Účet → Notifikace** | kanály (e-mail, Slack, Discord, Telegram, ntfy) a události, o kterých chcete vědět |
| **Nápověda → Dokumentace** | tato příručka přímo v panelu, v jazyce panelu; funguje i bez internetu |

Některé položky se objeví, až zapnete příslušný modul: **Klienti** až
s modulem klientů, **Herní servery** s herními servery, schránky
v **Pošta → Domény a schránky** s poštovním modulem.

## Vyhledávání

Stiskněte **⌘K** (macOS) nebo **Ctrl+K** (Windows, Linux) a začněte psát.
Vyhledávání najde web nebo databázi podle názvu a otevře jejich detail.

## Jazyk panelu

Panel je česky a anglicky. Jazyk si volí každý uživatel sám:

1. Otevřete menu účtu vpravo nahoře.
2. Zvolte **English**, nebo **Čeština**.

Volba se uloží k účtu a platí na každém počítači. Nový uživatel dostane
výchozí jazyk serveru, kterým je čeština.

::: info Poznámka
**Nápověda → Dokumentace** ukazuje tuto příručku v jazyce, který máte
v panelu nastavený. Tlačítko **Online příručka** otevře stejnou stránku na
webu.
:::

## Správce a klient

Co v panelu uvidíte, záleží na roli vašeho účtu.

| | Správce | Klient |
|---|---|---|
| Weby, databáze, naplánované úlohy | všechny | jen své |
| DNS zóny a pošta | všechny | jen své |
| Herní servery | všechny | jen své |
| Klienti a balíčky | spravuje | vidí svůj balíček a spotřebu na **Přehledu** |
| Server, zabezpečení, moduly | spravuje | nevidí |
| Účty panelu | spravuje | jen své přihlášení |

Klient se přihlašuje do stejného panelu na stejné adrese. Limity jeho
balíčku panel hlídá při každé akci: když klient narazí na limit, panel mu
řekne, který to je.

::: tip Doporučení
Správce se může podívat na panel očima klienta. V **Hosting → Klienti**
otevřete klienta a zvolte **Přihlásit se jako klient**. Zpět se vrátíte
tlačítkem **Vrátit se ke správě** v pruhu nahoře.
:::

## Související

- [Základní pojmy](/guide/concepts)
- [Po instalaci](/installation/first-steps)
- [Klienti a balíčky](/clients/overview)
- [Notifikace](/server/notifications)

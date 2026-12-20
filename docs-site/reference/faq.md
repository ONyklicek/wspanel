---
description: Odpovědi na časté otázky o WSPanelu – Docker, operační systém, nároky, Windows, WordPress, zálohy, přesun z cPanelu, klienti, licence a jazyky.
---

# Časté dotazy

Krátké odpovědi na otázky, které si lidé kladou před instalací WSPanelu
a v prvních dnech provozu. Podrobnosti najdete na odkazovaných stránkách.

## Instalace a provoz

### Potřebuje WSPanel Docker?

Ne. WSPanel běží nativně na Linuxu jako běžné systémové služby (systemd),
bez kontejnerů. Weby, databáze i pošta jsou obyčejné služby Debianu, které
spravuje panel. Viz [Co je WSPanel](/guide/introduction).

### Na jakém operačním systému běží?

Na čistém serveru s **Debianem 13 (trixie)**, architektura amd64 nebo
arm64. Server může být fyzický, virtuální, nebo cloudový. Jiné distribuce
podporované nejsou. Viz [Požadavky](/installation/requirements).

### Jaký server potřebuji?

Doporučené minimum je 2 GB RAM a 20 GB disku; s antivirem ClamAV pro poštu
3 GB RAM. Skutečná potřeba záleží na počtu a náročnosti webů. Kolik server
opravdu používá, ukáže [Vytížení](/server/monitoring).

### Můžu WSPanel provozovat na Windows?

Ano, ale jen ve virtuálním stroji Hyper-V s Debianem 13. Je to plnohodnotný
Linux server, takže platí vše jako na fyzickém serveru, včetně izolace webů
a kvót. Jiná varianta na Windows (třeba WSL nebo Docker) podporovaná není.
Viz [Windows a Hyper-V](/installation/hyper-v).

### Potřebuji pro panel doménu?

Doporučujeme ji: na doméně dostane panel certifikát Let's Encrypt. Bez
domény jde panel provozovat na IP adrese a vlastním portu, nebo ve vnitřní
síti s vlastní certifikační autoritou serveru. Volbu nabídne průvodce
instalací. Viz [Instalace](/installation/install).

### Jak WSPanel aktualizuji?

Jedním příkazem na serveru; panel o nové verzi řekne sám na **Přehledu**
a v **Zabezpečení → Aktualizace**. Weby, účty ani nastavení se při
aktualizaci nemažou a weby jsou nedostupné jen pár sekund. Když se
aktualizace nepovede, vrátí server na předchozí verzi příkaz
`wspanel-rollback`. Viz [Aktualizace panelu](/installation/updates).

### Spravuje jeden panel víc serverů?

Ne, každý server má vlastní panel. Dva servery ale mohou tvořit
**zrcadlo**: druhý server drží úplnou kopii prvního a při výpadku převezme
provoz. Viz [Zrcadlo](/high-availability/mirror).

### Jak nastavím plovoucí IP?

Plovoucí IP patří k zrcadlu: drží ji vždy server, který právě obsluhuje
weby. Nejsnáz ji zadáte už při párování, v poli **Plovoucí IP** formuláře
**Nastavit jako primár**; zrcadlo ji převezme samo. Dodatečně ji nastavíte
na obou serverech v **Server → Zrcadlo → Plovoucí IP**, nebo příkazem
`sudo panel-agent -mirror-vip <adresa>`. Tlačítko se objeví, až má server roli v zrcadle (**Nastavit
jako primár** nebo **Připojit jako zrcadlo**). Postup je v [Nastavení
plovoucí IP](/high-availability/mirror#plovouci-ip), celé zrcadlo
v [Návod: nastavení zrcadla](/high-availability/mirror-setup).

### V jakých jazycích je panel?

V češtině a angličtině. Jazyk si volí každý uživatel sám v menu účtu
vpravo nahoře, takže správce může pracovat česky a klient anglicky.
Některé texty generované na serveru (komentáře v konfiguraci) zůstávají
česky.

### Pod jakou licencí WSPanel je?

Pod licencí **MIT**. Můžete ho zdarma používat, upravovat i provozovat pro
zákazníky. Zdrojový kód a vydání jsou na
[GitHubu](https://github.com/ONyklicek/wspanel).

## Weby

### Můžu hostovat WordPress?

Ano. **Weby → Nová aplikace** založí WordPress jedním klikem i s databází:
stáhne ověřenou aktuální verzi a zbytek dokončíte v jeho instalaci. Jde
také nahrát vlastní WordPress přes SFTP do webu typu čisté PHP. Pluginy,
které potřebují spouštět systémové příkazy, fungovat nebudou. Viz
[Laravel, Symfony a WordPress](/sites/frameworks).

### Jaké technologie WSPanel podporuje?

PHP (8.1–8.5) pro čisté PHP, Laravel a Symfony, včetně worker režimu na
FrankenPHP; Node.js pro Nuxt, Next.js a vlastní servery; a jako volitelný
modul Python (Django, Flask, FastAPI). K tomu workery, fronty, plánovač,
Horizon, Reverb a Valkey nebo Redis. Viz [Založení webu](/sites/create).

### Jaké databáze můžu použít?

MariaDB a PostgreSQL, volitelně i MongoDB; Laravel může používat také
SQLite. Enginy zvolíte při instalaci a další přidáte později. Ke správě
dat je k dispozici phpMyAdmin a Adminer. Viz [Databáze](/databases/overview).

### Jak se dostanu k souborům webu?

Přes SFTP (FileZilla, WinSCP, Cyberduck) nebo SSH, s klíčem nebo heslem,
a také přes správce souborů přímo v panelu. Každý web má vlastního
uživatele a soubory zůstávají vždy upravitelné. Viz
[Soubory, SSH a SFTP](/sites/files).

### Jak převedu weby z cPanelu, jiného panelu nebo serveru bez panelu?

Máte-li ke starému serveru přístup přes SSH, otevřete **Server → Přenos
webů → Z jiného serveru (SSH)**. Panel rozpozná cPanel, Plesk, DirectAdmin,
HestiaCP, ISPConfig i server bez panelu a přenese vybrané weby nebo celý
server i s databázemi. Panel jde nainstalovat i přímo na server, kde weby
běží, a převzít je na místě. Bez SSH naimportujte do webu zálohu
(`cpmove-<účet>.tar.gz` nebo archiv souborů). Všechny možnosti popisuje
[Migrace na WSPanel](/migration/overview).

### Jak nasazuji aplikace?

Z Gitu (ručně, webhookem nebo automaticky po pushi), z GitHubu napojeného
jedním kliknutím, nebo hotovým buildem z GitHub Actions. Každý deploy je
nový release; když nová verze neodpovídá, web zůstane na předchozí. Viz
[Jak deploy funguje](/deploy/overview).

## Data a bezpečnost

### Jak jsou weby zálohované?

Zálohu webu (kód, nahrané soubory, `.env` a databáze) spustíte ručně, nebo
podle plánu denně či týdně. Kopie může panel hned nahrávat mimo server (S3,
FTP/FTPS, SMB), podepsané, aby je nešlo podvrhnout. Každou noc navíc vzniká
šifrovaná záloha celého serveru, ze které obnovíte panel na novém stroji.
Viz [Zálohy a obnova](/sites/backups) a
[Zálohy mimo server](/server/offsite-backups).

### Vidí se klienti navzájem?

Ne. Každý klient vidí v panelu jen své weby, databáze a DNS zóny. Na
serveru má každý web vlastního systémového uživatele a weby nevidí ani do
souborů jiných webů téhož klienta. Viz [Klienti a balíčky](/clients/overview).

### Můžu prodávat hosting zákazníkům?

Ano, k tomu slouží volitelný modul **Klienti a balíčky**. Vytvoříte
balíčky s limity (počet webů, místo na disku, databáze, schránky)
a klienty, kteří se přihlašují do vlastní části panelu. Klienta můžete
kdykoli pozastavit. Viz [Klienti a balíčky](/clients/overview).

### Jak je panel zabezpečený?

Panel sám nemá práva roota: privilegované operace provádí agent, který zná
jen pevný seznam operací a každou zapíše do auditu. Weby jsou od sebe
izolované, panel jde omezit na vybrané adresy a k dispozici je firewall,
fail2ban, blokování zemí a dvoufázové přihlášení. Viz
[Bezpečnost](/server/security).

### Může být panel dostupný jen z kanceláře nebo VPN?

Ano. V **Zabezpečení → Firewall → Přístup k panelu** zadáte povolené
adresy a sítě; ostatním se panel nezobrazí, a weby přitom zůstanou veřejné.
Deploy z GitHubu může fungovat dál. Viz
[Bezpečnost](/server/security#panel-access).

## Pošta a DNS

### Umí WSPanel poštu?

Weby odesílají poštu s podpisem DKIM, při vývoji ji můžete zachytávat
v Mailpitu. Volitelný modul přidá plný poštovní hosting: schránky, aliasy,
webmail a antispam. Viz [Přehled pošty](/mail/overview).

### Musím DNS spravovat na serveru?

Ne. DNS můžete nechat u registrátora (panel ukáže, jaké záznamy nastavit),
spravovat v Cloudflare přímo z panelu, nebo zapnout vlastní DNS server
(PowerDNS) jako volitelný modul. Viz [DNS](/network/dns).

### Jsou certifikáty HTTPS zdarma?

Ano. Certifikáty Let's Encrypt panel vydává a obnovuje sám, jakmile doména
míří na server. Pro weby ve vnitřní síti umí vydat certifikát vlastní
certifikační autorita serveru. Viz [Certifikáty](/network/certificates).

## Související

- [Co je WSPanel](/guide/introduction)
- [Požadavky](/installation/requirements)
- [Řešení problémů](/reference/troubleshooting)

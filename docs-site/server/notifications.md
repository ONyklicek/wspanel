---
description: Jaké notifikace WSPanel posílá, jak nastavit e-mail, Slack, Discord, Telegram nebo ntfy, hlídání serveru zvenku přes Healthchecks.io a odesílání přes externí SMTP.
---

# Notifikace

Panel vám dá vědět, když web přestane odpovídat, vyprší certifikát, spadne
služba nebo se zaplní disk. Zprávy chodí e-mailem, do Slacku, Discordu,
Telegramu nebo do telefonu přes ntfy.

Každý uživatel panelu si kanály nastavuje sám v **Účet → Notifikace**.
Klient tak dostává zprávy o svých webech, správce o celém serveru.

## Co přichází

| Událost | Kdy přijde |
|---|---|
| **Nový problém** | web neodpovídá, web je v chybovém stavu, certifikát vypršel, chybí nebo brzy vyprší, spadla služba, poslední běh naplánované úlohy selhal, selhala záloha nebo její kopie do úložiště, herní server padá nebo spadl a sám se znovu spustil |
| **Problém vyřešen** | oznámený problém pominul |
| **Deploye** | deploy doběhl nebo selhal (volitelné) |
| **Přihlášení na server (SSH)** | někdo se přihlásil na server přes SSH (volitelné, jen správce), viz [Přihlášení přes SSH](/server/security#ssh) |

Správce navíc dostává zprávy o celém serveru:

- disk zaplněný na 90 % a víc,
- disk, který se při současném tempu zaplní do 14 dní,
- paměť využitá na 95 % a víc,
- přetížení (zátěž nad dvojnásobkem počtu jader),
- pošta, která čeká ve frontě přes hodinu (10 a více zpráv),
- agent panelu, který neodpovídá,
- nová verze WSPanelu (jedna zpráva),
- záloha celého serveru, která selhala.

Panel kontroluje stav každou minutu. Problém oznámí, až trvá dvě kontroly
po sobě, takže krátký jednorázový výpadek zprávu nespustí. Zprávy chodí
jen při změně stavu, ne opakovaně.

**Během aktualizace, restartu serveru a přepnutí zrcadla** a pět minut potom
panel nové problémy zadrží, protože se při nich služby samy zastavují
a spouštějí. V zrcadle to platí i pro hlášení o druhém serveru, když se
aktualizuje nebo restartuje on. Co dál nefunguje, přijde hned potom; co trvá
přes 15 minut, i mezitím.
Problém, který mezitím zmizel, najdete jen v historii.

**Restart serveru:** před plánovaným restartem přijde zpráva, že se server
restartuje, a druhá, až znovu poběží, i s tím, jak dlouho byl vypnutý. Platí to
pro restart z panelu, automatický po aktualizacích i `shutdown -r`. Okamžitý
`reboot` z příkazové řádky ohlásí až ta druhá. Když se server restartuje bez
příkazu (pád, výpadek proudu), zpráva to řekne.

**Zrcadlo:** když provoz převezme druhý server, přijde z něj jedna zpráva, a další
po návratu na hlavní server. Ohlásí se i ruční přepnutí.

**Selhané zálohy** přijdou v jedné zprávě, i když jich selže víc, třeba při
výpadku úložiště. Panel proto počká, až deset minut žádná další neselže,
nejdéle však hodinu. Že je problém vyřešen, oznámí po další povedené záloze.
Důvod selhání dostává jen správce, protože může obsahovat název úložiště
nebo cestu na serveru; klient se dozví, čeho se záloha týká.

**Herní server**, který spadl jednou a znovu běží, ohlásí jedna zpráva;
„vyřešeno“ po ní nechodí. Vypnutí příkazem v konzoli pád není.

## Přidání kanálu

1. Otevřete **Účet → Notifikace** a zvolte **Přidat kanál**.
2. V poli **Kam** vyberte druh kanálu a vyplňte údaje podle tabulky níže.
3. V poli **Posílat** zaškrtněte, které události chcete dostávat
   (výchozí jsou **Nový problém** a **Problém vyřešen**).
4. Uložte a stiskněte **Zkusit**. Na kanál přijde zkušební zpráva, která
   ukáže, jak budou upozornění vypadat.

| Kanál | Co zadat |
|---|---|
| **E-mail** | adresu příjemce. Zprávy odesílá pošta serveru jako `wspanel@<server pošty>`, nebo [externí SMTP](#external-smtp). |
| **Slack** | Incoming Webhook (`https://hooks.slack.com/services/…`) |
| **Discord** | webhook kanálu (`https://discord.com/api/webhooks/…`) |
| **Telegram** | **Token bota** od @BotFather a **Chat ID** |
| **ntfy** | téma (topic) na ntfy.sh; zprávy odebíráte v aplikaci ntfy (Android, iOS). U rezervovaného tématu i přístupový token. |

Kanálů můžete mít několik, třeba e-mail pro vše a Telegram jen pro nové
problémy. U každého kanálu je vidět, kdy naposledy poslal zprávu, a
**Poslední chyba**, pokud doručení selhalo.

## Historie {#history}

**Účet → Notifikace → Historie notifikací** ukazuje, co panel poslal za
posledních 90 dní: kdy, co, kam, **proč** (které pravidlo zprávu poslalo)
a výsledek. Správce vidí zprávy všech uživatelů, klient jen svoje.

| Výsledek | Co znamená |
|---|---|
| **odesláno** | služba zprávu převzala (u e-mailu poštovní server) |
| **čeká** | notifikace pro telefon, kterou panel ještě posílá, nejdéle hodinu |
| **selhalo** | v detailu je důvod |
| **neodesláno** | telefon byl mezitím odebraný nebo má notifikace vypnuté |
| **nikomu** | událost nastala, ale žádný kanál ji neposílá |

V zrcadle posílá každý server svoje zprávy. Při převzetí provozu se historie
obou spojí a detail říká, který server zprávu odeslal.

::: info Poznámka
Webhooky smí mířit jen na adresy uvedených služeb: panel nepošle požadavek
na libovolnou adresu. Token bota Telegramu se ukládá šifrovaně.
:::

## Hlídání serveru zvenku

Když spadne celý server (výpadek u poskytovatele, zaplněný disk, zaseknutý
systém), panel to sám oznámit nemůže. Za něj to pozná služba
[Healthchecks.io](https://healthchecks.io), stačí bezplatný účet.

1. Na healthchecks.io založte kontrolu: *Period* 5 minut, *Grace* třeba
   10 minut. Nastavte, kam má Healthchecks.io posílat upozornění (e-mail,
   SMS, Slack…).
2. Zkopírujte její *Ping URL* (`https://hc-ping.com/…`).
3. V panelu otevřete **Účet → Notifikace → Hlídání serveru zvenku** (jen
   správce) a URL vložte do pole **Ping URL kontroly**.

Panel pak každých pět minut pošle signál, že běží. Při vážném problému
(spadlá služba, nedostupný web, vypršený certifikát) pošle místo něj
hlášení o selhání se seznamem problémů. Když signály přestanou chodit,
ozve se Healthchecks.io. Stav posledního signálu vidíte na stránce
**Notifikace**.

Panel posílá signály jen na `hc-ping.com`, nikam jinam.

::: tip Doporučení
Hlídání zvenku nastavte u každého serveru v provozu. Je to jediný způsob,
jak se dozvědět o výpadku, při kterém nefunguje ani panel.
:::

## Hlášení do monitoringu {#monitoring-reports}

Server může svůj stav hlásit i do vašeho vlastního monitoringu. Oproti
Healthchecks.io tam má každá služba, worker, web, certifikát
a naplánovaná úloha vlastní kontrolu. Funkce je ve výchozím stavu vypnutá.

Potřebujete server, který hlášení přijímá. WSPanel ho neobsahuje; co musí
umět, popisuje [protokol hlášení](/developers/monitoring).

1. V monitoringu si pro tento server nechte vydat klíč.
2. V panelu otevřete **Účet → Notifikace → Hlášení do monitoringu** (jen
   správce) a vyplňte **Adresu monitoringu** a **Klíč zdroje**.
3. Volitelně vyberte weby, ze kterých se mají posílat i chyby aplikací.
   Vynechte ty s balíčkem `laravel-nyoncode-monitor`, který je hlásí sám.

Panel a agent se hlásí každou minutu; když se oba odmlčí, monitoring
pozná výpadek celého serveru. Ostatní stavy odejdou při změně a jinak se
potvrzují po půl hodině. Problém se posílá, až když ho panel potvrdí
dvěma kontrolami po sobě, stejně jako u notifikací. Když monitoring
neodpovídá, neodeslané hlášení se zopakuje.

- **Panel na privátní doméně nevadí.** Spojení vždy navazuje server;
  stačí, aby se přes HTTPS dostal na adresu monitoringu. K panelu se zvenku
  nikdo nepřipojuje.
- **Monitoring může být i v privátní síti**, když má certifikát, kterému
  tento server důvěřuje. Adresa musí začínat `https://`; přesměrování
  panel nenásleduje.
- **Jiná adresa potřebuje nový klíč.** Uložený klíč se na jiný server
  nikdy nepošle.
- **Weby se kontrolují ze serveru.** Když web běží, ale z internetu se na
  něj nedá dostat (veřejné DNS, router, poskytovatel), tahle kontrola to
  nepozná.
- **Co se odesílá:** názvy služeb, domény, stav, popis problémů a chyby
  vybraných webů. Známé tvary hesel a tokenů, e-mailové adresy a hodnoty v SQL dotazech se
  z textů předem odstraní.
  U naplánovaných úloh se posílá jen název příkazu, ne jeho parametry.
- **V zrcadle má každý server svůj klíč.** Totéž platí pro Ping URL
  Healthchecks.io. Při převzetí provozu si je server ponechá; se stejným
  klíčem by oba mluvily za jeden a výpadek jednoho by nikdo nepoznal.
  Hlásí se i záložní a odstavený server; odstavený má chybu v kontrole
  **Zrcadlo**.
- Jeden server má nejvýš 200 kontrol. Problémy toho, co se nevejde, se
  hlásí v kontrole **Ostatní problémy**, stejně jako selhané zálohy a pády
  herních serverů.

## Odesílání přes externí SMTP {#external-smtp}

E-maily panelu (notifikace e-mailem, obnova hesla) ve výchozím stavu odchází
poštou tohoto serveru. Když server poštu ven poslat nemůže, protože
poskytovatel blokuje port 25 nebo chybí reverzní záznam (PTR), pošlete je
přes externí SMTP server (Gmail, Microsoft 365, SendGrid, Mailgun, Amazon
SES, Seznam…).

1. Otevřete **Účet → Notifikace → Odesílání e-mailů** (jen správce).
2. Zapněte **Posílat přes externí SMTP server**.
3. Vyplňte:

   | Pole | Co zadat |
   |---|---|
   | **Server**, **Port** | adresa SMTP serveru a port |
   | **Šifrování** | STARTTLS (obvykle port 587), SSL/TLS (obvykle port 465), nebo žádné (jen pro důvěryhodnou síť) |
   | **Uživatel**, **Heslo** | přihlašovací údaje k SMTP |
   | **Odesílatel (adresa)**, **Odesílatel (jméno)** | adresa, kterou SMTP server dovolí použít jako odesílatele |

4. Uložte. Na vaši adresu odejde zkušební e-mail. Další kdykoli pošlete
   tlačítkem **Zkušební e-mail**.

Heslo se uloží šifrovaně a už se nezobrazí. Když nastavení později uložíte
s prázdným heslem, zůstane uložené to původní.

Nastavení platí pro celý panel. Pošta, kterou odesílají weby, jde dál svou
vlastní cestou, viz [Odesílání z webů](/mail/sending).

## Řešení problémů

**Zkušební zpráva nedorazila**
- U kanálu se podívejte na **Poslední chyba**. Nejčastěji jde o překlep ve
  webhooku nebo zrušený webhook ve Slacku či Discordu.
- U Telegramu musíte botovi nejdřív sami napsat, jinak vám zprávu poslat
  nesmí; zkontrolujte i Chat ID.

**E-mailové notifikace nechodí, ostatní kanály ano**
- Server pravděpodobně poštu ven nedoručí. Podívejte se do
  **Pošta → Odesílání z webů → Log pošty** a případně nastavte
  [externí SMTP](#external-smtp).

## Související

- [Vytížení a logy](/server/monitoring)
- [Odesílání z webů](/mail/sending)
- [Doručitelnost a antispam](/mail/deliverability)
- [Bezpečnost](/server/security)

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
| **Nový problém** | web neodpovídá, web je v chybovém stavu, certifikát vypršel, chybí nebo brzy vyprší, spadla služba, poslední běh naplánované úlohy (třeba zálohy) selhal |
| **Problém vyřešen** | oznámený problém pominul |
| **Deploye** | deploy doběhl nebo selhal (volitelné) |

Správce navíc dostává zprávy o celém serveru:

- disk zaplněný na 90 % a víc,
- paměť využitá na 95 % a víc,
- přetížení (zátěž nad dvojnásobkem počtu jader),
- pošta, která čeká ve frontě přes hodinu (10 a více zpráv),
- agent panelu, který neodpovídá,
- nová verze WSPanelu (jedna zpráva).

Panel kontroluje stav každou minutu. Problém oznámí, až trvá dvě kontroly
po sobě, takže krátký jednorázový výpadek zprávu nespustí. Zprávy chodí
jen při změně stavu, ne opakovaně.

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

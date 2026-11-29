---
description: Odesílání pošty z webů ve WSPanelu – nastavení aplikací, Mailpit, záznamy SPF, DKIM a DMARC, relay přes SMTP poskytovatele, fronta a log.
---

# Odesílání z webů

Weby na serveru posílají poštu (registrace, objednávky, reset hesla) přes
Postfix na tomto serveru. Panel aplikaci připojí sám, každou zprávu podepíše
DKIM klíčem domény a podle režimu webu ji doručí příjemci, nebo zachytí
v Mailpitu.

Všechno k odchozí poště najdete v **Pošta → Odesílání z webů**: stav pošty,
režim a DNS záznamy každého webu, Mailpit, relay, frontu a log.

## Jak aplikace poštu posílají

Nic nastavovat nemusíte. Panel zapíše přístup k poště do `.env` webu podle
typu aplikace:

| Aplikace | Co panel nastaví |
|---|---|
| **Laravel** | `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=25` (v režimu Mailpitu `1025`), `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS=noreply@<doména>` |
| **Symfony** | `MAILER_DSN=smtp://<login>:<heslo>@127.0.0.1:25` |
| **Node.js** | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS` |
| **PHP `mail()`** (WordPress, Čisté PHP) | Nic, funguje rovnou a odesílá jako `noreply@<doména>` |

Každý web má vlastní přihlášení k Postfixu. Hodnoty v `.env` neměňte ručně,
panel je při změně režimu přepíše sám. Více o proměnných v
[Proměnné prostředí](/sites/environment).

::: info Poznámka
Weby se připojují k Postfixu jen uvnitř serveru (127.0.0.1, port 25) a bez
STARTTLS, protože certifikát patří serveru pošty, ne adrese 127.0.0.1. Spojení
neopouští server, takže šifrování není potřeba.
:::

## Přepnutí mezi odesíláním a Mailpitem

1. Otevřete **Pošta → Odesílání z webů**.
2. V sekci **Weby** najděte web. Sloupec ukazuje, zda **odesílá**, nebo
   **zachytává (Mailpit)**.
3. Zvolte **Začít odesílat**, nebo **Zachytávat v Mailpitu**.
4. Restartujte web, pokud má workery nebo běží jako Node.js či worker
   aplikace. Proces aplikace a workery načtou změnu až po restartu.

## Mailpit: prohlížení zachycené pošty

Pošta webů v režimu **Zachytávat** neodejde ven, ale skončí v Mailpitu.

1. Otevřete **Pošta → Odesílání z webů**.
2. Zvolte **Otevřít Mailpit** (adresa `https://<panel>/mailpit/`).

Mailpit je přístupný jen po přihlášení do panelu. Ukazuje HTML i textovou
podobu zprávy, hlavičky, přílohy a kontrolu odkazů. Uchovává posledních
5 000 zpráv, starší se mažou samy.

Zachycené zprávy se zobrazují v izolovaném rámci. HTML z e-mailu proto nemůže
nic provést jménem přihlášeného správce.

## DNS záznamy: SPF, DKIM a DMARC {#dns}

Aby pošta z webu nepadala do spamu, potřebuje každá doména, ze které web
posílá, tři záznamy TXT.

1. Otevřete **Pošta → Odesílání z webů**.
2. U domény zvolte **Vytvořit DKIM klíč**. Klíč vzniká na pozadí.
3. Panel ukáže tabulku záznamů (**Typ**, **Název**, **Hodnota**, **K čemu**):

   | Záznam | Název | Příklad hodnoty | K čemu |
   |---|---|---|---|
   | SPF | `<doména>` | `v=spf1 ip4:203.0.113.10 ~all` | Kdo smí posílat poštu za doménu |
   | DKIM | `wspanel._domainkey.<doména>` | `v=DKIM1; k=rsa; p=…` | Veřejný klíč podpisu |
   | DMARC | `_dmarc.<doména>` | `v=DMARC1; p=quarantine; rua=mailto:postmaster@<doména>` | Co mají příjemci dělat s nepodepsanou poštou a kam posílat přehledy |

4. Záznamy vložte do DNS domény. Spravuje-li zónu tento panel, otevřete
   **DNS**, zónu domény a zvolte **Doplnit doporučené**.
5. U poskytovatele serveru nastavte reverzní záznam (PTR) IP adresy serveru
   na doménu panelu.

::: warning Pozor
Doména smí mít jen **jeden** záznam SPF. Posílá-li i odjinud (Google,
Microsoft, newsletterová služba), spojte všechny zdroje do jednoho záznamu,
například:

```txt
v=spf1 ip4:203.0.113.10 include:_spf.google.com ~all
```

Dva samostatné záznamy SPF příjemci vyhodnotí jako chybu.
:::

Má-li doména na tomto serveru schránky, míří `rua` v DMARC na
`dmarc-reports@<doména>` a panel přehledy zpracuje sám, viz
[DMARC reporty](/mail/deliverability#dmarc-reporty). Podrobně
o doručitelnosti v [Doručitelnost a antispam](/mail/deliverability).

## Relay přes SMTP poskytovatele {#relay}

Bez relaye doručuje Postfix poštu přímo na servery příjemců. To vyžaduje
čistou IP adresu s reverzním záznamem (PTR) a otevřený odchozí port 25. Mnoho
poskytovatelů port 25 blokuje a nová IP adresa nemá u příjemců žádnou
reputaci. Spolehlivější je posílat přes službu jako Mailgun, Amazon SES,
Postmark, Brevo nebo SMTP vašeho hostingu.

1. Otevřete **Pošta → Odesílání z webů** a zvolte
   **Relay (SMTP poskytovatel)**.
2. Vyplňte:

   | Pole | Hodnota |
   |---|---|
   | **SMTP server** | Server poskytovatele, např. `smtp.eu.mailgun.org`. Prázdné = doručovat přímo |
   | **Port** | `587 (STARTTLS)` (obvykle), `465 (TLS)`, `2525` nebo `25` |
   | **Uživatel** | Přihlašovací jméno u poskytovatele |
   | **Heslo / API klíč** | Heslo nebo API klíč pro SMTP |

3. Uložte. Spojení s relayem je vždy šifrované (TLS). Heslo se uloží jen na
   serveru, panel ho neuchovává.
4. Do SPF domény přidejte `include:` poskytovatele (hodnotu najdete v jeho
   dokumentaci) a u poskytovatele ověřte doménu.

Relay zrušíte tak, že pole **SMTP server** vymažete a uložíte. Pošta se pak
opět doručuje přímo.

::: tip Doporučení
Na nově zřízeném serveru nebo v cloudu začněte s relayem. Přímé doručování
se vyplatí, až má IP adresa reverzní záznam a čistou historii.
:::

## Bezpečnost odesílání

- Postfix přijímá poštu od webů **jen ze serveru samotného** a jen od
  přihlášených webů. Port 25 je při zapnutých schránkách veřejný kvůli příjmu
  pošty, ale přihlášení webů na něm zvenku nefunguje.
- **Každý web smí odesílat jen za svou doménu.** Přes SMTP to hlídá jeho
  přihlášení, přes `sendmail` (PHP `mail()`) jeho systémový uživatel. Web
  `a.cz` tedy nemůže poslat podepsanou poštu jako `b.cz`.
- DKIM se podepisuje podle ověřeného odesílatele, ne podle hlavičky `From`.
- Počet zpráv za hodinu, které smí web poslat přes své SMTP přihlášení, omezují
  [limity odesílání](/mail/deliverability#limity-odesilani).

## Fronta a log

### Fronta

Sekce **Fronta** v **Pošta → Odesílání z webů** ukáže zprávy, které čekají na
doručení, a proč (server příjemce je nedostupný nebo zprávu odložil).

1. Zvolte **Načíst frontu**.
2. U každé zprávy vidíte, kdy byla přijata, od koho, komu a důvod čekání.
3. Zprávu smažte tlačítkem **Smazat**, celou frontu zkusíte doručit znovu
   tlačítkem **Odeslat znovu**.

::: danger Nevratné
**Smazat vše** odstraní všechny zprávy ve frontě. Nebudou doručeny a nejde je
vrátit.
:::

Zprávu, kterou nejde doručit, zkouší Postfix doručit znovu až 5 dní. Pak ji
vrátí odesílateli jako nedoručenku. Čeká-li ve frontě pošta déle než hodinu,
panel pošle upozornění (viz [Notifikace](/server/notifications)).

### Log pošty

Sekce **Log pošty** ukáže doručení, odmítnutí a odložené zprávy (Postfix
a OpenDKIM). Zvolte **Načíst log**.

## Řešení problémů

| Příznak | Co zkontrolovat |
|---|---|
| Pošta odchází, ale příjemcům padá do spamu | Záznamy SPF, DKIM a DMARC v DNS, reverzní záznam (PTR). Viz [Doručitelnost a antispam](/mail/deliverability) |
| Zprávy visí ve frontě s chybou spojení | Poskytovatel blokuje odchozí port 25. Nastavte relay |
| Fronta hlásí přihlášení k relayi jako chybné | Zkontrolujte uživatele, heslo / API klíč a port u relaye |
| Aplikace nic neposílá, ale nehlásí chybu | Web je v režimu **zachytává (Mailpit)**. Zkontrolujte Mailpit, případně zvolte **Začít odesílat** a restartujte web |
| Worker posílá poštu postaru i po změně režimu | Restartujte web, workery změnu načtou až po restartu |

## Související

- [Přehled pošty](/mail/overview)
- [Doručitelnost a antispam](/mail/deliverability)
- [DNS](/network/dns)
- [Staging](/sites/staging)

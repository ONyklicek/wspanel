---
description: Jak WSPanel řeší poštu – odesílání z webů s DKIM a Mailpitem a volitelný hosting schránek s IMAP, POP3, webmailem a antispamem.
---

# Přehled pošty

WSPanel řeší poštu ve dvou částech. **Odesílání z webů** (registrace, objednávky,
reset hesla) funguje na každém serveru hned po instalaci. **Hosting schránek**
(příjem pošty, IMAP/POP3, webmail, antispam) je volitelný modul, který zapnete,
jen když chcete poštu domén provozovat na vlastním serveru.

## Dvě části pošty

| Část | Co umí | Kde ji najdete | Je potřeba zapnout? |
|---|---|---|---|
| **Odesílání z webů** | Pošta z aplikací přes Postfix, podpis DKIM, zachytávání do Mailpitu, relay přes SMTP poskytovatele, fronta a log | **Pošta → Odesílání z webů** | Ne, je vždy součástí panelu |
| **Schránky** | Poštovní domény, schránky s kvótou, aliasy, přeposílání, automatické odpovědi, webmail, poštovní programy, antispam, DMARC reporty | **Pošta → Domény a schránky** a záložka **Pošta** u webu | Ano, modul **Pošta: schránky (IMAP, POP3, antispam)** |

Bez modulu schránek nechte schránky domén u poskytovatele (Google Workspace,
Microsoft 365, Seznam a podobně) a v DNS nastavte jeho MX záznamy. Weby na
serveru přitom posílají poštu dál bez omezení.

## Zapnutí schránek {#zapnuti-schranek}

::: info Poznámka
Schránky jsou volitelný modul. Zapnete je při instalaci volbou
`--mail-hosting=yes`, nebo kdykoli později v **Server → Moduly**.
:::

Při instalaci:

```sh
sudo wspanel-install --mail-hosting=yes
```

Nebo později v panelu:

1. Otevřete **Server → Moduly**.
2. U karty **Pošta: schránky (IMAP, POP3, antispam)** zvolte
   **Nainstalovat poštu (schránky)**.
3. Instalace běží na pozadí a trvá několik minut. Panel doinstaluje Dovecot
   (IMAP, POP3, filtry Sieve), Rspamd (antispam) a webmail, otevře poštovní
   porty a Postfix začne přijímat poštu pro přidané domény.

Server pošty (adresa pro MX, IMAP a SMTP) je ve výchozím stavu doména panelu.
Jiné jméno nastavíte při instalaci volbou `--mail-host=mail.example.com`.

### Odinstalace

Modul jde zase odebrat v **Server → Moduly** volbou **Odinstalovat poštu**,
jakmile nezbývá žádná poštovní doména (**Pošta → Domény a schránky**). Odejde
Dovecot, Rspamd a webmail, zavřou se porty 25, 465, 587, 993, 995 a 4190
a Postfix se vrátí k odesílání pošty z webů, které funguje dál.

::: warning Pozor
Poštovní doménu jde odebrat jen bez schránek. Smazání schránky smaže i všechny
zprávy v ní. Před odinstalací si poštu, kterou chcete zachovat, přeneste jinam.
:::

## Dva režimy každého webu

Každý web má vlastní režim odchozí pošty:

| Režim | Kam pošta jde | Kdy ho použít |
|---|---|---|
| **odesílá** | Přes Postfix na serveru přímo příjemcům, nebo přes nastavený relay | Produkční weby |
| **zachytává (Mailpit)** | Do Mailpitu v panelu, ven neodejde nic | Vývoj, testy, staging, kopie produkce |

Režim přepnete v **Pošta → Odesílání z webů** u daného webu tlačítkem
**Začít odesílat**, nebo **Zachytávat v Mailpitu**. Proces aplikace a workery
načtou změnu po restartu webu.

Výchozí režim nových webů zvolíte při instalaci (průvodce se zeptá, případně
volba `--mail=send` nebo `--mail=capture`). Staging web zachytává poštu vždy.

::: tip Doporučení
Kopii produkčního webu (s reálnými adresami zákazníků v databázi) přepněte do
režimu **Zachytávat v Mailpitu** dřív, než na ní spustíte cokoli, co posílá
poštu. Zákazníkům tak neodejde žádná testovací zpráva.
:::

## Potřebné porty

| Port | Služba | Kdy musí být otevřený |
|---|---|---|
| 25 | SMTP, příjem pošty a odchozí doručování | Odchozí 25: odesílání bez relaye. Příchozí 25: schránky |
| 465 | SMTP s TLS pro poštovní programy | Schránky |
| 587 | SMTP se STARTTLS pro poštovní programy | Schránky |
| 993 | IMAP s TLS | Schránky |
| 995 | POP3 s TLS | Schránky |
| 4190 | Správa filtrů (ManageSieve) | Schránky |

Firewall serveru panel nastaví sám. Porty ale musí propustit i poskytovatel
serveru nebo síťový firewall před ním.

::: info Poznámka
Mnoho cloudových poskytovatelů odchozí port 25 blokuje. Weby pak doručí poštu
jen přes relay (SMTP poskytovatele), viz
[Relay přes SMTP poskytovatele](/mail/sending#relay).
:::

## Co číst dál

| Chcete… | Stránka |
|---|---|
| poslat poštu z aplikace, prohlížet zachycenou poštu, nastavit relay | [Odesílání z webů](/mail/sending) |
| zřídit poštovní doménu, schránky, aliasy, webmail a poštovní programy | [Schránky a webmail](/mail/mailboxes) |
| aby pošta nepadala do spamu, číst DMARC reporty, nastavit antispam a antivir | [Doručitelnost a antispam](/mail/deliverability) |
| vložit záznamy MX, SPF, DKIM a DMARC do DNS | [DNS](/network/dns) |

## Související

- [Odesílání z webů](/mail/sending)
- [Schránky a webmail](/mail/mailboxes)
- [Systém, balíčky a moduly](/server/system)
- [Požadavky](/installation/requirements)

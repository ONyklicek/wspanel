---
description: Poštovní domény, schránky, aliasy, přesměrování, webmail a nastavení poštovních programů ve WSPanelu, včetně externí schránky a potřebných DNS záznamů.
---

# Schránky a webmail

S modulem schránek server přijímá poštu pro vaše domény. Založíte schránky
s kvótou, aliasy a přeposílání, automatické odpovědi a každá doména dostane
vlastní webmail. Schránky jde používat v jakémkoli poštovním programu přes
IMAP, POP3 a SMTP.

::: info Poznámka
Schránky jsou volitelný modul. Zapnete je při instalaci volbou
`--mail-hosting=yes`, nebo později v **Server → Moduly** (karta
**Pošta: schránky (IMAP, POP3, antispam)**). Viz
[Přehled pošty](/mail/overview#zapnuti-schranek).
:::

## Zřízení poštovní domény

1. Otevřete **Pošta → Domény a schránky** a zvolte **Přidat doménu**.
   Poštu pro doménu webu zřídíte i přímo u webu na záložce **Pošta**
   (u `www.firma.cz` se zřídí pro `firma.cz`).
2. Zadejte doménu. Zřízení běží na pozadí.
3. V detailu domény založte schránky a aliasy.
4. Do DNS domény vložte záznamy z kapitoly [DNS záznamy](#dns).

Sloupec **DNS pro poštu** v seznamu domén ukazuje, zda DNS domény míří na
tento server. Schránky a aliasy webu jsou vidět i na záložce **Pošta** u webu,
tlačítko **Nastavení domény** odtud vede do detailu poštovní domény.

### Kdo smí doménu zřídit

Doména musí patřit vašemu webu (jeho doména, alias nebo nadřazená doména),
nebo vaší DNS zóně v panelu. Doménu, kterou používá web nebo zóna jiného
vlastníka, nezřídí nikdo, ani správce: četl by cizí poštu. Při přesunu webu
ke klientovi jde jeho pošta s ním.

Klient navíc doménu prokazuje ve veřejném DNS, protože web nebo zónu si může
v panelu založit kdokoli pro jakékoli jméno. Stačí jedno z toho:

- MX domény míří na server pošty (nebo na jeho IP adresu),
- záznam A/AAAA domény míří na tento server,
- doména je delegovaná na jmenné servery tohoto serveru,
- záznam TXT `_wspanel.<doména>` s hodnotou, kterou panel ukáže v chybě při
  přidání domény.

Doménu, na které má e-mail jiný uživatel panelu (i správce), zřídí jen správce.
Správce sám nic prokazovat nemusí. U jmen mimo veřejné DNS (`.lan`,
`.internal` a podobně) platí pro klienta jen záznam TXT, jinak mu doménu zřídí
správce.

## Schránky

### Založení schránky

1. V detailu domény zvolte **Nová schránka**.
2. Zadejte adresu, **Heslo** a **Velikost (MB)**. Prázdné heslo panel
   vygeneruje a ukáže jen jednou.
3. Nemíří-li MX domény na server pošty nebo SPF nepovoluje tento server, panel
   na to upozorní. Schránku pak založíte potvrzením
   **Založit i tak: DNS nastavím (nebo převádím poštu odjinud a MX přepnu až po přenosu)**.

Potvrzení existuje kvůli převodu pošty odjinud: schránky se založí předem
a MX se přepne, až jsou zprávy přenesené.

Heslo panel odešle na server jen jako hash (SHA512-CRYPT). V čitelné podobě se
neukládá nikde.

U klientů omezuje počet schránek a součet jejich velikostí balíček, viz
[Klienti a balíčky](/clients/overview).

### Akce u schránky

| Akce | Co dělá |
|---|---|
| **Webmail** | Otevře webmail domény rovnou přihlášený za schránku (jednorázový odkaz z panelu, bez hesla) |
| **Profil pro iPhone a Mac** | Stáhne soubor `.mobileconfig`, který nastaví účet v aplikaci Mail. Heslo si zařízení vyžádá |
| **Heslo** | Nastaví schránce nové heslo |
| **Velikost a stav** | Kvóta a volba **Přihlášení povoleno (pošta chodí vždy)**. Zablokovaná schránka se nepřihlásí a její přihlášená sezení skončí, pošta do ní ale chodí dál |
| **Přesměrování** | Přepošle příchozí poštu na jinou schránku nebo jakoukoli adresu |
| **Automatická odpověď** | Předmět, text a **Jednomu odesílateli nejvýš jednou za (dní)** |
| **Externí schránka** | Stahování pošty od jiného poskytovatele, viz [Externí schránka](#externi-schranka) |
| **Smazat schránku** | Smaže schránku i všechny zprávy v ní |

### Přesměrování

V **Přesměrování** zadejte adresy do **Přeposílat na**. Volba
**Ponechat kopii ve schránce**:

- **Ano:** zpráva se přepošle a zůstane i ve schránce.
- **Ne:** zprávy se jen přepošlou, schránka zůstane prázdná a neběží ani její
  automatická odpověď.

Automatická odpověď platí vedle filtrů, které si schránka nastaví ve webmailu.

## Aliasy a přeposílání

Alias doručí poštu na jinou adresu, i mimo server.

1. V detailu domény zvolte **Nový alias / přeposílání**.
2. Zadejte adresu aliasu a do **Doručit na (jedna adresa na řádek)** jednu či
   více cílových adres.
3. Prázdná adresa aliasu znamená **catch-all**: zachytí všechno, co nemá
   vlastní schránku.

Schránka smí odesílat i jako alias, který na ni doručuje.

::: tip Doporučení
Catch-all přitahuje spam na náhodné adresy. Zapněte ho jen tehdy, když ho
opravdu potřebujete, a raději zakládejte konkrétní aliasy.
:::

Přeposílá-li se pošta mimo server, přečtěte si
[Přeposílání mimo server (SRS)](#srs).

## Webmail

Každá poštovní doména má vlastní webmail (Roundcube) na adrese
`https://webmail.<doména>`. Společný webmail pro všechny domény neexistuje.

- Přihlašuje se jen jménem schránky: na `webmail.firma.cz` stačí `info`
  (= `info@firma.cz`). Adresa jiné domény se tam nepřihlásí.
- Ve webmailu jsou filtry (Sieve), archiv a tlačítko pro označení spamu.
  Přesun zprávy do složky Junk (z webmailu i z jakéhokoli programu) učí
  antispam, přesun ven ho učí opak.

### Zapnutí a vypnutí

Webmail se zapíná a vypíná v detailu domény tlačítkem
**Webmail a nastavení programů**, volbou **Webmail na webmail.&lt;doména&gt;**.
Nová doména ho má zapnutý.

Webmail potřebuje záznam DNS `webmail.<doména>`. Certifikát server získá sám,
jakmile na něj DNS ukazuje. Adresy `webmail.`, `autoconfig.` a `autodiscover.`
poštovní domény si nemůže vzít žádný web. Pokud některou z nich už web má,
zůstane daná funkce vypnutá.

### Změna hesla ve webmailu

Uživatel si heslo změní sám ve webmailu v **Nastavení → Heslo** se zadáním
současného hesla. Nové heslo musí mít nejméně 10 znaků. Ostatní přihlášení se
starým heslem skončí. Po pěti chybných pokusech je potřeba počkat 15 minut.

Při otevření webmailu z panelu změna hesla není k dispozici (sezení heslo
schránky nezná). Zapomenuté heslo nastaví správce nebo klient v panelu akcí
**Heslo** u schránky.

## Nastavení poštovních programů {#programy}

| Služba | Server | Port | Šifrování |
|---|---|---|---|
| IMAP | `<server pošty>` | 993 | SSL/TLS |
| POP3 | `<server pošty>` | 995 | SSL/TLS |
| SMTP (odchozí) | `<server pošty>` | 465 | SSL/TLS |
| SMTP (odchozí) | `<server pošty>` | 587 | STARTTLS |
| Filtry (ManageSieve) | `<server pošty>` | 4190 | STARTTLS |

- **Uživatelské jméno** je celá e-mailová adresa, **heslo** je heslo
  schránky. Odchozí server vyžaduje přihlášení.
- **Server pošty** je doména panelu, pokud správce při instalaci nezvolil jiné
  jméno. Jeho certifikát je stejný jako certifikát panelu a obnovuje se s ním.
- Thunderbird a Outlook si nastavení najdou samy přes `autoconfig.<doména>`
  a `autodiscover.<doména>`. Zapíná se v detailu domény tlačítkem
  **Webmail a nastavení programů**, volbou
  **Automatické nastavení poštovních programů**.
- iPhone a Mac nastavíte staženým profilem (**Profil pro iPhone a Mac**).

Neúspěšná přihlášení hlídá fail2ban, viz [Bezpečnost](/server/security).

## Externí schránka {#externi-schranka}

Když poskytovatel dává na schránku málo místa (třeba 1 GB), může pošta dál
chodit k němu a server si ji od něj stahuje. Uživatelé pak čtou poštu z tohoto
serveru a místo omezuje jen velikost schránky tady (až 1 TB) a disk.

1. Založte schránku tady se stejnou adresou a dostatečnou velikostí. MX domény
   **nechte u poskytovatele** a upozornění na DNS potvrďte
   (**Založit i tak…**).
2. U schránky zvolte **⋯ → Externí schránka**.
3. Zapněte **Stahovat poštu z externí schránky** a vyplňte:

   | Pole | Hodnota |
   |---|---|
   | **Protokol** | IMAP (doporučeno) nebo POP3 |
   | **Server, ze kterého se stahuje** | IMAP nebo POP3 server poskytovatele |
   | **Port** | Standardní 993 (IMAP) nebo 995 (POP3) |
   | **Přihlašovací jméno u poskytovatele** | Obvykle celá e-mailová adresa |
   | **Heslo k účtu u poskytovatele** | Heslo (nebo heslo pro aplikace) u poskytovatele |
   | **Smazat u poskytovatele po (počet dní)** | Kolik dní stažená pošta zůstane u poskytovatele jako pojistka. Výchozí 7, 0 = smazat hned po stažení |

4. Volitelně zapněte **Odesílat přes SMTP poskytovatele** a zadejte jeho SMTP
   server (587 STARTTLS nebo 465 TLS) a přihlášení.
5. Zvolte **Vyzkoušet spojení**. Ověří přihlášení k oběma službám bez uložení.
6. Uložte. První stažení proběhne hned, pak **každé 2 minuty**.

Jak stahování funguje:

- Spojení je vždy šifrované a certifikát poskytovatele se ověřuje.
- Server poskytovatele musí být na internetu (ne tento server ani místní síť)
  a port standardní. Jiný port nebo server v místní síti nastaví jen správce.
- Stažená pošta se doručuje jako jakákoli jiná: platí kvóta, seznamy
  odesílatelů domény, třídění spamu do Junk a automatická odpověď.
- Z IMAP serveru se stahuje jen Doručená pošta. Co už je stažené, se znovu
  nestahuje.
- V tabulce schránek je u externí schránky vidět, kdy se naposledy stahovalo
  a kdy přišla poslední pošta, případně co se nepovedlo (třeba změněné heslo
  u poskytovatele).

Odesílání přes SMTP poskytovatele:

- Odchází tak jen pošta, kterou schránka poslala po přihlášení z programu nebo
  webmailu (port 587 nebo 465). Přeposlaná pošta ani zpráva, která se za
  schránku jen vydává, přihlášení poskytovatele nikdy nepoužije.
- Odeslané zprávy zůstanou ve složce Odeslané tady.
- Přihlášení musí u poskytovatele smět odesílat za tuto adresu (obvykle je to
  účet té adresy).
- Bez této volby odchází pošta přímo z tohoto serveru. Pak musí být v SPF
  domény i tento server.

::: info Poznámka
Hesla k poskytovateli zůstávají jen na serveru, panel je neukládá. Uložené
heslo se použije jen pro stejný server, port a přihlašovací jméno. Při jejich
změně je potřeba heslo zadat znovu.
:::

## Přeposílání mimo server (SRS) {#srs}

Přeposílání ven má jeden háček. Příklad: `info@firma.cz` se přeposílá na
`petr@seznam.cz` a přijde zpráva od `jan@gmail.com`. Server ji pošle dál na
Seznam, pořád s odesílatelem `jan@gmail.com`. Seznam se podívá do SPF Gmailu,
tento server tam nenajde a zprávu odmítne nebo označí jako spam.

Server proto obálkového odesílatele přeposílané zprávy přepíše (SRS) na
`SRS0=…@<server pošty>` a nedoručenky na tuto adresu vrátí původnímu
odesílateli. Hlavička `From` se nemění, příjemce dál vidí `jan@gmail.com`.

- Odesílatelé z domén tohoto serveru (weby, poštovní domény) se nepřepisují
  nikdy.
- Přesměrování na schránku na tomto serveru se SRS netýká, doručí se přímo.
- I u běžné příchozí pošty proto může být v hlavičce `Return-Path` adresa
  v podobě `SRS0=…`. Antispam s tím počítá.

Aby přeposlaná pošta prošla SPF, potřebuje i **server pošty** vlastní záznam
SPF, například:

```txt
mail.example.net.  TXT  "v=spf1 a -all"
```

Je-li zóna serveru pošty v panelu, doplní ho **Doplnit doporučené** v DNS.
U externího DNS ho hlídá **Kontrola doručitelnosti** a přesměrování nebo alias
mimo server bez něj jde uložit jen s potvrzením.

::: warning Pozor
Používáte-li relay (SMTP poskytovatele), rozhoduje o přeposílání cizí pošty
on. Mnozí poskytovatelé ho nedovolí a přeposlané zprávy odmítnou.
:::

## DNS záznamy {#dns}

Doména se schránkami potřebuje tyto záznamy (`<server pošty>` je obvykle
doména panelu):

| Typ | Název | Hodnota | K čemu |
|---|---|---|---|
| MX | `<doména>` | `<server pošty>` | Kam se doručuje pošta domény |
| SRV | `_imaps._tcp.<doména>` | `<server pošty>`, port 993 | Programy samy najdou IMAP |
| SRV | `_pop3s._tcp.<doména>` | `<server pošty>`, port 995 | Programy samy najdou POP3 |
| SRV | `_submission._tcp.<doména>` | `<server pošty>`, port 587 | Programy samy najdou SMTP |
| CNAME | `webmail.<doména>` | `<server pošty>` | Webmail |
| CNAME | `autoconfig.<doména>` | `<server pošty>` | Automatické nastavení (Thunderbird) |
| CNAME | `autodiscover.<doména>` | `<server pošty>` | Automatické nastavení (Outlook) |
| TXT | `<doména>` | `v=spf1 …` | SPF, viz [Odesílání z webů](/mail/sending#dns) |
| TXT | `wspanel._domainkey.<doména>` | `v=DKIM1; …` | DKIM klíč domény (vznikne se zřízením domény) |
| TXT | `_dmarc.<doména>` | `v=DMARC1; p=quarantine; rua=mailto:dmarc-reports@<doména>` | DMARC a přehledy |

Spravuje-li zónu tento panel, otevřete **DNS**, zónu domény a zvolte
**Doplnit doporučené**. Panel doplní všechny záznamy najednou. U externího DNS
je opište podle detailu domény a výsledek ověřte v **Kontrola doručitelnosti**,
viz [Doručitelnost a antispam](/mail/deliverability).

## Řešení problémů

| Příznak | Co zkontrolovat |
|---|---|
| Pošta do schránky nepřichází | Záznam MX domény a sloupec **DNS pro poštu**. Port 25 musí být z internetu otevřený |
| Program se nepřihlásí | Jméno musí být celá e-mailová adresa. Schránka nesmí být zablokovaná v **Velikost a stav** |
| Webmail nejde otevřít | Záznam `webmail.<doména>` v DNS a zapnutý webmail v **Webmail a nastavení programů** |
| Přeposlaná pošta u příjemce padá do spamu | Záznam SPF serveru pošty (`v=spf1 a -all`) |
| Externí schránka hlásí chybu | Heslo u poskytovatele, u Gmailu a Microsoftu často heslo pro aplikace; **Vyzkoušet spojení** |

## Související

- [Přehled pošty](/mail/overview)
- [Doručitelnost a antispam](/mail/deliverability)
- [DNS](/network/dns)
- [Klienti a balíčky](/clients/overview)

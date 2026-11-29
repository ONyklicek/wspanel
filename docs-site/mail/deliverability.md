---
description: Jak ve WSPanelu zajistit, aby pošta nepadala do spamu – PTR, SPF, DKIM a DMARC, kontrola doručitelnosti, DMARC reporty, limity odesílání, antispam, greylisting a antivirus.
---

# Doručitelnost a antispam

Doručitelnost rozhoduje, jestli odeslaná pošta skončí ve schránce příjemce,
nebo ve spamu. Antispam chrání vaše schránky před nevyžádanou poštou. Tato
stránka popisuje obojí: co nastavit v DNS, jak ověřit výsledek a jak server
chrání odchozí i příchozí poštu.

## Aby pošta nepadala do spamu

Servery příjemců (Gmail, Outlook, Seznam…) než poštu přijmou, kontrolují čtyři
věci. Všechny musí být v pořádku:

| Kontrola | Co znamená | Kde se nastavuje |
|---|---|---|
| **PTR** (reverzní záznam) | IP adresa serveru se hlásí jménem serveru pošty | U poskytovatele serveru (ne v DNS domény) |
| **SPF** | Seznam serverů, které smí za doménu posílat poštu | Záznam TXT domény |
| **DKIM** | Elektronický podpis zprávy klíčem domény | Záznam TXT `wspanel._domainkey.<doména>` |
| **DMARC** | Co mají příjemci dělat s poštou, která neprojde SPF ani DKIM, a kam posílat přehledy | Záznam TXT `_dmarc.<doména>` |

Postup:

1. Pro domény, ze kterých jen posílají weby, vytvořte DKIM klíč a záznamy
   podle [Odesílání z webů](/mail/sending#dns). Poštovní doména se schránkami
   má DKIM klíč od svého zřízení, pošta ze schránek (programy i webmail) je
   jím podepsaná.
2. Vložte záznamy SPF, DKIM a DMARC do DNS. Spravuje-li zónu tento panel,
   zvolte v zóně **Doplnit doporučené**.
3. U poskytovatele serveru nastavte PTR IP adresy serveru na doménu panelu
   (server pošty).
4. Výsledek ověřte v **Kontrola doručitelnosti**.

::: tip Doporučení
Nová IP adresa nemá u příjemců žádnou reputaci a cloudy často blokují odchozí
port 25. Pokud pošta i přes správné záznamy padá do spamu, posílejte přes
[relay (SMTP poskytovatele)](/mail/sending#relay).
:::

## Kontrola doručitelnosti

Kontrola ukáže najednou, co kontrolují ostatní servery, než poštu přijmou, a co
ji přivede sem.

1. Otevřete **Pošta → Domény a schránky** a detail domény.
2. Zvolte **Kontrola doručitelnosti**.

Kontrola ověří:

- **MX** domény a adresu serveru pošty,
- **reverzní záznam (PTR)** IP adresy serveru,
- **SPF** domény,
- **DKIM**: porovná klíč v DNS s klíčem, kterým server skutečně podepisuje,
- **DMARC** domény,
- **SPF serveru pošty**, potřebný pro přeposílání mimo server (viz
  [SRS](/mail/mailboxes#srs)),
- tři **DNS blacklisty** (jestli IP adresa serveru není na seznamu spammerů),
- záznamy **webmailu** a automatického nastavení programů.

U každé položky uvidíte, co je špatně a jaký záznam chybí. Po opravě DNS
spusťte kontrolu znovu. Změny v DNS se mohou šířit i několik hodin.

## DMARC reporty {#dmarc-reporty}

Velké poštovní servery posílají jednou denně souhrn: kolik zpráv s vaší doménou
v adrese odesílatele dostaly, ze kterých serverů a jestli prošly kontrolou
DKIM a SPF. Z reportů poznáte, kdo za doménu posílá poštu, a jestli ji někdo
nepodvrhuje.

Doporučený záznam DMARC domény se schránkami na tomto serveru posílá reporty
na `dmarc-reports@<doména>`:

```txt
_dmarc.example.com.  TXT  "v=DMARC1; p=quarantine; rua=mailto:dmarc-reports@example.com"
```

Tato adresa nepotřebuje schránku. Server reporty předá panelu, ten je každých
pět minut zpracuje a výsledek ukáže v detailu domény v sekci **DMARC reporty**:

| Sloupec | Význam |
|---|---|
| **Odesílající server** | IP adresa serveru, který poštu s vaší doménou poslal |
| **Zpráv** | Počet zpráv |
| **Příjemce naložil** | doručil, do spamu, nebo odmítl |
| **Report od** | Kdo report poslal (Gmail, Outlook…) |
| **Za den** | Den, kterého se report týká |

Přehled nad tabulkou shrnuje posledních 30 dní. Filtr **Výsledek DMARC** →
**neprošlo (podvržená nebo špatně nastavená pošta)** ukáže, kdo posílá poštu
jménem domény bez platného podpisu. Je to buď podvržená pošta, nebo služba,
která za doménu posílá (newsletter, fakturace, helpdesk) a chybí v SPF nebo
nemá DKIM. Takovou službu doplňte do SPF a nastavte u ní DKIM.

Reporty starší 180 dní se mažou.

- Kdo chce reporty číst sám, založí schránku `dmarc-reports`. Ta má přednost
  před zpracováním v panelu.
- Doména, jejíž poštu přijímá jiný server, reporty sem dostávat nemůže. Její
  doporučený záznam DMARC proto míří na `postmaster@<doména>`.

## Limity odesílání {#limity-odesilani}

Ukradené heslo schránky nebo napadený web rozešle během chvíle tisíce zpráv.
Adresa serveru pak skončí na blacklistech a pošta nedojde nikomu. Limity určí,
kolik zpráv za hodinu smí odeslat jedna schránka a jeden web.

1. Otevřete **Pošta → Domény a schránky** (jen správce).
2. Zvolte **Limity odesílání**.
3. Nastavte:

   | Pole | Na co se vztahuje | Výchozí |
   |---|---|---|
   | **Schránka (zpráv za hodinu)** | Odesílání z poštovních programů a webmailu | 200 |
   | **Web (zpráv za hodinu)** | Web přes své SMTP přihlášení (Laravel, Symfony, Node.js) | 1 000 |

   Hodnota 0 znamená bez limitu.

Nad limit server zprávu dočasně odmítne (kód 451) a odesílatel ji zkusí doručit
později. Nic se neztratí. Limit se dobíjí průběžně během hodiny.

::: info Poznámka
Pošta odeslaná přes PHP `mail()` (WordPress, Čisté PHP) limitem neprochází.
Web, který posílá hromadné zprávy (newsletter), nastavte na SMTP, nebo pro něj
použijte specializovanou službu.
:::

## Antispam

Rspamd hodnotí každou příchozí zprávu body:

| Skóre | Co se stane |
|---|---|
| od 15 bodů | Zpráva se odmítne, příjemce ji nedostane |
| od 6 bodů | Zpráva se označí a přesune do složky **Junk** |
| méně | Zpráva se doručí do Doručené pošty |

Prahy jsou společné pro celý server. Testovací zpráva GTUBE se odmítá vždy.

Antispam se učí. Přesun zprávy do složky Junk (z webmailu i z jakéhokoli
programu) ho naučí, že jde o spam. Přesun ze složky Junk ven ho naučí opak.

### Seznamy odesílatelů domény

V detailu domény zvolte **Antispam**:

- **Nikdy do Junk:** odesílatelé, jejichž pošta nikdy nepadne do Junk.
- **Zahodit:** odesílatelé, jejichž zprávy se tiše zahodí.

Do obou polí zadejte jednu adresu nebo `@doména` na řádek.

- Seznamy platí pro každého příjemce zvlášť. Seznam jedné domény tak
  nerozhoduje o poště pro jinou doménu ve stejné zprávě.
- Povolený odesílatel platí, jen když projde SPF. Podvržená adresa odesílatele
  nestačí, Rspamd zahodí hlavičky `Authentication-Results`, které si zpráva
  přinese, a doplní vlastní.

### Ochrana odesílání

- Odesílání z poštovních programů vyžaduje přihlášení a schránka smí odesílat
  jen za sebe a své aliasy.
- Opakovaně neúspěšná přihlášení zablokuje fail2ban, viz
  [Bezpečnost](/server/security).
- Port 25 přijímá poštu z internetu, ale přihlášení webů na něm zvenku
  nefunguje: AUTH se nenabízí a ani úspěšné přihlášení zvenku nic nepřepošle.

## Greylisting a antivirus

Doplňky antispamu pro celý server zapnete v **Pošta → Domény a schránky →
Ochrana pošty** (jen správce). Rspamd hodnotí každou zprávu i bez nich.

### Greylisting

Podezřelou zprávu (od 4 bodů) od odesílatele, kterého server ještě neviděl,
poprvé odmítne na 5 minut. Skutečné poštovní servery to zkusí znovu, většina
spamu ne. Taková pošta pak dorazí o pár minut později. Běžná pošta s nízkým
skóre se nezdržuje.

### Antivirus (ClamAV)

S volbou **Antivir (ClamAV)** se každá příchozí zpráva kontroluje na viry
a nakažená se odmítne.

- Při zapnutí se ClamAV nainstaluje a stáhne databázi virů. Trvá to několik
  minut a běží na pozadí.
- Při vypnutí se ClamAV zastaví.

::: warning Pozor
ClamAV sám potřebuje asi 1 GB paměti. Server s antivirem pro poštu by měl mít
alespoň **3 GB RAM**, viz [Požadavky](/installation/requirements). Na menším
serveru může nedostatek paměti zpomalit nebo zastavit weby.
:::

## Řešení problémů

| Příznak | Co zkontrolovat |
|---|---|
| Gmail nebo Outlook dávají poštu do spamu | **Kontrola doručitelnosti**: PTR, SPF, DKIM, DMARC. Případně relay |
| Kontrola hlásí rozdílný klíč DKIM | V DNS je starý klíč. Vložte hodnotu, kterou panel ukazuje teď |
| IP adresa je na blacklistu | Zjistěte, co spam posílalo (log pošty, limity odesílání), a požádejte o vyřazení u provozovatele blacklistu. Do té doby posílejte přes relay |
| Žádné DMARC reporty | Záznam `_dmarc` musí obsahovat `rua=mailto:dmarc-reports@<doména>`. První reporty chodí až po dni |
| Pošta od nového odesílatele přichází se zpožděním | Greylisting, zdržení je jen několik minut |
| Legitimní pošta končí v Junk | Přesuňte ji z Junk ven, případně přidejte odesílatele do **Nikdy do Junk** |

## Související

- [Odesílání z webů](/mail/sending)
- [Schránky a webmail](/mail/mailboxes)
- [DNS](/network/dns)
- [Bezpečnost](/server/security)

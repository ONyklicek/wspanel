---
description: DNS ve WSPanelu – volba mezi DNS serverem na vlastním serveru (PowerDNS) a Cloudflare, přidání zóny, delegace u registrátora, úprava záznamů, sekundární DNS, DNSSEC a kontrola.
---

# DNS

WSPanel umí spravovat DNS zóny přímo **na tomto serveru** (PowerDNS) nebo
**v Cloudflare**. Když zónu do panelu přidáte, panel do ní sám zapisuje
záznamy pro weby a poštu. Zónu ale v panelu mít nemusíte: když zůstane
u registrátora, panel aspoň ukáže, jaké záznamy nastavit, a ověří je.

DNS zóny najdete v **Síť → DNS**.

## Která možnost je pro vás

| | Tento server (PowerDNS) | Cloudflare | Jen u registrátora |
|---|---|---|---|
| Záznamy upravujete | v panelu | v panelu (přes API) | u registrátora |
| Panel doplní záznamy webů a pošty | ano | ano | ne, jen je ukáže |
| Co nastavit u registrátora | nameservery na tento server | nameservery Cloudflare | nic |
| Při výpadku serveru | doména neodpovídá ani v DNS | DNS běží dál | DNS běží dál |

::: tip Doporučení
Pokud už doménu máte v Cloudflare, připojte ji tam. DNS pak běží nezávisle na
serveru. Lokální DNS server se hodí, když chcete mít vše na jednom místě; pak
zvažte i [sekundární DNS](#sekundarni-dns).
:::

### Zapnutí DNS serveru na tomto serveru

::: info Poznámka
DNS server (PowerDNS) je volitelný modul. Zapnete ho při instalaci volbou
`--dns=powerdns`, nebo později v **Server → Moduly → Nainstalovat DNS server**.
Instalace běží na pozadí a otevře ve firewallu port 53 (UDP i TCP).
:::

Server odpovídá jen za zóny, které spravuje panel, a nic jiného nepřekládá
(není to rekurzivní resolver). Odinstalovat ho jde v **Server → Moduly**, až na
serveru nezbude žádná zóna.

## Přidání zóny

1. Otevřete **Síť → DNS** a zvolte **Přidat zónu**.
2. Zadejte **Doménu**, například `example.com`.
3. Vyberte, **Kde je zóna**:
   - **Tento server (PowerDNS)**: zadejte **Nameservery**. Výchozí jsou
     `ns1.<panel>` a `ns2.<panel>` a oba míří na tento server.
   - **Cloudflare**: vložte **Cloudflare API token** (viz níže). Zóna zůstává
     v Cloudflare a panel ji upravuje přes API.
4. Nechte zapnuté **Rovnou přidat doporučené záznamy**. Panel přidá:
   - A/AAAA na tento server,
   - CAA pro Let's Encrypt a ZeroSSL,
   - SPF a DMARC, a pokud má doména DKIM klíč, i DKIM.
5. Potvrďte.

### Token pro Cloudflare

1. V Cloudflare otevřete **My Profile → API Tokens → Create Token**.
2. Zvolte šablonu **Edit zone DNS**.
3. Omezte token jen na danou zónu (oprávnění Zone:Read a DNS:Edit).
4. Token vložte do panelu. Panel ho ukládá šifrovaně.

## Delegace u registrátora

Platí jen pro zóny **na tomto serveru**. Aby se svět na doménu ptal vašeho
serveru, nastavte u registrátora domény jako nameservery `ns1.<panel>`
a `ns2.<panel>` (nebo jména, která jste zadali při přidání zóny). Detail zóny
ukazuje, co přesně nastavit (**U registrátora nastavte**).

Pokud jsou nameservery ve stejné doméně jako zóna (například `ns1.example.com`
pro `example.com`), registrátor bude chtít i jejich IP adresy, takzvané glue
záznamy. Zadejte veřejnou IP adresu serveru.

::: info Poznámka
Změna nameserverů u registrátora se projeví obvykle během několika hodin,
někdy až za den nebo dva. Do té doby se některé resolvery ptají ještě starých
nameserverů.
:::

## Úprava záznamů

Na detailu zóny v tabulce **Záznamy** můžete záznamy přidat (**Přidat záznam**),
upravit (**Upravit**) a smazat (**Smazat**). Záznamy se spravují po skupinách:
všechny hodnoty jednoho názvu a typu dohromady, jedna hodnota na řádek.

**Název:** `@` nebo prázdné pole znamená doménu samotnou, jinak například
`www`, `mail` nebo `_dmarc`.

| Typ | Příklad hodnoty |
|---|---|
| A | `203.0.113.10` |
| AAAA | `2001:db8::10` |
| CNAME | `example.com` (nejde použít na kořeni domény) |
| MX | `10 mx1.mailprovider.com` |
| TXT | `v=spf1 ip4:203.0.113.10 ~all` (bez uvozovek; dlouhé hodnoty se rozdělí samy) |
| SRV | `10 5 5060 sip.example.com` |
| CAA | `0 issue "letsencrypt.org"` |
| NS | `ns1.example.net` |

Tlačítko **Doplnit doporučené** na detailu zóny kdykoli později přidá
doporučené záznamy, které v zóně chybí.

### Záznamy, které potřebuje web

Záložka **DNS** na detailu webu ukáže, co web v DNS potřebuje: A/AAAA pro jeho
domény, CAA, SPF, DMARC (a DKIM) a s poštou i MX, SRV a záznamy pro webmail.
U každého záznamu vidíte, jestli v zóně je, chybí, nebo má jinou hodnotu.

- **Doplnit chybějící** zapíše do zóny spravované panelem, co chybí. Záznam
  s jinou hodnotou panel nepřepíše, jen ho ukáže.
- **Spravovat DNS v panelu** založí zónu, pokud web ještě žádnou nemá.
- **DNS spravuji jinde (u registrátora)** ukáže tabulku připravenou pro
  formuláře registrátorů (název, priorita, hodnota, stav ve veřejném DNS).

Více v [Domény a HTTPS](/sites/domains-ssl).

## Sekundární DNS

Když DNS běží jen na tomto serveru, jeho výpadek vezme s sebou weby i poštu
všech domén. Proto je dobré mít druhý, sekundární DNS server, který drží kopii
zón (u jiného poskytovatele nebo na druhém stroji).

1. Otevřete **Síť → DNS** a zvolte **Sekundární DNS** (jen správce).
2. Do **IP adresy sekundárních serverů** zadejte jejich adresy. Jen ty si smí
   zóny stáhnout (přenos zóny AXFR) a při každé změně dostanou upozornění
   (NOTIFY).
3. Do **Jejich jména (NS)** zadejte jejich jména. Nové zóny je dostanou jako
   nameservery vedle `ns1.<panel>`.
4. Na sekundárním serveru nastavte tento server jako primární (master) pro
   dané zóny.

U zón založených dřív doplňte jména sekundárních serverů do NS záznamů zóny
a také u registrátora.

## DNSSEC

DNSSEC podepisuje odpovědi DNS, takže je nikdo cestou nepodvrhne. Platí pro
zóny na tomto serveru.

### Zapnutí

1. Na detailu zóny zvolte **DNSSEC**.
2. Zapněte **Podepisovat zónu (DNSSEC)** a uložte. Zóna se začne podepisovat.
3. Panel ukáže **DS záznam pro registrátora**. Vložte ho u registrátora domény.

Resolvery začnou podpisy ověřovat, až když je DS záznam u registrátora.

### Vypnutí

::: warning Pozor
Doména s DS záznamem u registrátora a bez podpisů v zóně přestane fungovat:
resolvery ji odmítnou jako podvrženou. Vypínejte proto v tomto pořadí.
:::

1. Odeberte DS záznam u registrátora.
2. Počkejte, až uplyne jeho TTL (obvykle hodiny až den).
3. Na detailu zóny v okně **DNSSEC** zaškrtněte **DS záznam u registrátora jsem
   odebral (a uplynulo jeho TTL)** a vypněte podepisování.

## Kontrola

Na detailu zóny zvolte **Kontrola DNS**. Panel ověří přes veřejné DNS, že:

- A záznam míří na tento server,
- nameservery jsou delegované (u zón na tomto serveru),
- existuje SPF a DMARC.

Změny se šíří podle TTL záznamů, obvykle minuty až hodiny.

### Kontrola před zapnutím funkcí

Funkce, které bez DNS nefungují, se před zapnutím podívají do veřejného DNS:

| Funkce | Co musí být v DNS |
|---|---|
| nová další nebo přesměrovaná doména webu | míří na server (kvůli certifikátu) |
| přepnutí HTTPS na Let's Encrypt | doména webu a jeho další domény míří na server |
| webmail a automatické nastavení poštovních programů | `webmail.`, `autoconfig.`, `autodiscover.` míří na server |
| přeposílání schránky nebo alias mimo server | SPF poštovního serveru |

Pokud něco chybí, okno to ukáže. Uložit jde i tak, po potvrzení volby
**Zapnout i tak**: DNS často nastavujete hned potom. Domény vnitřní sítě
(`.local`, `.test`, `.lan`…) a server bez nastavené veřejné IP adresy se
nekontrolují.

## Odebrání zóny

Na detailu zóny zvolte **Odebrat zónu**. Zóna zmizí z panelu. U zóny na tomto
serveru můžete zaškrtnout i **Smazat zónu i z DNS serveru**.

::: danger Nevratné
Smazáním zóny z DNS serveru přestane doména fungovat, pokud na server míří
nameservery. Před smazáním přesuňte delegaci jinam.
:::

## Řešení problémů

**Kontrola hlásí, že nameservery nejsou delegované.** Změna u registrátora se
ještě nerozšířila, nebo chybí glue záznamy. Ověřte nastavení u registrátora
a počkejte několik hodin.

**Cloudflare odmítá změny.** Token nemá potřebná oprávnění nebo je omezený na
jinou zónu. Vytvořte nový token podle šablony **Edit zone DNS**.

**Doména přestala fungovat po vypnutí DNSSEC.** U registrátora zůstal DS
záznam. Odeberte ho, nebo podepisování znovu zapněte.

## Související

- [Domény a HTTPS](/sites/domains-ssl)
- [Certifikáty](/network/certificates)
- [Doručitelnost a antispam](/mail/deliverability)
- [Windows DNS](/high-availability/windows-dns)

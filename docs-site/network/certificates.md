---
description: HTTPS certifikáty ve WSPanelu – Let's Encrypt a jeho automatická obnova, interní certifikační autorita pro vnitřní síť a instalace jejího kořenového certifikátu, vlastní certifikáty a řešení problémů s vydáním.
---

# Certifikáty

Každý web ve WSPanelu běží jen přes HTTPS. Certifikáty panel vydává
a obnovuje sám: pro veřejné domény od Let's Encrypt, pro vnitřní síť od
vlastní certifikační autority serveru. Přehled všech certifikátů najdete
v **Síť → SSL**.

## Odkud certifikát je

| Typ | Pro koho | Co je potřeba |
|---|---|---|
| **Let's Encrypt** | veřejné domény | doména míří na server a porty 80 a 443 jsou dostupné z internetu; zdarma, obnovuje se sám |
| **Interní certifikační autorita** | vnitřní síť, intranet, testy (`intranet.firma.lan`) | zařízení, která web otevírají, jednou nainstalují kořenový certifikát serveru |
| **Vlastní certifikát** | firemní CA, zakoupený certifikát | vložíte certifikát a soukromý klíč; obnovu hlídáte sami |

Typ certifikátu volíte u každého webu: detail webu → **Nastavení → Domény
a HTTPS → HTTPS** (okno **HTTPS / certifikát**, volba **Odkud je
certifikát**). Web s doménou vnitřní sítě (`.lan`, `.local`, `.internal`,
`.test`…) dostane interní certifikát automaticky, protože Let's Encrypt pro
takové domény certifikát vydat nemůže.

Podrobný postup u webu popisuje [Domény a HTTPS](/sites/domains-ssl).

## Přehled certifikátů

Stránka **Síť → SSL** (jen správce) ukazuje certifikát každé domény na
serveru:

| Sloupec | Význam |
|---|---|
| **Doména** | doména webu, další domény i panel |
| **Stav** | **platný**, **brzy vyprší**, **vypršel**, nebo **chybí**; po najetí myší se ukáže poslední chyba vydání |
| **Typ** | Let's Encrypt, **interní CA**, nebo **vlastní certifikát**, a kdo ho vydal |
| **Platí do** | datum konce platnosti |

**Ověřit stav** načte aktuální stav všech certifikátů hned, bez čekání na
pravidelnou kontrolu.

### Obnova

Certifikáty od Let's Encrypt a z interní CA se obnovují automaticky, zhruba
když jim zbývá třetina platnosti. Nemusíte nic dělat.

Stav **brzy vyprší** znamená:

- u **Let's Encrypt a interní CA**, že automatická obnova už nějakou dobu
  selhává (zbývá méně než pětina platnosti). Zjistěte příčinu, viz [Řešení
  problémů](#reseni-problemu),
- u **vlastního certifikátu**, že do konce platnosti zbývá méně než 14 dní.
  Nahrajte nový.

Problémy s certifikáty (vypršel, chybí, brzy vyprší) panel ukazuje na
**Přehledu** a posílá je jako [notifikace](/server/notifications).

## Interní certifikační autorita

Interní certifikační autorita (CA) je vlastní autorita tohoto serveru. Hodí se
všude, kde Let's Encrypt nejde použít:

- weby jen ve vnitřní síti (intranet, `*.firma.lan`),
- panel dostupný jen z vnitřní sítě nebo přes IP adresu a port, například
  `https://10.0.0.5:8443`,
- testovací a vývojové instalace.

Volba instalace `--local-certs` dá interní certifikát jen panelu. Panel tak
může být třeba na `panel.firma.local` a weby na veřejných doménách mít
certifikát od Let's Encrypt.

::: info Servery nainstalované s `--local-certs` ve verzi 1.29.2 nebo starší
Interní certifikát tam měly všechny weby, i když v nastavení bylo Let's
Encrypt. Po aktualizaci jim zůstane a nastavení ho ukáže. Weby na veřejných
doménách přepněte na Let's Encrypt v **Nastavení → Domény a HTTPS → HTTPS**.
:::

Autorita vznikne s prvním webem, který interní certifikát používá. Certifikáty
vydává a obnovuje sama.

Prohlížeč interní CA zpočátku nezná, a tak web označí jako nedůvěryhodný. To
vyřešíte jednorázovou instalací **kořenového certifikátu** na každé zařízení,
které má weby používat.

### Stažení kořenového certifikátu

1. Otevřete **Síť → SSL**.
2. Zvolte **Kořenový certifikát (interní CA)**.
3. Okno ukáže název autority, datum **Platí do** a **Otisk SHA-256**.
4. Zvolte **Stáhnout wspanel-root-ca.crt**.

::: warning Pozor
Po stažení ověřte, že otisk souboru sedí s otiskem v panelu. Kořenový
certifikát instalujte jen na zařízení, která mají weby používat: zařízení pak
věří všemu, co tato autorita vydá.
:::

Otisk souboru zjistíte například takto:

```sh
openssl x509 -in wspanel-root-ca.crt -noout -fingerprint -sha256
```

### Instalace kořenového certifikátu

::: details Windows
1. Dvakrát klikněte na `wspanel-root-ca.crt`.
2. Zvolte **Nainstalovat certifikát**.
3. Jako umístění vyberte **Místní počítač**.
4. Zvolte **Všechny certifikáty umístit v následujícím úložišti** a vyberte
   **Důvěryhodné kořenové certifikační autority**.
5. Dokončete průvodce.

Ve firemní síti certifikát rozešlete skupinovou politikou (GPO).
:::

::: details macOS
1. Otevřete `wspanel-root-ca.crt`. Otevře se aplikace Klíčenka.
2. Certifikát přidejte do klíčenky **Systém**.
3. Dvakrát klikněte na certifikát, rozbalte **Důvěra** a u položky „Při
   použití tohoto certifikátu“ zvolte **Vždy důvěřovat**.
4. Zavřete okno a potvrďte heslem.
:::

::: details Linux (Debian, Ubuntu)
```sh
sudo cp wspanel-root-ca.crt /usr/local/share/ca-certificates/
sudo update-ca-certificates
```

Firefox má vlastní úložiště certifikátů: **Nastavení → Soukromí a zabezpečení →
Certifikáty → Zobrazit certifikáty → Autority → Importovat**.
:::

::: details iPhone a iPad
1. Otevřete soubor (například z e-mailu nebo v Safari).
2. Otevřete **Nastavení → Profil stažen → Instalovat**.
3. Pak **Obecné → Informace → Nastavení důvěry certifikátů** a zapněte důvěru
   pro certifikát WSPanelu.
:::

::: details Android
1. Zkopírujte soubor do telefonu.
2. Otevřete **Nastavení → Zabezpečení → Šifrování a pověření → Nainstalovat
   certifikát → Certifikát CA** a vyberte soubor.

Přesné názvy položek se liší podle výrobce telefonu.
:::

Ve firemní síti můžete certifikát na počítače a telefony rozeslat centrálně
přes GPO nebo MDM.

## Vlastní certifikát

Pro firemní CA nebo zakoupený certifikát zvolte u webu v okně **HTTPS /
certifikát** možnost **Vlastní certifikát** a vložte:

- **Certifikát (PEM, včetně mezilehlých)**: certifikát domény a za ním
  mezilehlé certifikáty,
- **Privátní klíč (PEM, bez hesla)**.

Panel ověří, že certifikát a klíč k sobě patří, že certifikát platí a že
pokrývá doménu webu. Soukromý klíč zůstává jen na serveru a nezapisuje se do
auditu.

Vlastní certifikát se neobnovuje sám. Panel upozorní 14 dní před koncem
platnosti; pak nahrajte nový stejným postupem.

## Řešení problémů

Když certifikát od Let's Encrypt nevzniká, zvolte v **Síť → SSL** u domény
**Proč se nevydává?**. Panel ověří, kam doména ve veřejném DNS míří a jestli
je port 443 otevřený.

**Doména nemíří na server.** Let's Encrypt ověřuje, že doménu ovládáte, tím,
že se připojí na adresu z DNS. Nastavte záznam A (a případně AAAA) na
veřejnou IP adresu serveru, viz [DNS](/network/dns). Pozor na záznam AAAA: pokud
existuje a míří jinam, nebo server IPv6 nemá, ověření selže. Změny DNS se
šíří podle TTL, obvykle minuty až hodiny.

**Port 80 nebo 443 je zavřený.** Ověření probíhá z internetu na portech 80
a 443. Firewall serveru je má otevřené od instalace; zkontrolujte firewall
poskytovatele serveru nebo přesměrování portů na routeru.

::: info Poznámka
Za NATem nebo CDN (například s proxy Cloudflare) se veřejná adresa liší od
adresy serveru a kontrola může hlásit nesoulad, i když je vše v pořádku.
Veřejnou adresu serveru nastavíte v **Server → Systém → Veřejná adresa**.
:::

**Záznam CAA nepovoluje Let's Encrypt.** Pokud má doména záznam CAA, musí
povolovat `letsencrypt.org` (doporučené záznamy panelu přidají CAA pro
Let's Encrypt i ZeroSSL).

**Příliš mnoho pokusů (rate limit).** Let's Encrypt omezuje počet vydaných
certifikátů i neúspěšných pokusů o ověření. Po sérii neúspěchů vydávání na
čas pozastaví. Opravte příčinu (DNS, porty) a počkejte; panel to zkusí znovu
sám.

**Doména vnitřní sítě.** Pro `.lan`, `.local`, `.test` a podobné domény
Let's Encrypt certifikát nevydá. Použijte interní certifikační autoritu.

**Prohlížeč hlásí nedůvěryhodný certifikát u webu s interní CA.** Na zařízení
není nainstalovaný kořenový certifikát, nebo (ve Firefoxu) není v jeho
vlastním úložišti. Viz [Instalace kořenového
certifikátu](#instalace-korenoveho-certifikatu).

Podrobnosti o vydávání najdete v **Server → Logy** (záznamy proxy
a certifikátů).

## Související

- [Domény a HTTPS](/sites/domains-ssl)
- [DNS](/network/dns)
- [Bezpečnost](/server/security)
- [Notifikace](/server/notifications)

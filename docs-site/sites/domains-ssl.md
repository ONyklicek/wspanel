---
description: Další domény webu, přesměrované domény a cesty, ochrana heslem a IP adresou, jeden web na více doménách a HTTPS certifikát webu ve WSPanelu.
---

# Domény a HTTPS

Každý web má jednu hlavní doménu a může odpovídat na dalších doménách,
přesměrovávat staré adresy a mít vlastní certifikát. Všechno to zpracuje
proxy ještě před aplikací, takže to funguje stejně pro PHP, FrankenPHP, Node
i Python weby.

Přehled najdete na detailu webu v **Nastavení → Domény a HTTPS**. Tlačítko
**Domény a přístup** otevře úpravu domén, přesměrování a ochrany, tlačítko
**HTTPS** výběr certifikátu.

## Další domény webu

Web odpovídá i na dalších doménách se stejným obsahem, např. `example.cz`
vedle `example.com`.

1. Otevřete **Nastavení → Domény a HTTPS → Domény a přístup**.
2. Do **Další domény webu** přidejte domény, jednu po druhé.
3. Uložte. Nové domény dostanou certifikát během chvíle.

- Každá další doména musí mířit na server. Je-li její zóna spravovaná
  panelem, záznam A/AAAA se zapíše sám.
- Každá doména dostane vlastní certifikát.
- Doménu, kterou už používá jiný web nebo jiný klient, panel odmítne.
- U klientů počet dalších domén omezuje balíček
  ([Klienti a balíčky](/clients/overview)).

## Přesměrované domény

Pro `www.example.com`, starou doménu nebo překlep použijte **Přesměrované
domény**. Odpovídají trvalým přesměrováním (308) na hlavní doménu, i s cestou
a parametry: `https://www.example.com/kontakt?x=1` vede na
`https://example.com/kontakt?x=1`.

Přesměrovaná doména také musí mířit na server, aby pro ni šel vydat
certifikát.

## Přesměrování cest

Ve stejném okně v **Pravidla přesměrování** přidejte **Přidat přesměrování**:

| Pole | Příklad | Poznámka |
|---|---|---|
| **Z cesty** | `/stara-stranka`, `/blog/*` | začíná lomítkem; `/blog/*` přesměruje celou sekci |
| **Na** | `/nova-stranka`, `https://jiny-web.cz/` | cesta na tomto webu nebo celá adresa |
| **Typ** | 301, 302, 307, 308 | 301 a 308 jsou trvalé, 302 a 307 dočasné; 307 a 308 zachovají metodu (POST zůstane POST) |

Složitější přepisy (podle hlaviček, regulárních výrazů) zapíšete v **Pravidla
webserveru** ([Další nástroje webu](/sites/tools)).

## Ochrana heslem a IP adresou, hlavičky

V okně **Domény a přístup** jsou i:

- **Heslo:** na celý web, nebo jen na část (např. `/admin`), s uživatelským
  jménem. Panel si heslo nepamatuje, na serveru je jen jeho otisk (bcrypt).
  Při další úpravě nechte pole prázdné a heslo zůstane.
- **Povolené IP adresy:** jen tyto adresy či sítě (jedna na řádek) otevřou web
  nebo zvolenou cestu (např. `/wp-admin`). Ostatní dostanou 403. Prázdné
  znamená kdokoli.
- **Hlavičky:** HSTS, sada bezpečnostních hlaviček (nosniff, SAMEORIGIN,
  Referrer-Policy, Permissions-Policy) a vlastní hlavičky, třeba
  `X-Robots-Tag: noindex` pro testovací web.

::: warning Pozor
HSTS říká prohlížeči, aby web rok otevíral jen přes HTTPS. Zapněte ho, až
HTTPS na všech doménách webu spolehlivě funguje.
:::

Konfiguraci před použitím ověří server. Neplatná se nepoužije a platí dál
předchozí stav.

## Komprese {#komprese}

Proxy před aplikací komprimuje textové odpovědi (HTML, CSS, JavaScript, JSON,
SVG, písma) formátem **zstd** nebo **gzip**, podle toho, co prohlížeč umí.
Nastavuje se v **Nastavení → Komprese**:

- **Komprese za běhu:** *výchozí* hodí se pro většinu webů. *Rychlá* méně
  zatěžuje procesor (vytížený server, velké odpovědi API), *silnější* zmenší
  přenos o pár procent víc. *Vypnutá* je pro aplikace, které komprimují samy.
- **Předkomprimovat statické soubory při deployi** (jen weby v režimu
  Classic): textové soubory ve `public/` nad 1 kB dostanou při každém deployi
  kopii `.br` (Brotli na nejvyšší úrovni) a `.gz`. Server je posílá tak, jak
  jsou, takže návštěvník dostane Brotli a procesor při požadavku nic
  nekomprimuje. Soubory `.br` a `.gz`, které vytvořil už build (Vite a další),
  panel nepřepisuje. Při vypnutí předkomprese panel odebere jen své kopie.

::: warning Ruční úpravy souborů
Kopie se dělají při deployi. Když soubor upravíte přes SFTP, server dál posílá
starou kopii. Pak klikněte na **Předkomprimovat znovu**: zastaralé kopie se
vytvoří znovu a kopie smazaných souborů zmizí.
:::

**Změřit** stáhne přes proxy úvodní stránku a první styl a skript, které
načítá, jednou bez komprese a jednou jako prohlížeč. Ukáže použitý formát a
kolik se ušetřilo. Stejný údaj je i v přehledu webu v sekci **Výkon a
ladění**.

## Jeden web na více doménách (Laravel `Route::domain`) {#jeden-web-na-vice-domenach}

Další domény webu (ne přesměrované) obslouží tatáž aplikace a ta vidí, na
jakou doménu požadavek přišel. Jedna aplikace Laravel tak může obsluhovat
několik webů. Například web `aaa.example.cc` s další doménou `bbb.example.cc`:

```php
Route::domain('aaa.example.cc')->group(base_path('routes/aaa.php'));
Route::domain('bbb.example.cc')->group(base_path('routes/bbb.php'));
```

Co platí:

- Aplikace dostane původní hlavičku `Host` (`request()->getHost()`), ví, že
  jde o HTTPS (`request()->isSecure()` je `true`), a zná skutečnou IP
  návštěvníka (`request()->ip()`). `TrustProxies` v aplikaci nastavovat
  netřeba. Hlavičky `X-Forwarded-*` od návštěvníka proxy zahodí, takže je nejde
  podvrhnout.
- `url()` a odkazy na běžné routy vznikají na doméně, na kterou návštěvník
  přišel. `route()` u routy s `Route::domain()` vytvoří adresu její domény
  (z `aaa` jde odkázat na `bbb`).
- Route jedné domény na druhé neodpoví (404).
- `APP_URL` je jen jedna (hlavní doména). Použije se tam, kde žádný požadavek
  není: ve frontách, plánovači a e-mailech odeslaných z konzole.
- Přihlášení (cookie session) platí pro každou doménu zvlášť. Má-li platit
  pro všechny subdomény jedné domény, nastavte v **Prostředí**
  `SESSION_DOMAIN=.example.cc` (u SPA se Sanctum i `SANCTUM_STATEFUL_DOMAINS`).
- Platí to v režimu Classic i Worker (FrankenPHP/Octane) a stejně tak pro
  Node a Python weby.

## HTTPS a certifikát webu

Každý web běží jen přes HTTPS. Certifikát zvolíte při založení a změníte
v **Nastavení → Domény a HTTPS → HTTPS**.

| Volba | Pro koho | Co je potřeba |
|---|---|---|
| **Let's Encrypt** | veřejné domény | doména míří na server a porty 80 a 443 jsou dostupné z internetu; vydává a obnovuje se sám, zdarma |
| **Interní certifikační autorita** | vnitřní síť, intranet, testy (`intranet.firma.lan`) | počítače, které web otevírají, jednou nainstalují kořenový certifikát serveru |
| **Vlastní certifikát** | firemní CA, zakoupený certifikát | vložíte certifikát (PEM, i s mezilehlými) a soukromý klíč bez hesla |

### Vlastní certifikát

1. Zvolte **Vlastní certifikát**.
2. Vložte **Certifikát (PEM, včetně mezilehlých)** a **Privátní klíč (PEM, bez
   hesla)**.
3. Uložte. Panel ověří, že klíč k certifikátu patří a certifikát platí pro
   domény webu.

Soukromý klíč zůstává jen na serveru a nezapisuje se do auditu. Vlastní
certifikát se sám neobnovuje: panel upozorní 14 dní před vypršením a nový
nahrajete stejným postupem.

### Interní certifikační autorita

Kořenový certifikát stáhnete v **Síť → SSL**. Na počítače ho nainstalujete
jednou a pak jim budou věřit všechny weby s interním certifikátem. Postup pro
Windows, macOS, Linux a Firefox popisuje stránka
[Certifikáty](/network/certificates).

::: tip Doporučení
Při přepnutí z interního nebo vlastního certifikátu na Let's Encrypt panel
zkontroluje, že domény webu ve veřejném DNS míří na server. Opravte DNS dřív,
než certifikát přepnete.
:::

## Řešení problémů

- **Certifikát Let's Encrypt se nevydá:** doména nemíří na server, nebo port
  80/443 není z internetu dostupný (firewall, NAT). Zkontrolujte záložku
  **DNS** webu: u adres ukazuje, kam míří ve veřejném DNS.
- **Prohlížeč hlásí nedůvěryhodný certifikát u interní domény:** na počítači
  chybí kořenový certifikát serveru ([Certifikáty](/network/certificates)).
- **Další doménu nejde přidat:** používá ji už jiný web, nebo je vyčerpaný
  limit balíčku.

## Související

- [Certifikáty](/network/certificates)
- [DNS](/network/dns)
- [Založení webu](/sites/create)
- [Proměnné prostředí](/sites/environment)

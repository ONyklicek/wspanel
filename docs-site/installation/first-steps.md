---
description: Co udělat po instalaci WSPanelu – přihlášení, checklist na Přehledu, dvoufázové přihlášení, notifikace, zálohy mimo server, PTR a SPF a další účty panelu.
---

# Po instalaci

Server je nainstalovaný a panel běží. Než na něj pustíte ostrý provoz,
projděte kroky na této stránce. Většinu z nich vám panel sám připomene na
**Přehledu**.

## Přihlášení

Instalace na konci vypsala adresu panelu, e-mail a heslo správce.

1. Otevřete adresu panelu, například `https://panel.example.com`.
2. Přihlaste se e-mailem a heslem správce.

Pokud heslo zapomenete, použijte na přihlašovací stránce **Zapomněli jste
heslo?**. Panel pošle odkaz pro nastavení nového hesla poštou tohoto
serveru, takže server musí umět poštu odeslat.

::: info Poznámka
Panel s vlastní certifikační autoritou (na IP adrese nebo ve vnitřní síti)
prohlížeč napoprvé označí jako nedůvěryhodný. Stáhněte kořenový
certifikát v **Síť → SSL → Kořenový certifikát** a nainstalujte ho do
počítačů, které panel otevírají. Viz [Certifikáty](/network/certificates).
:::

## Dokončení nastavení serveru

Na **Přehledu** nového serveru je seznam **Dokončení nastavení serveru**.
Hotové kroky se odškrtnou samy, a až budou hotové všechny, seznam zmizí.
Kliknutím na krok otevřete stránku, kde ho dokončíte.

| Krok | Proč | Kde |
|---|---|---|
| **Založit první web** | doména, typ aplikace a na čem poběží | **Hosting → Weby → Nový web**, viz [Založení webu](/sites/create) |
| **Zapnout dvoufázové přihlášení** | ochrání účet správce, i když heslo unikne | profil v menu účtu, viz [níže](#dvoufazove-prihlaseni) |
| **Nastavit notifikace** | e-mail, Slack nebo webhook, když web spadne nebo dojde místo na disku | **Účet → Notifikace**, viz [níže](#notifikace) |
| **Zálohy mimo server** | kopie záloh přežijí i ztrátu serveru | **Server → Úložiště záloh**, viz [níže](#zalohy-mimo-server) |
| **DNS záznamy serveru** | adresa panelu, poštovní server, PTR a SPF platí | DNS domény a poskytovatel serveru, viz [níže](#ptr-a-spf) |

Seznam jde skrýt tlačítkem **Skrýt**. Doporučujeme ho ale nejdřív
dokončit.

## Dvoufázové přihlášení

1. V menu účtu vpravo nahoře otevřete svůj profil.
2. Zapněte **Dvoufázové přihlášení**.
3. Naskenujte kód aplikací v telefonu (Google Authenticator, Aegis,
   1Password…) a opište z ní ověřovací kód.
4. Uložte si **záložní kódy** mimo telefon, například do správce hesel.

::: warning Pozor
Bez telefonu i bez záložních kódů se ke svému účtu nedostanete. Záložní
kódy si uložte hned.
:::

Dvoufázové přihlášení můžete vyžadovat od ostatních uživatelů: v **Server →
Moduly → Dvoufázové přihlášení** zvolte, koho se to týká (nikoho, klientů,
nebo všech včetně správců). Uživatel bez dvoufázového přihlášení se pak po
přihlášení dostane jen do profilu, kde si ho nastaví.

## Notifikace

1. Otevřete **Účet → Notifikace**.
2. Přidejte kanál: e-mail, Slack, Discord, Telegram nebo ntfy.
3. Zvolte, co má chodit: nové problémy (web neodpovídá, spadlá služba,
   certifikát, plný disk…), jejich vyřešení a volitelně deploye.
4. Tlačítkem **Zkusit** pošlete zkušební zprávu a ověřte, že dorazila.

Každý uživatel si nastavuje vlastní kanály. Když spadne celý server,
panel to oznámit nemůže: pro ten případ nastavte na stejné stránce
hlídání serveru zvenku.

Viz [Notifikace](/server/notifications).

## Zálohy mimo server

Zálohy webů a databází leží nejdřív na samotném serveru. Aby přežily
i ztrátu serveru, nastavte jejich kopii jinam:

1. Otevřete **Server → Úložiště záloh**.
2. Zadejte úložiště: S3 (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi,
   MinIO), FTP(S), SMB (NAS) nebo další disk serveru (ten ale ztrátu
   serveru nepřežije). Panel před uložením ověří, že do něj
   jde zapisovat.
3. Uložte si **klíč pro obnovu** mimo server, například do správce hesel.
4. U webů zapněte plánované zálohy, aby se do úložiště dostala i jejich
   data a databáze.

Každou noc pak vznikne i šifrovaná **záloha serveru** s nastavením panelu,
webů, pošty a DNS. S ní a s klíčem pro obnovu postavíte server znovu na
novém stroji.

::: danger Nevratné
Bez klíče pro obnovu zálohu serveru otevřít nejde. Pokud o něj přijdete
spolu se serverem, obnova po havárii není možná.
:::

Viz [Úložiště záloh](/server/offsite-backups) a
[Zálohy a obnova](/sites/backups).

## PTR a SPF

Pokud server posílá poštu (z webů nebo ze schránek), servery příjemců
kontrolují, že mu mohou věřit:

- **Reverzní záznam (PTR)** IP adresy serveru nastavte u poskytovatele
  serveru na jméno poštovního serveru (výchozí je doména panelu). V DNS
  vaší domény se nenastavuje.
- **SPF** domény panelu a poštovních domén musí povolovat IP adresu
  serveru.

Panel tyto záznamy hlídá i dál (**Server → Systém**) a upozorní, když
některý přestane platit. Záznamy webů najdete v záložce **DNS** u webu.
Viz [Doručitelnost a antispam](/mail/deliverability).

## Další účty panelu

**Další správci:** otevřete **Server → Uživatelé** a založte účet se jménem,
e-mailem a heslem. Heslo jiného uživatele později měnit nejde: změní si ho
sám v profilu, nebo přes **Zapomněli jste heslo?**.

**Klienti** se zakládají jinde: v **Hosting → Klienti → Nový klient**, spolu
s balíčkem a prvním přihlášením. Další přihlášení klienta přidáte v jeho
detailu tlačítkem **Přidat přihlášení**. Viz
[Klienti a balíčky](/clients/overview).

::: tip Doporučení
Každý člověk má mít vlastní účet. Audit pak ukáže, kdo co změnil,
a odchod jednoho správce vyřešíte smazáním jeho účtu.
:::

## Přístup k panelu jen z vybraných adres

Pokud panel spravujete jen z kanceláře nebo přes VPN, omezte přístup
k němu v **Zabezpečení → Firewall → Přístup k panelu**. Weby zůstanou
veřejné. Viz [Bezpečnost](/server/security).

## Kde co na serveru je

Většinu věcí spravujete v panelu. Pro práci přes SSH se hodí znát tyto
cesty:

| Cesta | Obsah |
|---|---|
| `/srv/sites/<doména>` | soubory webů (`current`, `releases`, `shared`) |
| `/var/backups/wspanel` | zálohy webů a databází a noční záloha serveru |
| `/srv/panel/shared/.env` | nastavení panelu, například výchozí jazyk `APP_LOCALE` |
| `/etc/wspanel/install.flags` | volby instalace, které použije příští aktualizace |
| `/var/log/panel-agent/audit.log` | audit všech zásahů agenta (v panelu **Zabezpečení → Audit**) |
| `/var/log/panel-agent/deploys/` | logy deployů (v panelu na stránce **Deploy** webu) |

::: warning Pozor
Konfiguraci webserveru, PHP a služeb webů generuje WSPanel. Ruční úpravy
těchto souborů příští změna v panelu přepíše. Nastavení měňte v panelu.
:::

## Související

- [Rychlý start](/guide/quick-start)
- [Orientace v panelu](/guide/panel-tour)
- [Bezpečnost](/server/security)
- [Aktualizace panelu](/installation/updates)

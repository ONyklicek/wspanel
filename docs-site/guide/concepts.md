---
description: Základní pojmy WSPanelu – web, systémový uživatel, release, shared, klient, balíček, modul, agent a zrcadlo.
---

# Základní pojmy

Na této stránce jsou pojmy, se kterými se v panelu i v dokumentaci
setkáte nejčastěji. Když jim porozumíte, snáz pochopíte, proč se panel
chová tak, jak se chová.

## Web

**Web** je jedna aplikace na jedné hlavní doméně, například `example.com`.
Web může mít další domény: aliasy (stejný obsah na jiné doméně)
a přesměrované domény.

Každý web má:

- vlastního **systémového uživatele**,
- vlastní adresář `/srv/sites/<doména>`,
- vlastní procesy: PHP-FPM pool, proces aplikace (FrankenPHP worker,
  Node, Python) a workery,
- vlastní certifikát HTTPS.

Web na `www.example.com` je samostatná doména. Buď ji přidejte k webu
jako alias nebo přesměrování, nebo pro ni založte samostatný web.

## Systémový uživatel

Pod uživatelem webu běží všechno, co k webu patří: PHP, aplikace, workery,
naplánované úlohy i každý krok deploye. Jmenuje se `web_<doména>`, tečky
a pomlčky jsou nahrazené podtržítkem (`web_example_com`).

Díky tomu se **weby navzájem nevidí**. Napadený web se nedostane k souborům,
databázím ani procesům jiného webu, a kód z repozitáře nikdy neběží jako
root.

Pod stejným uživatelem se přihlašujete přes SFTP nebo SSH, pokud je
u webu zapnete. Viz [Soubory, SSH a SFTP](/sites/files).

## Release, current a shared

Weby nasazované deployem mají v adresáři tuto strukturu:

```
/srv/sites/example.com/
  current -> releases/20261129T101500Z   # verze, která právě běží
  releases/                              # nasazené verze
  shared/                                # .env, nahrané soubory, logy
  logs/  tmp/
```

| Pojem | Co znamená |
|---|---|
| **Release** | jedna nasazená verze aplikace ve složce `releases/<čas>`. Každý deploy vytvoří nový release vedle běžícího. |
| **current** | odkaz na release, který právě běží. Deploy ho přepne až po úspěšném buildu, najednou a bez výpadku. |
| **shared** | soubory, které přežijí každý deploy: `.env` (u Symfony `.env.local`), nahrané soubory (`storage/`), logy. Každý release je má připojené. |

Panel drží několik posledních releasů, takže se na kterýkoli z nich
můžete jedním kliknutím vrátit (rollback).

::: warning Pozor
Ruční úpravy souborů v `current` přepíše příští deploy. Trvalé změny kódu
patří do Gitu, konfigurace a data do `shared`.
:::

Weby bez deploye (třeba WordPress nahraný přes SFTP) mají soubory přímo
ve složce webu a nic se jim nepřepisuje. Viz
[Jak deploy funguje](/deploy/overview).

## Správce a klient

Do panelu se přihlašují dva druhy uživatelů:

- **Správce** spravuje celý server: weby všech klientů, služby, firewall,
  PHP, poštu, zálohy, moduly a účty panelu.
- **Klient** vidí a spravuje jen své weby, databáze, DNS zóny, naplánované
  úlohy a poštu. Serveru se nedotkne.

Klienti jsou volitelný modul. Bez něj panel používají jen správci.

## Balíček

**Balíček** je sada limitů, kterou přidělíte klientům: kolik smí mít webů,
databází, workerů, schránek, kolik místa na disku a v databázích, jestli
smí používat SSH a jaké režimy webu a verze PHP uvidí.

Změna balíčku platí hned pro všechny klienty, kteří ho mají. Jednotlivému
klientovi můžete limit upravit výjimkou. Viz
[Klienti a balíčky](/clients/overview).

## Modul

Základ WSPanelu je záměrně lehký. Funkce, které nepotřebuje každý server,
jsou **moduly**, které zapnete při instalaci nebo kdykoli později
v **Server → Moduly**:

| Modul | Co přidá |
|---|---|
| **Klienti a balíčky** | hosting pro více klientů s limity a kvótami |
| **Pošta: schránky (IMAP, POP3, antispam)** | schránky, webmail, antispam a antivir |
| **DNS server (PowerDNS)** | autoritativní DNS pro zóny spravované v panelu |
| **Python (Django, Flask, FastAPI)** | weby v Pythonu |
| **Herní servery** | Minecraft a Factorio |
| **Profilování PHP (XHProf + XHGui)** | měření výkonu PHP webů |

Na stejné stránce doinstalujete i další databázové servery a Valkey nebo
Redis. Databázový engine jde jen přidat, ne odebrat, protože by se
smazaly databáze webů.

Odebrat modul jde, jen když ho nic nepoužívá. Viz
[Systém, balíčky a moduly](/server/system).

## Agent

**Agent** je jediná část WSPanelu s právy roota. Panel sám do systému
nesahá: když chcete založit web nebo restartovat worker, panel požádá
agenta o tuto konkrétní operaci. Agent umí jen pevně daný seznam operací
a každou zapíše do auditu (**Zabezpečení → Audit**).

Když panel hlásí **Agent neodpovídá**, server běží dál, jen panel
nemůže nic měnit. Viz [Řešení problémů](/reference/troubleshooting).

## Zrcadlo

**Zrcadlo** je druhý server WSPanel, který drží úplnou kopii prvního:
weby, databáze i poštu. Server, který obsluhuje weby, se nazývá
**primár**. Při výpadku primáru zrcadlo převezme provoz, ručně nebo
automaticky, a návštěvníky k němu dovede plovoucí IP adresa nebo změna
DNS.

Každý server má vlastní panel pro správu samotného stroje. Weby,
databáze a poštu spravujete na aktivním serveru. Viz
[Zrcadlo](/high-availability/mirror).

## Související

- [Co je WSPanel](/guide/introduction)
- [Orientace v panelu](/guide/panel-tour)
- [Založení webu](/sites/create)
- [Bezpečnost](/server/security)

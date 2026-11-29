---
description: Staging v WSPanelu – kopie webu na staging.<doména> pro bezpečné testování a nasazení ověřené verze na produkci.
---

# Staging

Staging je kopie webu na adrese `staging.<doména>`, kde vyzkoušíte novou verzi, aktualizaci nebo úpravu dat, aniž byste ohrozili produkci. Když je vše v pořádku, nasadíte staging na produkci jedním krokem.

## Než začnete

Staging potřebuje DNS záznam pro `staging.<doména>`, který míří na server. Pokud DNS spravuje panel, přidejte záznam v [DNS](/network/dns); jinak ho založte u svého poskytovatele DNS.

## Vytvoření stagingu

1. Otevřete detail webu a **Nastavení → Staging a přesun**.
2. Zvolte **Vytvořit staging** a potvrďte.

Vytvoření běží na pozadí. Staging se v seznamu webů objeví jako samostatný web a jeho detail ukazuje, ke kterému webu patří.

## Co staging obsahuje

| Součást | Jak se kopíruje |
|---|---|
| aplikace | aktuální verze, nasazená jako běžný deploy |
| sdílené soubory | nahrané soubory a `storage`, **bez `.env`**; staging má vlastní nastavení |
| databáze | kopie každé databáze webu s názvem `stg_<název>`; přístup je v `.env` stagingu |
| pošta | **vždy se zachytává v Mailpitu**, takže test nikdy nenapíše skutečným zákazníkům |
| vyhledávače | hlavička `X-Robots-Tag: noindex`, staging se neindexuje |

::: tip Doporučení
Přidejte stagingu heslo v **Nastavení → Domény a přístup**, aby ho neviděl nikdo cizí. Viz [Domény a HTTPS](/sites/domains-ssl).
:::

Odeslanou poštu stagingu si prohlédnete v Mailpitu, viz [Odesílání z webů](/mail/sending).

## Nasazení stagingu na produkci

1. Otevřete detail **stagingu** a **Nastavení → Staging a přesun**.
2. Zvolte **Nasadit staging na produkci**.
3. Zvolte, co nasadit:
   - **Soubory (aktuální verze aplikace)**: nasadí se jako běžný deploy,
   - **Databáze (přepíše data produkce)**: jen když ji zaškrtnete.
4. Potvrďte.

Co se stane:

1. Nejdřív se zazálohuje produkce, soubory i databáze. Zálohu pak najdete na záložce **Zálohy** produkčního webu.
2. Soubory se nasadí jako běžný deploy. Když nová verze neodpoví, vrátí se předchozí.
3. Pokud jste zaškrtli databáze, databáze produkce se přepíše databází stagingu.

::: warning Pozor
Nasazení databáze přepíše data produkce: objednávky, registrace a vše ostatní, co od vytvoření stagingu vzniklo na produkci, zmizí. Pokud produkce mezitím přijímala data, nasaďte jen soubory a změny schématu proveďte migracemi.
:::

Když se nasazení nepovede nebo výsledek nesedí, obnovte produkci ze zálohy pořízené před nasazením, viz [Zálohy a obnova](/sites/backups#obnova).

## Řešení problémů

### Staging nemá certifikát

Certifikát se vydá, až DNS záznam `staging.<doména>` míří na server. Ověřte záznam a chvíli počkejte; viz [Certifikáty](/network/certificates).

### Chybí tlačítko Vytvořit staging

Web už staging má; každý web může mít jen jeden. Nový vytvoříte, až ten současný smažete.

## Související

- [Jak deploy funguje](/deploy/overview)
- [Zálohy a obnova](/sites/backups)
- [Domény a HTTPS](/sites/domains-ssl)
- [Odesílání z webů](/mail/sending)

---
description: Hosting pro klienty ve WSPanelu – balíčky s limity, založení klienta, co klient vidí, pozastavení, přihlášení jako klient a diskové kvóty.
---

# Klienti a balíčky

S modulem klientů může na jednom serveru hostovat weby víc zákazníků.
Každý klient se přihlásí do stejného panelu, ale vidí a spravuje jen své
věci, v mezích **balíčku**, který mu přidělíte.

::: info Volitelný modul
Klienti a balíčky jsou volitelný modul. Zapnete ho při instalaci
(`--clients=yes`), nebo později v **Server → Moduly → Klienti a balíčky**
tlačítkem **Zapnout klienty a balíčky**. Vypnout jde, jen když nejsou žádní
klienti. Bez modulu je panel pro jednoho správce.
:::

## Co vidí klient a co správce

| | Klient | Správce |
|---|---|---|
| Weby, jejich deploy, soubory, zálohy | jen své | všechny |
| Databáze, DNS zóny, naplánované úlohy | jen své | všechny |
| Poštovní schránky, herní servery | jen své, podle balíčku | všechny |
| Server (firewall, služby, PHP, moduly, vytížení, audit) | ne | ano |
| Pošta serveru, zálohy mimo server, účty panelu | ne | ano |
| Klienti a balíčky | ne | ano |

Klient nevidí ostatní klienty ani jejich weby. Notifikace dostává jen
o svých webech.

## Balíček

Balíček je sada limitů, kterou přidělíte jednomu nebo více klientům.

1. Otevřete **Hosting → Klienti → Balíčky** a zvolte **Nový balíček**.
2. Zadejte název a vyplňte limity podle tabulky níže.
3. Uložte.

| Limit | Co omezuje |
|---|---|
| **Weby**, **Databáze**, **Naplánované úlohy**, **Workery** | kolik jich klient smí mít |
| **Místo na disku (MB)** | součet velikostí všech webů klienta |
| **Velikost databází (MB)** | součet velikostí databází klienta |
| **SSH / SFTP** | vypnuto, jen SFTP, nebo SSH i SFTP |
| **Souběžné PHP procesy na web** | kolik požadavků PHP jeden web zpracuje najednou (výchozí 10); klient si u webu může nastavit méně |
| **Valkey na web (MB, 0 = ne)** | kolik paměti smí mít vlastní Valkey jednoho webu; 0 = nepovoleno |
| **Režimy webu**, **Verze PHP** | co klient uvidí při zakládání webu a změně verze (nic = vše) |
| **Aliasy domén** | kolik dalších domén (aliasů a přesměrování) mají weby klienta dohromady |
| **Poštovní schránky**, **Místo pro poštu (MB)** | kolik schránek a kolik místa (součet kvót schránek) klient smí mít |
| **Herní servery**, **Paměť herních serverů celkem (MB)**, **Procesor na herní server (% jádra)** | herní servery klienta, je-li zapnutý jejich modul |

Prázdné pole znamená **neomezeno**. Změna balíčku platí **hned** pro
všechny jeho klienty: limity se nekopírují, klienti balíček sdílejí.

## Založení klienta

1. Otevřete **Hosting → Klienti** a zvolte **Nový klient**.
2. Vyplňte kontakt (jméno, firmu, e-mail) a vyberte **Balíček**.
3. Zadejte první přihlášení do panelu: e-mail a heslo.
4. Uložte a přihlašovací údaje předejte klientovi.

Další lidi, kteří mají za klienta přistupovat do panelu (kolegy,
webového vývojáře), přidáte v detailu klienta tlačítkem **Přidat
přihlášení**.

::: tip Doporučení
Vyžadujte od klientů dvoufázové přihlášení: **Server → Moduly →
Dvoufázové přihlášení**, volba **Klienty**. Viz
[Bezpečnost](/server/security).
:::

## Spotřeba a výjimky

Detail klienta ukazuje **Spotřeba a limity**: kolik čeho klient používá
proti svým limitům a u každého limitu, odkud pochází (**z balíčku**, nebo
**výjimka pro tohoto klienta**).

Výjimku pro jednoho klienta nastavíte v **Limity klienta**:

- prázdné pole: platí hodnota z balíčku,
- číslo: přebije balíček,
- `∞`: neomezeno, i když balíček limit má.

## Weby a databáze klientů

- Klient zakládá weby sám. Panel přitom hlídá limity balíčku a klient je
  překročit nemůže.
- Správce může založit web přímo pro klienta (pole **Vlastník** při
  zakládání) nebo existující web klientovi přiřadit (**Nastavení →
  Vlastník**). S webem přejdou i jeho databáze a DNS zóna. Správce smí
  limity klienta vědomě překročit.
- Databáze klienta dostanou předponu `c<číslo klienta>_` (např.
  `c12_shop`), takže se názvy databází různých klientů nikdy nepotkají.
- Doména je jedinečná přes celý server: obsazenou doménu nemůže založit
  nikdo další.

Přiřazení webu jinému klientovi přesune jeho soubory i běžící procesy
k novému klientovi. U velkých webů to chvíli trvá. Přístupy původního
klienta přitom skončí: SSH a SFTP se vypne, CI token přestane platit,
webhook dostane novou adresu a tajný klíč a propojení s GitHubem se zruší.
Nový vlastník si je nastaví znovu. Hesla v `.env` a databázích se nemění.

## Pozastavení klienta

Když klient nezaplatí nebo porušuje podmínky, pozastavte ho:

1. Otevřete detail klienta a zvolte **Pozastavit**.
2. Potvrďte.

Běžící weby klienta se vypnou (návštěvníci uvidí chybu 503) a klient je
hned odhlášen z panelu. Tlačítko **Zrušit pozastavení** zapne přesně ty weby, které
předtím běžely, a klient se může zase přihlásit.

## Přihlášení jako klient

Chcete-li vidět panel očima klienta (třeba při podpoře), zvolte v detailu
klienta **Přihlásit se jako klient**. Uvidíte totéž co on a se stejnými
právy. Zpět se vrátíte tlačítkem **Vrátit se ke správě** v pruhu nahoře.

## Smazání klienta

**Smazat klienta** jde až tehdy, když klient nevlastní žádný web, databázi
ani DNS zónu. Weby nejdřív smažte, nebo je přiřaďte jinému vlastníkovi.

::: danger Nevratné
Smazáním webů klienta se smažou i jejich soubory a databáze. Před
smazáním si stáhněte zálohy.
:::

## Místo na disku a kvóty

**Místo na disku** hlídá přímo systém: zápis, který by limit překročil,
selže hned, bez jakékoli tolerance. Klient tak nemůže limit obejít ani
dočasně.

Detail klienta ukazuje, zda kvótu vynucuje systém, nebo ji jen měří panel:

- **Vynucuje systém:** instalace zapne kvóty sama na souborovém systému
  ext4 (výchozí souborový systém Debianu).
- **Jen měří panel:** souborový systém kvóty nepodporuje. Panel pak
  spotřebu jen měří a nový web nad limit nedovolí založit, zápis do
  existujícího webu ale nezastaví.

::: details Podrobnosti: XFS a skupiny klientů
Na souborovém systému XFS přidejte do `/etc/fstab` u příslušného oddílu
volbu `grpquota` a server restartujte.

Každý klient má na serveru vlastní systémovou skupinu, které patří soubory
všech jeho webů; kvóta se počítá právě na ni. Weby jednoho klienta jsou
přesto izolované i navzájem: skupina do adresářů webů přístup nemá, slouží
jen pro kvótu. Soubory nejde „schovat“ před kvótou změnou skupiny.
:::

## Související

- [Systém, balíčky a moduly](/server/system)
- [Bezpečnost](/server/security)
- [Založení webu](/sites/create)
- [Databáze](/databases/overview)

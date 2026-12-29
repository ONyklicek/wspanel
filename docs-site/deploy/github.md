---
description: Napojení repozitáře na GitHubu jedním kliknutím – aplikace GitHub nebo osobní token, oprávnění, panel v lokální síti, deploye v GitHubu a řešení problémů.
---

# Napojení na GitHub

Připojíte účet GitHub, u webu vyberete repozitář a větev ze seznamu a panel
přes GitHub API nastaví všechno ostatní sám. Nic nekopírujete ručně (deploy
klíč, adresu webhooku, secret) a výsledek každého deploye vidíte přímo
v GitHubu.

| Co panel udělá | Kde to v GitHubu uvidíte |
|---|---|
| přidá **deploy klíč** webu, jen pro čtení | Settings → Deploy keys → „WSPanel *doména*“ |
| nastaví deploy webu na repozitář a větev | – |
| založí **webhook** na push, podepsaný secretem | Settings → Webhooks |
| nebo místo webhooku každou minutu kontroluje repozitář | – |
| na přání uloží **CI token** jako secret `WSPANEL_TOKEN` | Settings → Secrets and variables → Actions |
| každý deploy nahlásí jako **Deployment** se stavem a odkazy | stránka repozitáře → Deployments |

Používáte GitLab, Bitbucket nebo vlastní Git server? Postupujte podle
[Deploy z Gitu](/deploy/git).

## Než začnete

- Máte účet na GitHubu s rolí **Admin** k repozitáři, který chcete nasazovat.
  Deploy klíče a webhooky smí přidávat jen správce repozitáře.
- Web je v panelu založený.

## Návod: první deploy z GitHubu

### Krok 1: Propojit s GitHubem

V panelu otevřete menu účtu (vpravo nahoře) → **Integrace**. Na kartě GitHub
klikněte na **Propojit s GitHubem**.

![Karta GitHub na stránce Integrace před propojením](/img/github-1-propojit.png)

Stejně dobře můžete začít přímo u webu: **Deploy** → tlačítko **GitHub**. Po
propojení se vrátíte tam, odkud jste přišli.

### Krok 2: Jen poprvé – vytvořit aplikaci panelu

Když s GitHubem propojuje panel úplně první uživatel (správce panelu), GitHub
nejdřív ukáže stránku **Create GitHub App for …** s předvyplněnou aplikací
panelu.

1. **GitHub App name** nechte, nebo změňte. Název musí být jedinečný na celém
   GitHubu.
2. Nic dalšího nevyplňujte, oprávnění i adresy připravil panel.
3. Klikněte na zelené **Create GitHub App for …**.

GitHub předá panelu klíče aplikace a rovnou pokračuje krokem 3. Panel klíče
uloží šifrovaně. Tento krok už nikdo další dělat nebude.

::: details Podrobnosti: aplikace pro organizaci a existující aplikace
- **Aplikace pro organizaci:** když má aplikace patřit organizaci místo vašeho
  účtu. Spravovat ji pak může kdokoli z vlastníků organizace.
- **Mám už aplikaci na GitHubu:** když aplikace už existuje (předání klíčů
  selhalo, nebo jste ji založili ručně). Na GitHubu otevřete Settings →
  Developer settings → GitHub Apps → aplikace, zkopírujte **App ID** a
  **Client ID**, vygenerujte **Client secret** a privátní klíč (`.pem`)
  a vložte je do panelu. Panel je ověří u GitHubu.
- Aplikace je **veřejná**, aby ji mohli nainstalovat i klienti na své účty.
  Neumí nic jiného než oprávnění z tabulky níže.
:::

Klient, který přijde dřív než správce, uvidí hlášku „Propojení tlačítkem zatím
nenastavil správce panelu. Můžete použít osobní token.“ Může buď počkat, nebo
se připojit [tokenem](#pripojeni-osobnim-tokenem).

### Krok 3: Nainstalovat aplikaci a vybrat repozitáře

GitHub zobrazí **Install WSPanel …**:

1. Vyberte, kam aplikaci nainstalovat: **váš účet**, nebo **organizaci**.
2. Zvolte **Only select repositories** a vyberte repozitáře, které chcete
   nasazovat (nebo *All repositories*).
3. Klikněte na **Install** (u nové instalace **Install & Authorize**).
4. Pokud se GitHub zeptá **Authorize WSPanel …**, potvrďte. Panel tím ověří,
   že instalace patří vám.

Vrátíte se do panelu. Na kartě přibude účet s počtem repozitářů:

![Karta GitHub s připojeným osobním účtem a organizací](/img/github-3-propojeno.png)

U organizace, kde nejste vlastník, musí instalaci schválit vlastník. Do té doby
panel hlásí „Nic k připojení“. Po schválení klikněte na **Propojit s GitHubem**
znovu.

### Krok 4: Napojit web na repozitář

Otevřete web → záložka **Deploy** → tlačítko **GitHub**:

![Tlačítko GitHub na stránce Deploy](/img/github-4-tlacitko.png)

V okně **Napojit na GitHub** vyberte:

| Pole | Co zvolit |
|---|---|
| **Účet GitHub** | když jich máte připojeno víc |
| **Repozitář** | nabízejí se jen repozitáře, které na GitHubu spravujete a ke kterým má panel přístup |
| **Větev** | načte se z repozitáře |
| **Co nasadit** | **Každý push do větve**, nebo **Nový release nebo tag** (nasadí přesně ten tag) |
| **Jak se panel o změně dozví** | **Webhook (GitHub zavolá panel)** je okamžitý; **Panel se každou minutu podívá do repozitáře** funguje i bez přístupu z internetu |
| **Uložit CI token do secretů repozitáře (WSPANEL_TOKEN)** | jen pokud budete nasazovat hotový build z GitHub Actions, viz [Releasy a GitHub Actions](/deploy/ci) |

![Okno Napojit na GitHub s vybraným repozitářem a větví](/img/github-5-repozitar.png)

Klikněte na **Napojit**. Panel přidá do repozitáře deploy klíč, nastaví deploy
na repozitář a větev a založí webhook (nebo začne repozitář sledovat).

Když se kterýkoli krok nepovede (chybí oprávnění, GitHub je nedostupný), panel
smaže, co už v repozitáři stihl založit, a web zůstane nenapojený. Ostatní
nastavení deploye (migrace, vlastní příkazy, počet releasů) se nemění.

::: warning Pozor
Volba **Uložit CI token do secretů repozitáře (WSPANEL_TOKEN)** vytvoří nový CI
token. Starý token webu tím přestane platit.
:::

### Krok 5: První deploy

Tlačítko teď ukazuje napojený repozitář:

![Stránka Deploy s napojeným repozitářem](/img/github-6-napojeno.png)

1. Spusťte první deploy tlačítkem **Deploy**, nebo pushněte do větve (případně
   vydejte release, pokud jste zvolili release nebo tag).
2. Průběh sledujte v **Historii** a **Logu** na stránce Deploy.
3. V GitHubu se deploy objeví v **Deployments** (pravý sloupec repozitáře)
   s odkazem na web a na log v panelu.

Migrace, vlastní příkazy po deployi a stránku údržby nastavíte v **Deploy →
Nastavení**, viz [Jak deploy funguje](/deploy/overview#nastaveni-deploye).

Další web napojíte stejně (krok 4). Další účet nebo organizaci přidáte na
stránce **Integrace** tlačítkem **Přidat účet nebo organizaci**.

## Připojení osobním tokenem

Když aplikaci GitHub použít nechcete nebo nemůžete (GitHub Enterprise, zákaz
aplikací v organizaci), připojte se tokenem: **Integrace → GitHub → Použít
osobní token**.

Na GitHubu otevřete Settings → Developer settings → **Fine-grained tokens** →
Generate new token:

- **Resource owner:** vy nebo organizace, které repozitáře patří,
- **Repository access:** *Only select repositories* a vyberte repozitáře,
- **Repository permissions:** podle tabulky oprávnění níže,
- **Expiration:** podle vašich pravidel.

Panel token ověří a uloží šifrovaně; už se nikde nezobrazí. Po vypršení panel
hlásí „GitHub odmítl token (vypršel nebo byl zrušen).“ Stačí vložit nový,
napojené weby zůstanou.

Funguje i classic token (`ghp_…`) se scope `repo` a `admin:repo_hook`, dává ale
přístup ke všem repozitářům účtu.

### Aplikace, nebo token?

| | Aplikace GitHub | Osobní token |
|---|---|---|
| Nastavení | jedním kliknutím, bez kopírování | token vytvoříte a vložíte ručně |
| Platnost | panel si pro každé volání vyžádá token platný hodinu, nic trvalého neukládá | platí do vypršení, pak je potřeba nový |
| Přístup | jen repozitáře vybrané v instalaci, které spravujete | repozitáře vybrané v tokenu |
| Kdy použít | doporučená cesta | GitHub Enterprise, organizace bez povolených aplikací |

Účet připojený tlačítkem i tokenem vidí a používá jen uživatel, který ho
připojil. Klient má svůj GitHub, správce svůj.

## Oprávnění

Aplikace (i token) potřebuje k repozitářům tato oprávnění:

| Oprávnění | Úroveň | Proč |
|---|---|---|
| Administration | Read and write | přidání a odebrání deploy klíče |
| Webhooks | Read and write | založení a odebrání webhooku |
| Deployments | Read and write | hlášení stavu deployů |
| Secrets | Read and write | uložení `WSPANEL_TOKEN` (volitelné) |
| Contents | Read-only | seznam větví |
| Metadata | Read-only | povinné, seznam repozitářů |

Panel nabídne jen repozitáře, ve kterých jste na GitHubu **správce**. Člen
organizace s právy jen pro čtení nebo zápis přes panel víc práv nezíská.
**Spravovat přístup** u účtu otevře nastavení instalace na GitHubu; po změně
klikněte na **Propojit s GitHubem** znovu a seznam se obnoví.

## Panel jen v lokální síti, nebo veřejný

Panel může být dostupný jen z lokální sítě (nebo jen z několika adres), zatímco
weby jsou veřejné. Panel to pozná a webhooky podle toho nasměruje:

| Panel | Web | Kam GitHub posílá webhook |
|---|---|---|
| veřejný | jakýkoli | na panel: `https://<panel>/hooks/deploy/<id>` |
| jen lokální síť nebo omezený na adresy | veřejná doména | přes doménu webu: `https://<doména>/.well-known/wspanel-deploy/<id>` |
| jen lokální síť | interní (`.local`, `.lan`, privátní IP) | nikam: panel repozitář kontroluje každou minutu |

Přes doménu webu propustí server k panelu **jen tuto jednu cestu** a jen s ID
tohoto webu, i když má web omezení na IP adresy nebo heslo. Panel každé
doručení ověří podpisem a přijme ho jen jednou. Zbytek panelu z internetu
dostupný není.

Nechcete webhooky z internetu vůbec? V **Zabezpečení → Firewall → Přístup
k panelu** vypněte **Webhooky a CI API dostupné odkudkoli (deploy z GitHubu
funguje dál)**. Panel pak nabízí jen kontrolu repozitáře každou minutu.

Na přístupnosti panelu nezávisí:

- **Propojení s GitHubem** jde přes prohlížeč. GitHub vás vrátí na adresu
  panelu, kterou máte otevřenou, i když je jen v lokální síti.
- Panel volá GitHub API jen směrem ven (`api.github.com`).
- Odkaz **log** u deploye v GitHubu vede do panelu, otevře se tedy jen
  z lokální sítě. Odkaz na web funguje odkudkoli.

## Deploye v GitHubu

Každý deploy webu (z tlačítka, webhooku, kontroly repozitáře, z CI i staging →
produkce) se do minuty objeví v GitHubu jako **Deployment** commitu v prostředí
`production`:

- stav *in progress* → *success*, nebo *failure* (deploy selhal nebo se vrátil
  zpět),
- **View deployment** vede na web, **log** na stránku Deploy v panelu,
- starší deploye GitHub označí jako neaktivní.

Hlásí se jen deploye od napojení. Build nahraný z CI s commitem, který
v repozitáři není (například lokální build), se přeskočí.

## Odpojení

- **U webu:** tlačítko s názvem repozitáře → **Odpojit**. Panel z repozitáře
  odebere svůj webhook a deploy klíč a vypne automatický deploy přes webhook.
  Nastavení deploye zůstane.
- **Účet:** **Odpojit** na stránce **Integrace**. Panel odebere webhooky
  a klíče ze všech napojených repozitářů účtu. Aplikaci z účtu na GitHubu
  nesmaže, protože instalaci můžou sdílet další uživatelé panelu. Odinstalaci
  provede vlastník účtu na GitHubu (Settings → Applications).
- **Aplikaci panelu:** když jste ji na GitHubu smazali nebo ji chcete nahradit
  jinou, klikněte na stránce **Integrace** na **Zapomenout aplikaci** (jen
  správce). Odpojí se všechny účty připojené přes ni. Potom vytvořte novou
  tlačítkem **Propojit s GitHubem** a weby znovu napojte.

## Řešení problémů

| Hláška | Co s tím |
|---|---|
| GitHub odmítl token (vypršel nebo byl zrušen). | Vložte nový token: **Integrace → GitHub → Použít osobní token**. |
| GitHub: Integration not found | Aplikace panelu na GitHubu už neexistuje. Na stránce **Integrace** klikněte na **Zapomenout aplikaci** a vytvořte novou. |
| Neplatný nebo prošlý návrat z GitHubu. | Návrat z GitHubu přišel z jiné relace nebo podruhé. Klikněte na **Propojit s GitHubem** znovu. |
| Nic k připojení | Instalaci v organizaci musí schválit vlastník, aplikace u účtu není nainstalovaná, nebo v instalaci nespravujete žádný repozitář. |
| K repozitáři … nemáte na GitHubu práva správce | Nemáte k repozitáři roli Admin, nebo ho instalace nezahrnuje. Po změně klikněte na **Propojit s GitHubem** znovu. |
| Repozitář chybí v seznamu | U aplikace: **Spravovat přístup** → přidejte ho do instalace. U tokenu: *Repository access*. Seznam se obnovuje po 5 minutách. |
| GitHub aplikaci se nepodařilo dokončit (HTTP 503/504) | Aplikace na GitHubu vznikla, jen GitHub nevydal její klíče. Na stránce **Integrace** klikněte na **Dokončit vytvoření aplikace** (do hodiny). Později použijte **Mám už aplikaci na GitHubu**. Aplikaci nezakládejte znovu. |
| GitHub aplikaci se nepodařilo vytvořit | Název aplikace je na GitHubu obsazený, nebo vypršel kód. Změňte název a zkuste to znovu. |
| Token nemá přístup k repozitáři nebo mu chybí oprávnění | Přidejte repozitář do *Repository access* tokenu a zkontrolujte tabulku oprávnění. |
| `key is already in use` | Klíč webu už je v tomto nebo jiném repozitáři jako deploy klíč. Odeberte ho tam (Settings → Deploy keys) a napojte znovu. |
| GitHub odmítl adresu webhooku: panel není dostupný z internetu. | Zvolte **Panel se každou minutu podívá do repozitáře**. Deploy proběhne do minuty po pushi. |
| Webhook v GitHubu hlásí chyby doručení | Panel není z internetu dostupný. Napojte web znovu s kontrolou každou minutu. |
| Deploy se v GitHubu neukazuje | Počkejte minutu. Build z CI s commitem, který v repozitáři není, se nehlásí. |

## Související

- [Deploy z Gitu](/deploy/git)
- [Releasy a GitHub Actions](/deploy/ci)
- [Jak deploy funguje](/deploy/overview)
- [Bezpečnost](/server/security)

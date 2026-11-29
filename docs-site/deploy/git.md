---
description: Nastavení deploye z Gitu ve WSPanelu – repozitář a větev, deploy klíč pro privátní repozitář, automatický deploy webhookem nebo kontrolou repozitáře a .env z .env.example.
---

# Deploy z Gitu

Web nasadíte přímo z Git repozitáře: z GitHubu, GitLabu, Bitbucketu, Gitey,
Forgeja nebo vlastního Git serveru. Server si kód stáhne, sestaví (Composer,
npm) a přepne web bez výpadku. Jak deploy probíhá, popisuje
[Jak deploy funguje](/deploy/overview).

::: tip Doporučení
Používáte GitHub? Repozitář napojíte jedním kliknutím a panel deploy klíč
i webhook nastaví sám, viz [Napojení na GitHub](/deploy/github). Tato stránka
popisuje ruční cestu, která funguje s jakýmkoli Git hostingem.
:::

## Než začnete

- Web je založený (viz [Založení webu](/sites/create)) a zapnutý.
- Máte adresu repozitáře a víte, kterou větev chcete nasazovat.
- U privátního repozitáře máte v Git hostingu právo přidat deploy klíč.

## První nastavení

1. Otevřete web a záložku **Deploy**.
2. Klikněte na **Nastavení** a vyplňte:
   - **Repozitář:** `git@github.com:firma/app.git` pro privátní repozitář
     (přes deploy klíč), nebo `https://github.com/firma/app.git` pro veřejný,
   - **Větev:** například `main`,
   - migrace a build assetů podle potřeby aplikace,
   - **Když nový release neodpovídá, vrátit předchozí:** doporučujeme nechat
     zapnuté,
   - **Držet releasů:** kolik starších verzí nechat pro rychlý rollback.
3. U privátního repozitáře přidejte deploy klíč (viz níže).
4. Doplňte konfiguraci aplikace v **Další → .env**. Údaje databáze a pošty
   tam panel zapíše sám.
5. Klikněte na **Deploy** a potvrďte. Sledujte živý log; deploy je hotový,
   když log skončí řádkem `✓ deployed`.

::: warning Pozor
Do adresy repozitáře nevkládejte heslo ani token (`https://token@github.com/…`).
Panel takovou adresu nepřijme. Privátní repozitář nasazujte přes deploy klíč.
:::

## Deploy klíč

Každý web má vlastní SSH klíč. Jeho veřejnou část přidáte do repozitáře jako
*deploy key* **jen pro čtení**: server pak smí kód stahovat, ale nic do
repozitáře nezapíše a nedostane se k jiným repozitářům.

1. Na stránce **Deploy** otevřete **Další → Deploy klíč**.
2. Zkopírujte **Veřejný klíč**.
3. Přidejte ho do repozitáře:

| Hosting | Kde |
|---|---|
| GitHub | Settings → Deploy keys → Add deploy key (nezaškrtávejte *Allow write access*) |
| GitLab | Settings → Repository → Deploy keys |
| Bitbucket | Repository settings → Access keys |
| Gitea / Forgejo | Settings → Deploy Keys |

::: info Poznámka
GitHub nedovolí použít stejný deploy klíč ve dvou repozitářích. Každý web má
proto svůj klíč a napojuje se na jeden repozitář.
:::

## Automatický deploy

Místo klikání na **Deploy** může nová verze nasadit sama. Na stránce
**Deploy** otevřete **Automatický deploy**, zapněte **Zapnuto** a v **Co
spustí deploy** zvolte spouštěč:

| Spouštěč | Jak funguje | Panel musí být dostupný z internetu |
|---|---|---|
| **Push do větve (webhook)** | Git hosting pošle webhook, nasadí se nejnovější commit větve | ano (jen adresa webhooku) |
| **Nový release nebo tag (webhook)** | nasadí se přesně vydaný tag (`v1.4.0`), push do větví se ignoruje | ano (jen adresa webhooku) |
| **Server sám kontroluje větev každou minutu** | server se jednou za minutu podívá do repozitáře a nasadí nový commit | **ne** |
| **Server sám kontroluje nové verze (tagy) každou minutu** | nasadí nejnovější tag podle čísla verze (`v1.10.0` je novější než `v1.9.3`) | **ne** |

Kontrola repozitáře se hodí, když panel není veřejný (viz
[Bezpečnost](/server/security)) nebo je server za NATem. Server se do
repozitáře přihlašuje stejně jako při deployi, tedy deploy klíčem nebo přes
veřejné `https://`. Výsledek poslední kontroly, případně chybu, ukazuje okno
**Automatický deploy** v řádku **Poslední kontrola repozitáře**.

Jak se automatický deploy chová:

- Nasadí se jen změna od poslední kontroly, a jen když ji poslední deploy ještě
  nenasadil. Ruční rollback se tak nepřepíše a commit, jehož build selhal, se
  nezkouší každou minutu znovu. Nasadí se až další commit, nebo ručně.
- Když zrovna běží deploy, nový stav se zařadí do fronty a nasadí se po jeho
  skončení.
- Stejný tag se nasadí jen jednou, i když GitHub při vydání releasu pošle
  release i push tagu.

## Webhook

Pro spouštěče s webhookem zkopírujte z okna **Automatický deploy** hodnoty
**Payload URL (webhook)** a **Secret** a zadejte je u Git hostingu:

| Hosting | Kde | Události |
|---|---|---|
| GitHub | Settings → Webhooks, Content type `application/json` | *Just the push event*, pro releasy *Releases* |
| Gitea / Forgejo | Settings → Webhooks → Gitea | *Push*, nebo *Release* |
| GitLab | Settings → Webhooks, *Secret token* = secret | *Push events*, *Tag push events* nebo *Releases events* |
| Bitbucket | Repository settings → Webhooks | *Repository push* |

- Bez platného podpisu se nic nespustí. Každé doručení, i odmítnuté, je vidět
  na stránce **Deploy**.
- Když panel není z internetu dostupný, ale web ano, okno ukáže i **Payload URL
  z internetu (GitHub.com)**. Ta vede přes veřejnou doménu webu, která panelu
  předá jen tento podepsaný požadavek. Podrobnosti v
  [Napojení na GitHub](/deploy/github#panel-jen-v-lokalni-siti-nebo-verejny).
- Tlačítko **Nové URL a secret** vydá nové údaje. Staré okamžitě přestanou
  platit a v Git hostingu je musíte zadat znovu.

## .env z .env.example

Má-li repozitář soubor `.env.example`, každý deploy z něj do sdíleného `.env`
doplní klíče, které tam ještě nejsou. První deploy tak začne z toho, co
aplikace čeká, a klíč, který přidá nová verze, přijde se svou výchozí hodnotou.

- **Nic se nepřepíše.** Co v `.env` už je, zůstane, i prázdná hodnota. Vaše
  úpravy v panelu i hodnoty z CI mají přednost.
- **Klíče panelu** (databáze, pošta, Valkey, Reverb) zapisuje panel.
- **Prázdné hodnoty se nepřebírají.** Prázdná hodnota by přebila výchozí
  hodnotu v konfiguraci aplikace, chybějící klíč ne.
- **Vývojové hodnoty se nahradí produkčními:** `APP_ENV=production`,
  `APP_DEBUG=false`, `APP_URL=https://<doména>`, `NODE_ENV=production`,
  `DEBUG=False`, `FLASK_DEBUG=0`.
- **Tajemství se nepřebírají nikdy.** Klíče, jejichž název obsahuje `KEY`,
  `SECRET`, `TOKEN`, `PASSWORD`, `PASS`, `SALT`, `PRIVATE`, `CREDENTIAL` nebo
  `DSN`, se nekopírují, protože hodnota v repozitáři je veřejná. `APP_KEY`
  a `APP_SECRET` vygeneruje deploy, ostatní vypíše log deploye, abyste je
  doplnili v `.env` webu.
- Řádky se kopírují tak, jak jsou napsané, takže odkazy jako `"${APP_NAME}"`
  dál fungují. Doplněné klíče najdete v `.env` pod komentářem
  `# From .env.example` a vypíše je i log deploye.

::: info Poznámka
Symfony tuto funkci nepotřebuje: jeho `.env` v repozitáři je šablona sama
a sdílený `.env.local` ji jen doplňuje.
:::

## Řešení problémů

| Příznak | Co s tím |
|---|---|
| **Permission denied (publickey)** při stažení | Deploy klíč není u repozitáře, nebo byl přidán k jinému repozitáři. |
| Webhook v Git hostingu hlásí chyby doručení | Panel není z internetu dostupný. Přepněte na kontrolu repozitáře každou minutu. |
| Automatický deploy nic nenasadí | Zkontrolujte **Poslední kontrola repozitáře** v okně **Automatický deploy**; commit, který už jednou selhal, se znovu sám nezkouší. |
| Aplikace po deployi vrací 500 | V `.env` chybí hodnota. Log deploye vypíše tajné klíče z `.env.example`, které je potřeba doplnit. |

## Související

- [Jak deploy funguje](/deploy/overview)
- [Napojení na GitHub](/deploy/github)
- [Releasy a GitHub Actions](/deploy/ci)
- [Proměnné prostředí](/sites/environment)

---
description: "Jak psát příručku a dokumentaci pro vývojáře WSPanelu a co umí vykreslit panel."
---

# Psaní dokumentace

Dokumentace WSPanelu je na jednom místě, v `docs-site/` (VitePress), a má
dvě části:

| Část | Pro koho | Cesta | Obsah | V panelu |
|---|---|---|---|---|
| **Příručka** | správci serverů a jejich klienti | `/guide/…` až `/reference/…` | `.vitepress/toc.json` | ano, v **Nápověda → Dokumentace** |
| **Pro vývojáře** | vývojáři WSPanelu | `/developers/…` | `.vitepress/developers.json` | ne |

Česky v kořeni, anglicky pod `/en/` na **stejné cestě**. Každá stránka
existuje v obou jazycích. GitHub Pages ji publikuje na
<https://onyklicek.github.io/wspanel/> (workflow `docs.yml`). V `docs/` zůstává
jen `openapi.yaml`.

```sh
cd docs-site
npm ci
npm run dev      # http://localhost:5173/wspanel/
npm run build    # selže na mrtvém odkazu
```

## Nová stránka

1. Soubor `docs-site/<sekce>/<stránka>.md` a `docs-site/en/<sekce>/<stránka>.md`.
2. Řádek do `toc.json` (příručka) nebo `developers.json` (vývojáři) s oběma
   názvy. Ze stejného souboru čte postranní panel webu i menu panelu.
3. Obrázky do `public/img/` a odkaz `/img/jmeno.png`.
4. `npm run build` a v `panel/` `php artisan test --filter=HelpTest`.

Přejmenovaná stránka příručky, na kterou mohou vést staré odkazy z panelu
(`?doc=…`), dostane záznam v `Handbook::LEGACY`.

## Čtenář a styl

**Příručka** je pro člověka, který chce něco udělat: hostovat web, nasadit,
nastavit poštu.

- Každá stránka začíná tím, co funkce čtenáři dá, a pak jak ji použít.
- Žádné vnitřnosti, se kterými čtenář nic neudělá (jména operací agenta,
  struktura repozitáře, dev kontejner).
- Volitelné moduly mají nahoře `::: info` s tím, jak je zapnout.

**Pro vývojáře** je pro člověka, který bude měnit kód. Jména souborů, funkcí
a operací sem patří; uvádějte je přesně, jak jsou v kódu.

Pro obě části:

- **Česky:** vykání, rozkazovací způsob („Otevřete **Weby**“), věcně, bez
  reklamních superlativů a zbytečných anglicismů.
- **Anglicky:** britský pravopis (*organisation*, *licence*, *colour*), druhá
  osoba, rozkazovací způsob („Open **Sites**“).
- Krátké odstavce, jedna myšlenka v každém. Postup jako číslovaný seznam,
  volby jako tabulka.
- *Proč* jen tam, kde mění, co čtenář udělá.

## Konvence

- **Popisky UI** tučně a přesně, jak je panel ukazuje. Cesty se šipkou:
  **Server → Moduly** / **Server → Modules**. Anglické popisky jsou
  v `panel/lang/en.json`; překlad popisku nevymýšlejte.
- **Příkazy** v blocích s jazykem (`sh`, `ini`, `yaml`, `json`). Zástupné
  hodnoty ve špičatých závorkách (`<doména>`), jako doménu používejte
  `example.com`.
- **Odkazy** absolutní cestou bez přípony: `[Deploy](/deploy/overview)`
  česky, `[Deployment](/en/deploy/overview)` anglicky.
- **Bloky:**
  - `::: tip Doporučení` – doporučení,
  - `::: info Poznámka` – užitečné pozadí,
  - `::: warning Pozor` – krok, který může ztratit data nebo někoho zablokovat,
  - `::: danger Nevratné` – nevratná akce,
  - `::: details Podrobnosti` – dlouhý nepovinný text.

  Anglicky bez nadpisu (výchozí).

## Šablona stránky

```md
---
description: Jedna věta pro vyhledávače a náhledy odkazů.
---

# Název

Jedna nebo dvě věty: co to je a k čemu.

## Než začnete          (jen s předpoklady)

## <Úkol>               (jedna sekce na úkol, číslované kroky)

## <Tabulka voleb>      (volby, limity)

## Řešení problémů      (jen problémy této stránky)

## Související          (2–4 odkazy)
```

## Co panel umí vykreslit

Panel stránky příručky vykresluje sám (`App\Support\Handbook`, CommonMark),
ne VitePressem. Ve stránkách příručky proto používejte jen to, co umí oba:

- CommonMark s tabulkami GitHubu a frontmatter,
- bloky `::: tip|info|warning|danger|details [nadpis]` … `:::` od začátku
  řádku (ne uvnitř seznamu),
- `{#id}` na konci nadpisu,
- `<kbd>` (jiné HTML se zobrazí jako text),
- odkazy `/sekce/stránka#kotva` a obrázky `/img/jmeno.png`.

Žádné komponenty Vue, `[[toc]]`, skupiny kódu, odznaky ani emoji kódy.

`HelpTest` vykreslí každou stránku příručky v obou jazycích a selže, když
v HTML zůstane syntaxe VitePressu nebo když odkaz či kotva nikam nevede.
Kotvy nadpisů panel tvoří stejně jako VitePress (`Handbook::slug`), takže
`/sites/files#editor-kodu` vede v obou na stejné místo.

Stránky pro vývojáře se v panelu nezobrazují a do balíčku vydání se
nedostanou (`provision/bundle.sh` je vynechává); mohou používat cokoli, co
umí VitePress.

---
description: "How to write WSPanel's handbook and developer documentation, and what the panel can render."
---

# Writing documentation

WSPanel's documentation lives in one place, `docs-site/` (VitePress), and has
two parts:

| Part | For whom | Path | Contents | In the panel |
|---|---|---|---|---|
| **Handbook** | server administrators and their clients | `/guide/…` to `/reference/…` | `.vitepress/toc.json` | yes, in **Help → Documentation** |
| **For developers** | WSPanel's developers | `/developers/…` | `.vitepress/developers.json` | no |

Czech at the root, English under `/en/` at the **same path**. Every page
exists in both languages. GitHub Pages publishes it at
<https://onyklicek.github.io/wspanel/> (the `docs.yml` workflow). Only
`openapi.yaml` stays in `docs/`.

```sh
cd docs-site
npm ci
npm run dev      # http://localhost:5173/wspanel/
npm run build    # fails on a dead link
```

## A new page

1. The file `docs-site/<section>/<page>.md` and `docs-site/en/<section>/<page>.md`.
2. A row in `toc.json` (handbook) or `developers.json` (developers) with both
   titles. The site's sidebar and the panel's menu read the same file.
3. Pictures into `public/img/`, referenced as `/img/name.png`.
4. `npm run build` and, in `panel/`, `php artisan test --filter=HelpTest`.

A renamed handbook page that old links from the panel (`?doc=…`) may point to
gets an entry in `Handbook::LEGACY`.

## Reader and style

**The handbook** is for someone who wants to get something done: host a
site, deploy, set up email.

- Every page starts with what the feature gives the reader, then how to use
  it.
- No internals the reader cannot act on (agent operation names, the
  repository layout, the dev container).
- Optional modules have a `::: info` at the top saying how to turn them on.

**For developers** is for someone who will change the code. File, function
and operation names belong here; give them exactly as they are in the code.

For both parts:

- **Czech:** vykání, imperative („Otevřete **Weby**“), factual, without
  marketing superlatives and needless anglicisms.
- **English:** British spelling (*organisation*, *licence*, *colour*), second
  person, imperative ("Open **Sites**").
- Short paragraphs, one idea each. A procedure as a numbered list, options as
  a table.
- *Why* only where it changes what the reader does.

## Conventions

- **UI labels** in bold, exactly as the panel shows them. Paths with an
  arrow: **Server → Moduly** / **Server → Modules**. The English labels are in
  `panel/lang/en.json`; never invent a translation of a label.
- **Commands** in blocks with a language (`sh`, `ini`, `yaml`, `json`).
  Placeholders in angle brackets (`<domain>`); use `example.com` as the
  domain.
- **Links** by absolute path without an extension: `[Deploy](/deploy/overview)`
  in Czech, `[Deployment](/en/deploy/overview)` in English.
- **Containers:**
  - `::: tip Doporučení` – a recommendation,
  - `::: info Poznámka` – useful background,
  - `::: warning Pozor` – a step that can lose data or lock someone out,
  - `::: danger Nevratné` – an irreversible action,
  - `::: details Podrobnosti` – long optional material.

  These are the Czech titles; English pages use the default titles.

## Page template

```md
---
description: One sentence for search engines and link previews.
---

# Title

One or two sentences: what this is and what it is for.

## Before you start     (only with prerequisites)

## <Task>               (one section per task, numbered steps)

## <Options table>      (options, limits)

## Troubleshooting      (only problems of this page)

## Related              (2–4 links)
```

## What the panel can render

The panel renders handbook pages itself (`App\Support\Handbook`, CommonMark),
not with VitePress. In handbook pages, therefore, use only what both
understand:

- CommonMark with GitHub tables and frontmatter,
- containers `::: tip|info|warning|danger|details [title]` … `:::` from the
  beginning of a line (not inside a list),
- `{#id}` at the end of a heading,
- `<kbd>` (any other HTML is shown as text),
- links `/section/page#anchor` and pictures `/img/name.png`.

No Vue components, `[[toc]]`, code groups, badges or emoji shortcodes.

`HelpTest` renders every handbook page in both languages and fails when
VitePress syntax is left in the HTML or a link or an anchor leads nowhere.
The panel builds heading anchors the same way VitePress does
(`Handbook::slug`), so `/sites/files#editor-kodu` leads to the same place in
both.

Developer pages are not shown in the panel and do not get into the release
bundle (`provision/bundle.sh` leaves them out); they may use anything
VitePress supports.

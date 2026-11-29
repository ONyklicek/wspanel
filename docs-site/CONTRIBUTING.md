# Writing the WSPanel documentation

This site is the documentation for people who **run** WSPanel: the
administrator of a server and the clients they host. It is not the
documentation of WSPanel's own code (that stays in `docs/vyvoj.md`, the code and
its comments).

`docs/*.md` (Czech) is what the panel shows in **Dokumentace** inside the app.
This site is the public, bilingual handbook. When a feature changes, update
both.

## Structure

- Czech pages live at the root (`/guide/…`), English pages under `/en/` at the
  **same path** (`/en/guide/…`). Every page exists in both languages.
- The table of contents is `.vitepress/sidebar.ts`. A new page is added there
  once, with both titles.
- Pictures go to `public/img/` and are referenced as `/img/name.png`.

```sh
npm ci
npm run dev      # http://localhost:5173/wspanel/
npm run build    # fails on a dead link
```

## Audience and voice

- The reader wants to get something done: host a site, deploy, set up email.
  Start every page with what the feature gives them, then how to use it.
- **Czech:** vykání, imperative ("Otevřete **Weby**", "Zvolte…"), plain and
  factual. No marketing superlatives, no anglicisms where a Czech word exists.
- **English:** British spelling (as in the panel: *organisation*, *licence*,
  *colour*), second person, imperative ("Open **Sites**").
- Short paragraphs, one idea each. Prefer a numbered list for a procedure and a
  table for options.
- Explain *why* only where it changes what the reader does.
- No internals the reader cannot act on (agent operation names, repository
  layout, the dev container, build targets).

## Conventions

- **UI labels** are bold and copied exactly as the panel shows them. Paths use
  an arrow: **Server → Moduly** / **Server → Modules**. English labels come from
  `panel/lang/en.json` (Czech text → English text); never invent a translation
  of a label.
- Commands in fenced blocks with a language (`sh`, `ini`, `yaml`, `json`).
  Placeholders in angle brackets: `<domain>`, `example.com` for domains.
- Use VitePress containers for asides:
  - `::: tip` a recommendation,
  - `::: info` background worth knowing,
  - `::: warning` a step that can lose data or lock someone out,
  - `::: danger` irreversible actions,
  - `::: details` long optional material.
  Czech titles: `::: tip Doporučení`, `::: warning Pozor`, `::: danger Nevratné`,
  `::: info Poznámka`, `::: details Podrobnosti`. English uses the defaults.
- Link between pages with absolute paths without an extension:
  `[Deploy](/deploy/overview)` in Czech, `[Deployment](/en/deploy/overview)`
  in English.
- Optional modules (clients, mail with mailboxes, DNS server, Python, game
  servers, profiling) are marked at the top of their page with a `::: info`
  saying how to turn them on.

## Page template

```md
# Title

One or two sentences: what this is and what it is for.

## Before you start          (only when there are prerequisites)

## <Task>                    (one section per task, numbered steps)

## <Reference table>         (options, limits)

## Troubleshooting           (only problems specific to this page)

## Related                   (2–4 links)
```

Frontmatter on every page:

```md
---
description: One sentence for search engines and link previews.
---
```

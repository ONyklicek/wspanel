# Writing the WSPanel documentation

This directory is the whole WSPanel documentation (VitePress), published at
<https://onyklicek.github.io/wspanel/>:

- **the handbook** for people who run WSPanel (`guide/` … `reference/`, table
  of contents in `.vitepress/toc.json`); the panel shows these pages under
  **Help → Documentation** (`panel/app/Support/Handbook.php`) and the release
  bundle ships them,
- **for developers** of WSPanel (`developers/`, table of contents in
  `.vitepress/developers.json`); on the site only.

Czech pages live at the root, English pages under `en/` at the same path.

```sh
npm ci
npm run dev      # http://localhost:5173/wspanel/
npm run build    # fails on a dead link
```

The rules for writing (audience, voice, conventions, the page template and
what the panel can render) are in
[Writing documentation](https://onyklicek.github.io/wspanel/en/developers/documentation)
(`developers/documentation.md`).

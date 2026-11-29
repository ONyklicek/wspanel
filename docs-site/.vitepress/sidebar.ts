import type { DefaultTheme } from 'vitepress'
import toc from './toc.json'
import developerToc from './developers.json'

/**
 * One table of contents for both languages, in toc.json: the panel reads the
 * same file for its Documentation page. Every page exists at the same path in
 * Czech (/) and in English (/en/); only the titles differ.
 */
type Lang = 'cs' | 'en'
type Page = { path: string; cs: string; en: string }
type Section = { base: string; cs: string; en: string; pages: Page[] }

export const sections: Section[] = toc

/**
 * The developer documentation (developers.json): on the site only, not in
 * the panel or the release bundle, with a sidebar of its own.
 */
export const developerSections: Section[] = developerToc

function items(list: Section[], lang: Lang): DefaultTheme.SidebarItem[] {
  const prefix = lang === 'en' ? '/en' : ''
  return list.map((s) => ({
    text: s[lang],
    collapsed: false,
    items: s.pages.map((p) => ({ text: p[lang], link: `${prefix}/${s.base}/${p.path}` })),
  }))
}

export function sidebar(lang: Lang): DefaultTheme.Sidebar {
  const prefix = lang === 'en' ? '/en' : ''
  return {
    [`${prefix}/developers/`]: items(developerSections, lang),
    [`${prefix}/`]: items(sections, lang),
  }
}

/** Top navigation: the first page of a few sections. */
export function nav(lang: Lang): DefaultTheme.NavItem[] {
  const prefix = lang === 'en' ? '/en' : ''
  const t = (cs: string, en: string) => (lang === 'en' ? en : cs)
  return [
    { text: t('Průvodce', 'Guide'), link: `${prefix}/guide/introduction`, activeMatch: `^${prefix}/(guide|installation)/` },
    {
      text: t('Funkce', 'Features'),
      items: sections
        .filter((s) => !['guide', 'installation', 'reference'].includes(s.base))
        .map((s) => ({ text: s[lang], link: `${prefix}/${s.base}/${s.pages[0].path}` })),
    },
    { text: 'API', link: `${prefix}/reference/api`, activeMatch: `^${prefix}/reference/` },
    { text: t('Pro vývojáře', 'Developers'), link: `${prefix}/developers/overview`, activeMatch: `^${prefix}/developers/` },
    {
      text: t('Vydání', 'Releases'),
      items: [
        { text: t('Seznam vydání', 'All releases'), link: 'https://github.com/ONyklicek/wspanel/releases' },
        { text: t('Nahlásit problém', 'Report an issue'), link: 'https://github.com/ONyklicek/wspanel/issues' },
      ],
    },
  ]
}

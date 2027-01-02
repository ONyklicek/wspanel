import { defineConfig } from 'vitepress'
import { nav, sidebar } from './sidebar'

const repo = 'https://github.com/ONyklicek/wspanel'

// GitHub Pages serves the project at /wspanel/ (the apt repository lives
// beside it at /wspanel/apt/). DOCS_BASE overrides it for another host.
const base = process.env.DOCS_BASE ?? '/wspanel/'

export default defineConfig({
  base,
  title: 'WSPanel',
  cleanUrls: true,
  lastUpdated: true,
  srcExclude: ['README.md', 'CONTRIBUTING.md'],

  head: [
    ['link', { rel: 'icon', type: 'image/svg+xml', href: `${base}favicon.svg` }],
    ['meta', { name: 'theme-color', content: '#0e7490' }],
    ['meta', { property: 'og:type', content: 'website' }],
    ['meta', { property: 'og:site_name', content: 'WSPanel' }],
    ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
  ],

  // What a shared link shows: the page's own title and description.
  transformPageData(page, { siteConfig }) {
    const en = page.relativePath.startsWith('en/')
    const locale = siteConfig.userConfig.locales?.[en ? 'en' : 'root']
    page.frontmatter.head ??= []
    page.frontmatter.head.push(
      ['meta', { property: 'og:title', content: page.title || 'WSPanel' }],
      ['meta', { property: 'og:description', content: page.description || locale?.description || '' }],
      ['meta', { property: 'og:image', content: `https://onyklicek.github.io/wspanel/social-preview${en ? '-en' : ''}.png` }],
    )
  },

  markdown: {
    lineNumbers: false,
    // `${{ db.password }}` in a sentence is text, not a Vue expression.
    config: (md) => {
      const inline = md.renderer.rules.code_inline
      md.renderer.rules.code_inline = (tokens, idx, options, env, self) => {
        tokens[idx].attrSet('v-pre', '')
        return inline(tokens, idx, options, env, self)
      }
    },
  },

  themeConfig: {
    logo: { light: '/logo-light.svg', dark: '/logo-dark.svg', alt: 'WSPanel' },
    siteTitle: false,
    socialLinks: [{ icon: 'github', link: repo }],
    search: {
      provider: 'local',
      options: {
        locales: {
          root: {
            translations: {
              button: { buttonText: 'Hledat', buttonAriaLabel: 'Hledat v dokumentaci' },
              modal: {
                displayDetails: 'Zobrazit podrobnosti',
                resetButtonTitle: 'Smazat hledání',
                backButtonTitle: 'Zavřít hledání',
                noResultsText: 'Nic nenalezeno pro',
                footer: { selectText: 'vybrat', navigateText: 'pohyb', closeText: 'zavřít' },
              },
            },
          },
        },
      },
    },
  },

  locales: {
    root: {
      label: 'Čeština',
      lang: 'cs-CZ',
      description: 'Hostingový panel pro vlastní server: weby, deploy, databáze, pošta, DNS a zálohy.',
      themeConfig: {
        nav: nav('cs'),
        sidebar: sidebar('cs'),
        editLink: { pattern: `${repo}/edit/main/docs-site/:path`, text: 'Upravit tuto stránku na GitHubu' },
        outline: { level: [2, 3], label: 'Na této stránce' },
        docFooter: { prev: 'Předchozí', next: 'Další' },
        lastUpdated: { text: 'Naposledy upraveno' },
        returnToTopLabel: 'Zpět nahoru',
        sidebarMenuLabel: 'Menu',
        darkModeSwitchLabel: 'Vzhled',
        lightModeSwitchTitle: 'Světlý režim',
        darkModeSwitchTitle: 'Tmavý režim',
        langMenuLabel: 'Jazyk',
        skipToContentLabel: 'Přejít na obsah',
        notFound: {
          title: 'STRÁNKA NENALEZENA',
          quote: 'Tahle stránka neexistuje nebo se přesunula.',
          linkLabel: 'na úvod',
          linkText: 'Zpět na úvod',
        },
        footer: {
          message: 'Svobodný software pod licencí MIT.',
          copyright: `© ${new Date().getFullYear()} WSPanel`,
        },
      },
    },
    en: {
      label: 'English',
      lang: 'en-US',
      link: '/en/',
      description: 'A hosting panel for your own server: sites, deployment, databases, email, DNS and backups.',
      themeConfig: {
        nav: nav('en'),
        sidebar: sidebar('en'),
        editLink: { pattern: `${repo}/edit/main/docs-site/:path`, text: 'Edit this page on GitHub' },
        outline: { level: [2, 3], label: 'On this page' },
        footer: {
          message: 'Free software under the MIT licence.',
          copyright: `© ${new Date().getFullYear()} WSPanel`,
        },
      },
    },
  },
})

import type { DefaultTheme } from 'vitepress'

/**
 * One table of contents for both languages. Every page exists at the same
 * path in Czech (/) and in English (/en/); only the titles differ.
 */
type Lang = 'cs' | 'en'
type Page = { link: string; cs: string; en: string }
type Section = { cs: string; en: string; base: string; items: Page[]; collapsed?: boolean }

export const sections: Section[] = [
  {
    cs: 'Začínáme', en: 'Getting started', base: '/guide/',
    items: [
      { link: 'introduction', cs: 'Co je WSPanel', en: 'What is WSPanel' },
      { link: 'quick-start', cs: 'Rychlý start', en: 'Quick start' },
      { link: 'concepts', cs: 'Základní pojmy', en: 'Core concepts' },
      { link: 'panel-tour', cs: 'Orientace v panelu', en: 'Finding your way around' },
    ],
  },
  {
    cs: 'Instalace', en: 'Installation', base: '/installation/',
    items: [
      { link: 'requirements', cs: 'Požadavky', en: 'Requirements' },
      { link: 'install', cs: 'Instalace', en: 'Installing' },
      { link: 'hyper-v', cs: 'Windows a Hyper-V', en: 'Windows and Hyper-V' },
      { link: 'first-steps', cs: 'Po instalaci', en: 'After installation' },
      { link: 'updates', cs: 'Aktualizace panelu', en: 'Updating the panel' },
    ],
  },
  {
    cs: 'Weby', en: 'Sites', base: '/sites/',
    items: [
      { link: 'create', cs: 'Založení webu', en: 'Creating a site' },
      { link: 'domains-ssl', cs: 'Domény a HTTPS', en: 'Domains and HTTPS' },
      { link: 'php', cs: 'PHP', en: 'PHP' },
      { link: 'frameworks', cs: 'Laravel, Symfony a WordPress', en: 'Laravel, Symfony and WordPress' },
      { link: 'node-python', cs: 'Node.js a Python', en: 'Node.js and Python' },
      { link: 'workers', cs: 'Procesy a workery', en: 'Processes and workers' },
      { link: 'environment', cs: 'Proměnné prostředí', en: 'Environment variables' },
      { link: 'files', cs: 'Soubory, SSH a SFTP', en: 'Files, SSH and SFTP' },
      { link: 'backups', cs: 'Zálohy a obnova', en: 'Backups and restore' },
      { link: 'valkey', cs: 'Valkey a Redis', en: 'Valkey and Redis' },
      { link: 'staging', cs: 'Staging', en: 'Staging' },
      { link: 'migration', cs: 'Přesun z jiného hostingu', en: 'Moving from another host' },
      { link: 'tools', cs: 'Další nástroje webu', en: 'More site tools' },
    ],
  },
  {
    cs: 'Deploy', en: 'Deployment', base: '/deploy/',
    items: [
      { link: 'overview', cs: 'Jak deploy funguje', en: 'How deployment works' },
      { link: 'git', cs: 'Deploy z Gitu', en: 'Deploying from Git' },
      { link: 'github', cs: 'Napojení na GitHub', en: 'Connecting GitHub' },
      { link: 'ci', cs: 'Releasy a GitHub Actions', en: 'Releases and GitHub Actions' },
      { link: 'existing-project', cs: 'Převod existujícího projektu', en: 'Bringing an existing project' },
    ],
  },
  {
    cs: 'Databáze', en: 'Databases', base: '/databases/',
    items: [
      { link: 'overview', cs: 'Databáze', en: 'Databases' },
      { link: 'remote-access', cs: 'Servery a vzdálený přístup', en: 'Servers and remote access' },
      { link: 'mongodb', cs: 'MongoDB a vyhrazené servery', en: 'MongoDB and dedicated servers' },
    ],
  },
  {
    cs: 'Pošta', en: 'Email', base: '/mail/',
    items: [
      { link: 'overview', cs: 'Přehled pošty', en: 'Email overview' },
      { link: 'sending', cs: 'Odesílání z webů', en: 'Sending from sites' },
      { link: 'mailboxes', cs: 'Schránky a webmail', en: 'Mailboxes and webmail' },
      { link: 'deliverability', cs: 'Doručitelnost a antispam', en: 'Deliverability and spam' },
    ],
  },
  {
    cs: 'Síť', en: 'Network', base: '/network/',
    items: [
      { link: 'dns', cs: 'DNS', en: 'DNS' },
      { link: 'certificates', cs: 'Certifikáty', en: 'Certificates' },
    ],
  },
  {
    cs: 'Hosting pro klienty', en: 'Hosting for clients', base: '/clients/',
    items: [
      { link: 'overview', cs: 'Klienti a balíčky', en: 'Clients and packages' },
    ],
  },
  {
    cs: 'Herní servery', en: 'Game servers', base: '/games/',
    items: [
      { link: 'overview', cs: 'Herní servery', en: 'Game servers' },
      { link: 'packages', cs: 'Herní balíčky', en: 'Game packages' },
    ],
  },
  {
    cs: 'Server', en: 'Server', base: '/server/',
    items: [
      { link: 'monitoring', cs: 'Vytížení a logy', en: 'Load and logs' },
      { link: 'notifications', cs: 'Notifikace', en: 'Notifications' },
      { link: 'security', cs: 'Bezpečnost', en: 'Security' },
      { link: 'system', cs: 'Systém, balíčky a moduly', en: 'System, packages and modules' },
      { link: 'offsite-backups', cs: 'Zálohy mimo server', en: 'Off-site backups' },
    ],
  },
  {
    cs: 'Vysoká dostupnost', en: 'High availability', base: '/high-availability/',
    items: [
      { link: 'mirror', cs: 'Zrcadlo', en: 'Mirror' },
      { link: 'mirror-setup', cs: 'Návod: nastavení zrcadla', en: 'Guide: setting up a mirror' },
      { link: 'windows-dns', cs: 'Windows DNS', en: 'Windows DNS' },
    ],
  },
  {
    cs: 'Reference', en: 'Reference', base: '/reference/',
    items: [
      { link: 'api', cs: 'REST API', en: 'REST API' },
      { link: 'cli', cs: 'Příkaz wspanel', en: 'The wspanel command' },
      { link: 'troubleshooting', cs: 'Řešení problémů', en: 'Troubleshooting' },
      { link: 'faq', cs: 'Časté dotazy', en: 'FAQ' },
    ],
  },
]

export function sidebar(lang: Lang): DefaultTheme.SidebarItem[] {
  const prefix = lang === 'en' ? '/en' : ''
  return sections.map((s) => ({
    text: s[lang],
    collapsed: s.collapsed ?? false,
    items: s.items.map((p) => ({ text: p[lang], link: `${prefix}${s.base}${p.link}` })),
  }))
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
        .filter((s) => !['/guide/', '/installation/', '/reference/'].includes(s.base))
        .map((s) => ({ text: s[lang], link: `${prefix}${s.base}${s.items[0].link}` })),
    },
    { text: 'API', link: `${prefix}/reference/api`, activeMatch: `^${prefix}/reference/` },
    {
      text: t('Vydání', 'Releases'),
      items: [
        { text: t('Seznam vydání', 'All releases'), link: 'https://github.com/ONyklicek/wspanel/releases' },
        { text: t('Nahlásit problém', 'Report an issue'), link: 'https://github.com/ONyklicek/wspanel/issues' },
      ],
    },
  ]
}

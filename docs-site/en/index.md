---
layout: home

hero:
  name: WSPanel
  text: Hosting on your own server, without compromise
  tagline: Sites, Git deployment, databases, email, DNS and backups in one panel. Native on Debian 13, no Docker.
  image:
    src: /mark.svg
    alt: WSPanel
  actions:
    - theme: brand
      text: Quick start
      link: /en/guide/quick-start
    - theme: alt
      text: What is WSPanel
      link: /en/guide/introduction
    - theme: alt
      text: GitHub
      link: https://github.com/ONyklicek/wspanel

features:
  - icon: 🌐
    title: Sites for every stack
    details: Plain PHP and WordPress, Laravel, Symfony, Nuxt, Next.js, Django, Flask and FastAPI. PHP-FPM, FrankenPHP worker, Node SSR or Python.
    link: /en/sites/create
    linkText: Create a site
  - icon: 🚀
    title: Zero-downtime deployment
    details: From Git, from GitHub Releases or from GitHub Actions. Every deployment is a new release; rolling back is one click.
    link: /en/deploy/overview
    linkText: How deployment works
  - icon: 🗄️
    title: Databases and backups
    details: MariaDB, PostgreSQL, MongoDB and SQLite. phpMyAdmin and Adminer without shared passwords; backups on the server and to S3, FTP or a NAS.
    link: /en/databases/overview
    linkText: Databases
  - icon: ✉️
    title: Email with DKIM
    details: Outgoing mail from sites with DKIM, SPF and DMARC, Mailpit for testing, and full mail hosting with mailboxes and webmail.
    link: /en/mail/overview
    linkText: Email
  - icon: 🛡️
    title: Secure by design
    details: Every site runs as its own system user. Only the agent has root, with a fixed list of operations. Firewall, fail2ban, 2FA and an audit trail.
    link: /en/server/security
    linkText: Security model
  - icon: 🔁
    title: High availability
    details: A second server as a mirror that takes over on its own when the first fails. Floating IP, Windows DNS or Cloudflare.
    link: /en/high-availability/mirror
    linkText: Mirror
---

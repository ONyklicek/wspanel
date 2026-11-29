---
layout: home

hero:
  name: WSPanel
  text: Hosting na vlastním serveru, bez kompromisů
  tagline: Weby, deploy z Gitu, databáze, pošta, DNS a zálohy v jednom panelu. Nativně na Debianu 13, bez Dockeru.
  image:
    src: /mark.svg
    alt: WSPanel
  actions:
    - theme: brand
      text: Rychlý start
      link: /guide/quick-start
    - theme: alt
      text: Co je WSPanel
      link: /guide/introduction
    - theme: alt
      text: GitHub
      link: https://github.com/ONyklicek/wspanel

features:
  - icon: 🌐
    title: Weby pro každý stack
    details: Čisté PHP a WordPress, Laravel, Symfony, Nuxt, Next.js, Django, Flask i FastAPI. PHP-FPM, FrankenPHP worker, Node SSR nebo Python.
    link: /sites/create
    linkText: Založit web
  - icon: 🚀
    title: Deploy bez výpadku
    details: Z Gitu, z GitHub Releases nebo z GitHub Actions. Každý deploy je nový release, rollback jedním klikem.
    link: /deploy/overview
    linkText: Jak deploy funguje
  - icon: 🗄️
    title: Databáze a zálohy
    details: MariaDB, PostgreSQL, MongoDB i SQLite. phpMyAdmin a Adminer bez sdílení hesel, zálohy na server i do S3, FTP nebo NAS.
    link: /databases/overview
    linkText: Databáze
  - icon: ✉️
    title: Pošta s DKIM
    details: Odchozí pošta z webů s DKIM, SPF a DMARC, Mailpit pro testování, plný mail hosting se schránkami a webmailem.
    link: /mail/overview
    linkText: Pošta
  - icon: 🛡️
    title: Bezpečnost od základu
    details: Každý web má vlastního systémového uživatele. Root má jen agent s pevným seznamem operací. Firewall, fail2ban, 2FA a audit.
    link: /server/security
    linkText: Bezpečnostní model
  - icon: 🔁
    title: Vysoká dostupnost
    details: Druhý server jako zrcadlo, které při výpadku samo převezme provoz. Plovoucí IP, Windows DNS nebo Cloudflare.
    link: /high-availability/mirror
    linkText: Zrcadlo
---

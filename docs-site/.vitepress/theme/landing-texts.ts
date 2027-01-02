// The texts of the front page. Say only what the handbook describes.

/** A one-letter preposition stays with its word: no line ends in "z" or "v". */
function tied<T>(value: T): T {
  if (typeof value === 'string') return value.replace(/(^|\s)([aikosuvz]) /gi, '$1$2\u00a0') as T
  if (Array.isArray(value)) return value.map(tied) as T
  return Object.fromEntries(Object.entries(value as object).map(([k, v]) => [k, tied(v)])) as T
}

export const cs = tied({
  copy: 'Kopírovat',
  copied: 'Zkopírováno',
  hero: {
    title: 'Z čistého Debianu hotový hosting',
    lead: 'Jeden příkaz nainstaluje WSPanel na váš server. Weby, deploy z Gitu, databáze, poštu, DNS i zálohy pak spravujete v prohlížeči. Server i data zůstávají vaše.',
    start: 'Rychlý start',
    source: 'Zdrojový kód',
    alt: 'Seznam webů ve WSPanelu: Laravel, Symfony, Nuxt, Django a čisté PHP vedle sebe na jednom serveru',
  },
  deploy: {
    title: 'Chyba v buildu web neshodí',
    text: [
      'Nová verze se staví vedle té běžící. Web se na ni přepne, až když je build hotový. Když selže, návštěvníci nic nepoznají.',
      'Starší verze zůstávají na serveru, takže návrat je okamžitý a bez nového buildu. Nasadit jde z Gitu, z GitHub Releases i z GitHub Actions.',
    ],
    link: 'Jak deploy funguje',
    alt: 'Stránka Deploy: běžící verze, historie nasazení a log posledního z nich',
  },
  mirror: {
    title: 'Když server vypadne, druhý převezme práci',
    text: 'Druhý server drží kopii webů, databází i pošty. Se zapnutým automatickým přepnutím se při výpadku ujme provozu sám a převezme i společnou IP adresu. Zkuste mu vypnout souseda.',
    link: 'Jak zrcadlo funguje',
    first: 'Server A',
    second: 'Server B',
    serves: 'obsluhuje weby',
    down: 'nedostupný',
    copies: 'kopíruje data',
    took: 'převzal provoz',
    cut: 'Vypnout server A',
    restore: 'Zapnout server A',
    stateFirst: 'Návštěvníky obsluhuje server A. Server B má jejich data připravená.',
    stateSecond: 'Návštěvníky obsluhuje server B na stejné IP adrese. Po návratu se server A nejdřív dorovná.',
  },
  parts: {
    title: 'Co všechno server zvládne',
    items: [
      { name: 'Weby a aplikace', to: '/sites/create', text: 'PHP a WordPress, Laravel, Symfony, Nuxt, Next.js, Django, Flask i FastAPI. Každý web má svou verzi PHP, Node nebo Pythonu a vlastního systémového uživatele.' },
      { name: 'Fronty a workery', to: '/sites/workers', text: 'Horizon, Reverb, Pulse, Messenger, Celery i plánovač. Po pádu se samy spustí znovu.' },
      { name: 'Databáze', to: '/databases/overview', text: 'MariaDB, PostgreSQL a MongoDB s plánovanými zálohami. phpMyAdmin a Adminer otevřete z panelu, heslo nikomu neposíláte.' },
      { name: 'Pošta', to: '/mail/overview', text: 'Odesílání z webů s DKIM, SPF a DMARC. Kdo chce, zapne i schránky s webmailem a antispamem.' },
      { name: 'DNS a HTTPS', to: '/network/dns', text: 'Vlastní DNS server nebo Cloudflare. Certifikáty Let’s Encrypt se vydají a obnovují samy, pro vnitřní síť je tu vlastní autorita.' },
      { name: 'Zálohy mimo server', to: '/server/offsite-backups', text: 'Do S3, na FTP nebo NAS. Nastavení serveru a pošta se zálohují každou noc, weby a databáze podle vašeho plánu. Ze záloh postavíte i nový server.' },
      { name: 'Hosting pro klienty', to: '/clients/overview', text: 'Balíčky s limity. Klient se přihlásí a vidí jen své weby, databáze a schránky.' },
      { name: 'Bezpečnost', to: '/server/security', text: 'Samotný panel nemá práva roota. Má je jen malý agent, který umí předem dané úkony a každý zapíše do auditu. K tomu firewall, fail2ban a dvoufázové přihlášení.' },
      { name: 'Přechod odjinud', to: '/migration/overview', text: 'Weby přenesete z jiného panelu, ze zálohy cPanelu i ze serveru, který žádný panel nemá.' },
      { name: 'Herní servery', to: '/games/overview', text: 'Minecraft, Factorio a Counter-Strike 2 s konzolí a zálohami. Modul, který zapnete, jen když ho chcete.' },
    ],
  },
  native: {
    title: 'Proč bez Dockeru',
    text: 'Weby běží přímo na Debianu. Každý má dál vlastního uživatele i verzi PHP, Node nebo Pythonu, jen vrstva navíc odpadá.',
    items: [
      { name: 'Místo na disku', text: 'Weby sdílejí systém i runtimy. Na disku neleží stovky megabajtů obrazů pro každou aplikaci.' },
      { name: 'Jedna aktualizace', text: 'Opravu systémové knihovny nainstaluje Debian jednou pro všechny weby, které ji používají. Žádné obrazy se znovu nesestavují.' },
      { name: 'Méně práv', text: 'Kdo ovládá Docker, má v praxi práva roota. Agent WSPanelu umí jen předem dané úkony a každý zapíše do auditu.' },
      { name: 'Známé nástroje', text: 'Služby řídí systemd, balíčky apt a soubory i logy webu leží v jeho složce. Kdo zná Debian, vyzná se i tady.' },
    ],
  },
  watch: {
    title: 'Když něco selže, panel napíše',
    text: [
      'Panel hlídá weby, služby, certifikáty i místo na disku. Zprávu pošle e-mailem, do Slacku, Discordu, Telegramu nebo ntfy.',
      'Vytížení serveru ukazuje živě i v grafech za 30 dní. Aktuální zátěž rozpočítá na jednotlivé weby, takže je vidět, který z nich server brzdí.',
    ],
    link: 'Co panel sleduje',
    alt: 'Stránka Vytížení serveru: procesor, paměť, disk, síť a grafy za poslední hodinu',
  },
  fit: {
    yes: 'Kdy se WSPanel hodí',
    yesItems: [
      'Vyvíjíte vlastní aplikace a chcete je nasazovat z Gitu na svůj server',
      'Staráte se o weby zákazníků a potřebujete je mít oddělené',
      'Prodáváte hosting a klienti se mají o své weby starat sami',
      'Provozujete interní aplikace ve firemní síti',
    ],
    no: 'Kdy sáhnout po něčem jiném',
    noItems: [
      'Chcete provozovat kontejnery: aplikace tu běží přímo na Debianu, bez Dockeru',
      'Máte na serveru jiný panel nebo jiný systém než Debian 13',
      'Chcete z jednoho místa řídit víc nezávislých serverů',
      'Nechcete se o server starat vůbec',
    ],
  },
  end: {
    title: 'Na první web stačí asi 15 minut',
    text: 'Potřebujete čistý Debian 13 s 2 GB paměti a 20 GB disku. Průvodce se zeptá na doménu, databáze a moduly, zbytek nastaví sám. WSPanel je zdarma pod licencí MIT.',
    needs: 'Požadavky',
  },
})

export const en: typeof cs = {
  copy: 'Copy',
  copied: 'Copied',
  hero: {
    title: 'From bare Debian to complete hosting',
    lead: 'One command installs WSPanel on your server. Then you manage sites, Git deployment, databases, mail, DNS and backups in the browser. The server and the data stay yours.',
    start: 'Quick start',
    source: 'Source code',
    alt: 'The list of sites in WSPanel: Laravel, Symfony, Nuxt, Django and plain PHP side by side on one server',
  },
  deploy: {
    title: 'A broken build does not take the site down',
    text: [
      'A new version is built next to the running one. The site switches only once the build is done. If it fails, visitors never notice.',
      'Older versions stay on the server, so going back is immediate and needs no new build. Deploy from Git, from GitHub Releases or from GitHub Actions.',
    ],
    link: 'How deployment works',
    alt: 'The Deploy page: the running version, the history of deployments and the log of the latest one',
  },
  mirror: {
    title: 'When a server fails, the other takes over',
    text: 'A second server keeps a copy of the sites, databases and mail. With automatic switching on, it takes over by itself in an outage, shared IP address included. Try switching its neighbour off.',
    link: 'How the mirror works',
    first: 'Server A',
    second: 'Server B',
    serves: 'serves the sites',
    down: 'unavailable',
    copies: 'copies the data',
    took: 'took over',
    cut: 'Switch server A off',
    restore: 'Switch server A on',
    stateFirst: 'Server A serves the visitors. Server B has their data ready.',
    stateSecond: 'Server B serves the visitors on the same IP address. Once back, server A catches up first.',
  },
  parts: {
    title: 'What the server can do',
    items: [
      { name: 'Sites and applications', to: '/sites/create', text: 'PHP and WordPress, Laravel, Symfony, Nuxt, Next.js, Django, Flask and FastAPI. Each site has its own version of PHP, Node or Python and its own system user.' },
      { name: 'Queues and workers', to: '/sites/workers', text: 'Horizon, Reverb, Pulse, Messenger, Celery and the scheduler. They start again on their own after a crash.' },
      { name: 'Databases', to: '/databases/overview', text: 'MariaDB, PostgreSQL and MongoDB with scheduled backups. phpMyAdmin and Adminer open from the panel, with no password to pass around.' },
      { name: 'Mail', to: '/mail/overview', text: 'Sending from sites with DKIM, SPF and DMARC. If you want, turn on mailboxes with webmail and spam filtering too.' },
      { name: 'DNS and HTTPS', to: '/network/dns', text: 'Your own DNS server or Cloudflare. Let’s Encrypt certificates are issued and renewed for you; an internal network gets its own authority.' },
      { name: 'Backups off the server', to: '/server/offsite-backups', text: 'To S3, FTP or a NAS. The server’s settings and mail are backed up every night, sites and databases on your schedule. A new server can be rebuilt from the backups.' },
      { name: 'Hosting for clients', to: '/clients/overview', text: 'Packages with limits. A client signs in and sees only their own sites, databases and mailboxes.' },
      { name: 'Security', to: '/server/security', text: 'The panel itself has no root rights. Only a small agent does; it knows a fixed set of operations and writes each one to the audit log. Plus a firewall, fail2ban and two-factor sign-in.' },
      { name: 'Moving from elsewhere', to: '/migration/overview', text: 'Bring sites from another panel, from a cPanel backup or from a server with no panel at all.' },
      { name: 'Game servers', to: '/games/overview', text: 'Minecraft, Factorio and Counter-Strike 2 with a console and backups. A module you turn on only if you want it.' },
    ],
  },
  native: {
    title: 'Why no Docker',
    text: 'Sites run directly on Debian. Each one still has its own user and its own version of PHP, Node or Python; only the extra layer is gone.',
    items: [
      { name: 'Disk space', text: 'Sites share the system and the runtimes. There are no images of hundreds of megabytes for each application.' },
      { name: 'One update', text: 'Debian installs a fix for a system library once, for every site that uses it. No images to rebuild.' },
      { name: 'Fewer rights', text: 'Control over Docker is in practice root access. The WSPanel agent knows only a fixed set of operations and writes each one to the audit log.' },
      { name: 'Familiar tools', text: 'systemd runs the services, apt the packages, and a site’s files and logs are in its folder. If you know Debian, you know your way around.' },
    ],
  },
  watch: {
    title: 'When something fails, the panel writes to you',
    text: [
      'The panel watches sites, services, certificates and disk space. It sends messages to e-mail, Slack, Discord, Telegram or ntfy.',
      'It shows the server load live and in charts for 30 days. The current load is split by site, so you can see which one slows the server down.',
    ],
    link: 'What the panel watches',
    alt: 'The Server load page: processor, memory, disk, network and charts for the last hour',
  },
  fit: {
    yes: 'When WSPanel fits',
    yesItems: [
      'You build your own applications and want to deploy them from Git to your server',
      'You look after customers’ sites and need them kept apart',
      'You sell hosting and clients should manage their own sites',
      'You run internal applications on a company network',
    ],
    no: 'When to choose something else',
    noItems: [
      'You want to run containers: applications run directly on Debian here, without Docker',
      'The server already has another panel, or a system other than Debian 13',
      'You want to manage several independent servers from one place',
      'You do not want to look after a server at all',
    ],
  },
  end: {
    title: 'The first site takes about 15 minutes',
    text: 'You need a clean Debian 13 with 2 GB of memory and 20 GB of disk. The wizard asks for the domain, databases and modules and sets up the rest. WSPanel is free under the MIT licence.',
    needs: 'Requirements',
  },
}

---
description: WSPanel je hostingový panel pro vlastní server s Debianem 13. Spravuje weby, deploy z Gitu, databáze, poštu, DNS, certifikáty a zálohy.
---

# Co je WSPanel

WSPanel je hostingový panel, který si nainstalujete na vlastní server
s Debianem 13. V jednom webovém rozhraní spravujete weby, deploy z Gitu,
databáze, poštu, DNS, certifikáty a zálohy, a to pro sebe i pro klienty,
kterým hosting poskytujete.

Panel běží nativně na serveru přes systemd, bez Dockeru. Na Windows ho
provozujete ve virtuálním stroji Hyper-V.

## Pro koho je

| Kdo | K čemu WSPanel použije |
|---|---|
| **Vývojář nebo malý tým** | vlastní server pro své aplikace v Laravelu, Symfony, Nuxtu nebo Djangu: deploy z Gitu bez výpadku, workery, fronty a plánovač |
| **Webové studio** | hosting webů zákazníků na jednom serveru, každý web oddělený, WordPress jedním klikem, zálohy mimo server |
| **Poskytovatel hostingu** | klienti s balíčky a limity, kteří se sami přihlásí a spravují jen své weby, databáze a DNS |
| **Firemní IT** | interní aplikace ve vnitřní síti s vlastní certifikační autoritou, provoz na Windows Serveru v Hyper-V, druhý server jako zrcadlo |

## Co umí

### Weby a aplikace

- **Typy aplikací:** čisté PHP (i WordPress), Laravel, Symfony, Nuxt,
  Next.js, vlastní Node aplikace, Django, Flask a FastAPI.
- **Režimy běhu:** PHP-FPM, FrankenPHP worker (Laravel Octane, Symfony
  Runtime), Node SSR a Python (gunicorn, uvicorn).
- **Více verzí PHP** vedle sebe, verze se mění u každého webu zvlášť.
- **Workery:** fronty, Horizon, Reverb, Pulse, Messenger, plánovač, Celery.
  Běží jako služby a po pádu se samy restartují.
- **Soubory, SSH a SFTP:** správce souborů s editorem kódu přímo v panelu,
  přístup přes SFTP nebo SSH s klíčem i heslem.
- **Aplikace jedním klikem:** WordPress, kostra Laravelu nebo Symfony.
- **Valkey nebo Redis** pro cache, fronty a session, s vlastní instancí
  pro každý web a prohlížečem klíčů.
- **Staging** a přesun webu z jiného hostingu.

### Deploy

- **Z Gitu:** každý deploy je nový release vedle běžícího. Web se přepne
  až po úspěšném buildu, takže chyba v buildu nezpůsobí výpadek.
- **Rollback** na kterýkoli z uchovaných releasů jedním kliknutím.
- **Webhook** z GitHubu, GitLabu, Bitbucketu, Gitey a Forgeja.
- **GitHub:** propojení repozitáře tlačítkem, nasazování releasů a buildů
  z GitHub Actions.

### Databáze

- **MariaDB, PostgreSQL a MongoDB**, pro jednoduché aplikace i SQLite.
- Plánované zálohy a obnova, vyhrazený databázový server pro jeden web.
- **phpMyAdmin a Adminer** s dočasným přihlášením, bez sdílení hesel.

### Pošta

- Odesílání z webů s DKIM, SPF a DMARC, nebo zachytávání v Mailpitu při
  vývoji.
- Volitelně plný poštovní hosting: schránky, aliasy, přesměrování,
  webmail a antispam.

### Síť a certifikáty

- **DNS** na vlastním serveru (PowerDNS) nebo v Cloudflare, včetně
  sekundárního DNS a DNSSEC.
- **HTTPS** pro každý web: Let's Encrypt, vlastní certifikační autorita
  pro vnitřní síť, nebo vlastní certifikát.

### Hosting pro klienty

- Klienti s balíčky a limity (weby, databáze, místo na disku, schránky).
- Každý klient vidí jen to, co mu patří. Diskové kvóty vynucuje jádro.

### Provoz a bezpečnost

- Vytížení serveru živě i s historií za 30 dní, rozpad podle webů, logy služeb.
- Notifikace e-mailem, do Slacku, Discordu, Telegramu nebo ntfy.
- Firewall, fail2ban, blokování zemí, dvoufázové přihlášení, audit všech
  zásahů do systému.
- Zálohy mimo server (S3, FTP, NAS), noční šifrovaná záloha celého serveru
  a obnova po havárii na nový stroj.
- Aktualizace systému a samotného WSPanelu z panelu, s možností návratu.

### Volitelně

- **Zrcadlo:** druhý server s úplnou kopií, který při výpadku sám převezme
  provoz (plovoucí IP, Windows DNS nebo Cloudflare).
- **Herní servery:** Minecraft a Factorio s konzolí, zálohami
  a aktualizacemi.
- **Profilování PHP** přes XHProf a XHGui.
- **REST API** a příkaz `wspanel` pro skripty.

## Jak je postavený

WSPanel tvoří dvě části, které na serveru běží odděleně:

- **Panel** je webové rozhraní. Běží pod neprivilegovaným uživatelem a sám
  do systému nesahá.
- **Agent** je jediná část s právy roota. Panel ho žádá o konkrétní,
  předem dané úkony (založ web, restartuj worker, vydej certifikát).
  Nic jiného agent neudělá a každý úkon zapíše do auditu.

Každý web má vlastního systémového uživatele, vlastní adresář a vlastní
procesy. Weby se navzájem nevidí a kód z repozitáře nikdy neběží jako root.

Všechno běží jako běžné služby systemd přímo na Debianu: webserver
(FrankenPHP), PHP-FPM, databáze, pošta, DNS. Server spravujete stejně
jako kterýkoli jiný Debian, aktualizace chodí přes apt.

::: info Poznámka
WSPanel je navržený pro jeden server. Druhý server můžete připojit jako
zrcadlo pro vysokou dostupnost, správa více nezávislých serverů z jednoho
panelu ale zatím není.
:::

## Co WSPanel není

- **Není to kontejnerová platforma.** Aplikace neběží v Dockeru, ale jako
  služby na serveru. Docker WSPanel pro provoz nepoužívá ani nepodporuje.
- **Není to správa libovolného Linuxu.** Instalace předpokládá čistý
  Debian 13 a server převezme celý: webserver, databáze, poštu i firewall.
  Na server s jiným hostingovým panelem ho neinstalujte.
- **Není to služba v cloudu.** Server je váš, data zůstávají na něm
  a o jeho provoz se staráte vy.

## Související

- [Rychlý start](/guide/quick-start)
- [Základní pojmy](/guide/concepts)
- [Požadavky](/installation/requirements)
- [Bezpečnost](/server/security)

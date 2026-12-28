---
description: Co potřebuje server pro WSPanel – hardware, Debian 13, doména, porty, odchozí přístup a doporučení k dimenzování.
---

# Požadavky

WSPanel se instaluje na samostatný server s čistým Debianem 13 a převezme
ho celý. Než začnete, zkontrolujte, že server splňuje požadavky níže.

## Server

| | Požadavek |
|---|---|
| **Systém** | **Debian 13 (trixie)**, čistá instalace (server, kde už weby běží, viz [Převzetí](/migration/takeover)) |
| **Architektura** | `amd64` nebo `arm64` |
| **Přístup** | root, nebo uživatel se `sudo` |
| **Paměť** | alespoň 2 GB RAM, s poštovním antivirem (ClamAV) alespoň 3 GB |
| **Disk** | alespoň 20 GB |
| **Typ** | fyzický server, virtuální server (VPS) nebo virtuální stroj; na Windows virtuální stroj Hyper-V |

Instalátor jiný systém odmítne. Neinstalujte WSPanel na server, kde už běží
jiný hostingový panel, webserver nebo databáze s daty: instalace nastaví
webserver, PHP, databáze, poštu i firewall po svém.

::: info Poznámka
Na Windows WSPanel přímo neběží. Nainstalujte ho do virtuálního stroje
s Debianem 13 v Hyper-V, viz [Windows a Hyper-V](/installation/hyper-v).
Docker ani WSL pro provoz podporované nejsou.
:::

## Dimenzování

Minimum stačí na panel a několik menších webů. Pro ostrý provoz počítejte
s rezervou:

| Použití | RAM | Disk | Procesory |
|---|---|---|---|
| Několik menších PHP webů nebo WordPressů | 2 GB | 20 GB | 1–2 |
| Aplikace v Laravelu nebo Symfony s workery, desítky webů | 4 GB | 40–80 GB | 2 |
| Plný poštovní hosting s antivirem | +1 GB | podle schránek | |
| Hosting pro klienty, desítky až stovky webů | 8 GB a více | 100 GB a více | 4 a více |
| Herní servery | Minecraft od 2 GB na server, Counter-Strike 2 alespoň 4 GB | podle hry, CS2 kolem 60 GB | podle hry |

Na disk se vejdou weby, databáze a také lokální zálohy
(`/var/backups/wspanel`). Počítejte s místem alespoň na několik záloh
největších webů a databází.

Při instalaci Debianu zvolte u rozdělení disku **Všechny soubory v jednom
oddílu**. Místo se pak nedělí a žádná část serveru se nezaplní dřív než
ostatní. Ani jiné rozložení nevadí: WSPanel uloží data tam, kde je místo,
viz [Disky a úložiště](/server/storage).

::: tip Doporučení
Zrcadlo potřebuje stejné prostředky jako primární server, protože po
převzetí ponese celý provoz.
:::

## Doména

Panel potřebuje adresu, na které ho budete otevírat. Máte tři možnosti:

- **Vlastní doména**, například `panel.example.com`, se záznamem A
  (případně AAAA) na server. Panel dostane certifikát Let's Encrypt. Tuto
  variantu doporučujeme.
- **IP adresa a port**, například `https://203.0.113.10:8443`. Bez domény,
  s certifikátem vlastní certifikační autority serveru.
- **Doména ve vnitřní síti**, například `panel.firma.lan`, pro servery bez
  přístupu z internetu. Certifikáty vydá vlastní certifikační autorita
  serveru.

Podrobnosti popisuje [Instalace → Adresa panelu](/installation/install#adresa-panelu).

Domény webů musí mířit na server (záznam A/AAAA), jinak pro ně Let's
Encrypt nevydá certifikát.

## Porty

Instalace sama nastaví firewall a otevře v něm, co server potřebuje.
Pokud je server za firewallem poskytovatele nebo za routerem s NATem,
povolte či přesměrujte tyto porty:

| Port | Protokol | K čemu | Kdy |
|---|---|---|---|
| 22 | TCP | SSH a SFTP (port jde změnit při instalaci) | vždy |
| 80 | TCP | HTTP, ověření Let's Encrypt, přesměrování na HTTPS | vždy |
| 443 | TCP | HTTPS webů a panelu | vždy |
| vlastní, např. 8443 | TCP i UDP | panel na vlastním portu | když panel neběží na 443 |
| 53 | TCP i UDP | DNS server | s modulem DNS server |
| 25 | TCP | příjem pošty z jiných serverů | s poštovním modulem |
| 465, 587 | TCP | odesílání pošty z poštovních programů | s poštovním modulem |
| 993 | TCP | IMAP | s poštovním modulem |
| 995 | TCP | POP3 | s poštovním modulem |
| 4190 | TCP | ManageSieve (filtry pošty) | s poštovním modulem |

Herní servery a přístup k databázím z internetu otevírají své porty
v panelu, až je zapnete.

::: warning Pozor
Řada poskytovatelů blokuje **odchozí** port 25. Bez něj pošta z webů
nedojde přímo k příjemcům: nastavte relay (odesílání přes jiný SMTP
server), viz [Odesílání z webů](/mail/sending).
:::

## Odchozí přístup

Server potřebuje přístup na internet při instalaci, aktualizacích a pro
certifikáty:

| Adresa | K čemu |
|---|---|
| `deb.debian.org`, `security.debian.org` | balíčky Debianu a bezpečnostní aktualizace |
| `packages.sury.org` | PHP-FPM |
| `pkg.henderkes.com` | FrankenPHP |
| `github.com`, `api.github.com`, `onyklicek.github.io` | vydání WSPanelu, jeho apt repozitář, Mailpit, nástroje pro Node a Python |
| `nodejs.org` | Node.js |
| `files.phpmyadmin.net` | phpMyAdmin |
| `packages.redis.io` | Redis 8, jen pokud ho zvolíte |
| `repo.mongodb.org` | MongoDB, jen pokud ho doinstalujete |
| Let's Encrypt (`acme-v02.api.letsencrypt.org`) | certifikáty |
| `cloudflare.com` | zjištění veřejné IP adresy za NATem |

Server ve vnitřní síti, na který není vidět z internetu, potřebuje
odchozí přístup k těmto adresám také. Let's Encrypt ale nepotřebuje:
certifikáty mu vydává vlastní certifikační autorita serveru.

## Další

- **Reverzní záznam (PTR)** IP adresy serveru, pokud server posílá poštu.
  Nastavuje se u poskytovatele serveru, ne v DNS domény. Bez něj servery
  příjemců poštu často odmítají.
- **Přesný čas.** Synchronizaci času (NTP) zkontrolujete v
  **Server → Systém**. Bez ní přestanou sedět certifikáty, kódy
  dvoufázového přihlášení i podpisy pošty.
- **Souborový systém ext4 nebo XFS**, pokud chcete klientům vynucovat
  místo na disku. Na ext4 zapne kvóty instalace sama.

## Související

- [Instalace](/installation/install)
- [Windows a Hyper-V](/installation/hyper-v)
- [Bezpečnost](/server/security)
- [Zrcadlo](/high-availability/mirror)

---
description: "Jak je WSPanel postavený: agent s právy roota, neprivilegovaný panel, procesy na serveru a tok jedné akce."
---

# Architektura

Tato část je pro vývojáře WSPanelu a pro každého, kdo chce rozumět, jak panel
funguje uvnitř. Návod k používání panelu je v [příručce](/guide/introduction).

## Komponenty

WSPanel má dvě hlavní části s ostře oddělenými oprávněními.

| Komponenta | Jazyk | Běží jako | Úloha |
|---|---|---|---|
| **Agent** (`agent/`, `panel-agent`) | Go, jen standardní knihovna | `root` | jediná část s právy roota; vykonává pevný seznam operací přes Unix socket |
| **Panel** (`panel/`) | Laravel 13, WireStack (Livewire 4) | `panel` | webové rozhraní, REST API, plánovač; stav v SQLite |
| **CLI** (`agent/cmd/wspanel`) | Go | uživatel | klient REST API pro terminál a CI |
| **Instalátor** (`provision/`) | Bash | `root` | instalace a upgrade serveru, balíčky `.deb`, apt repozitář |
| **Příručka** (`docs-site/`) | VitePress | – | tato dokumentace; panel ukazuje její uživatelskou část |

Panel nesmí nic, co vyžaduje roota: nezakládá uživatele, nepíše do `/etc`,
nespouští `systemctl`. Všechno takové žádá od agenta po jedné pojmenované
operaci (`site.create`, `db.backup`…). Agent každou operaci validuje, provede
a zapíše do auditního logu.

## Procesy na serveru

```
                Internet :80 / :443
                        │
               ┌────────▼────────┐
               │   panel-proxy   │  Caddy (FrankenPHP), TLS, Let's Encrypt
               │  uživatel       │  hrana pro panel i všechny weby
               │  panel-proxy    │
               └──┬──────────┬───┘
     panel        │          │  weby
        ┌─────────▼──┐   ┌───▼────────────────────────────────┐
        │ panel-web  │   │ PHP-FPM pool webu / FrankenPHP     │
        │ Caddy →    │   │ worker / Node / Python / nginx     │
        │ FPM pool   │   │ (panel-static), vždy jako web_<…>  │
        │ [panel]    │   └────────────────────────────────────┘
        └─────┬──────┘
              │ PHP 8.4 jako uživatel panel
   ┌──────────▼───────────┐     ┌─────────────────┐
   │ Laravel panel        │     │ panel-queue     │ queue:work
   │ /srv/panel/current   │     │ panel-scheduler │ schedule:work
   └──────────┬───────────┘     └────────┬────────┘
              │ JSON přes /run/panel-agent.sock (0660 root:panel)
   ┌──────────▼──────────────────────────▼───┐
   │ panel-agent (root)                      │
   │ whitelist operací → allowlist binárek   │
   │ audit /var/log/panel-agent/audit.log    │
   └─────────────────────────────────────────┘
```

- **`panel-proxy`** je hrana: jediný proces na portech 80 a 443, ukončuje TLS
  a směruje podle domény. Konfigurace webů jsou bloky v
  `/etc/panel-proxy/sites/`, které generuje agent.
- **`panel-web`** obsluhuje samotný panel přes Unix socket
  `/run/panel-web/web.sock` a předává PHP do poolu `[panel]`
  (`/run/php/php8.4-panel.sock`, `exec` a `proc_open` zakázané).
- **`panel-queue`** a **`panel-scheduler`** běží jako `panel`
  a vykonávají dlouhé operace a pravidelné úlohy.
- **Weby** běží každý pod vlastním systémovým uživatelem `web_<doména>`
  v režimu PHP-FPM, FrankenPHP worker, Node, Python nebo statický nginx.

## Tok jedné akce

Příklad: uživatel v panelu zvolí **Nasadit** u webu.

1. Livewire akce v panelu ověří oprávnění (gate `admin` nebo vlastnictví webu
   klientem) a zavolá doménovou třídu v `app/Actions/Sites/`.
2. Ta zavolá `AgentClient::call('deploy.run', [...])`. Klient otevře Unix
   socket, pošle jeden řádek JSON a čeká na jeden řádek odpovědi.
3. Agent zkontroluje UID volajícího (`SO_PEERCRED`), dekóduje parametry
   (neznámý klíč = chyba) a validuje je.
4. `deploy.run` je asynchronní operace: agent hned vrátí `job_id` a práci
   dělá na pozadí.
5. Panel uloží `AgentTask` se stavem `running`. Indikátor úloh v horní liště
   se každé 3 s ptá `job.status` a po dokončení spustí obsluhu výsledku
   (notifikace, obnovení stránky).
6. Agent zapíše operaci do auditu, s tajnými hodnotami nahrazenými otiskem.

Podrobnosti: [Agent](/developers/agent), [Panel](/developers/panel).

## Úložiště stavu

| Co | Kde | Vlastník |
|---|---|---|
| uživatelé, klienti, weby, nastavení, tokeny API, fronta | `/srv/panel/shared/database.sqlite` | panel |
| skutečný stav webů (režim, porty, příkazy workerů) | `/var/lib/panel-agent/sites/<doména>.json` | agent |
| konfigurace agenta | `/etc/panel-agent/agent.json` | root |
| soubory webů | `/srv/sites/<doména>/` | `web_<doména>` |
| audit | `/var/log/panel-agent/audit.log` | root |

Agent databázi panelu nevěří. Který příkaz spustit a na jakém portu web
poslouchá, ví ze svého vlastního stavu. Kompromitovaný panel tak nemůže
podstrčit libovolný příkaz pod rootem.

## Hlavní rozhodnutí

- **Nativně, bez kontejnerů.** Produkce běží přes systemd na Debianu 13, na
  Windows ve virtuálním stroji Hyper-V. Docker slouží jen vývoji a testům.
- **Lehký základ.** Další runtimy a služby (MongoDB, Python, poštovní
  hosting, PowerDNS, herní servery) jsou volitelné moduly instalované až na
  vyžádání, ne součást základu.
- **Cizí software z balíčků jeho správců.** PHP ze sury, FrankenPHP
  z `pkg.henderkes.com`, Redis z `packages.redis.io`. WSPanel nic nepřebaluje.
- **Dlouhé operace vždy na pozadí** se stavem v UI, bez nutnosti obnovit
  stránku.
- **Soubory webů zůstávají editovatelné** přes SSH a SFTP; releasy se nikdy
  nezamykají.

## Kde pokračovat

- [Bezpečnostní model](/developers/security-model): hranice důvěry a jak je kód drží.
- [Vývojové prostředí](/developers/environment): spuštění na vašem počítači.
- [Konvence a příspěvky](/developers/conventions): styl kódu, překlady, commity.

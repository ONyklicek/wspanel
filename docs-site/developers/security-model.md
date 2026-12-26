---
description: "Hranice důvěry WSPanelu a pravidla, která musí dodržet každá změna agenta a panelu."
---

# Bezpečnostní model

WSPanel spravuje server jako root, ale většina jeho kódu roota nemá.
Tato stránka popisuje hranice důvěry a pravidla, která každá změna musí
dodržet. Bezpečnost z pohledu správce serveru popisuje příručka v
[Bezpečnosti](/server/security).

## Hranice důvěry

| Hranice | Kdo stojí venku | Co ji drží |
|---|---|---|
| Internet → hrana | kdokoli | `panel-proxy` jako neprivilegovaný uživatel, TLS, omezení přístupu k panelu (`--panel-allow`), fail2ban |
| prohlížeč → panel | přihlášený uživatel | Fortify, 2FA a passkeys, gates, globální scope klienta |
| API → panel | držitel tokenu | token `wspa_…` uložený jen jako hash, příznak zápisu, expirace, rate limit |
| telefon → panel | spárovaný telefon | každý požadavek podepsaný klíčem ze Secure Enclave, nonce, práva telefonu, Face ID pro nebezpečné akce ([Mobilní API](/developers/mobile-api)) |
| panel → agent | proces `panel` | socket 0660 `root:panel`, kontrola UID, whitelist operací, validace |
| agent → systém | – | allowlist binárek s absolutními cestami, žádný shell, pevné prostředí |
| web → web | uživatel `web_<doména>` | vlastní uživatel a skupina, oprávnění `/srv/sites` 0751, omezení loopback portů |

Panel je navržen jako **nedůvěryhodný klient agenta**. Kdo ovládne proces
`panel`, smí volat jen operace, které by smělo volat UI, a s parametry, které
projdou validací agenta.

## Pravidla pro agenta

- **Žádná obecná operace „spusť příkaz“.** Neexistuje a nebude existovat.
  Každá schopnost je pojmenovaná operace s vlastním schématem parametrů.
  Výjimka `site.exec` spouští příkaz jen jako uživatel webu, nikdy jako root.
- **Striktní dekódování.** `decode()` odmítá neznámé klíče. Jména domén,
  databází, uživatelů a skupin procházejí validátory v
  `agent/internal/validate`.
- **Žádný shell.** `executor.Real` spouští jen binárky z allowlistu
  (`binaries()` v `agent/cmd/panel-agent/main.go`) s absolutní cestou,
  v adresáři `/` a s pevným `PATH`, `LANG` a `HOME`. Výstup je omezený na
  32 MiB na proud.
- **Práce se soubory webu jako uživatel webu.** Správce souborů spouští agenta
  znovu v režimu `-fileop` pod uživatelem webu. Ten pracuje přes `os.Root`
  nad domovským adresářem webu a s `O_NOFOLLOW` a odmítne běžet jako root.
  Další čtení pod rootem z prostoru webu používají `O_NOFOLLOW`
  a bind mounty procházejí cestu po jedné složce (`Openat`).
- **Atomické zápisy.** `fsx.WriteFile` píše přes dočasný soubor, `fsync`
  a `rename` se správným vlastníkem a právy. Konfigurace Caddy se po zápisu
  validuje; při chybě se vrátí předchozí soubor.
- **Vlastní stav.** Příkazy workerů, porty a režim webu bere agent ze svého
  stavu v `/var/lib/panel-agent`, ne z parametrů panelu.
- **Ochrana před zablokováním.** Porty v `protected_ports` (22, 80, 443) firewall
  nikdy nezakáže a jednotky panelu jdou restartovat, ale ne zastavit.

## Pravidla pro panel

- **Oprávnění na serveru.** Každá Livewire akce a každý endpoint API ověřuje
  oprávnění znovu; skrytí tlačítka v UI nestačí.
- **Klienti vidí jen své.** Modely s `OwnedByClient` filtruje globální scope
  podle aktuálního klienta. Dotaz bez scope (`withoutGlobalScopes`) musí mít
  důvod napsaný v komentáři.
- **Tajné hodnoty** (hesla databází, tokeny, klíče DKIM) se zobrazují jen
  jednou (`Toast::secret`) a v auditu agenta se nahrazují otiskem
  (`agent/internal/audit/redact.go`). Nová operace s tajným parametrem
  ho musí přidat do redakce.
- **Žádné `exec` v PHP.** Pool panelu má `exec`, `proc_open` a podobné funkce
  zakázané a `open_basedir` nastavený. Co potřebuje proces, patří do agenta.

## Dodavatelský řetězec

- Vydání obsahují `SHA256SUMS` podepsané klíčem repozitáře a záznam o původu
  buildu (`actions/attest-build-provenance`). `get.sh` od verze 1.7.1
  odmítne nepodepsané vydání.
- Apt repozitář a katalog her jsou podepsané stejným klíčem
  (`provision/files/wspanel-archive-keyring.asc`); agent katalog ověřuje
  přes `gpgv`.
- Cizí software se stahuje jen s ověřeným otiskem (`gh_release_get`
  v `install.sh`) nebo z apt repozitáře správce s připnutým klíčem.

## Hlášení zranitelností

Zranitelnost nehlaste veřejným issue. Napište správci repozitáře soukromě
(kontakt je na jeho profilu na GitHubu) a popište dotčenou verzi, kroky
k reprodukci a dopad. Opravu vydáme jako patch verzi a v poznámkách
k vydání uvedeme, koho se týká.

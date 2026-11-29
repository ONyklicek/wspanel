---
description: "Struktura repozitáře, styl kódu, překlady, commity, pull requesty a kompatibilita."
---

# Konvence a příspěvky

## Struktura repozitáře

```
agent/        Go agent (panel-agent), CLI wspanel, testovací S3
  cmd/          binárky: panel-agent, wspanel, dev-fake-s3
  internal/     ops (operace), server, protocol, executor, fsx, validate,
                config, audit, peercred, fileop, s3
panel/        Laravel 13 + WireStack: UI, REST API, plánovač
provision/    install.sh, moduly, build .deb, apt repozitář, systemd unity
  files/        unity, šablony Caddy a nginx, manuálové stránky, skripty pro Windows
dev/          dev kontejner, e2e testy, zrcadlo e2e, simulace deploye a vydání
docs-site/    příručka (VitePress): uživatelská část a tato část pro vývojáře
docs/         openapi.yaml (specifikace REST API)
games/        katalog herních balíčků (games/catalog/*.json)
.github/      workflows: ci, release, apt, docs
```

## Styl kódu

| Část | Nástroj | Kontrola v CI |
|---|---|---|
| Go | `gofmt`, `go vet` | `gofmt -l` musí být prázdné; `go vet` pro linux/amd64 i arm64 |
| PHP | Laravel Pint (`panel/pint.json`, preset `laravel`) | `vendor/bin/pint --test` |
| Bash | `set -euo pipefail` | `bash -n` pro `provision/*.sh` a `dev/*.sh` |
| příručka | VitePress | build selže na mrtvém odkazu |

Před pushnutím spusťte:

```sh
make test
(cd panel && vendor/bin/pint --dirty)
```

### Obecně

- **Komentáře a identifikátory anglicky**, texty UI česky (viz
  [Překlady](#preklady)). Komentář vysvětluje *proč*, ne *co*.
- **Agent bez závislostí.** `agent/go.mod` nemá žádné `require`; nová
  závislost potřebuje silný důvod. Agent běží jako root.
- **Malé, pojmenované operace** místo obecných. Nová schopnost serveru =
  nová operace agenta s vlastní validací ([Operace agenta](/developers/agent-operations)).
- **Lehký základ.** Nový runtime nebo služba je volitelný modul: příznak
  instalátoru a karta v **Server → Moduly**, ne součást každé instalace.
- **Dlouhé operace na pozadí.** Cokoli, co může trvat déle než pár sekund,
  běží jako asynchronní operace agenta nebo úloha ve frontě a UI ukazuje
  průběh bez obnovení stránky.

## Překlady

Texty panelu se píšou **česky** a obalují do `__('…')`; český text je
zároveň klíčem. Anglický překlad je v `panel/lang/en.json`.

- Novou větu přidejte i do `en.json` (britská angličtina: *organisation*,
  *licence*, *colour*). `tests/Unit/TranslationsTest.php` selže, když
  některý klíč z `app/` nebo `resources/views` překlad nemá.
- Proměnné jako placeholdery: `__('Web :domain smazán', ['domain' => $d])`,
  nikdy skládáním řetězců.
- Popisky v konstantách se překládají až při použití: `__($label)` nebo
  `App\Support\Lang::values($pole)`.
- České množné číslo (1 / 2–4 / 5+) přes `Lang::count()`, ne `trans_choice`.
- Chybové hlášky agenta jsou anglicky; do češtiny je převádí
  `App\Services\Agent\AgentMessages`.

## Commity

- Předmět v angličtině, nejvýš kolem 72 znaků, ve tvaru
  `Oblast: co se změnilo` (`Installer: …`, `Mirror: …`, `Docs: …`).
- Za předmětem prázdný řádek, pak tělo: co se změnilo z pohledu uživatele
  nebo správce, proč, a co by čtenáře překvapilo. Řádky do 76 znaků.
- Jeden commit = jedna logická změna i se svými testy a dokumentací.
- Tělo commitů se stává seznamem změn vydání (balíček `CHANGES`,
  `changelog.gz` v `.deb`, poznámky na GitHubu), pište ho proto pro čtenáře
  mimo projekt.

## Pull requesty

1. Větev z `main`, jeden PR na jedno téma.
2. Testy pro novou funkci i pro opravu chyby (test, který bez opravy selže).
3. Změna, kterou uživatel uvidí, má aktualizovanou příručku v obou jazycích.
4. Změna REST API má aktualizovaný `docs/openapi.yaml` a
   [referenci API](/reference/api).
5. CI musí projít: agent, panel, syntaxe skriptů a u změny `docs-site/`
   i build příručky.

## Kompatibilita

Verze se řídí [sémantickým verzováním](/developers/releases#cisla-verzi).
Za nekompatibilní změnu se považuje:

- odebraný nebo změněný endpoint REST API nebo příkaz CLI,
- změněný formát herního balíčku,
- upgrade, který vyžaduje ruční zásah správce.

Změna operace agenta není veřejné API (panel a agent se vydávají spolu),
ale `install.sh` musí umět upgradovat server z kterékoli podporované verze.

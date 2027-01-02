---
description: "Čísla verzí, workflows CI, vydání verze, apt repozitář a podpisový klíč WSPanelu."
---

# CI a vydání verze

## Čísla verzí

Verze se řídí [sémantickým verzováním](https://semver.org/lang/cs/). Před
vydáním projděte commity od posledního tagu (`git log v1.19.1..HEAD`)
a podle nejzávažnější změny zvolte číslo:

| Změna od posledního vydání | Verze | Příklad |
|---|---|---|
| jen opravy chyb | patch | 1.3.0 → 1.3.1 |
| nová funkce, zpětně kompatibilní (stránka, endpoint API, modul, varianta hry) | minor | 1.3.1 → 1.4.0 |
| nekompatibilní změna (odebraný nebo změněný endpoint API, formát herního balíčku, ruční zásah při upgradu) | major | 1.4.0 → 2.0.0 |

Předběžná verze (`v1.4.0-rc1`) jen tehdy, když ji má někdo vyzkoušet před
vydáním. Číslo verze je jen v tagu Gitu. Odtud se dostane do agenta
(ldflags `ops.Version`), do souboru `VERSION` v bundlu, do `PANEL_VERSION`
v `.env` panelu a do verze balíčků `.deb`. Soubor CHANGELOG není: seznam
změn vzniká z těl commitů (viz [Commity](/developers/conventions#commity)).

## Workflows

| Workflow | Spouští ho | Co dělá |
|---|---|---|
| `ci.yml` | push na `main`, pull request | agent (gofmt, `go vet` amd64 + arm64, testy), panel (Pint, build assetů, testy), `bash -n` skriptů |
| `release.yml` | tag `v*`, ručně s číslem verze | kontroly z CI, build, test vydání, publikace, apt |
| `apt.yml` | po vydání, ručně s tagem | apt repozitář a katalog her na GitHub Pages |
| `docs.yml` | změna v `docs-site/`, ručně | build příručky, na `main` publikace na GitHub Pages |

`apt.yml` a `docs.yml` sdílejí skupinu souběhu `apt-repository`, takže se
na větev `gh-pages` nikdy nezapisuje dvakrát najednou.

## Vydání

```sh
git tag v1.20.0 && git push origin v1.20.0     # v1.20.0-rc1 = předběžná verze
```

`release.yml` pak:

1. **Kontroly:** spustí `ci.yml`.
2. **Build** pro amd64 a arm64: ověří formát verze, `bundle.sh`, balíčky
   `.deb` a jejich kontrolu `lintian --fail-on error`.
3. **Test vydání** čtyřikrát (`dev/release-smoke.sh`): bundle na amd64, bundle
   na arm64, instalace přes apt a upgrade z předchozího vydání.
4. **Publikace** (jen pro tag): `get.sh` ze šablony, `SHA256SUMS` podepsané
   klíčem z tajné proměnné `APT_SIGNING_KEY` (`SHA256SUMS.asc`), záznam
   o původu buildu (`actions/attest-build-provenance`) pro tarbally, balíčky
   i `get.sh`, poznámky z commitů od předchozího vydání a `gh release create`.
   Tag s pomlčkou se vydá jako předběžná verze.
5. **Apt:** `apt.yml`.

Ruční spuštění (**Actions → Release → Run workflow** s číslem verze) balíčky
sestaví a otestuje, ale nevydá. Lokálně totéž: `make release-smoke VERSION=<verze>`.

## Apt repozitář

`provision/apt-repo.sh` udržuje repozitář ve složce `apt/` větve `gh-pages`:

| Kanál (suite) | Obsah |
|---|---|
| `1.19`, `1.20`… | řada verzí; nejnovější 2 verze (`APT_KEEP`) |
| `1.20-pre` | předběžné verze řady, po ostré verzi už jen ta |
| `stable`, `pre` | nejnovější vydání a nejnovější předběžná verze |

Server dostává přes apt opravy své řady; na novou řadu přejde příkazem
`wspanel-update`. Starší verze zůstávají ve vydáních na GitHubu, takže web
na Pages neroste. Nejnovější `wspanel-archive-keyring.deb` je na pevné adrese
`…/apt/wspanel-archive-keyring.deb` (první krok instalace přes apt).

## Podpisový klíč

Indexy apt, `SHA256SUMS` a katalog her podepisuje klíč z `APT_SIGNING_KEY`.
Servery mu věří podle veřejného klíče v
`provision/files/wspanel-archive-keyring.asc`
(otisk `51525652EBC466696C479E9DEECED19A06101F1F`).

Výměna klíče bez výpadku:

1. Vygenerujte nový pár.
2. Vydejte verzi, kde `wspanel-archive-keyring.asc` obsahuje **oba** klíče,
   starý první (podepisuje se dál starým). Servery ho dostanou přes apt
   v balíčku `wspanel-archive-keyring`.
3. V další verzi dejte nový klíč první, nastavte ho jako `APT_SIGNING_KEY`
   a starý odeberte.

## Cizí software

- **Z balíčků jeho správců, nikdy přebalený.** FrankenPHP a jeho PHP jsou
  z `pkg.henderkes.com` (verze a otisky klíčů v `install.sh`:
  `FRANKENPHP_PHP`, `FRANKENPHP_KEY_FPR`). Jeho `frankenphp.service` je
  zamaskovaná, rozšíření jsou `php-zts-*` a po jejich aktualizaci restartuje
  dpkg trigger balíčku `wspanel-agent` služby, které na nich běží.
- **Stahování v instalátoru, kde balíček není** (fnm, Mailpit, Adminer): přes
  `gh_release_get` v `install.sh` (odkaz na vydání, při chybě totéž přes API),
  vždy s ověřením kontrolního součtu.

## Ověření staženého vydání

```sh
sha256sum -c SHA256SUMS --ignore-missing
gh attestation verify wspanel-1.20.0-linux-amd64.tar.gz --repo ONyklicek/wspanel
```

Podpis `SHA256SUMS.asc` ověřuje `get.sh` sám, proti klíči vloženému při
vydání.

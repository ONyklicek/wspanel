---
description: "Jak funguje zrcadlo v agentovi: role, spojení mezi uzly, replikace dat, převzetí a plovoucí IP."
---

# Zrcadlo uvnitř

Zrcadlo jsou dva servery, z nichž jeden obsluhuje provoz (primár) a druhý
drží jeho kopii a při výpadku ho převezme. Z pohledu správce ho popisuje
příručka v [Zrcadle](/high-availability/mirror); tady je, jak funguje
v agentovi. Celé zrcadlo je v `agent/internal/ops/mirror*.go`.

## Role

| Role | Obsluhuje weby | Přijímá zápisy dat | Popis |
|---|---|---|---|
| `primary` | ano | ano | běžný provoz |
| `standby` | ne | ne | stahuje kopii z primáru, je připravený převzít |
| `fenced` | ne | ne | odstavený uzel: bloky hrany přesunuté do `sites-fenced`, databáze jen pro čtení, jednotky webů zastavené |

Na uzlu `standby` nebo `fenced` server agenta odmítne operace měnící data
služeb kódem `conflict` ještě před jejich spuštěním (`mirrorguard.go`). Po
úspěšné mutující operaci na primáru agent pošle druhému uzlu „nudge“, aby
synchronizaci spustil hned.

## Spojení mezi uzly

- Jeden port (výchozí **7443**) s **oboustranným TLS**, ve firewallu
  otevřený jen pro druhý uzel.
- Vlastní certifikační autorita zrcadla (`mirrorpki.go`). Párování používá
  jednorázový kód `WSPM1…` platný hodinu, který nese otisk certifikátu
  a tajemství.
- Protokol: jeden řádek JSON na požadavek, za ním případně surový proud.
  Operace mezi uzly: `hello`, `nudge`, `fence`, `repl_prepare`, `promote`,
  `snapshot`, `dump`, `rsync`, `tunnel` (`mirrorpeer.go`). Operace socketu
  panelu po síti dostupné nejsou.
- Stav zrcadla: `/var/lib/panel-agent/mirror/`.

## Co se kopíruje

| Data | Způsob | Soubor |
|---|---|---|
| stav a konfigurace (panel, agent, weby) | snímek zálohy serveru v každém cyklu | `mirrorsync.go` |
| soubory webů a pošta | rsync přes spojení zrcadla; strana primáru povolí jen `rsync --server --sender` | `mirrorpeer.go`, `-mirror-pipe` |
| MariaDB | replikace GTID | `mirrordb.go` |
| PostgreSQL | streaming replikace, slot `wspanel_mirror` | `mirrordb.go` |
| MongoDB, vyhrazené instance databází | dump každých 5 min | `mirrorsync.go` |
| Valkey / Redis webů | repliky | `mirrorkv.go` |

Replikace databází jde přes loopback tunely, které nftables omezují podle UID
(`mirrortunnel.go`).

## Smyčka a převzetí

`mirrorloop.go` tiká každých 5 s: zdraví druhého uzlu, cykly synchronizace
(výchozí 60 s), převzetí a odstavení.

- **Automatické převzetí** jen se zapnutou volbou. Primár musí selhat ve všech
  sondách (spojení zrcadla, HTTPS i HTTP) po celou dobu limitu (výchozí 60 s,
  rozsah 20–3600 s) **a zároveň musí odpovídat svědek** (brána nebo řadič
  domény). Bez svědka zrcadlo nepřebírá: nejde rozlišit výpadek primáru od
  vlastní odříznuté sítě.
- **Odstavení sebe sama:** primár, který nevidí druhý uzel ani svědka, se
  odstaví (`fenced`). Kdo je primárem potom, rozhoduje čítač `epoch`.
- **Startovací brána** (`mirrorstart.go`): po startu stroje (bez značky
  `/run/wspanel-mirror-booted`) se primár odstaví s důvodem `starting`, dokud
  mu druhý uzel nepotvrdí roli. Hrana čeká přes `-mirror-boot-gate`
  v `ExecStartPre`.
- **Povýšení** (`mirrorpromote.go`): `promote`, `fence` a `rejoin`. Háčky
  správce běží z `/etc/wspanel/mirror/hooks/<událost>.d` (jen soubory roota).

## Plovoucí IP a DNS

- **Plovoucí IP** (`mirrorvip.go`): adresa /32 přidaná jako sekundární
  a ohlášená gratuitous ARP. Nikdy se nezapisuje do trvalé konfigurace sítě,
  takže ji po restartu nedrží nikdo, dokud o tom nerozhodne zrcadlo.
- **Windows DNS** (`windns.go`): mění záznamy A přes SSH. Na straně Windows
  běží `wspanel-dns.ps1` jako `ForceCommand` (`provision/files/windows/`).
  Alternativou je Cloudflare.

## Weby mimo zrcadlo

Web vyřazený ze zrcadla běží jen na jednom uzlu. Druhý uzel ho drží
„zaparkovaný“ v `/var/lib/panel-agent/sites-elsewhere` (`mirrorlocal.go`),
aby ho synchronizace nesmazala ani nespustila.

## Testování

Zrcadlo má vlastní sadu end-to-end testů se třemi kontejnery a 30 scénáři,
viz [Testování](/developers/testing#zrcadlo-end-to-end). Jednotkové testy
používají `pairedMirror` a `servePeerOn` (`mirror_test.go`).

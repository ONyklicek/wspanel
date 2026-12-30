---
description: Protokol, kterým WSPanel hlásí stav serveru do monitoringu. Co musí umět server, který hlášení přijímá.
---

# Protokol hlášení do monitoringu

WSPanel umí hlásit stav serveru do libovolného monitoringu, který přijímá
tenhle požadavek. Zapnutí popisují [Notifikace](/server/notifications#monitoring-reports).
Odesílá `Services/Notify/MonitoringExport` příkazem `panel:monitor` každou
minutu, seznam kontrol skládá `Services/Notify/MonitorChecks`.

## Požadavek

`POST <adresa monitoringu>/api/monitor/v1/batch` s hlavičkami
`Authorization: Bearer <klíč>` a `Content-Type: application/json`. Klíč
určuje, který server se hlásí: 16 až 250 tisknutelných znaků ASCII bez mezer.

```json
{
  "batch_id": "5b0c0d0e-6f0a-4a57-9a63-0a5d5f0f7f11",
  "sent_at": "2026-12-24T12:00:05.120Z",
  "checks": [
    {"key": "panel", "name": "WSPanel", "period_seconds": 60, "grace_seconds": 300},
    {"key": "site:example.com", "name": "example.com", "period_seconds": 1800, "grace_seconds": 900}
  ],
  "retired": ["site:old.example.com"],
  "signals": [
    {"check": "panel", "kind": "success", "at": "2026-12-24T12:00:05.000Z"},
    {"check": "site:example.com", "kind": "fail", "at": "2026-12-24T12:00:05.000Z", "message": "HTTP 502"}
  ],
  "exceptions": [
    {"type": "RuntimeException", "message": "…", "location": "example.com ~/app/Foo.php:12", "level": "error",
     "at": "2026-12-24T11:59:40Z", "count": 3, "release": "20261224115000", "trace": ["#0 …"], "context": {"host": "example.com"}}
  ]
}
```

Vždy přijde jen `batch_id` a `sent_at`, ostatní jen když v nich něco je.

| Pole | Význam |
|---|---|
| `batch_id` | UUID dávky. Opakovaná dávka má stejné, podruhé se nesmí započítat. |
| `sent_at` | Čas odeslání podle hodin serveru; rozdíl proti vašim hodinám opravuje ostatní časy. |
| `checks` | Nové kontroly a ty, které se právě hlásí. Kontrola, která se neozve do `period_seconds` + `grace_seconds`, mlčí. |
| `retired` | Kontroly, které na serveru už nejsou. Dál je nehlídejte. |
| `signals` | První řádek `message` říká, co se stalo, a hodí se jako titulek; další jsou podrobnosti. `kind` je stav kontroly: `success`, `fail`, nebo `skip` (agent neodpovídá, stav není známý: termín je splněný, dosavadní problém trvá). |
| `exceptions` | Chyby aplikací z vybraných webů; `count` je počet výskytů od minulé dávky, `level` je `error` nebo `warning`. |

Nejvýš přijde 200 kontrol a 40 chyb v dávce. Neznámá pole ignorujte,
můžou přibýt.

## Odpověď

| Kód | Co udělá WSPanel |
|---|---|
| 2xx | Dávka je přijatá. Tělo odpovědi nečte. |
| 413, 422 | Dávku zahodí a v další pošle všechny stavy znovu. |
| cokoli jiného, nedostupnost | Za minutu pošle tutéž dávku se stejným `batch_id`. |

Přesměrování WSPanel nenásleduje a na odpověď čeká nejvýš 15 sekund. Pole
`message` v JSON odpovědi s chybou ukáže správci na stránce **Notifikace**.

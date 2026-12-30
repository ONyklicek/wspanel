---
description: The protocol WSPanel uses to report the server's state to a monitoring, and what the receiving server has to do.
---

# Monitoring report protocol

WSPanel can report the server's state to any monitoring that takes this
request. [Notifications](/en/server/notifications#monitoring-reports)
describes how to switch it on. `Services/Notify/MonitoringExport` sends it
with `panel:monitor` every minute; `Services/Notify/MonitorChecks` puts the
list of checks together.

## Request

`POST <address of the monitoring>/api/monitor/v1/batch` with the headers
`Authorization: Bearer <key>` and `Content-Type: application/json`. The key
says which server reports: 16 to 250 printable ASCII characters, no spaces.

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

Only `batch_id` and `sent_at` always come, the rest when there is something
in it.

| Field | Meaning |
|---|---|
| `batch_id` | The batch's UUID. A repeated batch has the same one and must not count twice. |
| `sent_at` | Time of sending by the server's clock; its difference from yours corrects the other times. |
| `checks` | New checks and those reporting now. A check not heard of within `period_seconds` + `grace_seconds` is silent. |
| `retired` | Checks no longer on the server. Stop watching them. |
| `signals` | The first line of `message` says what happened and makes a good title; the rest are details. A check's state: `success`, `fail`, or `skip` (the agent does not answer and the state is unknown: the deadline is met, a problem so far goes on). |
| `exceptions` | Application errors of the chosen sites; `count` is the occurrences since the last batch, `level` is `error` or `warning`. |

At most 200 checks and 40 errors come in a batch. Ignore unknown fields,
more can be added.

## Response

| Status | What WSPanel does |
|---|---|
| 2xx | The batch is accepted. The body is not read. |
| 413, 422 | Drops the batch and sends every state anew in the next one. |
| anything else, no answer | Sends the same batch with the same `batch_id` in a minute. |

WSPanel follows no redirects and waits 15 seconds at most. The field
`message` of a JSON error response is shown to the administrator on the
**Notifications** page.

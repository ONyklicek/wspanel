---
description: "How the mirror works in the agent: roles, the link between nodes, data replication, failover and the floating IP."
---

# Mirror internals

A mirror is two servers: one serves traffic (the primary) and the other
holds its copy and takes over when it fails. The handbook describes it from
the administrator's side in [Mirror](/en/high-availability/mirror); this page
describes how it works in the agent. The whole mirror lives in
`agent/internal/ops/mirror*.go`.

## Roles

| Role | Serves sites | Accepts data writes | Description |
|---|---|---|---|
| `primary` | yes | yes | normal operation |
| `standby` | no | no | pulls the copy from the primary, ready to take over |
| `fenced` | no | no | a node taken out of service: edge blocks moved to `sites-fenced`, databases read-only, site units stopped |

On a `standby` or `fenced` node the agent's server refuses operations that
change service data with `conflict` before they run (`mirrorguard.go`). After
a successful mutating operation on the primary, the agent sends the other
node a "nudge" so it starts a sync at once.

## The link between nodes

- One port (default **7443**) with **mutual TLS**, opened in the firewall to
  the other node only.
- The mirror's own certificate authority (`mirrorpki.go`). Pairing uses a
  one-time `WSPM1…` code valid for an hour, which carries the certificate
  fingerprint and a secret.
- Protocol: one JSON line per request, optionally followed by a raw stream.
  Operations between nodes: `hello`, `nudge`, `fence`, `repl_prepare`,
  `promote`, `snapshot`, `dump`, `rsync`, `tunnel` (`mirrorpeer.go`). The
  panel's socket operations are not reachable over the network.
- Mirror state: `/var/lib/panel-agent/mirror/`.

## What is copied

| Data | How | File |
|---|---|---|
| state and configuration (panel, agent, sites) | a server-backup snapshot each cycle | `mirrorsync.go` |
| site files and mail | rsync over the mirror link; the primary's side allows only `rsync --server --sender` | `mirrorpeer.go`, `-mirror-pipe` |
| MariaDB | GTID replication | `mirrordb.go` |
| PostgreSQL | streaming replication, slot `wspanel_mirror` | `mirrordb.go` |
| MongoDB, dedicated database instances | a dump every 5 min | `mirrorsync.go` |
| sites' Valkey / Redis | replicas | `mirrorkv.go` |

Database replication goes through loopback tunnels that nftables restricts by
UID (`mirrortunnel.go`).

## The loop and failover

`mirrorloop.go` ticks every 5 s: the other node's health, sync cycles
(default 60 s), failover and fencing.

- **Automatic failover** only with the option turned on. The primary must fail
  every probe (the mirror link, HTTPS and HTTP) for the whole limit (default
  60 s, range 20–3600 s) **and the witness must answer** (a gateway or a
  domain controller). Without a witness the mirror does not take over: it
  cannot tell a failed primary from its own cut-off network.
- **Self-fencing:** a primary that sees neither the other node nor the witness
  fences itself (`fenced`). Who is primary afterwards is settled by the
  `epoch` counter.
- **Start gate** (`mirrorstart.go`): after a machine boot (no
  `/run/wspanel-mirror-booted` marker) a primary fences itself with the reason
  `starting` until the other node confirms its role. The edge waits through
  `-mirror-boot-gate` in `ExecStartPre`.
- **Promotion** (`mirrorpromote.go`): `promote`, `fence` and `rejoin`. The
  administrator's hooks run from `/etc/wspanel/mirror/hooks/<event>.d` (root's
  files only).

## Floating IP and DNS

- **Floating IP** (`mirrorvip.go`): a /32 address added as a secondary one and
  announced with gratuitous ARP. It is never written into the permanent
  network configuration, so after a reboot nobody holds it until the mirror
  decides.
- **Windows DNS** (`windns.go`): changes A records over SSH. On the Windows
  side `wspanel-dns.ps1` runs as a `ForceCommand` (`provision/files/windows/`).
  Cloudflare is the alternative.

## Sites outside the mirror

A site taken out of the mirror runs on one node only. The other node keeps it
"parked" in `/var/lib/panel-agent/sites-elsewhere` (`mirrorlocal.go`), so that
the sync neither deletes nor starts it.

## Testing

The mirror has its own end-to-end suite with three containers and 30
scenarios, see [Testing](/en/developers/testing#mirror-end-to-end). Unit tests
use `pairedMirror` and `servePeerOn` (`mirror_test.go`).

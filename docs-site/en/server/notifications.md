---
description: Which notifications WSPanel sends, how to set up e-mail, Slack, Discord, Telegram or ntfy, watching the server from outside with Healthchecks.io, and sending through an external SMTP server.
---

# Notifications

The panel tells you when a site stops answering, a certificate expires, a
service goes down or the disk fills up. Messages arrive by e-mail, in Slack,
Discord or Telegram, or on your phone through ntfy.

Every panel user sets up their own channels in **Account → Notifications**.
A client gets messages about their own sites; an administrator about the
whole server.

## What arrives

| Event | When it arrives |
|---|---|
| **New problem** | a site does not answer, a site is in an error state, a certificate has expired, is missing or expires soon, a service has gone down, the last run of a scheduled job failed, a backup or its copy to the storage failed, a game server keeps crashing or crashed and started again by itself |
| **Problem resolved** | a problem that was reported has gone away |
| **Deploys** | a deploy finished or failed (optional) |
| **Sign-in to the server (SSH)** | someone signed in to the server over SSH (optional, administrators only), see [SSH sign-ins](/en/server/security#ssh) |

Administrators also get messages about the server as a whole:

- the disk is 90 % full or more,
- a disk that will be full within 14 days at the current pace,
- memory is 95 % used or more,
- overload (load above twice the number of cores),
- mail waiting in the queue for over an hour (10 messages or more),
- the panel agent does not answer,
- a new WSPanel version is out (a single message),
- the backup of the whole server failed.

The panel checks the state every minute. It reports a problem once it lasts
for two checks in a row, so a short one-off outage does not trigger a
message. Messages arrive only when the state changes, not repeatedly.

**During an update, a restart of the server and a switch of the mirror**, and
for five minutes after, the panel keeps new problems back, because services
stop and start by themselves then. In a mirror this also holds for messages
about the other server while that one is being updated or restarts. What is
still broken arrives right after; what lasts over 15 minutes arrives even
meanwhile. A
problem that went away meanwhile is only in the history.

**Restart of the server:** before a planned restart you get a message that the
server is restarting, and another once it runs again, with how long it was down.
This covers a restart from the panel, the automatic one after updates and
`shutdown -r`. An immediate `reboot` from the command line is reported only by
the second message. When the server restarts without a command (a crash, a power
cut), the message says so.

**Mirror:** when the other server takes over, it sends one message, and another
follows once the service is back on the main server. A manual switch is
reported too.

**Failed backups** arrive in one message even when several fail, as when the
storage is away. The panel waits until no other has failed for ten minutes,
an hour at most. It reports the problem as resolved after the next backup
that succeeds. Only administrators get the reason, which may name the storage
or a path on the server; a client learns what the backup was of.

**A game server** that crashed once and runs again is reported in one
message, with no "resolved" after it. Stopping it with a command in the
console is not a crash.

## Adding a channel

1. Open **Account → Notifications** and choose **Add channel**.
2. In **Where**, pick the kind of channel and fill in the details from the
   table below.
3. In **Send**, tick the events you want (the default is **New problem**
   and **Problem resolved**).
4. Save and press **Try**. A test message arrives on the channel and shows
   what notifications will look like.

| Channel | What to enter |
|---|---|
| **E-mail** | the recipient's address. The server's mail sends the messages as `wspanel@<mail server>`, or an [external SMTP server](#external-smtp) does. |
| **Slack** | an Incoming Webhook (`https://hooks.slack.com/services/…`) |
| **Discord** | the channel's webhook (`https://discord.com/api/webhooks/…`) |
| **Telegram** | the **Bot token** from @BotFather and the **Chat ID** |
| **ntfy** | a topic on ntfy.sh; you subscribe to it in the ntfy app (Android, iOS). For a reserved topic, an access token too. |

You can have several channels, for example e-mail for everything and
Telegram for new problems only. Each channel shows when it last sent a
message, and the **Last error** if delivery failed.

## History {#history}

**Account → Notifications → History of notifications** shows what the panel
sent in the last 90 days: when, what, where to, **why** (which rule sent it)
and the result. An administrator sees the messages of all users, a client
only their own.

| Result | What it means |
|---|---|
| **sent** | the service took the message over (for e-mail, the mail server) |
| **waiting** | a notification for a phone the panel is still sending, an hour at most |
| **failed** | the detail says why |
| **not sent** | the phone was removed or has its notifications off meanwhile |
| **nobody** | it happened, but no channel sends such an event |

In a mirror each server sends its own messages. A takeover joins the history
of both, and the detail says which server sent a message.

::: info
Webhooks may point only to the addresses of these services: the panel never
sends a request to an arbitrary address. The Telegram bot token is stored
encrypted.
:::

## Watching the server from outside

When the whole server goes down (a provider outage, a full disk, a hung
system), the panel cannot report it itself.
[Healthchecks.io](https://healthchecks.io) notices it instead; a free
account is enough.

1. On healthchecks.io, create a check: *Period* 5 minutes, *Grace* 10
   minutes, for example. Set where Healthchecks.io should send alerts
   (e-mail, SMS, Slack…).
2. Copy its *Ping URL* (`https://hc-ping.com/…`).
3. In the panel, open **Account → Notifications → Watching the server from
   outside** (administrators only) and paste the URL into **The check's
   ping URL**.

The panel then sends a signal every five minutes saying it is running. On
a serious problem (a service down, a site unreachable, an expired
certificate) it sends a failure report with the list of problems instead.
When the signals stop, Healthchecks.io alerts you. The state of the last
signal is shown on the **Notifications** page.

The panel sends signals only to `hc-ping.com`, nowhere else.

::: tip
Set up watching from outside for every server in production. It is the only
way to learn about an outage in which the panel is down too.
:::

## Reports to a monitoring {#monitoring-reports}

The server can also report its state to a monitoring of your own. Unlike
with Healthchecks.io, every service, worker, site, certificate and
scheduled task has a check of its own there. It is off by default.

You need a server that takes the reports. WSPanel does not include one;
the [report protocol](/en/developers/monitoring) describes what it has to do.

1. Have the monitoring issue a key for this server.
2. In the panel, open **Account → Notifications → Reports to a monitoring**
   (administrators only) and fill in the **Address of the monitoring** and
   the **Source key**.
3. Optionally choose the sites whose application errors are sent too. Leave
   out those with the `laravel-nyoncode-monitor` package, which reports them
   itself.

The panel and the agent report every minute; when both go silent, the
monitoring knows the whole server is down. Other states are sent when they
change and confirmed every half an hour. A problem is sent once two checks
in a row have confirmed it, as with notifications. When the monitoring does
not answer, the unsent report is repeated.

- **A panel on a private domain is fine.** The server always opens the
  connection; it only has to reach the monitoring's address over HTTPS.
  Nobody connects to the panel from outside.
- **The monitoring can be in a private network too**, with a certificate
  this server trusts. The address has to start with `https://`; the panel
  follows no redirects.
- **Another address needs a new key.** The stored key is never sent to
  another server.
- **Sites are checked from the server.** When a site runs but cannot be
  reached from the internet (public DNS, a router, the provider), this
  check does not notice.
- **What is sent:** names of services, domains, states, descriptions of
  problems and the errors of the chosen sites. Known forms of passwords and
  tokens, e-mail addresses and the values in SQL queries are taken out of
  the texts first. Of a scheduled task only the
  command's name is sent, not its options.
- **In a mirror each server has a key of its own.** So it is with the Ping
  URL of Healthchecks.io. A server keeps them when it takes over; with the
  same key both would speak as one, and nobody would notice that one went down.
  The standby and a fenced server report too; a fenced one has a problem in the
  check **Mirror**.
- One server has 200 checks at most. Problems of what does not fit are
  reported in the check **Other problems**, as are failed backups and
  crashed game servers.

## Sending through an external SMTP server {#external-smtp}

By default, the panel's own e-mails (e-mail notifications, password
resets) go out through this server's mail. When the server cannot deliver
mail to the outside world, because the provider blocks port 25 or the
reverse record (PTR) is missing, send them through an external SMTP server
instead (Gmail, Microsoft 365, SendGrid, Mailgun, Amazon SES, Seznam…).

1. Open **Account → Notifications → Sending e-mail** (administrators only).
2. Turn on **Send through an external SMTP server**.
3. Fill in:

   | Field | What to enter |
   |---|---|
   | **Server**, **Port** | the SMTP server's address and port |
   | **Encryption** | STARTTLS (usually port 587), SSL/TLS (usually port 465), or none (trusted network only) |
   | **User**, **Password** | the SMTP sign-in details |
   | **Sender (address)**, **Sender (name)** | an address the SMTP server allows you to send as |

4. Save. A test e-mail goes to your address. Send another at any time with
   **Test e-mail**.

The password is stored encrypted and is never shown again. If you later
save the settings with the password left empty, the stored one is kept.

The setting applies to the whole panel. Mail sent by the sites keeps going
its own way; see [Sending from sites](/en/mail/sending).

## Troubleshooting

**The test message did not arrive**
- Look at the channel's **Last error**. Most often the webhook has a typo,
  or it was deleted in Slack or Discord.
- In Telegram, you must message the bot yourself first, otherwise it may
  not message you; check the Chat ID too.

**E-mail notifications do not arrive, other channels do**
- The server probably cannot deliver mail to the outside world. Look in
  **Mail → Sending from sites → Mail log** and, if needed, set up an
  [external SMTP server](#external-smtp).

## Related

- [Load and logs](/en/server/monitoring)
- [Sending from sites](/en/mail/sending)
- [Deliverability and spam](/en/mail/deliverability)
- [Security](/en/server/security)

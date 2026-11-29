---
description: How to keep WSPanel mail out of spam – PTR, SPF, DKIM and DMARC, the deliverability check, DMARC reports, sending limits, spam filtering, greylisting and antivirus.
---

# Deliverability and spam

Deliverability decides whether the mail you send reaches the recipient's inbox
or their spam folder. The spam filter protects your mailboxes from unwanted
mail. This page covers both: what to set in DNS, how to check the result and
how the server protects outgoing and incoming mail.

## Keeping mail out of spam

Before accepting mail, the recipients' servers (Gmail, Outlook and others)
check four things. All of them must be in order:

| Check | What it means | Where it is set |
|---|---|---|
| **PTR** (reverse record) | The server's IP address answers with the mail server's name | At your server provider (not in the domain's DNS) |
| **SPF** | The list of servers allowed to send mail for the domain | A TXT record of the domain |
| **DKIM** | A digital signature of the message with the domain's key | A TXT record `wspanel._domainkey.<domain>` |
| **DMARC** | What recipients should do with mail that passes neither SPF nor DKIM, and where to send summaries | A TXT record `_dmarc.<domain>` |

Steps:

1. For domains that only sites send from, create a DKIM key and the records as
   described in [Sending from sites](/en/mail/sending#dns). A mail domain with
   mailboxes has a DKIM key from the moment it is set up, and mail sent from
   its mailboxes (programs and webmail) is signed with it.
2. Add the SPF, DKIM and DMARC records to DNS. If this panel manages the zone,
   choose **Add recommended** in the zone.
3. Ask your server provider to set the PTR of the server's IP address to the
   panel's domain (the mail server).
4. Verify the result with the **Deliverability check**.

::: tip
A new IP address has no reputation with recipients, and clouds often block
outgoing port 25. If mail still lands in spam despite correct records, send it
through a [relay (an SMTP provider)](/en/mail/sending#relay).
:::

## Deliverability check

The check shows at a glance what other servers check before accepting mail,
and what brings mail here.

1. Open **Mail → Domains and mailboxes** and the domain's detail.
2. Choose **Deliverability check**.

The check verifies:

- the domain's **MX** and the mail server's address,
- the **reverse record (PTR)** of the server's IP address,
- the domain's **SPF**,
- **DKIM**: it compares the key in DNS with the key the server actually signs
  with,
- the domain's **DMARC**,
- the **mail server's SPF**, needed for forwarding off the server (see
  [SRS](/en/mail/mailboxes#srs)),
- three **DNS blacklists** (whether the server's IP address is listed as a
  spammer),
- the records for **webmail** and automatic setup of mail programs.

Each item tells you what is wrong and which record is missing. Run the check
again after fixing DNS. DNS changes can take several hours to spread.

## DMARC reports {#dmarc-reports}

Large mail providers send a daily summary: how many messages with your domain
in the sender address they received, from which servers, and whether they
passed DKIM and SPF. The reports tell you who sends mail for your domain and
whether anyone is spoofing it.

The recommended DMARC record of a domain with mailboxes on this server sends
reports to `dmarc-reports@<domain>`:

```txt
_dmarc.example.com.  TXT  "v=DMARC1; p=quarantine; rua=mailto:dmarc-reports@example.com"
```

This address needs no mailbox. The server hands the reports to the panel, which
processes them every five minutes and shows the result in the domain's detail in
the **DMARC reports** section:

| Column | Meaning |
|---|---|
| **Sending server** | The IP address of the server that sent mail with your domain |
| **Messages** | The number of messages |
| **Receiver's action** | delivered, to spam, or rejected |
| **Reported by** | Who sent the report (Gmail, Outlook…) |
| **For the day** | The day the report covers |

The overview above the table sums up the last 30 days. The **DMARC result**
filter → **failed (spoofed or misconfigured mail)** shows who sends mail in
the domain's name without a valid signature. That is either spoofed mail, or a
service that sends for the domain (a newsletter, invoicing, a helpdesk) and is
missing from SPF or has no DKIM. Add such a service to SPF and set up DKIM
with it.

Reports older than 180 days are deleted.

- If you want to read the reports yourself, create a mailbox
  `dmarc-reports`. It takes precedence over processing in the panel.
- A domain whose mail is received by another server cannot have its reports
  delivered here. Its recommended DMARC record therefore points to
  `postmaster@<domain>`.

## Sending limits {#sending-limits}

A stolen mailbox password or a hacked site can send thousands of messages in
moments. The server's address then ends up on blacklists and mail reaches no
one. The limits set how many messages per hour one mailbox and one site may
send.

1. Open **Mail → Domains and mailboxes** (administrator only).
2. Choose **Sending limits**.
3. Set:

   | Field | Applies to | Default |
   |---|---|---|
   | **Mailbox (messages per hour)** | Sending from mail programs and webmail | 200 |
   | **Site (messages per hour)** | A site through its SMTP login (Laravel, Symfony, Node.js) | 1,000 |

   A value of 0 means no limit.

Over the limit, the server refuses the message temporarily (code 451) and the
sender tries again later. Nothing is lost. The limit refills gradually over the
hour.

::: info
Mail sent through PHP `mail()` (WordPress, plain PHP) is not subject to the
limit. For a site that sends bulk mail (a newsletter), use SMTP or a
specialised service.
:::

## Spam filtering

Rspamd scores every incoming message:

| Score | What happens |
|---|---|
| 15 points or more | The message is rejected; the recipient never gets it |
| 6 points or more | The message is marked and moved to the **Junk** folder |
| less | The message is delivered to the Inbox |

The thresholds are shared by the whole server. The GTUBE test message is always
rejected.

The spam filter learns. Moving a message into the Junk folder (from webmail or
any program) teaches it that the message is spam. Moving a message out of Junk
teaches it the opposite.

### The domain's sender lists

In the domain's detail choose **Antispam**:

- **Never into Junk:** senders whose mail never goes to Junk.
- **Drop:** senders whose messages are silently dropped.

Enter one address or `@domain` per line in either field.

- The lists apply to each recipient separately. One domain's list therefore
  does not decide about mail for another domain in the same message.
- An allowed sender counts only when it passes SPF. A forged sender address is
  not enough: Rspamd discards any `Authentication-Results` headers a message
  brings with it and adds its own.

### Sending protection

- Sending from mail programs requires signing in, and a mailbox may send only
  as itself and its aliases.
- Repeated failed logins are blocked by fail2ban, see
  [Security](/en/server/security).
- Port 25 accepts mail from the internet, but the sites' logins do not work on
  it from outside: AUTH is not offered, and even a successful login from
  outside relays nothing.

## Greylisting and antivirus

Switch on the server-wide extras of the spam filter in
**Mail → Domains and mailboxes → Mail protection** (administrator only).
Rspamd scores every message without them too.

### Greylisting

A suspicious message (score 4 or more) from a sender the server has not seen
before is refused for 5 minutes the first time. Real mail servers retry, most
spam does not. Such mail then arrives a few minutes later. Ordinary mail with a
low score is not delayed.

### Antivirus (ClamAV)

With **Antivirus (ClamAV)** every incoming message is scanned for viruses and
infected ones are rejected.

- When you switch it on, ClamAV is installed and downloads its virus database.
  This takes a few minutes and runs in the background.
- When you switch it off, ClamAV is stopped.

::: warning
ClamAV alone needs about 1 GB of memory. A server with antivirus for mail
should have at least **3 GB of RAM**, see
[Requirements](/en/installation/requirements). On a smaller server the lack of
memory can slow down or stop your sites.
:::

## Troubleshooting

| Symptom | What to check |
|---|---|
| Gmail or Outlook put mail in spam | **Deliverability check**: PTR, SPF, DKIM, DMARC. Consider a relay |
| The check reports a different DKIM key | DNS has an old key. Enter the value the panel shows now |
| The IP address is on a blacklist | Find out what sent the spam (mail log, sending limits) and ask the blacklist operator for removal. Send through a relay in the meantime |
| No DMARC reports | The `_dmarc` record must contain `rua=mailto:dmarc-reports@<domain>`. The first reports arrive only after a day |
| Mail from a new sender arrives late | Greylisting; the delay is only a few minutes |
| Legitimate mail ends up in Junk | Move it out of Junk, or add the sender to **Never into Junk** |

## Related

- [Sending from sites](/en/mail/sending)
- [Mailboxes and webmail](/en/mail/mailboxes)
- [DNS](/en/network/dns)
- [Security](/en/server/security)

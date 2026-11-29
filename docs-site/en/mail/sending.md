---
description: Sending mail from sites in WSPanel – application settings, Mailpit, SPF, DKIM and DMARC records, relay through an SMTP provider, queue and log.
---

# Sending from sites

Sites on the server send mail (sign-ups, orders, password resets) through
Postfix on this server. The panel connects the application for you, signs every
message with the domain's DKIM key and, depending on the site's mode, either
delivers it to the recipient or catches it in Mailpit.

Everything about outgoing mail is in **Mail → Sending from sites**: the mail
status, each site's mode and DNS records, Mailpit, the relay, the queue and the
log.

## How applications send mail

There is nothing to configure. The panel writes the mail settings into the
site's `.env` according to the application type:

| Application | What the panel sets |
|---|---|
| **Laravel** | `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=25` (`1025` in Mailpit mode), `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS=noreply@<domain>` |
| **Symfony** | `MAILER_DSN=smtp://<login>:<password>@127.0.0.1:25` |
| **Node.js** | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS` |
| **PHP `mail()`** (WordPress, plain PHP) | Nothing; it works as it is and sends as `noreply@<domain>` |

Each site has its own login to Postfix. Do not edit these values in `.env` by
hand; the panel rewrites them itself when the mode changes. See
[Environment variables](/en/sites/environment) for more on variables.

::: info
Sites connect to Postfix only inside the server (127.0.0.1, port 25) and
without STARTTLS, because the certificate belongs to the mail server, not to
the address 127.0.0.1. The connection never leaves the server, so it needs no
encryption.
:::

## Switching between sending and Mailpit

1. Open **Mail → Sending from sites**.
2. Find the site in the **Sites** section. It shows whether it **sends** or
   **catches (Mailpit)**.
3. Choose **Start sending** or **Catch in Mailpit**.
4. Restart the site if it has workers or runs as a Node.js or worker
   application. The application process and workers pick up the change only
   after a restart.

## Mailpit: viewing caught mail

Mail from sites in catch mode never leaves the server; it ends up in Mailpit.

1. Open **Mail → Sending from sites**.
2. Choose **Open Mailpit** (at `https://<panel>/mailpit/`).

Mailpit is available only after signing in to the panel. It shows the HTML and
text versions of a message, its headers, attachments and a link check. It keeps
the last 5,000 messages and removes older ones by itself.

Caught messages are shown in an isolated frame, so the HTML of an email cannot
do anything on behalf of the signed-in administrator.

## DNS records: SPF, DKIM and DMARC {#dns}

So that mail from a site does not end up in spam, every domain a site sends
from needs three TXT records.

1. Open **Mail → Sending from sites**.
2. Next to the domain choose **Create a DKIM key**. The key is created in the
   background.
3. The panel shows a table of records (**Type**, **Name**, **Value**,
   **What for**):

   | Record | Name | Example value | What for |
   |---|---|---|---|
   | SPF | `<domain>` | `v=spf1 ip4:203.0.113.10 ~all` | Who may send mail for the domain |
   | DKIM | `wspanel._domainkey.<domain>` | `v=DKIM1; k=rsa; p=…` | The public signing key |
   | DMARC | `_dmarc.<domain>` | `v=DMARC1; p=quarantine; rua=mailto:postmaster@<domain>` | What recipients should do with unsigned mail and where to send summaries |

4. Add the records to the domain's DNS. If this panel manages the zone, open
   **DNS**, the domain's zone, and choose **Add recommended**.
5. Ask your server provider to set the reverse record (PTR) of the server's IP
   address to the panel's domain.

::: warning
A domain may have only **one** SPF record. If it also sends from elsewhere
(Google, Microsoft, a newsletter service), merge all sources into a single
record, for example:

```txt
v=spf1 ip4:203.0.113.10 include:_spf.google.com ~all
```

Recipients treat two separate SPF records as an error.
:::

If the domain has mailboxes on this server, the DMARC `rua` points to
`dmarc-reports@<domain>` and the panel processes the summaries itself, see
[DMARC reports](/en/mail/deliverability#dmarc-reports). For more on
deliverability see [Deliverability and spam](/en/mail/deliverability).

## Relay through an SMTP provider {#relay}

Without a relay, Postfix delivers mail directly to the recipients' servers. That
needs a clean IP address with a reverse record (PTR) and an open outgoing
port 25. Many providers block port 25, and a new IP address has no reputation
with recipients. Sending through a service such as Mailgun, Amazon SES,
Postmark, Brevo or your hosting provider's SMTP is more reliable.

1. Open **Mail → Sending from sites** and choose
   **Relay (SMTP provider)**.
2. Fill in:

   | Field | Value |
   |---|---|
   | **SMTP server** | The provider's server, e.g. `smtp.eu.mailgun.org`. Empty = deliver directly |
   | **Port** | `587 (STARTTLS)` (usually), `465 (TLS)`, `2525` or `25` |
   | **User** | Your login at the provider |
   | **Password / API key** | The SMTP password or API key |

3. Save. The connection to the relay is always encrypted (TLS). The password is
   stored only on the server; the panel does not keep it.
4. Add the provider's `include:` to the domain's SPF record (see the provider's
   documentation) and verify the domain with the provider.

To stop using the relay, clear **SMTP server** and save. Mail is then delivered
directly again.

::: tip
On a newly set-up server or in the cloud, start with a relay. Direct delivery
pays off once the IP address has a reverse record and a clean history.
:::

## Sending security

- Postfix accepts mail from sites **only from the server itself** and only from
  signed-in sites. With mailboxes switched on, port 25 is public so that mail
  can be received, but the sites' logins do not work on it from outside.
- **Each site may send only for its own domain.** Over SMTP its login enforces
  this, through `sendmail` (PHP `mail()`) its system user does. A site `a.com`
  therefore cannot send signed mail as `b.com`.
- DKIM signing follows the authenticated sender, not the `From` header.
- The number of messages per hour a site may send through its SMTP login is
  capped by the [sending limits](/en/mail/deliverability#sending-limits).

## Queue and log

### Queue

The **Queue** section in **Mail → Sending from sites** shows messages waiting
for delivery, and why (the recipient's server is unreachable or deferred them).

1. Choose **Load the queue**.
2. For each message you see when it was **Received**, **From**, **To** and the
   **Reason** it is waiting.
3. Remove a single message with **Delete**, or try the whole queue again with
   **Send again**.

::: danger
**Delete all** removes every message in the queue. They will not be delivered
and cannot be recovered.
:::

Postfix keeps retrying a message it cannot deliver for up to 5 days, then
returns it to the sender as a bounce. If mail has been waiting in the queue for
over an hour, the panel sends an alert (see
[Notifications](/en/server/notifications)).

### Mail log

The **Mail log** section shows deliveries, refusals and deferred messages
(Postfix and OpenDKIM). Choose **Load log**.

## Troubleshooting

| Symptom | What to check |
|---|---|
| Mail goes out but lands in recipients' spam | The SPF, DKIM and DMARC records in DNS and the reverse record (PTR). See [Deliverability and spam](/en/mail/deliverability) |
| Messages stay in the queue with a connection error | The provider blocks outgoing port 25. Set up a relay |
| The queue reports a failed login to the relay | Check the relay's user, password / API key and port |
| The application sends nothing but reports no error | The site is in **catches (Mailpit)** mode. Check Mailpit, or choose **Start sending** and restart the site |
| A worker still sends the old way after a mode change | Restart the site; workers pick up the change only after a restart |

## Related

- [Email overview](/en/mail/overview)
- [Deliverability and spam](/en/mail/deliverability)
- [DNS](/en/network/dns)
- [Staging](/en/sites/staging)

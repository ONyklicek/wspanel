---
description: How WSPanel handles email – sending from sites with DKIM and Mailpit, and optional mailbox hosting with IMAP, POP3, webmail and spam filtering.
---

# Email overview

WSPanel handles email in two parts. **Sending from sites** (sign-ups, orders,
password resets) works on every server straight after installation. **Mailbox
hosting** (receiving mail, IMAP/POP3, webmail, spam filtering) is an optional
module you switch on only when you want to run your domains' email on your own
server.

## The two parts of email

| Part | What it does | Where to find it | Needs switching on? |
|---|---|---|---|
| **Sending from sites** | Mail from applications through Postfix, DKIM signing, catching in Mailpit, relay through an SMTP provider, queue and log | **Mail → Sending from sites** | No, it is always part of the panel |
| **Mailboxes** | Mail domains, mailboxes with a quota, aliases, forwarding, automatic replies, webmail, mail programs, spam filtering, DMARC reports | **Mail → Domains and mailboxes** and the site's **Mail** tab | Yes, the **Mail: mailboxes (IMAP, POP3, antispam)** module |

Without the mailbox module, keep your domains' mailboxes with a provider
(Google Workspace, Microsoft 365 and the like) and point the domain's MX
records at that provider. Sites on the server keep sending mail without any
restriction.

## Switching mailboxes on {#enable-mailboxes}

::: info
Mailboxes are an optional module. Switch them on during installation with
`--mail-hosting=yes`, or at any time later in **Server → Modules**.
:::

During installation:

```sh
sudo wspanel-install --mail-hosting=yes
```

Or later in the panel:

1. Open **Server → Modules**.
2. On the **Mail: mailboxes (IMAP, POP3, antispam)** card choose
   **Install mail (mailboxes)**.
3. The installation runs in the background and takes a few minutes. The panel
   installs Dovecot (IMAP, POP3, Sieve filters), Rspamd (spam filtering) and
   webmail, opens the mail ports, and Postfix starts accepting mail for the
   domains you add.

The mail server (the name used for MX, IMAP and SMTP) is the panel's domain by
default. To use a different name, pass `--mail-host=mail.example.com` during
installation.

### Uninstalling

You can remove the module again in **Server → Modules** with
**Uninstall mail** once no mail domain is left (**Mail → Domains and
mailboxes**). Dovecot, Rspamd and webmail are removed, ports 25, 465, 587,
993, 995 and 4190 are closed, and Postfix goes back to sending mail from
sites, which keeps working.

::: warning
A mail domain can only be removed when it has no mailboxes. Deleting a mailbox
deletes all messages in it. Move any mail you want to keep elsewhere before
uninstalling.
:::

## The two modes of each site

Every site has its own outgoing mail mode:

| Mode | Where the mail goes | When to use it |
|---|---|---|
| **sends** | Through Postfix on the server directly to recipients, or through the configured relay | Production sites |
| **catches (Mailpit)** | Into Mailpit in the panel; nothing leaves the server | Development, tests, staging, copies of production |

Switch the mode in **Mail → Sending from sites** next to the site with
**Start sending** or **Catch in Mailpit**. The application process and
workers pick up the change after the site restarts.

You choose the default mode for new sites during installation (the wizard
asks, or use `--mail=send` or `--mail=capture`). A staging site always catches
its mail.

::: tip
Switch a copy of a production site (with real customer addresses in its
database) to **Catch in Mailpit** before you run anything on it that sends
mail. That way no test message reaches your customers.
:::

## Required ports

| Port | Service | When it must be open |
|---|---|---|
| 25 | SMTP, receiving mail and outgoing delivery | Outgoing 25: sending without a relay. Incoming 25: mailboxes |
| 465 | SMTP over TLS for mail programs | Mailboxes |
| 587 | SMTP with STARTTLS for mail programs | Mailboxes |
| 993 | IMAP over TLS | Mailboxes |
| 995 | POP3 over TLS | Mailboxes |
| 4190 | Filter management (ManageSieve) | Mailboxes |

The panel configures the server's own firewall. Your hosting provider, or any
network firewall in front of the server, must let these ports through as well.

::: info
Many cloud providers block outgoing port 25. Sites can then deliver mail only
through a relay (an SMTP provider), see
[Relay through an SMTP provider](/en/mail/sending#relay).
:::

## What to read next

| You want to… | Page |
|---|---|
| send mail from an application, view caught mail, set up a relay | [Sending from sites](/en/mail/sending) |
| set up a mail domain, mailboxes, aliases, webmail and mail programs | [Mailboxes and webmail](/en/mail/mailboxes) |
| keep mail out of spam, read DMARC reports, set up spam filtering and antivirus | [Deliverability and spam](/en/mail/deliverability) |
| add MX, SPF, DKIM and DMARC records to DNS | [DNS](/en/network/dns) |

## Related

- [Sending from sites](/en/mail/sending)
- [Mailboxes and webmail](/en/mail/mailboxes)
- [System, packages and modules](/en/server/system)
- [Requirements](/en/installation/requirements)

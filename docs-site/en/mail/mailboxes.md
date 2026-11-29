---
description: Mail domains, mailboxes, aliases, redirects, webmail and mail program settings in WSPanel, including external mailboxes and the DNS records you need.
---

# Mailboxes and webmail

With the mailbox module the server receives mail for your domains. You create
mailboxes with a quota, aliases and forwarding, automatic replies, and every
domain gets its own webmail. Mailboxes work in any mail program over IMAP, POP3
and SMTP.

::: info
Mailboxes are an optional module. Switch them on during installation with
`--mail-hosting=yes`, or later in **Server → Modules** (the
**Mail: mailboxes (IMAP, POP3, antispam)** card). See
[Email overview](/en/mail/overview#enable-mailboxes).
:::

## Setting up a mail domain

1. Open **Mail → Domains and mailboxes** and choose **Add domain**.
   You can also set up mail for a site's domain directly on the site's
   **Mail** tab (for `www.example.com` it is set up for `example.com`).
2. Enter the domain. The setup runs in the background.
3. Create mailboxes and aliases in the domain's detail.
4. Add the records from [DNS records](#dns) to the domain's DNS.

The **Mail DNS** column in the list of domains shows whether the domain's DNS
points to this server. A site's mailboxes and aliases are also shown on its
**Mail** tab; the **Domain settings** button there leads to the mail domain's
detail.

### Who may set up a domain

The domain must belong to your site (its domain, an alias or a parent domain)
or to your DNS zone in the panel. A domain used by another owner's site or zone
cannot be set up by anyone, not even the administrator: they would be reading
someone else's mail. When a site moves to a client, its mail moves with it.

A client must also prove the domain in public DNS, because anyone can create a
site or zone in the panel for any name. One of these is enough:

- the domain's MX points to the mail server (or its IP address),
- the domain's A/AAAA record points to this server,
- the domain is delegated to this server's name servers,
- a TXT record `_wspanel.<domain>` with the value the panel shows in the error
  when you add the domain.

A domain where another panel user (including the administrator) already has
email can be set up only by the administrator. The administrator does not have
to prove anything. For names outside public DNS (`.lan`, `.internal` and the
like) only the TXT record counts for a client; otherwise the administrator sets
the domain up for them.

## Mailboxes

### Creating a mailbox

1. In the domain's detail choose **New mailbox**.
2. Enter the address, **Password** and **Size (MB)**. If you leave the password
   empty, the panel generates one and shows it only once.
3. If the domain's MX does not point to the mail server or SPF does not allow
   this server, the panel warns you. You then create the mailbox by confirming
   **Create anyway: I will set DNS (or I am migrating mail and will switch MX after the copy)**.

The confirmation exists for migrating mail from elsewhere: you create the
mailboxes in advance and switch the MX once the messages have been copied.

The panel sends the password to the server only as a hash (SHA512-CRYPT). It is
not stored in readable form anywhere.

For clients, the number of mailboxes and their total size are limited by the
package, see [Clients and packages](/en/clients/overview).

### Mailbox actions

| Action | What it does |
|---|---|
| **Webmail** | Opens the domain's webmail already signed in as the mailbox (a one-time link from the panel, no password) |
| **Profile for iPhone and Mac** | Downloads a `.mobileconfig` file that sets up the account in the Mail app. The device asks for the password |
| **Password** | Sets a new password for the mailbox |
| **Size and status** | The quota and **Sign-in allowed (mail always arrives)**. A blocked mailbox cannot sign in and its open sessions end, but mail keeps arriving |
| **Redirects** | Forwards incoming mail to another mailbox or any address |
| **Automatic reply** | Subject, text and **To one sender at most once per (days)** |
| **External mailbox** | Downloading mail from another provider, see [External mailbox](#external-mailbox) |
| **Delete mailbox** | Deletes the mailbox and all messages in it |

### Redirects

In **Redirects** enter the addresses in **Forward to**. The
**Keep a copy in the mailbox** option:

- **Yes:** the message is forwarded and also stays in the mailbox.
- **No:** messages are only forwarded, the mailbox stays empty and its
  automatic reply does not run either.

The automatic reply works alongside the filters the mailbox sets up in
webmail.

## Aliases and forwarding

An alias delivers mail to another address, even outside the server.

1. In the domain's detail choose **New alias / forwarding**.
2. Enter the alias address and one or more target addresses in
   **Deliver to (one address per line)**.
3. An empty alias address means **catch-all**: it takes everything that has no
   mailbox of its own.

A mailbox may also send as an alias that delivers to it.

::: tip
A catch-all attracts spam sent to random addresses. Switch it on only when you
really need it, and prefer specific aliases.
:::

If mail is forwarded outside the server, read
[Forwarding off the server (SRS)](#srs).

## Webmail

Each mail domain has its own webmail (Roundcube) at
`https://webmail.<domain>`. There is no shared webmail for all domains.

- Users sign in with the mailbox name only: on `webmail.example.com`, `info` is
  enough (= `info@example.com`). An address of another domain cannot sign in
  there.
- Webmail has filters (Sieve), an archive and a button to mark spam. Moving a
  message into the Junk folder (from webmail or any program) trains the spam
  filter; moving it out trains the opposite.

### Switching webmail on and off

Switch webmail on or off in the domain's detail with the
**Webmail and program settings** button, option
**Webmail on webmail.&lt;domain&gt;**. A new domain has it switched on.

Webmail needs a DNS record `webmail.<domain>`. The server obtains the
certificate by itself as soon as DNS points to it. No site can take the
`webmail.`, `autoconfig.` and `autodiscover.` addresses of a mail domain. If a
site already has one of them, that feature stays off.

### Changing the password in webmail

Users change their password themselves in webmail under
**Settings → Password**, entering the current password. The new password must
have at least 10 characters. Other sessions using the old password end. After
five failed attempts there is a 15-minute wait.

When webmail is opened from the panel, changing the password is not available
(the session does not know the mailbox password). If a password is forgotten,
the administrator or client sets a new one in the panel with the mailbox's
**Password** action.

## Mail program settings {#mail-programs}

| Service | Server | Port | Encryption |
|---|---|---|---|
| IMAP | `<mail server>` | 993 | SSL/TLS |
| POP3 | `<mail server>` | 995 | SSL/TLS |
| SMTP (outgoing) | `<mail server>` | 465 | SSL/TLS |
| SMTP (outgoing) | `<mail server>` | 587 | STARTTLS |
| Filters (ManageSieve) | `<mail server>` | 4190 | STARTTLS |

- The **user name** is the full email address and the **password** is the
  mailbox password. The outgoing server requires authentication.
- The **mail server** is the panel's domain, unless the administrator chose a
  different name during installation. Its certificate is the same as the
  panel's and is renewed with it.
- Thunderbird and Outlook find the settings by themselves through
  `autoconfig.<domain>` and `autodiscover.<domain>`. Switch this on in the
  domain's detail with the **Webmail and program settings** button, option
  **Automatic setup of mail programs**.
- Set up iPhone and Mac with the downloaded profile
  (**Profile for iPhone and Mac**).

Failed logins are watched by fail2ban, see [Security](/en/server/security).

## External mailbox {#external-mailbox}

When a provider gives a mailbox little space (say 1 GB), mail can keep arriving
there while this server downloads it. Users then read their mail from this
server, and space is limited only by the mailbox size here (up to 1 TB) and the
disk.

1. Create a mailbox here with the same address and enough space. **Leave the
   domain's MX with the provider** and confirm the DNS warning
   (**Create anyway…**).
2. On the mailbox choose **⋯ → External mailbox**.
3. Switch on **Download mail from an external mailbox** and fill in:

   | Field | Value |
   |---|---|
   | **Protocol** | IMAP (recommended) or POP3 |
   | **Server to download from** | The provider's IMAP or POP3 server |
   | **Port** | The standard 993 (IMAP) or 995 (POP3) |
   | **Login at the provider** | Usually the full email address |
   | **Password of the account at the provider** | The password (or app password) at the provider |
   | **Remove at the provider after (days)** | How many days downloaded mail stays at the provider as a safety net. Default 7; 0 = remove right after downloading |

4. Optionally switch on **Send through the provider's SMTP** and enter the
   **Provider's SMTP server (outgoing mail)** (587 STARTTLS or 465 TLS) and the
   login.
5. Choose **Test the connection**. It checks the login to both services without
   saving.
6. Save. The first download runs immediately, then **every 2 minutes**.

How downloading works:

- The connection is always encrypted and the provider's certificate is
  verified.
- The provider's server must be on the internet (not this server or the local
  network) and use a standard port. Only the administrator can set a different
  port or a server on the local network.
- Downloaded mail is delivered like any other: the quota, the domain's sender
  lists, sorting spam into Junk and the automatic reply all apply.
- Only the Inbox is downloaded from an IMAP server. Messages already downloaded
  are not downloaded again.
- In the mailbox table each external mailbox shows when it last downloaded and
  when the last mail arrived, or what went wrong (for example a changed
  password at the provider).

Sending through the provider's SMTP:

- Only mail the mailbox sent after signing in from a program or webmail
  (port 587 or 465) goes out this way. Forwarded mail, or a message that merely
  claims to be from the mailbox, never uses the provider's login.
- Sent messages stay in the Sent folder here.
- The login must be allowed to send for this address at the provider (usually
  it is that address's own account).
- Without this option mail goes out directly from this server. This server
  must then be in the domain's SPF record too.

::: info
Passwords for the provider stay only on the server; the panel does not store
them. A saved password is used only for the same server, port and login. If you
change any of them, enter the password again.
:::

## Forwarding off the server (SRS) {#srs}

Forwarding to an outside address has one catch. Example: `info@example.com`
forwards to `peter@example.net`, and a message arrives from `jan@gmail.com`.
The server passes it on to `example.net`, still with the sender
`jan@gmail.com`. The receiving server looks up Gmail's SPF, does not find this
server there, and rejects the message or marks it as spam.

The server therefore rewrites the envelope sender of forwarded mail (SRS) to
`SRS0=…@<mail server>` and returns bounces sent to that address to the original
sender. The `From` header does not change; the recipient still sees
`jan@gmail.com`.

- Senders from this server's domains (sites, mail domains) are never
  rewritten.
- A redirect to a mailbox on this server is not affected by SRS; it is
  delivered directly.
- So even ordinary incoming mail may have a `Return-Path` in the form
  `SRS0=…`. The spam filter accounts for this.

For forwarded mail to pass SPF, the **mail server** also needs its own SPF
record, for example:

```txt
mail.example.net.  TXT  "v=spf1 a -all"
```

If the mail server's zone is in the panel, **Add recommended** in DNS adds it.
With external DNS the **Deliverability check** watches for it, and a redirect
or alias outside the server can be saved without it only after you confirm.

::: warning
If you use a relay (an SMTP provider), the provider decides whether forwarding
other people's mail is allowed. Many do not allow it and reject forwarded
messages.
:::

## DNS records {#dns}

A domain with mailboxes needs these records (`<mail server>` is usually the
panel's domain):

| Type | Name | Value | What for |
|---|---|---|---|
| MX | `<domain>` | `<mail server>` | Where the domain's mail is delivered |
| SRV | `_imaps._tcp.<domain>` | `<mail server>`, port 993 | Programs find IMAP by themselves |
| SRV | `_pop3s._tcp.<domain>` | `<mail server>`, port 995 | Programs find POP3 by themselves |
| SRV | `_submission._tcp.<domain>` | `<mail server>`, port 587 | Programs find SMTP by themselves |
| CNAME | `webmail.<domain>` | `<mail server>` | Webmail |
| CNAME | `autoconfig.<domain>` | `<mail server>` | Automatic setup (Thunderbird) |
| CNAME | `autodiscover.<domain>` | `<mail server>` | Automatic setup (Outlook) |
| TXT | `<domain>` | `v=spf1 …` | SPF, see [Sending from sites](/en/mail/sending#dns) |
| TXT | `wspanel._domainkey.<domain>` | `v=DKIM1; …` | The domain's DKIM key (created with the mail domain) |
| TXT | `_dmarc.<domain>` | `v=DMARC1; p=quarantine; rua=mailto:dmarc-reports@<domain>` | DMARC and its reports |

If this panel manages the zone, open **DNS**, the domain's zone, and choose
**Add recommended**. The panel adds all the records at once. With external DNS,
copy them from the domain's detail and verify the result with the
**Deliverability check**, see [Deliverability and spam](/en/mail/deliverability).

## Troubleshooting

| Symptom | What to check |
|---|---|
| Mail does not arrive in the mailbox | The domain's MX record and the **Mail DNS** column. Port 25 must be open from the internet |
| A program cannot sign in | The user name must be the full email address. The mailbox must not be blocked in **Size and status** |
| Webmail does not open | The `webmail.<domain>` DNS record and webmail switched on in **Webmail and program settings** |
| Forwarded mail lands in the recipient's spam | The mail server's SPF record (`v=spf1 a -all`) |
| An external mailbox reports an error | The password at the provider (Gmail and Microsoft often need an app password); **Test the connection** |

## Related

- [Email overview](/en/mail/overview)
- [Deliverability and spam](/en/mail/deliverability)
- [DNS](/en/network/dns)
- [Clients and packages](/en/clients/overview)

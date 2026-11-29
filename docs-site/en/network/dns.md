---
description: DNS in WSPanel – choosing between a DNS server on your own server (PowerDNS) and Cloudflare, adding a zone, delegation at the registrar, editing records, secondary DNS, DNSSEC and checks.
---

# DNS

WSPanel can manage DNS zones directly **on this server** (PowerDNS) or **in
Cloudflare**. Once you add a zone to the panel, the panel writes the records
for sites and email into it itself. You do not have to keep the zone in the
panel, though: if it stays at your registrar, the panel at least shows which
records to set and checks them.

DNS zones are under **Network → DNS**.

## Which option suits you

| | This server (PowerDNS) | Cloudflare | Registrar only |
|---|---|---|---|
| You edit records | in the panel | in the panel (through the API) | at the registrar |
| The panel adds records for sites and email | yes | yes | no, it only shows them |
| What to set at the registrar | nameservers pointing to this server | Cloudflare's nameservers | nothing |
| If the server goes down | the domain stops answering in DNS too | DNS keeps running | DNS keeps running |

::: tip
If the domain is already in Cloudflare, connect it there. DNS then runs
independently of the server. A local DNS server suits you when you want
everything in one place; then consider [secondary DNS](#secondary-dns) as
well.
:::

### Turning on the DNS server on this server

::: info
The DNS server (PowerDNS) is an optional module. Turn it on at install time
with `--dns=powerdns`, or later under **Server → Modules → Install the DNS
server**. The installation runs in the background and opens port 53 (UDP and
TCP) in the firewall.
:::

The server answers only for the zones the panel manages and resolves nothing
else (it is not a recursive resolver). You can uninstall it under **Server →
Modules** once no zone is left on the server.

## Adding a zone

1. Open **Network → DNS** and choose **Add zone**.
2. Enter the **Domain**, for example `example.com`.
3. Choose **Where the zone is**:
   - **This server (PowerDNS)**: enter the **Nameservers**. The defaults are
     `ns1.<panel>` and `ns2.<panel>`, both pointing to this server.
   - **Cloudflare**: paste a **Cloudflare API token** (see below). The zone
     stays in Cloudflare and the panel edits it through the API.
4. Leave **Add the recommended records right away** on. The panel adds:
   - A/AAAA pointing to this server,
   - CAA for Let's Encrypt and ZeroSSL,
   - SPF and DMARC, and DKIM if the domain has a DKIM key.
5. Confirm.

### A token for Cloudflare

1. In Cloudflare, open **My Profile → API Tokens → Create Token**.
2. Choose the **Edit zone DNS** template.
3. Limit the token to that one zone (permissions Zone:Read and DNS:Edit).
4. Paste the token into the panel. The panel stores it encrypted.

## Delegation at the registrar

This applies to zones **on this server** only. For the world to ask your
server about the domain, set `ns1.<panel>` and `ns2.<panel>` (or the names you
entered when adding the zone) as the domain's nameservers at your registrar.
The zone's detail page shows exactly what to set (**At the registrar, set**).

If the nameservers are in the same domain as the zone (for example
`ns1.example.com` for `example.com`), the registrar will also ask for their IP
addresses, the so-called glue records. Enter the server's public IP address.

::: info
A nameserver change at the registrar usually takes effect within a few hours,
sometimes a day or two. Until then some resolvers still ask the old
nameservers.
:::

## Editing records

On the zone's detail page, the **Records** table lets you add (**Add
record**), change (**Edit**) and remove (**Delete**) records. Records are
managed in groups: all values of one name and type together, one value per
line.

**Name:** `@` or an empty field means the domain itself; otherwise for example
`www`, `mail` or `_dmarc`.

| Type | Example value |
|---|---|
| A | `203.0.113.10` |
| AAAA | `2001:db8::10` |
| CNAME | `example.com` (not allowed at the root of the domain) |
| MX | `10 mx1.mailprovider.com` |
| TXT | `v=spf1 ip4:203.0.113.10 ~all` (without quotes; long values are split automatically) |
| SRV | `10 5 5060 sip.example.com` |
| CAA | `0 issue "letsencrypt.org"` |
| NS | `ns1.example.net` |

**Add recommended** on the zone's detail page adds any recommended records
that are missing from the zone, at any time later.

### Records a site needs

The **DNS** tab on a site's detail page shows what the site needs in DNS:
A/AAAA for its domains, CAA, SPF, DMARC (and DKIM), and with email also MX,
SRV and the webmail records. For every record you see whether the zone has
it, is missing it, or has a different value.

- **Add the missing ones** writes what is missing into a zone the panel
  manages. A record with a different value is not overwritten, only shown.
- **Manage DNS in the panel** creates a zone if the site does not have one
  yet.
- **I manage DNS elsewhere (at the registrar)** shows a table laid out for
  registrars' forms (name, priority, value, status in public DNS).

See [Domains and HTTPS](/en/sites/domains-ssl) for more.

## Secondary DNS

When DNS runs only on this server, an outage of the server takes down the
sites and email of every domain with it. That is why a second, secondary DNS
server holding a copy of the zones (at another provider or on a second
machine) is a good idea.

1. Open **Network → DNS** and choose **Secondary DNS** (administrators only).
2. In **IP addresses of the secondary servers**, enter their addresses. Only
   these may download the zones (AXFR zone transfer), and they are notified on
   every change (NOTIFY).
3. In **Their names (NS)**, enter their names. New zones get them as
   nameservers next to `ns1.<panel>`.
4. On the secondary server, set this server as the primary (master) for those
   zones.

For zones created earlier, add the secondary servers' names to the zone's NS
records and at the registrar as well.

## DNSSEC

DNSSEC signs DNS answers so that nobody can forge them on the way. It applies
to zones on this server.

### Turning it on

1. On the zone's detail page, choose **DNSSEC**.
2. Turn on **Sign the zone (DNSSEC)** and save. The zone starts being signed.
3. The panel shows the **DS record for the registrar**. Enter it at the
   domain's registrar.

Resolvers start verifying the signatures only once the DS record is at the
registrar.

### Turning it off

::: warning
A domain with a DS record at the registrar but no signatures in the zone
stops working: resolvers reject it as forged. Turn DNSSEC off in this order.
:::

1. Remove the DS record at the registrar.
2. Wait until its TTL has passed (usually hours to a day).
3. In the **DNSSEC** window on the zone's detail page, tick **I removed the DS
   record at the registrar (and its TTL has passed)** and turn signing off.

## Checks

On the zone's detail page, choose **DNS check**. The panel verifies through
public DNS that:

- the A record points to this server,
- the nameservers are delegated (for zones on this server),
- SPF and DMARC exist.

Changes spread according to the records' TTL, usually minutes to hours.

### Checks before a feature is switched on

Features that do not work without DNS look at public DNS before you switch
them on:

| Feature | What DNS must have |
|---|---|
| a new extra or redirected domain of a site | points to the server (for the certificate) |
| switching HTTPS to Let's Encrypt | the site's domain and its extra domains point to the server |
| webmail and automatic mail client set-up | `webmail.`, `autoconfig.`, `autodiscover.` point to the server |
| forwarding a mailbox or an alias outside the server | the mail server's SPF |

If something is missing, the window tells you. You can still save after
ticking **Switch on anyway**: you often set DNS right afterwards. Internal
network domains (`.local`, `.test`, `.lan`…) and a server without a public IP
address set are not checked.

## Removing a zone

On the zone's detail page, choose **Remove zone**. The zone disappears from the
panel. For a zone on this server, you can also tick **Delete the zone from the
DNS server too**.

::: danger
Deleting the zone from the DNS server stops the domain working if its
nameservers point to this server. Move the delegation elsewhere first.
:::

## Troubleshooting

**The check says the nameservers are not delegated.** The change at the
registrar has not spread yet, or glue records are missing. Check the settings
at the registrar and wait a few hours.

**Cloudflare refuses changes.** The token lacks the required permissions or is
limited to a different zone. Create a new token from the **Edit zone DNS**
template.

**The domain stopped working after DNSSEC was turned off.** The DS record is
still at the registrar. Remove it, or turn signing back on.

## Related

- [Domains and HTTPS](/en/sites/domains-ssl)
- [Certificates](/en/network/certificates)
- [Deliverability and spam](/en/mail/deliverability)
- [Windows DNS](/en/high-availability/windows-dns)

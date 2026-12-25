---
description: HTTPS certificates in WSPanel – Let's Encrypt and its automatic renewal, the internal certificate authority for internal networks and installing its root certificate, your own certificates, and troubleshooting issuance.
---

# Certificates

Every site in WSPanel is served over HTTPS only. The panel issues and renews
certificates itself: from Let's Encrypt for public domains, and from the
server's own certificate authority for internal networks. All certificates are
listed under **Network → SSL**.

## Where a certificate comes from

| Type | For | What you need |
|---|---|---|
| **Let's Encrypt** | public domains | the domain points to the server and ports 80 and 443 are reachable from the internet; free, renews itself |
| **Internal certificate authority** | internal networks, intranets, tests (`intranet.company.lan`) | the devices that open the site install the server's root certificate once |
| **Own certificate** | a company CA, a purchased certificate | you paste the certificate and private key; you take care of renewal |

You choose the certificate type per site: the site's detail page →
**Settings → Domains and HTTPS → HTTPS** (the **HTTPS / certificate** window,
option **Where the certificate comes from**). A site with an internal network
domain (`.lan`, `.local`, `.internal`, `.test`…) gets an internal certificate
automatically, because Let's Encrypt cannot issue certificates for such
domains.

The step-by-step procedure for a site is in
[Domains and HTTPS](/en/sites/domains-ssl).

## The certificate list

The **Network → SSL** page (administrators only) shows the certificate of
every domain on the server:

| Column | Meaning |
|---|---|
| **Domain** | the site's domain, its extra domains and the panel |
| **Status** | **valid**, **expires soon**, **expired** or **missing**; hover over it to see the last issuance error |
| **Type** | Let's Encrypt, **internal CA** or **own certificate**, and who issued it |
| **Valid until** | the expiry date |

**Check status** loads the current state of all certificates straight away,
without waiting for the regular check.

### Renewal

Certificates from Let's Encrypt and from the internal CA renew automatically,
roughly when a third of their lifetime is left. You do not need to do
anything.

The status **expires soon** means:

- for **Let's Encrypt and the internal CA**, that automatic renewal has been
  failing for a while (less than a fifth of the lifetime is left). Find the
  cause, see [Troubleshooting](#troubleshooting),
- for an **own certificate**, that fewer than 14 days are left. Upload a new
  one.

Certificate problems (expired, missing, expires soon) appear on the
**Overview** and are sent as [notifications](/en/server/notifications).

## The internal certificate authority

The internal certificate authority (CA) is this server's own authority. It is
useful wherever Let's Encrypt cannot be used:

- sites on the internal network only (an intranet, `*.company.lan`),
- a panel reachable only from the internal network or by IP address and port,
  for example `https://10.0.0.5:8443`,
- test and development installs.

The installation option `--local-certs` gives the internal certificate to the
panel only. The panel can be at `panel.company.local`, for example, while sites
on public domains have certificates from Let's Encrypt.

::: info Servers installed with `--local-certs` in version 1.29.2 or older
All sites had an internal certificate there, even when their setting said
Let's Encrypt. They keep it after the upgrade, and the setting shows it. Switch
sites on public domains to Let's Encrypt in their HTTPS settings.
:::

The authority is created with the first site that uses an internal
certificate. It issues and renews certificates by itself.

At first, browsers do not know the internal CA and mark the site as untrusted.
You fix that by installing the **root certificate** once on every device that
should use the sites.

### Downloading the root certificate

1. Open **Network → SSL**.
2. Choose **Root certificate (internal CA)**.
3. The window shows the authority's name, the **Valid until** date and the
   **SHA-256 fingerprint**.
4. Choose **Download wspanel-root-ca.crt**.

::: warning
After downloading, check that the file's fingerprint matches the one in the
panel. Install the root certificate only on devices that should use the
sites: such a device then trusts everything this authority issues.
:::

You can get the file's fingerprint like this:

```sh
openssl x509 -in wspanel-root-ca.crt -noout -fingerprint -sha256
```

### Installing the root certificate

::: details Windows
1. Double-click `wspanel-root-ca.crt`.
2. Choose **Install Certificate**.
3. Select **Local Machine** as the store location.
4. Choose **Place all certificates in the following store** and select
   **Trusted Root Certification Authorities**.
5. Finish the wizard.

On a company network, distribute the certificate through Group Policy (GPO).
:::

::: details macOS
1. Open `wspanel-root-ca.crt`. Keychain Access opens.
2. Add the certificate to the **System** keychain.
3. Double-click the certificate, expand **Trust** and set "When using this
   certificate" to **Always Trust**.
4. Close the window and confirm with your password.
:::

::: details Linux (Debian, Ubuntu)
```sh
sudo cp wspanel-root-ca.crt /usr/local/share/ca-certificates/
sudo update-ca-certificates
```

Firefox has its own certificate store: **Settings → Privacy & Security →
Certificates → View Certificates → Authorities → Import**.
:::

::: details iPhone and iPad
1. Open the file (for example from an email or in Safari).
2. Open **Settings → Profile Downloaded → Install**.
3. Then go to **General → About → Certificate Trust Settings** and turn on
   trust for the WSPanel certificate.
:::

::: details Android
1. Copy the file to the phone.
2. Open **Settings → Security → Encryption & credentials → Install a
   certificate → CA certificate** and select the file.

The exact menu names vary by phone manufacturer.
:::

On a company network you can distribute the certificate to computers and
phones centrally through GPO or MDM.

## Own certificate

For a company CA or a purchased certificate, choose **Own certificate** in the
site's **HTTPS / certificate** window and paste:

- **Certificate (PEM, intermediates included)**: the domain's certificate
  followed by the intermediate certificates,
- **Private key (PEM, without a password)**.

The panel checks that the certificate and key belong together, that the
certificate is valid and that it covers the site's domain. The private key
stays on the server only and is never written to the audit log.

An own certificate does not renew itself. The panel warns you 14 days before
it expires; then upload a new one the same way.

## Troubleshooting

When a Let's Encrypt certificate is not being issued, choose **Why is it not
issued?** next to the domain under **Network → SSL**. The panel checks where
the domain points in public DNS and whether port 443 is open.

**The domain does not point to the server.** Let's Encrypt verifies that you
control the domain by connecting to the address in DNS. Set the A record (and
AAAA, if used) to the server's public IP address, see [DNS](/en/network/dns).
Watch out for AAAA: if it exists and points elsewhere, or the server has no
IPv6, validation fails. DNS changes spread according to the TTL, usually
minutes to hours.

**Port 80 or 443 is closed.** Validation comes from the internet on ports 80
and 443. The server's firewall has them open since installation; check your
hosting provider's firewall or the port forwarding on your router.

::: info
Behind NAT or a CDN (for example with the Cloudflare proxy) the public address
differs from the server's own, and the check may report a mismatch even when
everything is fine. Set the server's public address under **Server → System →
Public address**.
:::

**A CAA record does not allow Let's Encrypt.** If the domain has a CAA record,
it must allow `letsencrypt.org` (the panel's recommended records add CAA for
both Let's Encrypt and ZeroSSL).

**Too many attempts (rate limit).** Let's Encrypt limits both the number of
certificates issued and the number of failed validations. After a series of
failures it pauses issuance for a while. Fix the cause (DNS, ports) and wait;
the panel tries again by itself.

**An internal network domain.** Let's Encrypt does not issue certificates for
`.lan`, `.local`, `.test` and similar domains. Use the internal certificate
authority.

**The browser reports an untrusted certificate on a site with the internal
CA.** The root certificate is not installed on the device, or (in Firefox) not
in Firefox's own store. See [Installing the root
certificate](#installing-the-root-certificate).

For details about issuance, look at **Server → Logs** (proxy and certificate
entries).

## Related

- [Domains and HTTPS](/en/sites/domains-ssl)
- [DNS](/en/network/dns)
- [Security](/en/server/security)
- [Notifications](/en/server/notifications)

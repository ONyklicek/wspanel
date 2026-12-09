---
description: Additional site domains, redirected domains and paths, password and IP protection, one site on several domains, and the site's HTTPS certificate in WSPanel.
---

# Domains and HTTPS

Every site has one main domain and can also answer on other domains, redirect
old addresses and use its own certificate. All of this is handled by the
proxy before the request reaches the app, so it works the same for PHP,
FrankenPHP, Node and Python sites.

You will find the overview on the site detail under **Settings → Domains and
HTTPS**. The **Domains and access** button opens the editor for domains,
redirects and protection; the **HTTPS** button opens the certificate choice.

## More domains of the site

The site also answers on other domains with the same content, for example
`example.co.uk` next to `example.com`.

1. Open **Settings → Domains and HTTPS → Domains and access**.
2. Add the domains under **More domains of the site**, one at a time.
3. Save. New domains get a certificate within moments.

- Each additional domain must point to the server. If its zone is managed by
  the panel, the A/AAAA record is written automatically.
- Each domain gets its own certificate.
- The panel refuses a domain that another site or another client already
  uses.
- For clients, the package limits the number of additional domains
  ([Clients and packages](/en/clients/overview)).

## Redirected domains

For `www.example.com`, an old domain or a typo domain, use **Redirected
domains**. They answer with a permanent redirect (308) to the main domain,
keeping the path and parameters: `https://www.example.com/contact?x=1` leads
to `https://example.com/contact?x=1`.

A redirected domain must also point to the server so that a certificate can
be issued for it.

## Path redirects

In the same dialog, under **Redirect rules**, use **Add redirect**:

| Field | Example | Note |
|---|---|---|
| **From the path** | `/old-page`, `/blog/*` | starts with a slash; `/blog/*` redirects a whole section |
| **To** | `/new-page`, `https://another-site.com/` | a path on this site or a full address |
| **Type** | 301, 302, 307, 308 | 301 and 308 are permanent, 302 and 307 temporary; 307 and 308 keep the method (a POST stays a POST) |

More complex rewrites (by header or regular expression) go into **Web server
rules** ([More site tools](/en/sites/tools)).

## Password and IP protection, headers

The **Domains and access** dialog also holds:

- **Password:** for the whole site or only part of it (for example `/admin`),
  with a user name. The panel does not remember the password; the server keeps
  only its hash (bcrypt). Leave the field empty on later edits and the
  password stays.
- **Allowed IP addresses:** only these addresses or networks (one per line)
  can open the site or the chosen path (for example `/wp-admin`). Everyone
  else gets 403. Empty means anyone.
- **Headers:** HSTS, a set of security headers (nosniff, SAMEORIGIN,
  Referrer-Policy, Permissions-Policy) and custom headers, such as
  `X-Robots-Tag: noindex` for a test site.

::: warning
HSTS tells browsers to open the site over HTTPS only, for a year. Switch it on
once HTTPS works reliably on all of the site's domains.
:::

The server checks the configuration before applying it. An invalid one is not
used and the previous state stays in force.

## Compression {#compression}

The proxy in front of the application compresses text answers (HTML, CSS,
JavaScript, JSON, SVG, fonts) with **zstd** or **gzip**, whichever the browser
supports. You set it in **Settings → Compression**:

- **Compression on the fly:** *default* suits most sites. *Fast* puts less
  load on the CPU (a busy server, large API answers). *Stronger* makes
  transfers a few percent smaller. *Off* is for applications that compress
  their own answers.
- **Precompress static files at deploy** (classic sites only): at each
  deploy, text files in `public/` larger than 1 kB get a `.br` copy (Brotli
  at its best level) and a `.gz` copy. The server sends them as they are, so
  visitors get Brotli and no request costs compression time. The panel never
  overwrites `.br` and `.gz` files that the build made itself (Vite and
  others). When you switch precompression off, the panel removes only its own
  copies.

::: warning Editing files by hand
The copies are made at deploy. If you edit a file over SFTP, the server keeps
sending the old copy. Click **Precompress again** afterwards: stale copies are
made again and copies of deleted files go away.
:::

**Measure** fetches the home page and the first stylesheet and script it
loads through the proxy, once without compression and once as a browser
would. It shows the format used and how much was saved. The site overview
shows the same under **Performance and debugging**.

## One site on several domains (Laravel `Route::domain`) {#one-site-on-several-domains}

The site's additional domains (not redirected ones) are served by the same
app, which can see which domain a request came in on. One Laravel app can
therefore serve several sites. For example, the site `aaa.example.cc` with the
additional domain `bbb.example.cc`:

```php
Route::domain('aaa.example.cc')->group(base_path('routes/aaa.php'));
Route::domain('bbb.example.cc')->group(base_path('routes/bbb.php'));
```

What applies:

- The app receives the original `Host` header (`request()->getHost()`), knows
  the request is HTTPS (`request()->isSecure()` is `true`) and sees the
  visitor's real IP (`request()->ip()`). There is no need to configure
  `TrustProxies`. The proxy drops `X-Forwarded-*` headers sent by visitors, so
  they cannot be spoofed.
- `url()` and links to ordinary routes are built on the domain the visitor
  came in on. `route()` for a route with `Route::domain()` builds an address on
  that route's domain (so `aaa` can link to `bbb`).
- One domain's routes do not answer on the other (404).
- There is only one `APP_URL` (the main domain). It is used where there is no
  request: in queues, the scheduler and emails sent from the console.
- Sign-in (the session cookie) applies to each domain separately. To share it
  across all subdomains of one domain, set `SESSION_DOMAIN=.example.cc` under
  **Environment** (for an SPA with Sanctum, also `SANCTUM_STATEFUL_DOMAINS`).
- This works in Classic and Worker (FrankenPHP/Octane) mode, and equally for
  Node and Python sites.

## The site's HTTPS certificate

Every site runs over HTTPS only. You choose the certificate when creating the
site and change it under **Settings → Domains and HTTPS → HTTPS**.

| Option | For | What it needs |
|---|---|---|
| **Let's Encrypt** | public domains | the domain points to the server and ports 80 and 443 are reachable from the internet; issued and renewed automatically, free |
| **Internal certificate authority** | internal networks, intranets, tests (`intranet.company.lan`) | the computers that open the site install the server's root certificate once |
| **Own certificate** | a company CA, a purchased certificate | you paste the certificate (PEM, with intermediates) and a private key without a password |

### Your own certificate

1. Choose **Own certificate**.
2. Paste the **Certificate (PEM, intermediates included)** and the **Private
   key (PEM, without a password)**.
3. Save. The panel checks that the key belongs to the certificate and that the
   certificate is valid for the site's domains.

The private key stays on the server only and is never written to the audit
log. Your own certificate is not renewed automatically: the panel warns you
14 days before it expires, and you upload the new one the same way.

### The internal certificate authority

Download the root certificate under **Network → SSL**. Install it on your
computers once, and they will trust every site with an internal certificate.
The steps for Windows, macOS, Linux and Firefox are on
[Certificates](/en/network/certificates).

::: tip
When you switch from an internal or own certificate to Let's Encrypt, the
panel checks that the site's domains point to the server in public DNS. Fix
DNS before switching the certificate.
:::

## Troubleshooting

- **The Let's Encrypt certificate is not issued:** the domain does not point
  to the server, or port 80/443 is not reachable from the internet (firewall,
  NAT). Check the site's **DNS** tab: for addresses it shows where they point
  in public DNS.
- **The browser reports an untrusted certificate on an internal domain:** the
  computer is missing the server's root certificate
  ([Certificates](/en/network/certificates)).
- **An additional domain cannot be added:** another site already uses it, or
  the package limit has been reached.

## Related

- [Certificates](/en/network/certificates)
- [DNS](/en/network/dns)
- [Creating a site](/en/sites/create)
- [Environment variables](/en/sites/environment)

---
description: Staging in WSPanel – a copy of a site on staging.<domain> for safe testing, and deploying the tested version to production.
---

# Staging

Staging is a copy of a site at `staging.<domain>` where you try out a new version, an update or a data change without putting production at risk. When everything is fine, deploy staging to production in one step.

## Before you start

Staging needs a DNS record for `staging.<domain>` pointing to the server. If the panel manages your DNS, add the record in [DNS](/en/network/dns); otherwise create it with your DNS provider.

## Creating staging

1. Open the site and go to **Settings → Staging and migration**.
2. Choose **Create staging** and confirm.

Creation runs in the background. Staging appears in the site list as a separate site, and its overview says which site it belongs to.

## What staging contains

| Part | How it is copied |
|---|---|
| the app | the current version, deployed like an ordinary deploy |
| shared files | uploaded files and `storage`, **without `.env`**; staging has its own settings |
| databases | a copy of each of the site's databases named `stg_<name>`; the access details are in staging's `.env` |
| mail | **always caught in Mailpit**, so a test never writes to real customers |
| search engines | the `X-Robots-Tag: noindex` header, so staging is not indexed |

::: tip
Give staging a password in **Settings → Domains and access** so no outsider can see it. See [Domains and HTTPS](/en/sites/domains-ssl).
:::

Read the mail staging sends in Mailpit; see [Sending from sites](/en/mail/sending).

## Deploying staging to production

1. Open the **staging** site and go to **Settings → Staging and migration**.
2. Choose **Deploy staging to production**.
3. Choose what to deploy:
   - **Files (the current version of the app)**: deployed like an ordinary deploy,
   - **Databases (overwrites production data)**: only if you tick it.
4. Confirm.

What happens:

1. Production is backed up first, files and databases. The backup then appears on the production site's **Backups** tab.
2. The files are deployed like an ordinary deploy. When the new version does not answer, the previous one comes back.
3. If you ticked the databases, the production databases are overwritten with the staging ones.

::: warning
Deploying the databases overwrites production data: orders, sign-ups and everything else created on production since staging was made disappear. If production has been taking data in the meantime, deploy only the files and change the schema with migrations.
:::

If the deployment fails or the result is not right, restore production from the backup taken before the deployment; see [Backups and restore](/en/sites/backups#restoring).

## Troubleshooting

### Staging has no certificate

The certificate is issued once the `staging.<domain>` DNS record points to the server. Check the record and wait a moment; see [Certificates](/en/network/certificates).

### The Create staging button is missing

The site already has staging; each site can have only one. You can create a new one after deleting the current one.

## Related

- [How deployment works](/en/deploy/overview)
- [Backups and restore](/en/sites/backups)
- [Domains and HTTPS](/en/sites/domains-ssl)
- [Sending from sites](/en/mail/sending)

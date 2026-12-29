---
description: Linking a GitHub repository with one click – the GitHub App or a personal token, permissions, a panel on the local network, deployments in GitHub and troubleshooting.
---

# Connecting GitHub

Connect your GitHub account, choose a repository and a branch from a list at
the site, and the panel sets up everything else itself through the GitHub API.
You copy nothing by hand (deploy key, webhook address, secret), and you see
the result of every deploy right in GitHub.

| What the panel does | Where you see it in GitHub |
|---|---|
| adds the site's read-only **deploy key** | Settings → Deploy keys → “WSPanel *domain*” |
| points the site's deploys at the repository and branch | – |
| creates a **webhook** for pushes, signed with a secret | Settings → Webhooks |
| or, instead of a webhook, checks the repository every minute | – |
| on request, stores the **CI token** as the `WSPANEL_TOKEN` secret | Settings → Secrets and variables → Actions |
| reports every deploy as a **Deployment** with its state and links | the repository page → Deployments |

Using GitLab, Bitbucket or your own Git server? Follow
[Deploying from Git](/en/deploy/git).

## Before you start

- You have a GitHub account with the **Admin** role on the repository you want
  to deploy. Only a repository's administrators may add deploy keys and
  webhooks.
- The site exists in the panel.

## Guide: the first deploy from GitHub

The screenshots show the panel in Czech; the buttons are in the same places in
English.

### Step 1: Connect GitHub

In the panel, open the account menu (top right) → **Integrations**. On the
GitHub card, click **Connect GitHub**.

![The GitHub card on the Integrations page before connecting](/img/github-1-propojit.png)

You can just as well start at the site: **Deploy** → the **GitHub** button.
After connecting you come back to where you started.

### Step 2: First time only – create the panel's app

When the very first user (the panel's administrator) connects the panel to
GitHub, GitHub first shows a **Create GitHub App for …** page with the panel's
app filled in.

1. Keep the **GitHub App name** or change it. It must be unique across all of
   GitHub.
2. Fill in nothing else; the panel has prepared the permissions and addresses.
3. Click the green **Create GitHub App for …**.

GitHub hands the app's keys to the panel and goes straight on to step 3. The
panel stores the keys encrypted. Nobody has to do this step again.

::: details App for an organisation and an existing app
- **App for an organisation:** when the app should belong to an organisation
  rather than your account. Any of the organisation's owners can then manage
  it.
- **I already have an app on GitHub:** when the app exists already (handing
  over its keys failed, or you created it by hand). On GitHub open Settings →
  Developer settings → GitHub Apps → the app, copy the **App ID** and
  **Client ID**, generate a **Client secret** and a private key (`.pem`) and
  paste them into the panel. The panel checks them with GitHub.
- The app is **public** so that clients can install it on their own accounts
  too. It can do nothing beyond the permissions in the table below.
:::

A client who comes before the administrator sees “The panel administrator has
not set up connecting with a button yet. You can use a personal token.” They
can wait, or connect [with a token](#connecting-with-a-personal-token).

### Step 3: Install the app and choose repositories

GitHub shows **Install WSPanel …**:

1. Choose where to install the app: **your account**, or an **organisation**.
2. Choose **Only select repositories** and pick the repositories you want to
   deploy (or *All repositories*).
3. Click **Install** (for a new installation **Install & Authorize**).
4. If GitHub asks **Authorize WSPanel …**, confirm. This lets the panel verify
   that the installation is yours.

You come back to the panel. The card now lists the account with its number of
repositories:

![The GitHub card with a connected personal account and an organisation](/img/github-3-propojeno.png)

In an organisation you do not own, an owner has to approve the installation.
Until then the panel says “Nothing to connect”. After the approval, click
**Connect GitHub** again.

### Step 4: Link the site to a repository

Open the site → the **Deploy** tab → the **GitHub** button:

![The GitHub button on the Deploy page](/img/github-4-tlacitko.png)

In the **Link to GitHub** window choose:

| Field | What to choose |
|---|---|
| **GitHub account** | when you have more than one connected |
| **Repository** | only repositories you administer on GitHub that the panel may access are offered |
| **Branch** | loaded from the repository |
| **What to deploy** | **Every push to the branch**, or **A new release or tag** (deploys exactly that tag) |
| **How the panel learns about a change** | **Webhook (GitHub calls the panel)** is immediate; **The panel checks the repository every minute** works without access from the internet |
| **Store the CI token in the repository's secrets (WSPANEL_TOKEN)** | only if you will deploy a finished build from GitHub Actions, see [Releases and GitHub Actions](/en/deploy/ci) |

![The Link to GitHub window with a repository and a branch chosen](/img/github-5-repozitar.png)

Click **Link**. The panel adds the deploy key to the repository, points the
deploys at the repository and branch, and creates the webhook (or starts
watching the repository).

When any step fails (a missing permission, GitHub unavailable), the panel
removes whatever it already created in the repository and the site stays
unlinked. The other deploy settings (migrations, custom commands, number of
releases) do not change.

::: warning
**Store the CI token in the repository's secrets (WSPANEL_TOKEN)** creates a new
CI token. The site's previous token stops working.
:::

### Step 5: The first deploy

The button now shows the linked repository:

![The Deploy page with a linked repository](/img/github-6-napojeno.png)

1. Start the first deploy with **Deploy**, or push to the branch (or publish a
   release, if you chose release or tag).
2. Follow the progress in the **History** and the **Log** on the Deploy page.
3. In GitHub the deploy appears under **Deployments** (the repository's right
   column) with links to the site and to the log in the panel.

Set migrations, custom post-deploy commands and the maintenance page in
**Deploy → Settings**, see
[How deployment works](/en/deploy/overview#deploy-settings).

Link another site the same way (step 4). Add another account or organisation on
the **Integrations** page with **Add an account or organisation**.

## Connecting with a personal token

When you do not want or cannot use the GitHub App (GitHub Enterprise, apps not
allowed in your organisation), connect with a token: **Integrations → GitHub →
Use a personal token**.

On GitHub open Settings → Developer settings → **Fine-grained tokens** →
Generate new token:

- **Resource owner:** you, or the organisation the repositories belong to,
- **Repository access:** *Only select repositories*, and pick the repositories,
- **Repository permissions:** as in the permissions table below,
- **Expiration:** by your own rules.

The panel checks the token and stores it encrypted; it is never shown again.
When it expires the panel reports “GitHub rejected the token (expired or
revoked).” Paste a new one; linked sites stay linked.

A classic token (`ghp_…`) with the `repo` and `admin:repo_hook` scopes works
too, but it gives access to all of the account's repositories.

### App or token?

| | GitHub App | Personal token |
|---|---|---|
| Setup | one click, nothing to copy | you create and paste the token by hand |
| Validity | for each call the panel requests a token valid for an hour; nothing long-lived is stored | valid until it expires, then you need a new one |
| Access | only the repositories in the installation that you administer | the repositories chosen in the token |
| When to use | the recommended way | GitHub Enterprise, organisations that do not allow apps |

An account connected either way is seen and used only by the user who
connected it. A client has their own GitHub, the administrator theirs.

## Permissions

The app (and a token) needs these repository permissions:

| Permission | Level | Why |
|---|---|---|
| Administration | Read and write | adding and removing the deploy key |
| Webhooks | Read and write | creating and removing the webhook |
| Deployments | Read and write | reporting deploy states |
| Secrets | Read and write | storing `WSPANEL_TOKEN` (optional) |
| Contents | Read-only | listing branches |
| Metadata | Read-only | mandatory, listing repositories |

The panel offers only repositories you **administer** on GitHub. An
organisation member with read or write access gains no more rights through the
panel. **Manage access** at the account opens the installation's settings on
GitHub; after a change, click **Connect GitHub** again and the list refreshes.

## A panel on the local network, or a public one

The panel may be reachable only from the local network (or from a few
addresses) while the sites are public. The panel detects this and points the
webhooks accordingly:

| Panel | Site | Where GitHub sends the webhook |
|---|---|---|
| public | any | to the panel: `https://<panel>/hooks/deploy/<id>` |
| local network only, or limited to addresses | public domain | through the site's domain: `https://<domain>/.well-known/wspanel-deploy/<id>` |
| local network only | internal (`.local`, `.lan`, private IP) | nowhere: the panel checks the repository every minute |

Through the site's domain, the server lets **only this one path** through to
the panel, and only with this site's ID, even when the site is limited to IP
addresses or protected by a password. The panel verifies every delivery by its
signature and accepts it only once. The rest of the panel stays unreachable
from the internet.

Do not want webhooks from the internet at all? In **Security → Firewall →
Panel access**, switch off **Webhooks and the CI API reachable from anywhere
(deploys from GitHub keep working)**. The panel then offers only checking the
repository every minute.

These do not depend on whether the panel is reachable:

- **Connecting GitHub** goes through your browser. GitHub returns you to the
  panel address you have open, even one on the local network.
- The panel calls the GitHub API only outwards (`api.github.com`).
- The **log** link of a deploy in GitHub leads to the panel, so it opens only
  from the local network. The link to the site works from anywhere.

## Deployments in GitHub

Every deploy of the site (from the button, a webhook, a repository check, CI,
or staging → production) appears in GitHub within a minute as a
**Deployment** of the commit in the `production` environment:

- state *in progress* → *success*, or *failure* (the deploy failed or was
  rolled back),
- **View deployment** leads to the site, **log** to the Deploy page in the
  panel,
- GitHub marks older deployments as inactive.

Only deploys since linking are reported. A build uploaded from CI with a commit
the repository does not have (a local build, for example) is skipped.

## Disconnecting

- **A site:** the button with the repository's name → **Disconnect**. The panel
  removes its webhook and deploy key from the repository and switches off
  automatic deploys through the webhook. The deploy settings stay.
- **An account:** **Disconnect** on the **Integrations** page. The panel
  removes its webhooks and keys from all the account's linked repositories. It
  does not uninstall the app from the GitHub account, because other panel users
  may share the installation. The account's owner uninstalls it on GitHub
  (Settings → Applications).
- **The panel's app:** when you deleted it on GitHub or want to replace it,
  click **Forget the app** on the **Integrations** page (administrators only).
  Every account connected through it is disconnected. Then create a new one
  with **Connect GitHub** and link the sites again.

## Troubleshooting

| Message | What to do |
|---|---|
| GitHub rejected the token (expired or revoked). | Paste a new token: **Integrations → GitHub → Use a personal token**. |
| GitHub: Integration not found | The panel's app no longer exists on GitHub. Click **Forget the app** on the **Integrations** page and create a new one. |
| Invalid or expired return from GitHub. Try again. | The return from GitHub came from another session or a second time. Click **Connect GitHub** again. |
| Nothing to connect | An organisation owner has to approve the installation, the app is not installed on the account, or you administer no repository in the installation. |
| You are not an administrator of … on GitHub | You lack the Admin role on the repository, or the installation does not include it. After a change, click **Connect GitHub** again. |
| The repository is missing from the list | With the app: **Manage access** → add it to the installation. With a token: *Repository access*. The list refreshes after 5 minutes. |
| Could not finish the GitHub App (HTTP 503/504) | The app was created on GitHub, only GitHub did not hand over its keys. On the **Integrations** page click **Finish creating the app** (within an hour). Later, use **I already have an app on GitHub**. Do not create the app again. |
| Could not create the GitHub App | The app name is taken on GitHub, or the code expired. Change the name and try again. |
| The token has no access to the repository or lacks a permission | Add the repository to the token's *Repository access* and check the permissions table. |
| `key is already in use` | The site's key is already a deploy key in this or another repository. Remove it there (Settings → Deploy keys) and link again. |
| GitHub refused the webhook address: the panel is not reachable from the internet. | Choose **The panel checks the repository every minute**. The deploy runs within a minute of the push. |
| The webhook in GitHub reports delivery errors | The panel is not reachable from the internet. Link the site again with checking every minute. |
| The deploy does not show in GitHub | Wait a minute. A CI build with a commit the repository does not have is not reported. |

## Related

- [Deploying from Git](/en/deploy/git)
- [Releases and GitHub Actions](/en/deploy/ci)
- [How deployment works](/en/deploy/overview)
- [Security](/en/server/security)

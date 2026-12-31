#!/usr/bin/env bash
# WSPanel's upgrade started from the panel (Zabezpečení → Aktualizace).
#
#   panel-upgrade.sh <version>
#
# The agent starts it as its own systemd unit (wspanel-upgrade): the upgrade
# restarts the panel and the agent, and a unit of its own outlives both. It
# does what the documented command does, with the choices the server was
# installed with: through apt (wspanel-update) when WSPanel came that way,
# otherwise get.sh of that release, checked against the release's signed
# SHA256SUMS first. The rest (the bundle against SHA256SUMS, the snapshot for
# wspanel-rollback) is the installer's, as from the command line.
set -euo pipefail
version=${1:?version}
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || { echo "not a version: $version" >&2; exit 2; }

# Where the release comes from is root's (/etc/wspanel/release.conf, written
# by the installer), never the panel's .env: the panel user can write that,
# and a repository named there would be anyone's release, run as root. Only
# the token comes from .env; it can do no more than read the release from
# this repository.
conf=/etc/wspanel/release.conf
[[ -f $conf && ! -L $conf && "$(stat -c %u:%a "$conf")" =~ ^0:[0-7][0145][0145]$ ]] || {
  echo "$conf is missing or not root's own: upgrade once from the command line (get.sh)" >&2
  exit 2
}
conf_get() { sed -nE "s/^$1=\"?([^\"]*)\"?\$/\1/p" "$conf" | tail -1; }
env_get() { sed -nE "s/^$1=\"?([^\"]*)\"?\$/\1/p" /srv/panel/shared/.env 2>/dev/null | tail -1; }
method="$(conf_get PANEL_INSTALL_METHOD)"
repo="$(conf_get PANEL_RELEASE_REPO)"
token="$(env_get PANEL_RELEASE_TOKEN)"
export DEBIAN_FRONTEND=noninteractive

echo "WSPANEL-UPGRADE start $version (${method:-bundle})"
if [[ $method == apt ]] && command -v wspanel-update >/dev/null; then
  # The channel of the version asked for: a release candidate's, or stable
  # (from a release candidate to a release, too).
  channel=--stable
  [[ $version == *-* ]] && channel=--pre
  wspanel-update "$channel" --yes </dev/null
else
  [[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo "no release repository (PANEL_RELEASE_REPO)" >&2; exit 2; }
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' EXIT
  auth=()
  if [[ -n "$token" ]]; then
    [[ "$token" =~ ^[A-Za-z0-9_]+$ ]] || { echo "PANEL_RELEASE_TOKEN does not look like a GitHub token" >&2; exit 2; }
    (umask 077 && printf 'header = "Authorization: Bearer %s"\nheader = "Accept: application/octet-stream"\n' "$token" > "$tmp/auth.curlrc")
    auth=(-K "$tmp/auth.curlrc")
  fi
  # The release's get.sh, verified like the bundle it then fetches.
  for f in get.sh SHA256SUMS SHA256SUMS.asc; do
    if [[ -z "$token" ]]; then
      curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$tmp/$f" "https://github.com/$repo/releases/download/v$version/$f"
    else
      id="$(curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -K <(printf 'header = "Authorization: Bearer %s"\n' "$token") \
        "https://api.github.com/repos/$repo/releases/tags/v$version" | tr ',{}[]' '\n\n\n\n\n' \
        | awk -v want="$f" '/"id":/ { gsub(/[^0-9]/, "", $0); id = $0 } /"name":/ { if (index($0, "\"" want "\"")) { print id; exit } }')"
      [[ "$id" =~ ^[0-9]+$ ]] || { echo "$f is not in release v$version" >&2; exit 3; }
      curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors "${auth[@]}" -o "$tmp/$f" "https://api.github.com/repos/$repo/releases/assets/$id"
    fi
  done
  # Signed with the key this server already has: get.sh and the sums changed
  # together in the release do not pass.
  key=/usr/lib/wspanel/wspanel-archive-keyring.asc
  [[ -s $key ]] || key=/usr/share/keyrings/wspanel-archive-keyring.asc
  [[ -s $key ]] || { echo "the signing key is missing ($key): upgrade once from the command line (get.sh)" >&2; exit 3; }
  sed -e '1,/^[[:space:]]*$/d' -e '/^=/,$d' -e '/^-----/d' "$key" | base64 -d > "$tmp/wspanel.gpg" \
    || { echo "the signing key $key is damaged" >&2; exit 3; }
  if command -v sqv >/dev/null; then verify=sqv; else verify=gpgv; fi
  "$verify" --keyring "$tmp/wspanel.gpg" "$tmp/SHA256SUMS.asc" "$tmp/SHA256SUMS" >/dev/null 2>&1 \
    || { echo "SHA256SUMS of v$version is not signed by WSPanel's key" >&2; exit 3; }
  (cd "$tmp" && grep -E '  get\.sh$' SHA256SUMS | sha256sum -c --status) || { echo "get.sh does not match the release's SHA256SUMS" >&2; exit 3; }
  echo "get.sh of $version: signature and checksum OK"
  WSPANEL_VERSION="$version" WSPANEL_REPO="$repo" WSPANEL_TOKEN="$token" bash "$tmp/get.sh" --yes </dev/null
fi
echo "WSPANEL-UPGRADE done $version"

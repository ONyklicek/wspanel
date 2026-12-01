#!/usr/bin/env bash
# Meilisearch as an optional search engine (Server → Moduly): the official
# community build (MIT) from Meilisearch's GitHub releases, checked against
# the SHA-256 GitHub publishes for it. Installed for the binary only: every
# site that switches it on runs its own Meilisearch under its own user, with
# its own master key, data and memory limit (like Valkey).
#
#   meilisearch.sh install     (also: a newer release)
#   meilisearch.sh --remove    (the agent first checks that no site uses it)
set -euo pipefail
umask 022

BIN=/usr/local/bin/meilisearch

if [[ "${1:-}" == --remove ]]; then
  rm -f "$BIN"
  echo "meilisearch removed"
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: meilisearch.sh install | --remove" >&2; exit 2; }

case "$(uname -m)" in
  x86_64) asset=meilisearch-linux-amd64 ;;
  aarch64) asset=meilisearch-linux-aarch64 ;;
  *) echo "Meilisearch has no build for $(uname -m)" >&2; exit 1 ;;
esac
release=$(curl -fsSL --retry 5 --retry-delay 5 -H 'Accept: application/vnd.github+json' https://api.github.com/repos/meilisearch/meilisearch/releases/latest)
read -r tag url digest < <(printf '%s' "$release" | python3 -c '
import json, sys
d = json.load(sys.stdin)
a = next(a for a in d["assets"] if a["name"] == sys.argv[1])
print(d["tag_name"], a["browser_download_url"], (a.get("digest") or "").removeprefix("sha256:"))
' "$asset")
[[ "$url" == https://github.com/meilisearch/meilisearch/releases/download/* && ${#digest} == 64 ]] || { echo "no checked Meilisearch release found" >&2; exit 1; }
if [[ -x $BIN ]] && [[ "$("$BIN" --version 2>/dev/null)" == *"${tag#v}"* ]]; then
  echo "meilisearch $tag already installed"
  exit 0
fi
tmp=$(mktemp)
trap 'rm -f "$tmp"' EXIT
curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$tmp" "$url"
echo "$digest  $tmp" | sha256sum -c --status || { echo "the Meilisearch download does not match its SHA-256" >&2; exit 1; }
install -m 0755 "$tmp" "$BIN"
echo "meilisearch $tag installed"

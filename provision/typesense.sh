#!/usr/bin/env bash
# Typesense as an optional search engine (Server → Moduly): the official
# build (GPL-3.0) from dl.typesense.org. Typesense publishes no checksums
# beside its downloads, so the version and the SHA-256 of each archive are
# pinned here, as the installer pins Mailpit and fnm; a newer Typesense comes
# with a newer WSPanel. Installed for the binary only: every site that
# switches it on runs its own Typesense under its own user, with its own API
# key, data and memory limit (like Meilisearch).
#
#   typesense.sh install     (also: the version pinned here, over an older one)
#   typesense.sh --remove    (the agent first checks that no site uses it)
set -euo pipefail
umask 022

VERSION=30.2
declare -A SHA256=(
  [amd64]=cd791605e7c6cc7be457794f534cd4b9f9d361781adb10e40020efc22840ebc3
  [arm64]=a9b9d6e2927c863900306290e8532c17f66bdff34ef2ad043b24ed4ccec8a6bc
)
BIN=/usr/local/bin/typesense-server

if [[ "${1:-}" == --remove ]]; then
  rm -f "$BIN"
  echo "typesense removed"
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: typesense.sh install | --remove" >&2; exit 2; }

case "$(uname -m)" in
  x86_64) arch=amd64 ;;
  aarch64) arch=arm64 ;;
  *) echo "Typesense has no build for $(uname -m)" >&2; exit 1 ;;
esac
if [[ -x $BIN ]] && [[ "$("$BIN" --version 2>/dev/null)" == *"$VERSION"* ]]; then
  echo "typesense $VERSION already installed"
  exit 0
fi
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$tmp/ts.tgz" \
  "https://dl.typesense.org/releases/$VERSION/typesense-server-$VERSION-linux-$arch.tar.gz"
echo "${SHA256[$arch]}  $tmp/ts.tgz" | sha256sum -c --status || { echo "the Typesense download does not match its pinned SHA-256" >&2; exit 1; }
tar -xzf "$tmp/ts.tgz" -C "$tmp" typesense-server
install -m 0755 "$tmp/typesense-server" "$BIN"
echo "typesense $VERSION installed"

#!/usr/bin/env bash
# pgvector for PostgreSQL (Server → Moduly): Debian's package for every
# PostgreSQL version on the server (the shared server and the dedicated
# ones run the same binaries). A database gets the extension from the panel
# (Databáze → pgvector): it needs a superuser, which no site has.
#
#   pgvector.sh install
#   pgvector.sh --remove    (the agent first checks that no database uses it)
#
# Idempotent.
set -euo pipefail
umask 022
export DEBIAN_FRONTEND=noninteractive

versions=()
for d in /usr/lib/postgresql/*/bin/postgres; do
  [[ -x $d ]] || continue
  v=${d#/usr/lib/postgresql/}; versions+=("${v%%/*}")
done
((${#versions[@]})) || { echo "PostgreSQL is not installed" >&2; exit 1; }
pkgs=()
for v in "${versions[@]}"; do pkgs+=("postgresql-$v-pgvector"); done

if [[ "${1:-}" == --remove ]]; then
  mapfile -t installed < <(dpkg-query -W -f='${Package} ${Status}\n' "${pkgs[@]}" 2>/dev/null | awk '/ok installed/ {print $1}')
  ((${#installed[@]} == 0)) || apt-get purge -y -q -o DPkg::Lock::Timeout=900 "${installed[@]}" >/dev/null
  echo "pgvector removed"
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: pgvector.sh install | --remove" >&2; exit 2; }
apt-get install -y -q -o DPkg::Lock::Timeout=900 --no-install-recommends "${pkgs[@]}" >/dev/null
echo "pgvector installed for PostgreSQL ${versions[*]}"

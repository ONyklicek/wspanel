#!/usr/bin/env bash
# Redis 8 as an optional per-site key-value server beside Valkey (Server →
# Moduly), from Redis' own repository (packages.redis.io), never a
# repackaged copy. Installed for the binaries only: every site that picks
# Redis runs its own redis-server under its own user (like Valkey); the
# packaged shared server stays off.
#
#   redis.sh install
#   redis.sh key          (the current signing key, where Redis is set up)
#   redis.sh --remove     (the agent first checks that no site uses Redis)
#
# Idempotent.
set -euo pipefail
# Run by the agent (umask 077): the repository and the binaries are read by others.
umask 022
export DEBIAN_FRONTEND=noninteractive

KEY=/etc/apt/keyrings/redis-archive-keyring.asc
SOURCE=/etc/apt/sources.list.d/redis.sources
PIN=/etc/apt/preferences.d/wspanel-redis

if [[ "${1:-}" == --remove ]]; then
  mapfile -t pkgs < <(dpkg-query -W -f='${Package} ${Status}\n' redis redis-server redis-tools 2>/dev/null | awk '/ok installed/ {print $1}')
  ((${#pkgs[@]} == 0)) || apt-get purge -y -q -o DPkg::Lock::Timeout=900 "${pkgs[@]}" >/dev/null
  rm -f "$SOURCE" "$PIN" "$KEY"
  apt-get update -q >/dev/null || true
  echo "redis removed"
  exit 0
fi
# Redis' signing key, kept here instead of downloaded: what the server trusts
# is decided by this file, not by what the download server answers. Since
# 2026-12-16 the repository is signed by this one
# (7D18B3118601AE8E7164060C1DAFBC586C45B649, https://packages.redis.io/keys/deb);
# the one before it (54318FA4052D1E61A6B6F7BB5F4349D6BF53AA0C) leaked and is
# revoked, so a server that still has it gets it replaced.
write_key() {
  install -d -m 0755 /etc/apt/keyrings
  cat >"$KEY.tmp" <<'EOF'
-----BEGIN PGP PUBLIC KEY BLOCK-----

xv8AAAINBGsinBMBEADafoFjbxky4sC4o+EMaCwHpwqmkrbOX/QLF8Np5PfRByvr
rhuLFqXAOTSw26lkPeymWRhHRchSEQ5Lc4iNWQ5ocrdBOSFwzC/vEH82ywXLPeNx
yAIR0x3gHAy2PEpFVGBIxlcOXmG6E9btmT4e6NeF2n+DTRlmfbAV9E2UZipB1Sgz
V9kWBH8SyB4d06y8yjAgO6Zhdjq6dI8KsvnILUyJtavZv4kc0l5nfbSljFYTm9YT
C3SwCY3tQx6/SUVQ63HgXwm3WPf5NnJbChACmdIr4VU+cvZFa/5ZRBwYLmlONrjj
ma8wR66ZK/PtHzk2KLYy1HoQtI/zmXlc+MQVyLZbSSTsWJ8Ro/NffS461kadW0Ut
Oh8FwrbfBdjN46xo2cNcRnFTBahpu765VoNICVcbzbhjz80z1QaR4pj/aCtoXuYZ
soKqN8v39syEmpaDx6ysM0Sgn72C+g4EtuFdBvmkktPPb+s4neo4hpmnKJVY7Htk
T0kMuvAiWsFZh0K//qOeoWlzsm6Bfla0ZkI/5+E8eTymCQazBYgSrxRTapcu0Wd6
GQNWL89XQtS60L8vyvDS0qRSJyINgt7PoDStlXvBDz7TF0VXHVfykjMotXznB1ug
4TWpeJ4McuMVdgtdaA4+/e0CDbncq+aYGkt2HLmVhUejeTRM3jNNHIaeJmaeuwAR
AQABzf8AAAA+UmVkaXMgKERFQiBSZXBvc2l0b3J5IFNpZ25pbmcpIDxjb3JlLXBs
YXRmb3JtLXNjcnVtQHJlZGlzLmNvbT7C/wAAAkAEEwEKACoWIQR9GLMRhgGujnFk
Bgwdr7xYbEW2SQUCayKcFAIbAwMVCggCHgECGQEACgkQHa+8WGxFtkmXIg//fMlN
9BkaxVKr8LmM6AqiZUT16ZBt6pjWiNJl57wrf9fVmmhUaF0LJhFrw400yjx/tx6T
Kg90Dihh8OvDop3ZmPyW4QIlEu1b1UgUhfqc+ZSJsLPHbNHb0shAKIArl5r+Ea2e
Lo/8PieoNbjoSQu2nTEN33r/ek3rqLoDpD1G+nHgHFfhS6jTS3wxk9Z857mePohI
brV6saDMlzndCUl5KhqmDZ/a732+4ckWQUdD62/uSwNm0UUbjFUdafMJ3AAy4yah
l2t/9CvpzOAyzIHJYb9nL6nCYDDnEMRIMh4VzxDx5ziFb91IGj9oz/7A1ugOQijA
OGRehghxrwbEx7S594bzr4gCJfCrT88OTguNS0JtAQ0EjrnLXu7VCngFmV3XSloS
dtDZIv/Wfk24+B7QNrk0CCjK1xWOf0BcIgZdA3vJehJLT+lkJ+ZWpv58Zz+CZGT8
sldAnd33nHc7z+ZYiQ5P+apBF8Iolc2oudzDj2+KPlfURrrYdFUExa2ghKT7Fa7y
EimhgzO2cmLfOVTY+UR6EJCWikcZYYz+iOGZXJM4YCd5lUbS+v/w6duspOE45at9
VwcszHJ0z+G0kL/ZZDxm1NgJ3t+aHuU7g2g7S2Rds51ga0RnpLMn2ZINmUr9fVRm
3uxOIXLhSM465qZh1IbI4Zgx8pHsMYQ4olwhH6Y=
=msFL
-----END PGP PUBLIC KEY BLOCK-----
EOF
  if cmp -s "$KEY.tmp" "$KEY"; then rm -f "$KEY.tmp"; else mv -f "$KEY.tmp" "$KEY"; fi
}
if [[ "${1:-}" == key ]]; then
  [[ ! -f $SOURCE ]] || write_key
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: redis.sh install | key | --remove" >&2; exit 2; }

. /etc/os-release
SUITE=${VERSION_CODENAME:-trixie}
write_key
write_source() {
  cat >"$SOURCE" <<EOF
# Managed by WSPanel (redis.sh).
Types: deb
URIs: https://packages.redis.io/deb
Suites: $1
Components: main
Signed-By: $KEY
EOF
}
# Redis' packages win over Debian's own redis (an older 8.0 in Debian 13).
cat >"$PIN" <<'EOF'
# Managed by WSPanel (redis.sh): Redis from packages.redis.io.
Package: redis redis-server redis-tools
Pin: origin packages.redis.io
Pin-Priority: 1001
EOF
# Redis publishes per Debian release; for one it has nothing for yet, its
# Debian 12 (bookworm) build (the same libraries through the t64 successors).
write_source "$SUITE"
apt-get update -q >/dev/null || true
# (Read whole first: a grep -q that stops at the first match ends apt-cache
# with SIGPIPE, which pipefail takes for "not found".)
policy=$(apt-cache policy redis-server 2>/dev/null || true)
if [[ $policy != *packages.redis.io* && $SUITE != bookworm ]]; then
  echo "Redis has no packages for $SUITE yet: its Debian 12 (bookworm) build" >&2
  write_source bookworm
fi
for attempt in 1 2 3; do
  apt-get update -q >/dev/null && apt-get install -y -q --no-install-recommends -o DPkg::Lock::Timeout=900 redis-server redis-tools >/dev/null && break
  [[ $attempt == 3 ]] && { echo "installing redis-server failed" >&2; exit 1; }
  sleep 20
done
# Binaries only: each site runs its own server.
systemctl disable --now redis-server >/dev/null 2>&1 || true
systemctl mask redis-server >/dev/null 2>&1 || true
v=$(/usr/bin/redis-server --version | sed -n 's/.* v=\([0-9.]*\).*/\1/p')
case "$v" in 8.*|9.*) ;; *) echo "redis-server $v is not Redis 8 or newer" >&2; exit 1 ;; esac
echo "redis $v installed"

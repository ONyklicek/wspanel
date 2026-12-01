#!/usr/bin/env bash
# OpenSearch as an optional search server (Server → Moduly), from
# OpenSearch's own repository. One single-node server on 127.0.0.1 (a JVM is
# too heavy to run per site); every site that switches it on gets a user of
# its own whose role reaches only the indexes with its prefix (the security
# plugin). The administrator's password is generated here into the given file
# (root only) and never leaves the agent.
#
#   opensearch.sh install <admin password file> <heap MB>
#   opensearch.sh --remove     (the agent first checks that no site uses it)
set -euo pipefail
umask 022
export DEBIAN_FRONTEND=noninteractive

KEY=/etc/apt/keyrings/opensearch.asc
SOURCE=/etc/apt/sources.list.d/opensearch.sources

if [[ "${1:-}" == --remove ]]; then
  systemctl disable --now opensearch >/dev/null 2>&1 || true
  mapfile -t pkgs < <(dpkg-query -W -f='${Package} ${Status}\n' opensearch 2>/dev/null | awk '/ok installed/ {print $1}')
  ((${#pkgs[@]} == 0)) || apt-get purge -y -q -o DPkg::Lock::Timeout=900 "${pkgs[@]}" >/dev/null
  rm -rf "$SOURCE" "$KEY" /etc/systemd/system/opensearch.service.d/wspanel.conf /etc/sysctl.d/90-wspanel-opensearch.conf /var/lib/opensearch /etc/opensearch
  apt-get update -q >/dev/null || true
  echo "opensearch removed"
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: opensearch.sh install <admin password file> <heap MB> | --remove" >&2; exit 2; }
PW_FILE=${2:?admin password file}
HEAP=${3:?heap MB}
[[ "$HEAP" =~ ^[0-9]{3,5}$ ]] || { echo "heap: MB" >&2; exit 2; }

if [[ ! -s $KEY ]]; then
  install -d -m 0755 /etc/apt/keyrings
  curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$KEY.tmp" https://artifacts.opensearch.org/publickeys/opensearch-release.pgp
  grep -q "BEGIN PGP PUBLIC KEY BLOCK" "$KEY.tmp" || { echo "the OpenSearch key is not a PGP key" >&2; exit 1; }
  mv "$KEY.tmp" "$KEY"
fi
cat >"$SOURCE" <<EOF
# Managed by WSPanel (opensearch.sh).
Types: deb
URIs: https://artifacts.opensearch.org/releases/bundle/opensearch/3.x/apt
Suites: stable
Components: main
Signed-By: $KEY
EOF
# OpenSearch maps its indexes into memory.
echo "vm.max_map_count = 262144" >/etc/sysctl.d/90-wspanel-opensearch.conf
sysctl -q -w vm.max_map_count=262144 || true

if [[ ! -s $PW_FILE ]]; then
  # The security plugin wants upper, lower, digit and special characters.
  pw="$(head -c 24 /dev/urandom | base64 | tr -d '/+=' | head -c 24)Aa1!"
  install -m 0600 /dev/null "$PW_FILE"
  printf '%s' "$pw" >"$PW_FILE"
fi
pw=$(cat "$PW_FILE")
for attempt in 1 2 3; do
  apt-get update -q >/dev/null && OPENSEARCH_INITIAL_ADMIN_PASSWORD="$pw" apt-get install -y -q -o DPkg::Lock::Timeout=900 \
    -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold opensearch >/dev/null && break
  [[ $attempt == 3 ]] && { echo "installing opensearch failed" >&2; exit 1; }
  sleep 20
done

conf=/etc/opensearch/opensearch.yml
# This server only; one node; plain HTTP on the loopback (the security
# plugin still asks every request for a user and checks its role).
sed -i '/^# BEGIN WSPanel/,/^# END WSPanel/d; /^network.host:/d; /^http.port:/d; /^discovery.type:/d; /^plugins.security.ssl.http.enabled:/d' "$conf"
cat >>"$conf" <<'EOF'
# BEGIN WSPanel (opensearch.sh)
network.host: 127.0.0.1
http.port: 9200
discovery.type: single-node
plugins.security.ssl.http.enabled: false
action.destructive_requires_name: true
# END WSPanel
EOF
install -d -m 0755 /etc/opensearch/jvm.options.d
# A fixed heap, and the server's memory read the plain way: inside a container
# (LXC, Docker) Java looks for its limit in a cgroup path OpenSearch's own
# sandbox will not let it read, takes the total as 0 and the start fails.
printf -- '-Xms%sm\n-Xmx%sm\n-XX:-UseContainerSupport\n' "$HEAP" "$HEAP" >/etc/opensearch/jvm.options.d/wspanel.options
# Its own temporary directory: it unpacks native libraries there, and /tmp
# on this server is mounted noexec.
install -d -m 0750 -o opensearch -g opensearch /var/lib/opensearch/tmp
install -d -m 0755 /etc/systemd/system/opensearch.service.d
cat >/etc/systemd/system/opensearch.service.d/wspanel.conf <<'EOF2'
# Managed by WSPanel (opensearch.sh).
[Service]
Environment=OPENSEARCH_TMPDIR=/var/lib/opensearch/tmp
EOF2
# The performance analyzer agent: an extra JVM nobody here reads.
systemctl disable --now opensearch-performance-analyzer >/dev/null 2>&1 || true
systemctl daemon-reload
systemctl enable opensearch >/dev/null
systemctl restart opensearch
for _ in $(seq 1 90); do
  curl -fsS -K - http://127.0.0.1:9200/_cluster/health >/dev/null 2>&1 <<<"user = \"admin:$pw\"" && { echo "opensearch installed"; exit 0; }
  sleep 2
done
echo "opensearch does not answer on 127.0.0.1:9200" >&2
exit 1

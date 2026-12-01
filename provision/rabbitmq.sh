#!/usr/bin/env bash
# RabbitMQ as an optional message broker (Server → Moduly), Debian's own
# package. One server, and per site a virtual host of its own with a user of
# its own that may use only that virtual host: what hosting panels give an
# account. Listens on 127.0.0.1 only; the default guest user is removed.
#
#   rabbitmq.sh install
#   rabbitmq.sh --remove     (the agent first checks that no site uses it)
#
# Idempotent.
set -euo pipefail
umask 022
export DEBIAN_FRONTEND=noninteractive

if [[ "${1:-}" == --remove ]]; then
  systemctl disable --now rabbitmq-server >/dev/null 2>&1 || true
  mapfile -t pkgs < <(dpkg-query -W -f='${Package} ${Status}\n' rabbitmq-server 2>/dev/null | awk '/ok installed/ {print $1}')
  ((${#pkgs[@]} == 0)) || apt-get purge -y -q -o DPkg::Lock::Timeout=900 "${pkgs[@]}" >/dev/null
  rm -rf /etc/rabbitmq/conf.d/90-wspanel.conf /var/lib/rabbitmq
  echo "rabbitmq removed"
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: rabbitmq.sh install | --remove" >&2; exit 2; }

install -d -m 0755 /etc/rabbitmq/conf.d
cat >/etc/rabbitmq/conf.d/90-wspanel.conf <<'EOF'
# Managed by WSPanel (rabbitmq.sh): this server only, no guest login.
listeners.tcp.default = 127.0.0.1:5672
loopback_users.guest = true
# The broker leaves room for the sites: it stops accepting messages past 20 % of RAM.
vm_memory_high_watermark.relative = 0.2
disk_free_limit.absolute = 1GB
EOF
# Erlang's distribution port (epmd, 4369; 25672) stays on this host too.
install -d -m 0755 /etc/systemd/system/rabbitmq-server.service.d
cat >/etc/systemd/system/rabbitmq-server.service.d/wspanel.conf <<'EOF'
# Managed by WSPanel (rabbitmq.sh).
[Service]
Environment=ERL_EPMD_ADDRESS=127.0.0.1
Environment=RABBITMQ_NODE_IP_ADDRESS=127.0.0.1
Environment=RABBITMQ_DIST_PORT=25672
Environment=RABBITMQ_SERVER_ADDITIONAL_ERL_ARGS="-kernel inet_dist_use_interface {127,0,0,1}"
EOF
cat >/etc/rabbitmq/rabbitmq-env.conf <<'EOF'
# Managed by WSPanel (rabbitmq.sh).
NODENAME=rabbit@localhost
NODE_IP_ADDRESS=127.0.0.1
EOF
for attempt in 1 2 3; do
  apt-get update -q >/dev/null && apt-get install -y -q -o DPkg::Lock::Timeout=900 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold --no-install-recommends rabbitmq-server >/dev/null && break
  [[ $attempt == 3 ]] && { echo "installing rabbitmq-server failed" >&2; exit 1; }
  sleep 20
done
systemctl daemon-reload
systemctl enable rabbitmq-server >/dev/null
systemctl restart rabbitmq-server
for _ in $(seq 1 60); do
  rabbitmqctl -q status >/dev/null 2>&1 && break
  sleep 2
done
rabbitmqctl -q status >/dev/null || { echo "rabbitmq-server does not answer" >&2; exit 1; }
rabbitmqctl -q delete_user guest >/dev/null 2>&1 || true
echo "rabbitmq installed"

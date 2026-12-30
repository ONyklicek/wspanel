#!/usr/bin/env bash
# MongoDB as an optional database engine (Databáze → Servery → Doinstalovat
# engine), from MongoDB's own repository, never a repackaged copy.
#
#   mongodb.sh <admin password file> <php version>...
#
# The server listens on 127.0.0.1 only and requires authentication. The
# panel's administrator (wspanel, role root) is created once through the
# localhost exception; its password is generated here into the given file
# (root only) and never leaves the agent.
set -euo pipefail
# Run by the agent (umask 077): the repository and the config are read by others.
umask 022

PW_FILE=${1:?usage: mongodb.sh <admin password file> <php version>...}
shift
VER=8.0
# A key downloaded by hand: /etc/apt/keyrings (/usr/share/keyrings is for
# keyring packages).
KEY=/etc/apt/keyrings/mongodb-server-$VER.asc
. /etc/os-release
SUITE=${VERSION_CODENAME:-trixie}

if [[ ! -s $KEY ]]; then
  install -d -m 0755 /etc/apt/keyrings
  curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$KEY.tmp" "https://pgp.mongodb.com/server-$VER.asc"
  grep -q "BEGIN PGP PUBLIC KEY BLOCK" "$KEY.tmp" || { echo "the MongoDB key is not a PGP key" >&2; exit 1; }
  mv "$KEY.tmp" "$KEY"
fi
rm -f /usr/share/keyrings/mongodb-server-$VER.asc # where 1.2.0 release candidates put it
write_source() {
  cat >/etc/apt/sources.list.d/mongodb-org-$VER.sources <<EOF
# Managed by WSPanel (mongodb.sh).
Types: deb
URIs: https://repo.mongodb.org/apt/debian
Suites: $1/mongodb-org/$VER
Components: main
Signed-By: $KEY
EOF
}
# MongoDB publishes its server per Debian release; for a release it has only
# the tools for so far (Debian 13 in 2026), its build for Debian 12 (the
# same libraries: libssl3, libcurl4 are provided by their t64 successors).
# The newer suite is taken as soon as it carries the server.
write_source "$SUITE"
apt-get update -q >/dev/null || true
# (madison: what the repositories have; `show` also knows the installed one.)
if [[ $SUITE != bookworm && -z $(apt-cache madison mongodb-org-server 2>/dev/null) ]]; then
  echo "MongoDB $VER has no server for $SUITE yet: its Debian 12 (bookworm) build" >&2
  write_source bookworm
fi

pkgs=(mongodb-org)
for v in "$@"; do
  [[ "$v" =~ ^(7\.4|[89]\.[0-9]{1,2})$ ]] || { echo "invalid PHP version: $v" >&2; exit 1; }
  pkgs+=("php$v-mongodb")
done
for attempt in 1 2 3; do
  apt-get update -q >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends "${pkgs[@]}" >/dev/null && break
  [[ $attempt == 3 ]] && { echo "installing ${pkgs[*]} failed" >&2; exit 1; }
  sleep 20
done

# The package gives the folder to mongodb only when it makes it itself; bound
# from the disk with room (install.sh --storage) it is there before, root's.
install -d -o mongodb -g mongodb -m 0755 /var/lib/mongodb

# mongod.conf: $1 = where it listens. While the panel's administrator does
# not exist yet MongoDB lets anyone who reaches it create the first user (the
# localhost exception): that first start listens only on a socket in a
# directory only mongodb (and root) may enter, never on 127.0.0.1, where any
# site's process could take the exception first.
write_conf() {
  cat >/etc/mongod.conf <<CONF
# Managed by WSPanel (mongodb.sh): localhost only, authentication required.
storage:
  dbPath: /var/lib/mongodb
systemLog:
  destination: file
  logAppend: true
  path: /var/log/mongodb/mongod.log
  logRotate: reopen
net:
  port: 27017
  bindIp: $1
  unixDomainSocket:
    enabled: true
    pathPrefix: $2
    filePermissions: 0700
processManagement:
  timeZoneInfo: /usr/share/zoneinfo
security:
  authorization: enabled
CONF
}
wait_mongod() { # $1: connection string
  local end=$((SECONDS + 120))
  while ((SECONDS < end)); do
    # (mongosh alone tries for half a minute.)
    timeout 15 mongosh --quiet --norc "$1" --eval 'db.runCommand({ping: 1}).ok' >/dev/null 2>&1 && return 0
    sleep 1
  done
  echo "mongod does not answer" >&2
  exit 1
}
systemctl enable mongod >/dev/null 2>&1

# MongoDB's packages rotate nothing: logrotate renames the log, SIGUSR1 has
# mongod reopen it (logRotate: reopen above).
cat >/etc/logrotate.d/wspanel-mongodb <<'ROT'
# Managed by WSPanel (mongodb.sh).
/var/log/mongodb/mongod.log {
	weekly
	maxsize 100M
	rotate 8
	compress
	delaycompress
	missingok
	notifempty
	create 0600 mongodb mongodb
	sharedscripts
	postrotate
		systemctl kill --signal=SIGUSR1 --kill-whom=main mongod.service >/dev/null 2>&1 || true
	endscript
}
ROT

# Every run starts on the private socket first and only opens 127.0.0.1 once
# the administrator provably exists: the password file is only a hint (an
# interrupted run, a wiped data directory). On any error mongod stays stopped.
BOOT=/run/wspanel-mongodb-setup
OVERRIDE=/etc/systemd/system/mongod.service.d/zz-wspanel-setup.conf
admin_ok=0
SOCK_URI="mongodb://$(printf '%s' "$BOOT/mongod.sock" | sed 's|/|%2F|g')"
done_ok=0
cleanup() {
  if [[ $done_ok != 1 ]]; then
    systemctl stop mongod 2>/dev/null || true
    rm -f "$PW_FILE.new"
    echo "MongoDB left stopped: the setup did not finish" >&2
  fi
  rm -rf "$BOOT"
  # Without the administrator it stays, over a reboot too: whoever starts
  # mongod gets no listener (the socket's directory is gone). Run this again.
  if [[ $admin_ok == 1 && -e $OVERRIDE ]]; then
    rm -f "$OVERRIDE"
    systemctl daemon-reload
  fi
}
trap cleanup EXIT
install -d -o mongodb -g mongodb -m 0700 "$BOOT"
# The mirror's settings (wspanel-mirror.conf) name addresses to listen on. They
# stay, but do not count until the administrator exists: removed, the running agent
# could put them back before mongod starts.
install -d -m 0755 "${OVERRIDE%/*}"
cat >"$OVERRIDE" <<'UNIT'
# Managed by WSPanel (mongodb.sh), until the setup is done.
[Service]
ExecStart=
ExecStart=/usr/bin/mongod --config /etc/mongod.conf
UNIT
systemctl daemon-reload
write_conf "$BOOT/mongod.sock" "$BOOT"
systemctl restart mongod
wait_mongod "$SOCK_URI/admin"

# JavaScript for mongosh in a root-only file; connection strings with a
# password are inside it (connect()), never on a command line.
run_js() {
  local script rc=0
  script=$(mktemp --suffix=.js)
  chmod 0600 "$script"
  printf '%s\n' "$1" > "$script"
  mongosh --quiet --norc --nodb "$script" >/dev/null 2>&1 || rc=$?
  rm -f "$script"
  return $rc
}
admin_works() {
  [[ -s $PW_FILE ]] || return 1
  run_js "const d = connect(\"$SOCK_URI/admin\"); if (!d.auth(\"wspanel\", \"$(cat "$PW_FILE")\")) { quit(1); }"
}
if ! admin_works; then
  # Through the localhost exception (over the socket): it allows only
  # createUser, and only while no user exists.
  ( umask 077; head -c 48 /dev/urandom | base64 | tr -d '/+=\n' | head -c 32 > "$PW_FILE.new" )
  if ! run_js "connect(\"$SOCK_URI/admin\").createUser({user: \"wspanel\", pwd: \"$(cat "$PW_FILE.new")\", roles: [\"root\"]});"; then
    echo "creating the panel's MongoDB administrator failed: MongoDB already has users, and the panel's password ($PW_FILE) does not work" >&2
    exit 1
  fi
  mv -f "$PW_FILE.new" "$PW_FILE"
  admin_works || { echo "the panel's MongoDB administrator does not work" >&2; exit 1; }
fi
chmod 0600 "$PW_FILE"
admin_ok=1

# Only now on 127.0.0.1: the administrator exists, the exception is gone.
write_conf 127.0.0.1 /tmp
rm -f "$OVERRIDE"
systemctl daemon-reload
systemctl restart mongod
wait_mongod "mongodb://127.0.0.1:27017/admin"
done_ok=1

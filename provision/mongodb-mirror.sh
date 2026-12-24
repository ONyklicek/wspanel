#!/usr/bin/env bash
# The standby's MongoDB before it joins the primary's replica set: an empty
# data folder that holds only the set's configuration (EJSON on stdin).
# Started with --replSet afterwards, mongod copies everything from the
# primary itself. (A member normally gets the configuration from the
# primary, which would have to reach the standby; here only the standby
# connects.)
#
#   mongodb-mirror.sh seed <data folder>
#
# This one start has no accounts yet, so it listens on a socket only
# mongodb (and root) may reach, never on the network.
set -euo pipefail
umask 077

[[ ${1:-} == seed && -d ${2:-} ]] || { echo "usage: mongodb-mirror.sh seed <data folder>" >&2; exit 1; }
DATA=$2
[[ -z $(ls -A "$DATA") ]] || { echo "$DATA is not empty" >&2; exit 1; }
BOOT=/run/wspanel-mongodb-mirror
pid=
cleanup() {
  if [[ -n $pid ]] && kill -0 "$pid" 2>/dev/null; then
    kill "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
  fi
  rm -rf "$BOOT"
}
trap cleanup EXIT
rm -rf "$BOOT"
install -d -o mongodb -g mongodb -m 0700 "$BOOT"
cat > "$BOOT/conf.json"
# (Not through a function: $! would be a shell's, and mongod outlive it.)
setpriv --reuid=mongodb --regid=mongodb --init-groups --reset-env -- \
  /usr/bin/mongod --dbpath "$DATA" --bind_ip "$BOOT/mongod.sock" --unixSocketPrefix "$BOOT" >"$BOOT/log" 2>&1 &
pid=$!
URI="mongodb://$(printf '%s' "$BOOT/mongod.sock" | sed 's|/|%2F|g')/local"
for _ in $(seq 60); do
  mongosh --quiet --norc "$URI" --eval 'db.runCommand({ping: 1}).ok' >/dev/null 2>&1 && break
  kill -0 "$pid" 2>/dev/null || { tail -n 3 "$BOOT/log" >&2; echo "mongod did not start" >&2; exit 1; }
  sleep 0.5
done
mongosh --quiet --norc "$URI" --eval "
  const c = EJSON.parse(require('fs').readFileSync('$BOOT/conf.json', 'utf8'), {relaxed: false});
  if (!c._id || !c.members) throw new Error('not a replica set configuration');
  db.getCollection('system.replset').insertOne(c);" >/dev/null
kill "$pid"
wait "$pid" || true
pid=
# mongod.service takes the folder over: nobody may hold it any more.
if ! setpriv --reuid=mongodb --regid=mongodb --init-groups flock -n "$DATA/mongod.lock" true; then
  echo "the preparing mongod still runs" >&2
  exit 1
fi

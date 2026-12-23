#!/usr/bin/env bash
# An upgrade and a rollback while every site is being asked:
#
#   dev/upgrade-under-load.sh --from 1.28.0 dist/wspanel-1.29.0-linux-amd64.tar.gz
#
# A clean Debian 13 (a systemd container) gets the published release, with six
# sites on it (PHP-FPM, FrankenPHP worker, Node, Python, Flask, FastAPI; those
# of dev/zero-downtime.sh). Then: upgrade to the bundle, a deploy, a broken
# deploy, wspanel-rollback, a deploy by the old version, the upgrade again.
# After each step every site must serve the release deployed last. During an
# upgrade and a rollback no connection may be refused, no answer may be an
# error and none may take MAX_WAIT seconds. A reload of the edge closes a few
# connections it has just taken; MAX_DROPPED per site are allowed.
#
# Needs Docker with privileged containers. SMOKE_KEEP=1 keeps the container.
set -uo pipefail
if [[ "${1:-}" != --inside ]]; then
	[[ "${1:-}" == --from && "${2:-}" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ && -f "${3:-}" ]] || { sed -n '2,4p' "$0" >&2; exit 2; }
	FROM=$2 BUNDLE=$3 N=${SMOKE_CONTAINER:-wspanel-upgrade}
	HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
	on() { docker exec "$N" bash -c "$1"; }
	docker build -q -t wspanel-smoke-base -f "$HERE/Dockerfile" "$HERE" >/dev/null || exit 1
	docker rm -f "$N" >/dev/null 2>&1
	trap '[[ -n "${SMOKE_KEEP:-}" ]] || docker rm -f "$N" >/dev/null 2>&1' EXIT
	docker run -d --name "$N" --hostname "$N" --privileged --cgroupns=host \
		-v /sys/fs/cgroup:/sys/fs/cgroup:rw --tmpfs /run --tmpfs /run/lock --tmpfs /tmp wspanel-smoke-base >/dev/null || exit 1
	for _ in $(seq 30); do on 'systemctl is-system-running 2>/dev/null | grep -qE "running|degraded"' && break; sleep 1; done
	on 'rm -f /usr/sbin/policy-rc.d; mkdir -p /opt/wspanel /root/up; apt-get update -q >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -q gpgv git python3 >/dev/null 2>&1' || exit 1
	docker cp -q "$HERE" "$N:/opt/wspanel/dev" && docker cp -q "$BUNDLE" "$N:/root/bundle.tar.gz" || exit 1
	echo "== The published release $FROM"
	on "curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors https://github.com/${SMOKE_REPO:-ONyklicek/wspanel}/releases/download/v$FROM/get.sh \
		| env WSPANEL_VERSION=$FROM bash -s -- --yes --panel-domain=panel.localhost --local-certs --db=mariadb --php=8.3,8.4 --python=3.13 \
			--mail=capture --allow-unenforced-socket-bind --admin-email=admin@smoke.test >/root/up/install.log 2>&1" \
		|| { on 'tail -40 /root/up/install.log' >&2; exit 1; }
	on 'rm -rf /root/wspanel && tar -C /root -xzf /root/bundle.tar.gz' || exit 1
	docker exec -e MAX_WAIT -e MAX_DROPPED -e LOAD_SECONDS "$N" bash /opt/wspanel/dev/upgrade-under-load.sh --inside "$FROM"
	exit
fi

FROM=$2 TO=$(cat /root/wspanel/VERSION) L=/root/up
ZD_ONLY_SETUP=1 source /opt/wspanel/dev/zero-downtime.sh zdc zdw zdn zdp zdf zda
cat >"$L/probe.py" <<'PY'
import collections, http.client, os, socket, ssl, sys, threading, time
stop, hosts, max_wait, max_dropped = sys.argv[1], sys.argv[2].split(","), float(sys.argv[3]), int(sys.argv[4])
ctx = ssl._create_unverified_context(); lock = threading.Lock()
n = collections.Counter(); wait = collections.defaultdict(float); dropped = collections.Counter(); bad = []
class C(http.client.HTTPSConnection):
    def connect(self): self.sock = ctx.wrap_socket(socket.create_connection(("127.0.0.1", 443), 40), server_hostname=self.host)
def visit(h, keep, path, takes):
    c = C(h, timeout=40)
    while not os.path.exists(stop):
        at, t = time.strftime("%H:%M:%S"), time.monotonic()
        try:
            c.request("GET", path); r = c.getresponse(); r.read(); s = r.status
        except (http.client.RemoteDisconnected, ConnectionResetError, BrokenPipeError, ssl.SSLEOFError): s = "dropped"
        except Exception as e: s = type(e).__name__
        d = time.monotonic() - t - takes
        with lock:
            n[h] += 1
            if s == "dropped": dropped[h] += 1
            elif s != 200: bad.append((at, h, s))
            else: wait[h] = max(wait[h], d)
        if not keep or s != 200: c.close(); c = C(h, timeout=40)
        time.sleep(.05)
T = [threading.Thread(target=visit, args=a) for h in hosts for a in ((h, 0, "/", 0), (h, 1, "/", 0), (h, 0, "/?slow=5", 5))]
[t.start() for t in T]; [t.join() for t in T]
ok = not bad
for h in hosts:
    print(f"  {h}: {n[h]} requests, longest wait {wait[h]:.2f} s, {dropped[h]} connections closed by a reload")
    ok = ok and wait[h] < max_wait and dropped[h] <= max_dropped
for (s, h), k in sorted(collections.Counter((str(s), h) for _, h, s in bad).items()): print(f"  {h}: {k}x {s}")
if bad: print("  errors from", min(b[0] for b in bad), "to", max(b[0] for b in bad))
sys.exit(not ok)
PY
version() { sed -n 's/^PANEL_VERSION=//p' /srv/panel/shared/.env; }
asked() { # asked NAME VERSION COMMAND...: the command while every site is asked
	local name=$1 want=$2 pid rc; shift 2
	echo "== $name, under load"; rm -f "$W/stop"
	python3 "$L/probe.py" "$W/stop" "zdx.localhost,$(IFS=,; echo "${SITES[*]}")" "${MAX_WAIT:-3}" "${MAX_DROPPED:-4}" & pid=$!
	sleep 5; "$@" >"$L/${name// /-}.log" 2>&1; rc=$?
	sleep 20; touch "$W/stop"
	wait $pid; expect "$name: every site answered all the time" "$?" 0
	expect "$name finished" "$rc" 0; [[ $rc == 0 ]] || tail -30 "$L/${name// /-}.log"
	expect "the panel is on $want" "$(version)" "$want"
	expect "the panel answers" "$(curl -sk -o /dev/null -w '%{http_code}' --resolve panel.localhost:443:127.0.0.1 https://panel.localhost/login)" 200
}
serve() { # serve RELEASE: every site, and nothing failed
	for h in "${SITES[@]}"; do expect "$h serves $1" "$(get "$h" / -s)" "$1"; done
	expect "no failed units" "$(systemctl --failed --no-legend | wc -l)" 0
}
upgrade() { (cd /root/wspanel && ./install --yes); }

echo "== Deployed by $FROM"
release v1; expect "v1 deployed" "$(deploy)" success; serve v1
asked "Upgrade" "$TO" upgrade; serve v1
echo "== A deploy after the upgrade, under load"
release v2; under_load v2 "${LOAD_SECONDS:-30}"; expect "v2 deployed" "$STATUS" success; serve v2
echo "== A broken release"
release v3; expect "v3 refused" "$(deploy)" rolled_back; serve v2
asked "Rollback" "$FROM" wspanel-rollback --yes; serve v2
echo "== Two deploys by $FROM (a worker site restarts its workers in place)"
release v4; expect "v4 deployed" "$(deploy)" success; serve v4
release v5; expect "v5 deployed" "$(deploy)" success; serve v5
asked "Second upgrade" "$TO" upgrade; serve v5
echo "== And a deploy"
release v6; expect "v6 deployed" "$(deploy)" success; serve v6
# Then the other way round: a worker site in its first slot goes back too.
release v7; expect "v7 deployed" "$(deploy)" success; serve v7
asked "Second rollback" "$FROM" wspanel-rollback --yes; serve v7
release v8; expect "v8 deployed by $FROM" "$(deploy)" success; serve v8
echo; if [[ $FAIL == 0 ]]; then echo "OK: $FROM -> $TO and back"; else echo "FAILED"; fi
exit $FAIL

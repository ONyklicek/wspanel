#!/usr/bin/env bash
# Deploys under load, run INSIDE the dev container as root (dev/e2e.sh runs it
# too): docker compose -f dev/compose.yaml exec devserver /opt/wspanel/dev/zero-downtime.sh
#
# Six sites (PHP-FPM, FrankenPHP worker, Node; then Python on its own, under
# gunicorn and under uvicorn), three at a time, are asked without a pause
# while a new release goes out on all of them at once, with a 20 s request
# running on each and on a fourth site that has nothing to do with it. Then a
# broken release goes out. Every request must be answered 200, none may wait,
# no visitor may see the broken release.
set -uo pipefail
W=/tmp/zd; rm -rf "$W"; mkdir -p "$W" && chmod 1777 "$W"
# Three at a time: more builds at once measure the machine, not the deploy.
if [[ $# == 0 ]]; then "$0" zdc zdw zdn; a=$?; "$0" zdp zdf zda; b=$?; exit $((a | b)); fi
NAMES=("$@") # classic zdc, worker zdw, node zdn, python zdp, flask zdf, fastapi zda
SITES=("${NAMES[@]/%/.localhost}")
FAIL=0
expect() { if [[ $2 == "$3" ]]; then echo "  PASS $1"; else echo "  FAIL $1 — got '$2', want '$3'"; FAIL=1; fi; }
php() {
	local f; f=$(mktemp "$W/XXXXXX.php"); printf '<?php\n%s\n' "$1" >"$f"; chmod 644 "$f"
	(cd /srv/panel/current && runuser -u panel -- php artisan tinker --execute "require '$f';" 2>&1)
}

cat >"$W/load.py" <<'PY'
import collections, http.client, json, socket, ssl, sys, threading, time
out, secs, hosts = sys.argv[1], float(sys.argv[2]), sys.argv[3].split(",")
ctx = ssl._create_unverified_context(); lock = threading.Lock()
res = {h: [] for h in hosts}; slow = {}
class C(http.client.HTTPSConnection):
    def connect(self): self.sock = ctx.wrap_socket(socket.create_connection(("127.0.0.1", 443), 40), server_hostname=self.host)
def get(c, path):
    t = time.time()
    try:
        c.request("GET", path); r = c.getresponse(); return r.status, r.read().decode(errors="replace").split("\n")[0], time.time() - t
    except Exception as e: return type(e).__name__, str(e), time.time() - t
stop = time.time() + secs
def visit(h, keep):
    c = C(h, timeout=40)
    while time.time() < stop:
        x = get(c, "/")
        with lock: res[h].append(x)
        if not keep or not isinstance(x[0], int): c.close(); c = C(h, timeout=40)
        time.sleep(.03)
def long(h): slow[h] = get(C(h, timeout=60), "/?slow=20")
T = [threading.Thread(target=visit, args=(h, k)) for h in hosts for k in (0, 0, 1)]
T += [threading.Thread(target=long, args=(h,)) for h in hosts + ["zdx.localhost"]]
[t.start() for t in T]; [t.join() for t in T]
json.dump({"slow": {h: x[0] for h, x in slow.items()}, "sites": {h: {
    "n": len(r), "status": dict(collections.Counter(str(x[0]) for x in r)), "max": round(max(x[2] for x in r), 2),
    "bodies": dict(collections.Counter(x[1] for x in r)), "bad": [x for x in r if x[0] != 200][:3]} for h, r in res.items()}}, open(out, "w"))
PY
field() { python3 -c 'import json,sys; d=json.load(open(sys.argv[1]))
print(eval(sys.argv[2]))' "$1" "$2"; }

echo "== Sites and their repositories"
php 'echo App\Support\AgentTasks::wait(app(App\Actions\Server\ManagePython::class)->install("3.13"), 300)->status;' | tail -1
id git >/dev/null 2>&1 || useradd --create-home --shell /usr/bin/git-shell git
install -d -m 0700 -o git -g git /home/git/.ssh
php 'foreach (["zdx.localhost" => ["classic", "php", "8.4"], "zdc.localhost" => ["classic", "laravel", "8.4"], "zdw.localhost" => ["worker", "laravel", null], "zdn.localhost" => ["node", "node", null],
    "zdp.localhost" => ["python", "python", null], "zdf.localhost" => ["python", "flask", null], "zda.localhost" => ["python", "fastapi", null]] as $d => [$mode, $fw, $v]) {
    if (! in_array($n = explode(".", $d)[0], ["zdx", ...explode(" ", "'"${NAMES[*]}"'")], true)) continue;
    if ($s = App\Models\Site::where("domain", $d)->first()) app(App\Actions\Sites\DeleteSite::class)->handle($s);
    $s = app(App\Actions\Sites\CreateSite::class)->handle(array_filter(["domain" => $d, "mode" => $mode, "framework" => $fw, "php_version" => $v, "node_version" => $mode === "node" ? "24" : null, "python_version" => $mode === "python" ? "3.13" : null]));
    if ($d === "zdx.localhost") continue;
    $m = app(App\Actions\Sites\ManageDeploys::class);
    $m->configure($s, ["repo" => "git@localhost:".explode(".", $d)[0].".git", "branch" => "main", "migrate" => false, "assets" => false, "auto_rollback" => true, "keep" => 5]);
    file_put_contents("'"$W"'/$d.pub", $m->publicKey($s).PHP_EOL);
}'
cat "$W"/*.pub | sed 's/$/ zd-test/' >"$W/keys"
grep -v ' zd-test$' /home/git/.ssh/authorized_keys >"$W/others" 2>/dev/null; cat "$W/others" "$W/keys" >/home/git/.ssh/authorized_keys
chown git:git /home/git/.ssh/authorized_keys && chmod 600 /home/git/.ssh/authorized_keys
install -o web_zdx_localhost -g web_zdx_localhost -m 0640 /dev/stdin /srv/sites/zdx.localhost/current/public/index.php <<<'<?php sleep((int) ($_GET["slow"] ?? 0)); echo "neighbour";'
ANSWER='$v = trim(file_get_contents(__DIR__."/../VERSION")); if ($v === "v3") { http_response_code(500); } sleep((int) ($_GET["slow"] ?? 0)); echo $v;'
for s in "${NAMES[@]}"; do
	rm -rf "/home/git/$s.git" "$W/$s"; runuser -u git -- git init -q --bare -b main "/home/git/$s.git"
	if [[ $s == zdn ]]; then
		mkdir "$W/$s"; echo '{"name":"zd","private":true}' >"$W/$s/package.json"
		cat >"$W/$s/server.js" <<'JS'
const v = require('fs').readFileSync(__dirname + '/VERSION', 'utf8').trim()
require('http').createServer((q, r) => setTimeout(() => { r.statusCode = v === 'v3' ? 500 : 200; r.end(v) }, 1000 * (/slow=(\d+)/.exec(q.url)?.[1] ?? 0))).listen(process.env.PORT, process.env.HOST)
JS
	elif [[ $s == zdp ]]; then
		mkdir "$W/$s"; cat >"$W/$s/app.py" <<'PY'
import os, re, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
v = open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "VERSION")).read().strip()
class H(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    def do_GET(self):
        m = re.search(r"slow=(\d+)", self.path); time.sleep(int(m[1]) if m else 0)
        self.send_response(500 if v == "v3" else 200); self.send_header("Content-Length", str(len(v))); self.end_headers(); self.wfile.write(v.encode())
    def log_message(self, *a): pass
class S(ThreadingHTTPServer): request_queue_size = 128
S((os.environ["HOST"], int(os.environ["PORT"])), H).serve_forever()
PY
	elif [[ $s == zdf ]]; then
		mkdir "$W/$s"; echo flask >"$W/$s/requirements.txt"; cat >"$W/$s/app.py" <<'PY'
import pathlib, time
from flask import Flask, request
v = (pathlib.Path(__file__).parent / "VERSION").read_text().strip()
app = Flask(__name__)
@app.get("/")
def index():
    time.sleep(int(request.args.get("slow", 0)))
    return v, 500 if v == "v3" else 200
PY
	elif [[ $s == zda ]]; then
		mkdir "$W/$s"; echo fastapi >"$W/$s/requirements.txt"; cat >"$W/$s/main.py" <<'PY'
import asyncio, pathlib
from fastapi import FastAPI
from fastapi.responses import PlainTextResponse
v = (pathlib.Path(__file__).parent / "VERSION").read_text().strip()
app = FastAPI()
@app.get("/")
async def index(slow: int = 0):
    await asyncio.sleep(slow)
    return PlainTextResponse(v, 500 if v == "v3" else 200)
PY
	else
		cp -r /opt/wspanel/dev/deploy-test-app "$W/$s"; echo "<?php $ANSWER" >"$W/$s/public/index.php"
		# As Octane's: the application is loaded once, from APP_BASE_PATH.
		cat >"$W/$s/public/frankenphp-worker.php" <<'PHP'
<?php $v = trim(file_get_contents($_SERVER["APP_BASE_PATH"]."/VERSION"));
while (frankenphp_handle_request(function () use ($v) { if ($v === "v3") { http_response_code(500); } sleep((int) ($_GET["slow"] ?? 0)); echo $v; })) {}
PHP
	fi
	chown -R git:git "$W/$s"; runuser -u git -- git -C "$W/$s" init -q -b main
done
release() { # release VERSION: commit it to every repository
	for s in "${NAMES[@]}"; do
		echo "$1" >"$W/$s/VERSION"
		if [[ $s == zd[cw] ]]; then rm -rf "$W/$s/public/build"; mkdir -p "$W/$s/public/build/assets"; echo "$1" >"$W/$s/public/build/assets/app-$1.js"; fi
		chown -R git:git "$W/$s"
		runuser -u git -- git -c user.email=e2e@local -c user.name=e2e -C "$W/$s" add -A
		runuser -u git -- git -c user.email=e2e@local -c user.name=e2e -C "$W/$s" commit -qm "$1"
		runuser -u git -- git -C "$W/$s" push -q "/home/git/$s.git" main
	done
}
deploy() { # deploy: all at once; their statuses, each once, when they ended
	php '$m = app(App\Actions\Sites\ManageDeploys::class); $r = [];
foreach (explode(" ", "'"${NAMES[*]}"'") as $n) { $s = App\Models\Site::where("domain", "$n.localhost")->sole(); $r[$n] = [$s, trim($m->start($s))]; }
$end = time() + 150; $out = [];
foreach ($r as $n => [$s, $id]) { do { usleep(500000); $l = $m->log($s, $id, 0); } while ($l["status"] === "running" && time() < $end); $out[$l["status"]] = $l["status"]; file_put_contents("'"$W"'/$n-".time().".log", $l["content"]); }
echo implode(" ", $out);' | tail -1
}
get() { curl -sk --max-time 15 --resolve "$1:443:127.0.0.1" "$3" "https://$1$2"; }
under_load() { # under_load NAME SECONDS -> deploy status in $STATUS, results in $W/NAME.json
	python3 "$W/load.py" "$W/$1.json" "$2" "$(IFS=,; echo "${SITES[*]}")" & local pid=$!
	sleep 2; STATUS=$(deploy); wait $pid
	for h in "${SITES[@]}"; do
		field "$W/$1.json" "'  $h: %(n)d requests, %(status)s, slowest %(max).2f s, answers %(bodies)s %(bad)s' % d['sites']['$h']"
		expect "$h: every request answered 200" "$(field "$W/$1.json" "list(d['sites']['$h']['status'])")" "['200']"
		expect "$h: none waited a second" "$(field "$W/$1.json" "d['sites']['$h']['max'] < 1")" "True"
	done
	expect "20 s requests of all sites and of their neighbour finished" "$(field "$W/$1.json" "sorted(set(d['slow'].values()))")" "[200]"
}

# dev/upgrade-under-load.sh takes the sites and the functions, and goes on itself.
if [[ -n "${ZD_ONLY_SETUP:-}" ]]; then return 0; fi

echo "== First release"
release v1; expect "v1 deployed" "$(deploy)" "success"
echo "== A new release under load"
release v2; under_load v2 "${LOAD_SECONDS:-30}"; expect "v2 deployed" "$STATUS" "success"
for h in "${SITES[@]}"; do expect "$h: switched while under load" "$(field "$W/v2.json" "sorted(d['sites']['$h']['bodies'])")" "['v1', 'v2']"; done
for h in "${SITES[@]}"; do expect "$h serves v2" "$(get "$h" / -s)" "v2"; done
for h in "${SITES[@]}"; do [[ $h == zd[cw].* ]] || continue; expect "$h: a file of the build before is still there" "$(get "$h" /build/assets/app-v1.js -s)" "v1"; done
echo "== A broken release under load"
release v3; under_load v3 "${LOAD_SECONDS:-30}"; expect "v3 refused" "$STATUS" "rolled_back"
for h in "${SITES[@]}"; do expect "$h: nobody saw v3" "$(field "$W/v3.json" "list(d['sites']['$h']['bodies'])")" "['v2']"; done
sleep 4
UNITS=("${NAMES[@]/#/wspanel-web_}"); UNITS=("${UNITS[@]/%/_localhost-app*}")
expect "old slots stopped" "$(systemctl list-units --state=active --no-legend "${UNITS[@]}" | wc -l)" "$(printf '%s\n' "${NAMES[@]}" | grep -vc zdc)"
exit $FAIL

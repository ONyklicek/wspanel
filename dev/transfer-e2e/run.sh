#!/usr/bin/env bash
# Server → Přenos webů end to end, on this machine with Docker: two Debian 13
# servers installed by provision/install.sh (the mirror suite's cluster,
# unpaired), a site set up on the old one through its panel (a client with a
# panel login, MariaDB and PostgreSQL, Valkey, a cron job, an alias, a
# protected area, PHP settings) and moved to the new one:
#
#   the offer and the pairing (and a third machine refused), the copy, the
#   site answering on the new server from its copied data with the same
#   database credentials, a second sync, the switch (the old server passes
#   requests on, checking the new one's certificate), back to the source,
#   switch again, finish. The site has Typesense and its PostgreSQL database
#   pgvector (an HNSW index): the new server gets its own Typesense instance
#   (the site's .env pointing at it, also after a sync) and the vectors.
#
#   make agent-build && dev/transfer-e2e/run.sh [--keep] [--reuse]
#
# --reuse keeps the installed servers as images (shared with the mirror
# suite's --reuse); --keep leaves the containers running afterwards.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
ROOT=$PWD
ARCH=${ARCH:-amd64}
# shellcheck source=../mirror-e2e/lib.sh
source "$ROOT/dev/mirror-e2e/lib.sh"
# shellcheck source=../mirror-e2e/cluster.sh
source "$ROOT/dev/mirror-e2e/cluster.sh"

KEEP=0
REUSE=0
for arg in "$@"; do
	case $arg in
	--keep) KEEP=1 ;;
	--reuse) REUSE=1 ;;
	*) die "unknown option: $arg" ;;
	esac
done
[[ -x $ROOT/build/panel-agent-linux-$ARCH ]] || die "build the agent first: make agent-build"
RUN=$(date -u +%Y%m%dT%H%M%SZ)
ARTIFACTS=$ROOT/var/transfer-e2e/$RUN
mkdir -p "$ARTIFACTS"

DOM=shop.firma.local
USERNAME=web_shop_firma_local

finish() {
	local rc=$?
	SCENARIO=${SCENARIO:-setup}
	if ((SCENARIO_FAILED)); then
		for n in "$P" "$S"; do
			docker exec "$n" journalctl -u panel-agent --no-pager -n 300 >"$ARTIFACTS/$n-agent.log" 2>&1
			docker exec "$n" bash -c 'tail -200 /srv/panel/shared/storage/logs/laravel*.log' >"$ARTIFACTS/$n-panel.log" 2>&1
		done
	fi
	write_junit "$ARTIFACTS/junit.xml"
	((KEEP)) || remove_cluster
	summary || rc=1
	printf 'results: %s\n' "$ARTIFACTS"
	exit "$rc"
}
trap finish EXIT
trap 'exit 130' INT TERM

# tinker NODE PHP: the panel's code as the panel's user; its last line out.
tinker() {
	docker exec -i "$1" runuser -u panel -- php /srv/panel/current/artisan tinker --no-ansi 2>&1 <<<"$2" | sed -e 's/^= //' | grep -v '^$' | tail -1
}
page() { # page NODE PATH [CURL ARGS]: the site's page from the third machine
	local node=$1 path=$2
	shift 2
	local ip=$PIP
	[[ $node == "$S" ]] && ip=$SIP
	docker exec "$D" curl -sk --max-time 15 --resolve "$DOM:443:$ip" --resolve "www.$DOM:443:$ip" "$@" "https://$DOM$path"
}
transfer_field() { tinker "$S" "echo App\\Models\\SiteTransfer::query()->where('domain','$DOM')->latest('id')->value('$1');"; }
transfer_settles() { # transfer_settles STATUS
	local st
	st=$(transfer_field status)
	[[ $st == "$1" ]] && return 0
	[[ $st == failed ]] && { log "failed: $(transfer_field error)"; return 2; }
	return 1
}
await_status() { # await_status SECS STATUS
	local end=$((SECONDS + $1)) rc
	while ((SECONDS < end)); do
		transfer_settles "$2"
		rc=$?
		((rc == 0)) && return 0
		((rc == 2)) && return 1
		sleep 5
	done
	return 1
}

setup_cluster
docker exec "$D" bash -c 'command -v curl >/dev/null || (apt-get update -q >/dev/null && apt-get install -y -q curl netcat-openbsd >/dev/null)'

# ---------------------------------------------------------------- the optional modules
begin_scenario modules "Typesense and pgvector installed on both servers (Server → Moduly)"
for n in "$P" "$S"; do
	tinker "$n" "app(App\\Actions\\Server\\ManageTypesense::class)->install(); echo 'ok';" >/dev/null
done
for n in "$P" "$S"; do
	eventually 600 "Typesense on $n" bash -c "docker exec $n php /opt/wspanel/dev/agent-call.php typesense.status | grep -q '\"installed\":true'"
	tinker "$n" "app(App\\Actions\\Server\\ManagePgvector::class)->install(); echo 'ok';" >/dev/null
done
for n in "$P" "$S"; do
	eventually 600 "pgvector on $n" bash -c "docker exec $n php /opt/wspanel/dev/agent-call.php pgvector.status | grep -q '\"installed\":true'"
done
end_scenario

# ---------------------------------------------------------------- the old server's site
begin_scenario source "a site on the old server, set up through its panel"
out=$(tinker "$P" "
\$pkg = App\\Models\\Package::create(['name' => 'Business', 'max_sites' => 10, 'max_databases' => 5, 'max_typesense_mb' => 256]);
\$c = app(\\App\\Actions\\Clients\\ManageClients::class)->create(['name' => 'Shop', 'email' => 'it@shop.firma.local', 'package_id' => \$pkg->id, 'login_email' => 'jana@shop.firma.local', 'login_password' => 'Jana-heslo-2026']);
\$s = app(\\App\\Actions\\Sites\\CreateSite::class)->handle(['domain' => '$DOM', 'framework' => 'php', 'php_version' => '8.4', 'client_id' => \$c->id]);
app(\\App\\Actions\\Databases\\ManageDatabases::class)->create('postgresql', 'shoppg', \$s); app(\\App\\Actions\\Databases\\ManageDatabases::class)->create('mariadb', 'shop', \$s);
app(\\App\\Actions\\Sites\\ManageValkey::class)->set(\$s, ['enabled' => true, 'maxmemory_mb' => 32, 'persist' => true]);
app(\\App\\Actions\\ManageCronJobs::class)->create(\$s, ['kind' => 'php', 'command' => 'cron.php', 'schedule' => '*/5 * * * *']);
app(\\App\\Actions\\Sites\\ManageEdge::class)->set(\$s, ['aliases' => ['www.$DOM'], 'auth_mode' => 'path', 'auth_path' => '/admin', 'auth_user' => 'boss', 'auth_password' => 'Tajne-heslo-1']);
app(\\App\\Actions\\Sites\\ManagePhpSettings::class)->set(\$s, ['memory_limit' => '384M']);
echo 'ok '.\$s->fresh()->status->value.' '.\$s->databases()->pluck('name')->join(',');
")
contains "client, package, login, site, databases, Valkey, cron, alias, protected area" "$out" "ok active"
on "$P" bash -c "cat > /tmp/index.php <<'PHP'
<?php
\$e = parse_ini_string(preg_replace('/^#.*\$/m', '', file_get_contents(dirname(__DIR__, 3).'/shared/.env')), false, INI_SCANNER_RAW);
\$db = new PDO('mysql:host='.\$e['DB_HOST'].';port='.\$e['DB_PORT'].';dbname='.\$e['DB_DATABASE'], \$e['DB_USERNAME'], \$e['DB_PASSWORD']);
\$rows = \$db->query('SELECT v FROM t ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
\$k = fsockopen('127.0.0.1', (int) \$e['REDIS_PORT']);
fwrite(\$k, \"AUTH \".\$e['REDIS_PASSWORD'].\"\\r\\nGET greeting\\r\\n\");
fgets(\$k); fgets(\$k); \$greeting = trim(fgets(\$k));
echo json_encode(['host' => gethostname(), 'rows' => \$rows, 'greeting' => \$greeting, 'file' => trim(@file_get_contents(dirname(__DIR__, 3).'/shared/note.txt')), 'memory' => ini_get('memory_limit')]);
PHP
install -o $USERNAME -g \$(id -gn $USERNAME) -m 0640 /tmp/index.php /srv/sites/$DOM/current/public/index.php
echo first | runuser -u $USERNAME -- tee /srv/sites/$DOM/shared/note.txt >/dev/null"
pw=$(on "$P" sed -n 's/^DB_PASSWORD="\(.*\)"$/\1/p' /srv/sites/$DOM/shared/.env)
on "$P" mariadb -uc1_shop "-p$pw" c1_shop -e "CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(40)); INSERT INTO t (v) VALUES ('seed');" && ok "data as the site's own account" || bad "MariaDB data"
on "$P" runuser -u postgres -- psql -q -d c1_shoppg -c "CREATE TABLE t (v text); INSERT INTO t VALUES ('pg-seed'); ALTER TABLE t OWNER TO c1_shoppg;" >/dev/null && ok "PostgreSQL data" || bad "PostgreSQL data"
VK_PW=$(on "$P" sed -n 's/^requirepass //p' /etc/panel-sites/valkey-auth/$USERNAME.conf)
on "$P" bash -c "echo '$VK_PW' | runuser -u $USERNAME -- valkey-cli --askpass --no-auth-warning -s /run/wspanel-valkey/$USERNAME/valkey.sock SET greeting before" >/dev/null
out=$(tinker "$P" "
\$s = App\\Models\\Site::acrossClients()->where('domain', '$DOM')->first();
app(\\App\\Actions\\Server\\ManageTypesense::class)->set(\$s, 128);
app(\\App\\Actions\\Server\\ManagePgvector::class)->set(App\\Models\\Database::acrossClients()->where('name', 'c1_shoppg')->first(), true);
echo 'ok '.\$s->fresh()->typesense_mb;
")
contains "Typesense for the site, pgvector for its PostgreSQL database" "$out" "ok 128"
on "$P" runuser -u postgres -- psql -q -d c1_shoppg -c "CREATE TABLE items (id int PRIMARY KEY, embedding public.vector(3)); INSERT INTO items VALUES (1, '[1,0,0]'), (2, '[0,1,0]'), (3, '[0.9,0.1,0]');
  CREATE INDEX items_hnsw ON items USING hnsw (embedding public.vector_l2_ops); ALTER TABLE items OWNER TO c1_shoppg;" >/dev/null && ok "vectors with an HNSW index" || bad "pgvector data"
ts() { # ts NODE PATH [CURL ARGS]: the site's Typesense as the site's user, with the key from its .env
	local node=$1 path=$2
	shift 2
	on "$node" bash -c "set -a; . <(grep '^TYPESENSE_' /srv/sites/$DOM/shared/.env); set +a; runuser -u $USERNAME -- curl -s --max-time 10 -H \"X-TYPESENSE-API-KEY: \$TYPESENSE_API_KEY\" \"\$TYPESENSE_URL$path\" $*"
}
ts "$P" /collections -X POST -d "'{\"name\":\"products\",\"fields\":[{\"name\":\"title\",\"type\":\"string\"}]}'" >/dev/null
ts "$P" /collections/products/documents -X POST -d "'{\"id\":\"1\",\"title\":\"Modrá konvice\"}'" >/dev/null
contains "the site's Typesense finds with a typo" "$(ts "$P" '/collections/products/documents/search?q=konvyce&query_by=title')" '"found":1'
contains "the old server serves it" "$(page "$P" /)" '"host":"wsm-primary","rows":["seed"],"greeting":"before","file":"first","memory":"384M"'
end_scenario

# ---------------------------------------------------------------- pairing
begin_scenario pairing "the offer for the new server, the code, and nobody else"
code=$(tinker "$P" "echo app(App\\Actions\\Server\\ManageTransfer::class)->offer('$SIP')['code'];")
contains "a code for the new server's address" "$code" "WSPT1-"
check "the port is open for the new server only" on "$P" bash -c "ufw status | grep 7444 | grep -q '$SIP'"
docker exec "$D" bash -c "timeout 5 bash -c '</dev/tcp/$PIP/7444'" 2>/dev/null && bad "a third machine reaches the transfer port" || ok "a third machine does not reach the transfer port"
out=$(tinker "$S" "echo json_encode(app(App\\Actions\\Server\\ManageTransfer::class)->connect('$PIP', 7444, '$code')['source']['address'] ?? 'none');")
contains "the new server connects with the code" "$out" "$PIP"
out=$(tinker "$S" "echo json_encode(collect(app(App\\Actions\\Server\\ManageTransfer::class)->sourceSites(true))->pluck('domain'));")
contains "it sees the old server's sites" "$out" "$DOM"
out=$(agent_out "$P" transfer.status)
lacks "the code is used up" "$out" '"offer"'
end_scenario

# ---------------------------------------------------------------- copy
begin_scenario copy "the copy, and the site answering on the new server"
tinker "$S" "app(App\\Actions\\Server\\ManageTransfer::class)->begin(['$DOM']); echo 'started';" >/dev/null
if await_status 900 synced; then ok "copied (status synced)"; else bad "the copy did not finish" "$(transfer_field error)"; fi
contains "the new server serves it from the copied data, with the same database account" "$(page "$S" /)" '"host":"wsm-standby","rows":["seed"],"greeting":"before","file":"first","memory":"384M"'
contains "the alias came along" "$(page "$S" / -H "Host: www.$DOM")" '"rows":["seed"]'
expect "the protected area asks for the password" "$(page "$S" /admin/ -o /dev/null -w '%{http_code}')" 401
code_auth=$(page "$S" /admin/ -u boss:Tajne-heslo-1 -o /dev/null -w '%{http_code}')
[[ $code_auth != 401 ]] && ok "the protected area takes the old password ($code_auth)" || bad "the password does not work on the new server"
expect "PostgreSQL's data" "$(on "$S" runuser -u postgres -- psql -tAq -d c1_shoppg -c 'SELECT v FROM t')" pg-seed
pgpw=$(on "$P" bash -c "runuser -u postgres -- psql -tAq -c \"SELECT rolpassword FROM pg_authid WHERE rolname='c1_shoppg'\"")
expect "PostgreSQL's owner has the old password (its hash)" "$(on "$S" bash -c "runuser -u postgres -- psql -tAq -c \"SELECT rolpassword FROM pg_authid WHERE rolname='c1_shoppg'\"")" "$pgpw"
out=$(tinker "$S" "\$c = App\\Models\\Client::where('email','it@shop.firma.local')->first(); \$u = App\\Models\\User::where('email','jana@shop.firma.local')->first(); echo (\$c?->package?->name).' '.(Illuminate\\Support\\Facades\\Hash::check('Jana-heslo-2026', \$u?->password ?? '') ? 'login' : 'nologin').' '.App\\Models\\Site::acrossClients()->where('domain','$DOM')->value('client_id').'='.\$c?->id;")
[[ $out =~ ^Business\ login\ ([0-9]+)=([0-9]+)$ && ${BASH_REMATCH[1]} == "${BASH_REMATCH[2]}" ]] && ok "client, package and the client's login came along ($out)" || bad "client/login" "$out"
contains "the cron job came along" "$(agent_out "$S" cron.list "{\"domain\":\"$DOM\"}")" "cron.php"
check "its files belong to the site user" on "$S" bash -c "[[ \$(stat -c %U /srv/sites/$DOM/shared/note.txt) == $USERNAME ]]"
expect "the nearest vector, through the HNSW index, on the new server" "$(on "$S" runuser -u postgres -- psql -tAq -d c1_shoppg -c "SET enable_seqscan = off; SELECT id FROM items ORDER BY embedding OPERATOR(public.<->) '[1,0,0]' LIMIT 2" | tr '\n' ' ')" "1 3 "
contains "with the index" "$(on "$S" runuser -u postgres -- psql -tAq -d c1_shoppg -c "SELECT indexdef FROM pg_indexes WHERE indexname = 'items_hnsw'")" "USING hnsw"
expect "the panel knows the database uses pgvector" "$(tinker "$S" "echo (int) App\\Models\\Database::acrossClients()->where('name','c1_shoppg')->value('pgvector');")" 1
expect "the site has Typesense here too" "$(tinker "$S" "echo App\\Models\\Site::acrossClients()->where('domain','$DOM')->value('typesense_mb');")" 128
contains "its own instance answers with the key in the site's .env" "$(ts "$S" /health)" '"ok":true'
kp=$(on "$P" sed -n 's/^TYPESENSE_API_KEY=//p' /srv/sites/$DOM/shared/.env)
ks=$(on "$S" sed -n 's/^TYPESENSE_API_KEY=//p' /srv/sites/$DOM/shared/.env)
[[ -n $ks && $ks != "$kp" ]] && ok "a key of its own, not the old server's" || bad "the Typesense key" "old '$kp' new '$ks'"
contains "its index is empty until the site fills it (scout:import)" "$(ts "$S" /collections)" '[]'
end_scenario

# ---------------------------------------------------------------- sync again
begin_scenario resync "a second sync carries what changed on the old server"
on "$P" mariadb -uc1_shop "-p$pw" c1_shop -e "INSERT INTO t (v) VALUES ('later');"
on "$P" bash -c "echo second | runuser -u $USERNAME -- tee /srv/sites/$DOM/shared/note.txt >/dev/null"
on "$P" bash -c "echo '$VK_PW' | runuser -u $USERNAME -- valkey-cli --askpass --no-auth-warning -s /run/wspanel-valkey/$USERNAME/valkey.sock SET greeting after" >/dev/null
tinker "$S" "app(App\\Actions\\Server\\ManageTransfer::class)->sync(App\\Models\\SiteTransfer::where('domain','$DOM')->latest('id')->first()); echo 'ok';" >/dev/null
if await_status 600 synced; then ok "synced again"; else bad "the second sync" "$(transfer_field error)"; fi
contains "the new data is on the new server" "$(page "$S" /)" '"rows":["seed","later"],"greeting":"after","file":"second"'
contains "after the sync the site's .env still points at this server's Typesense" "$(ts "$S" /health)" '"ok":true'
expect "and the vectors are still there" "$(on "$S" runuser -u postgres -- psql -tAq -d c1_shoppg -c 'SELECT count(*) FROM items')" 3
end_scenario

# ---------------------------------------------------------------- switch
begin_scenario switch "the switch: the old server passes the site's requests on"
on "$P" mariadb -uc1_shop "-p$pw" c1_shop -e "INSERT INTO t (v) VALUES ('last');"
tinker "$S" "app(App\\Actions\\Server\\ManageTransfer::class)->switchOver(App\\Models\\SiteTransfer::where('domain','$DOM')->latest('id')->first()); echo 'ok';" >/dev/null
if await_status 600 switched; then ok "switched"; else bad "the switch" "$(transfer_field error)"; fi
contains "the old server's address now answers from the new server, with the last write" "$(page "$P" /)" '"host":"wsm-standby","rows":["seed","later","last"]'
contains "the alias too" "$(page "$P" / -H "Host: www.$DOM")" '"host":"wsm-standby"'
expect "the protected area through the old server" "$(page "$P" /admin/ -o /dev/null -w '%{http_code}')" 401
check "the old server checks the new one's certificate" on "$P" grep -q "tls_trust_pool file" /etc/panel-proxy/sites/$DOM.caddy
lacks "and never skips the check" "$(on "$P" cat /etc/panel-proxy/sites/$DOM.caddy)" "insecure"
contains "the old server lists the site as moved" "$(agent_out "$P" transfer.status)" "\"domain\":\"$DOM\",\"since\""
end_scenario

# ---------------------------------------------------------------- back and again
begin_scenario back "back to the old server, then the switch again and finish"
tinker "$S" "app(App\\Actions\\Server\\ManageTransfer::class)->cancelSwitch(App\\Models\\SiteTransfer::where('domain','$DOM')->latest('id')->first()); echo 'ok';" >/dev/null
contains "the old server serves the site itself again" "$(page "$P" /)" '"host":"wsm-primary"'
tinker "$S" "app(App\\Actions\\Server\\ManageTransfer::class)->switchOver(App\\Models\\SiteTransfer::where('domain','$DOM')->latest('id')->first()); echo 'ok';" >/dev/null
if await_status 600 switched; then ok "switched again"; else bad "the second switch" "$(transfer_field error)"; fi
out=$(tinker "$S" "\$t = App\\Models\\SiteTransfer::where('domain','$DOM')->latest('id')->first(); app(App\\Actions\\Server\\ManageTransfer::class)->finish(\$t, true); echo \$t->fresh()->status;")
expect "finished" "$out" done
contains "the site still answers on the new server" "$(page "$S" /)" '"host":"wsm-standby"'
out=$(tinker "$S" "app(App\\Actions\\Server\\ManageTransfer::class)->disconnect(); echo 'ok';")
expect "the new server disconnects" "$out" ok
check "the old server's port closes for it" on "$P" bash -c "! ufw status | grep 7444 | grep -q '$SIP'"
end_scenario

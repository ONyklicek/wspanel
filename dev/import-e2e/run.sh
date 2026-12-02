#!/usr/bin/env bash
# Sites from another hosting server over SSH (Server → Přenos webů → Z jiného
# serveru), end to end with Docker: a WSPanel installed by install.sh (the
# mirror suite's cluster; its standby is the new server) and a plain Debian
# laid out as a cPanel server (userdata, a WordPress-like site with its
# database under the account's prefix, Redis, cron, mailboxes) that also has
# a Laravel-like project outside the panel.
#
#   the host key confirmed before anything is read, the probe, the copy, the
#   site answering here from its copied data (wp-config.php pointed at the
#   new database), a Laravel project with its own .env and storage, a second
#   sync, finish.
#
#   make agent-build && dev/import-e2e/run.sh [--keep] [--reuse]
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
ARTIFACTS=$ROOT/var/import-e2e/$RUN
mkdir -p "$ARTIFACTS"
NEW=$S   # the WSPanel the sites move to
OLD=$D   # the other hosting server
BLOG=blog.firma.local
APP=app.firma.local

finish() {
	local rc=$?
	SCENARIO=${SCENARIO:-setup}
	if ((SCENARIO_FAILED)); then
		docker exec "$NEW" journalctl -u panel-agent --no-pager -n 300 >"$ARTIFACTS/agent.log" 2>&1
		docker exec "$NEW" bash -c 'tail -200 /srv/panel/shared/storage/logs/laravel*.log' >"$ARTIFACTS/panel.log" 2>&1
	fi
	write_junit "$ARTIFACTS/junit.xml"
	((KEEP)) || remove_cluster
	summary || rc=1
	printf 'results: %s\n' "$ARTIFACTS"
	exit "$rc"
}
trap finish EXIT
trap 'exit 130' INT TERM

tinker() { docker exec -i "$1" runuser -u panel -- php /srv/panel/current/artisan tinker --no-ansi 2>&1 <<<"$2" | sed -e 's/^= //' | grep -v '^$' | tail -1; }
page() { # page DOMAIN PATH [CURL ARGS]: the site on the new server
	local dom=$1 path=$2
	shift 2
	docker exec "$NEW" curl -sk --max-time 15 --resolve "$dom:443:127.0.0.1" --resolve "www.$dom:443:127.0.0.1" "$@" "https://$dom$path"
}
field() { tinker "$NEW" "echo App\\Models\\SiteTransfer::query()->where('domain','$1')->latest('id')->value('$2');"; }
await_status() { # await_status SECS DOMAIN STATUS
	local end=$((SECONDS + $1)) st
	while ((SECONDS < end)); do
		st=$(field "$2" status)
		[[ $st == "$3" ]] && return 0
		[[ $st == failed ]] && { log "failed: $(field "$2" error)"; return 1; }
		sleep 5
	done
	return 1
}
M="app(\\App\\Actions\\Server\\ManageImport::class)"
T="app(\\App\\Actions\\Server\\ManageTransfer::class)"

setup_cluster

# ---------------------------------------------------------------- the old server
begin_scenario old-server "a cPanel-like server with a WordPress, Redis, cron, mail, and a Laravel project"
docker exec "$OLD" bash -c 'apt-get install -y -q mariadb-server redis-server rsync cron >/dev/null 2>&1
  (pgrep -x mariadbd >/dev/null || (mkdir -p /run/mysqld && chown mysql: /run/mysqld && (mariadbd-safe >/dev/null 2>&1 &)))
  (pgrep -x redis-server >/dev/null || redis-server --port 6379 --requirepass "Redis-heslo-9" --daemonize yes >/dev/null)
  for i in $(seq 1 30); do mysql -NBe "select 1" >/dev/null 2>&1 && break; sleep 1; done' && ok "MariaDB, Redis, rsync" || bad "packages"
docker exec -i "$OLD" bash -s <<'SETUP'
set -e
id jan >/dev/null 2>&1 || useradd -m -s /bin/bash jan
mkdir -p /var/cpanel/userdata/jan /home/jan/public_html /home/jan/mail/blog.firma.local/info /home/jan/mail/blog.firma.local/sales
cat >/var/cpanel/userdata/jan/blog.firma.local <<EOF
---
documentroot: /home/jan/public_html
phpversion: ea-php84
serveralias: www.blog.firma.local
servername: blog.firma.local
EOF
echo "main_domain: blog.firma.local" >/var/cpanel/userdata/jan/main
mysql -e "CREATE DATABASE IF NOT EXISTS jan_wp1; CREATE USER IF NOT EXISTS 'jan_wp'@'localhost' IDENTIFIED BY 'Stare-heslo-1'; GRANT ALL ON jan_wp1.* TO 'jan_wp'@'localhost';
  CREATE TABLE IF NOT EXISTS jan_wp1.wp_posts (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(80)); INSERT INTO jan_wp1.wp_posts (title) VALUES ('Ahoj z cPanelu');
  CREATE DATABASE IF NOT EXISTS appdb; CREATE TABLE IF NOT EXISTS appdb.items (v VARCHAR(40)); INSERT INTO appdb.items VALUES ('laravel-row');"
cat >/home/jan/public_html/wp-config.php <<'EOF'
<?php
define( 'DB_NAME', 'jan_wp1' );
define( 'DB_USER', 'jan_wp' );
define( 'DB_PASSWORD', 'Stare-heslo-1' );
define( 'DB_HOST', 'localhost' );
EOF
cat >/home/jan/public_html/index.php <<'EOF'
<?php
require __DIR__.'/wp-config.php';
$db = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME, DB_USER, DB_PASSWORD);
echo json_encode(['host' => gethostname(), 'db' => DB_NAME, 'posts' => $db->query('SELECT title FROM wp_posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'upload' => trim(@file_get_contents(__DIR__.'/wp-content/uploads/a.txt'))]);
EOF
mkdir -p /home/jan/public_html/wp-content/uploads && echo first-upload >/home/jan/public_html/wp-content/uploads/a.txt
# a setuid file and a device: neither may arrive as such
cp /bin/true /home/jan/public_html/suid-test && chmod 4755 /home/jan/public_html/suid-test
chown -R jan: /home/jan
echo '*/5 * * * * php /home/jan/public_html/wp-cron.php' | crontab -u jan -
redis-cli -a Redis-heslo-9 --no-auth-warning SET greeting z-redisu >/dev/null
echo "requirepass Redis-heslo-9" >/etc/redis/redis.conf.wsp && cat /etc/redis/redis.conf.wsp >>/etc/redis/redis.conf
# The Laravel project outside the panel.
mkdir -p /var/www/app/public /var/www/app/storage/app /var/www/app/vendor
echo '<?php // artisan' >/var/www/app/artisan
printf 'APP_NAME=Imported\nDB_CONNECTION=mysql\nDB_DATABASE=appdb\nDB_USERNAME=root\nDB_PASSWORD=\n' >/var/www/app/.env
echo stored-file >/var/www/app/storage/app/s.txt
cat >/var/www/app/public/index.php <<'EOF'
<?php
$e = parse_ini_string(preg_replace('/^#.*$/m', '', file_get_contents(dirname(__DIR__).'/.env')), false, INI_SCANNER_RAW);
$db = new PDO('mysql:host='.$e['DB_HOST'].';port='.$e['DB_PORT'].';dbname='.$e['DB_DATABASE'], $e['DB_USERNAME'], $e['DB_PASSWORD']);
echo json_encode(['app' => $e['APP_NAME'], 'items' => $db->query('SELECT v FROM items')->fetchAll(PDO::FETCH_COLUMN), 'storage' => trim(file_get_contents(dirname(__DIR__).'/storage/app/s.txt'))]);
EOF
SETUP
ok "laid out"
end_scenario

# ---------------------------------------------------------------- the key and the probe
begin_scenario probe "the host key confirmed first, then the sites"
pub=$(tinker "$NEW" "echo $M->publicKey();")
contains "the new server has a key of its own" "$pub" "ssh-ed25519 "
docker exec "$OLD" bash -c "mkdir -p /root/.ssh && chmod 700 /root/.ssh && echo '$pub' >>/root/.ssh/authorized_keys && chmod 600 /root/.ssh/authorized_keys"
out=$(tinker "$NEW" "echo json_encode($M->probe('$DIP', 22, 'root'));")
contains "an unknown host key is shown, not trusted" "$out" '"trusted":false'
fp=$(docker exec "$OLD" ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub | awk '{print $2}')
contains "the fingerprint shown is the server's own" "$out" "${fp//\//\\/}"
out=$(tinker "$NEW" "echo json_encode($M->probe('$DIP', 22, 'root', 'SHA256:not-this-one'));")
contains "a wrong fingerprint is not pinned" "$out" '"trusted":false'
out=$(tinker "$NEW" "echo json_encode($M->probe('$DIP', 22, 'root', '$fp'));")
contains "confirmed: the panel is recognised" "$out" '"panel":"cpanel"'
contains "the WordPress and its database from wp-config.php" "$out" '"domain":"blog.firma.local","path":"\/home\/jan\/public_html","php":"8.4","framework":"php","config":"\/home\/jan\/public_html\/wp-config.php","aliases":["www.blog.firma.local"],"databases":[{"engine":"mariadb","name":"jan_wp1"}],"mailboxes":2'
contains "root reaches the databases" "$out" '"dump":"root"'
contains "Redis is found" "$out" '"redis_port":6379'
contains "the account's cron" "$out" "wp-cron.php"
site=$(tinker "$NEW" "echo json_encode($M->probeSite('$DIP', 22, 'root', '$APP', '/var/www/app/public'));")
contains "a Laravel project outside the panel" "$site" '"framework":"laravel","project":"\/var\/www\/app"'
end_scenario

# ---------------------------------------------------------------- the copy
begin_scenario copy "the copy, and the sites answering here"
tinker "$NEW" "\$p = $M->probe('$DIP', 22, 'root'); $M->begin(['host' => '$DIP', 'port' => 22, 'user' => 'root'], \$p, ['$BLOG'], ['clients' => true, 'redis' => true]); echo 'ok';" >/dev/null
tinker "$NEW" "\$p = $M->probeSite('$DIP', 22, 'root', '$APP', '/var/www/app/public'); $M->begin(['host' => '$DIP', 'port' => 22, 'user' => 'root'], \$p, ['$APP'], ['clients' => false]); echo 'ok';" >/dev/null
if await_status 900 "$BLOG" synced; then ok "the WordPress copied"; else bad "the WordPress copy" "$(field "$BLOG" error)"; fi
if await_status 900 "$APP" synced; then ok "the Laravel project copied"; else bad "the Laravel copy" "$(field "$APP" error)"; fi
out=$(page "$BLOG" /)
contains "the WordPress answers here from its copied data" "$out" '"posts":["Ahoj z cPanelu"],"upload":"first-upload"'
[[ $out =~ \"db\":\"c[0-9]+_wp1\" ]] && ok "wp-config.php names the new database (${BASH_REMATCH[0]})" || bad "wp-config.php" "$out"
contains "the alias came along" "$(page "$BLOG" / -H "Host: www.$BLOG")" '"posts":["Ahoj z cPanelu"]'
check "the client is the account" bash -c "[[ \$(docker exec -i $NEW runuser -u panel -- php /srv/panel/current/artisan tinker --no-ansi <<<\"echo App\\\\Models\\\\Site::acrossClients()->where('domain','$BLOG')->first()->client?->name;\" | tail -1) == *jan* ]]"
home=/srv/sites/$BLOG
check "no file here belongs to anyone but the site" docker exec "$NEW" bash -c "! find $home -xdev ! -user web_blog_firma_local | grep -q ."
check "the setuid bit did not come" docker exec "$NEW" bash -c "f=\$(readlink -f $home/current)/public/suid-test; [[ -f \$f && ! -u \$f ]]"
check "the Redis keys came" docker exec "$NEW" bash -c "pw=\$(sed -n 's/^requirepass //p' /etc/panel-sites/valkey-auth/web_blog_firma_local.conf); [[ \$(echo \"\$pw\" | runuser -u web_blog_firma_local -- valkey-cli --askpass --no-auth-warning -s /run/wspanel-valkey/web_blog_firma_local/valkey.sock GET greeting) == z-redisu ]]"
notes=$(tinker "$NEW" "echo json_encode(App\\Models\\SiteTransfer::query()->where('domain','$BLOG')->latest('id')->value('notes'), JSON_UNESCAPED_UNICODE);")
contains "the cron job is in the notes" "$notes" "wp-cron.php"
contains "the mailboxes are in the notes" "$notes" "2 po"
out=$(page "$APP" /)
contains "the Laravel project answers with its .env, storage and database" "$out" '"app":"Imported","items":["laravel-row"],"storage":"stored-file"'
check "its .env and storage are the shared ones" docker exec "$NEW" bash -c "[[ \$(readlink /srv/sites/$APP/current/.env) == /srv/sites/$APP/shared/.env && \$(readlink /srv/sites/$APP/current/storage) == /srv/sites/$APP/shared/storage ]]"
end_scenario

# ---------------------------------------------------------------- again
begin_scenario resync "a second sync carries what changed there"
docker exec "$OLD" bash -c "mysql -e \"INSERT INTO jan_wp1.wp_posts (title) VALUES ('Druhy prispevek')\"; echo second-upload >/home/jan/public_html/wp-content/uploads/a.txt; chown jan: /home/jan/public_html/wp-content/uploads/a.txt"
tinker "$NEW" "$T->sync(App\\Models\\SiteTransfer::where('domain','$BLOG')->latest('id')->first()); echo 'ok';" >/dev/null
if await_status 600 "$BLOG" synced; then ok "synced again"; else bad "the second sync" "$(field "$BLOG" error)"; fi
out=$(page "$BLOG" /)
contains "the new post and file are here, wp-config still points here" "$out" '"posts":["Ahoj z cPanelu","Druhy prispevek"],"upload":"second-upload"'
[[ $out =~ \"db\":\"c[0-9]+_wp1\" ]] && ok "wp-config.php fixed again after the sync" || bad "wp-config.php after the sync" "$out"
check "old releases are pruned" docker exec "$NEW" bash -c "(( \$(ls /srv/sites/$BLOG/releases | wc -l) <= 3 ))"
out=$(tinker "$NEW" "\$t = App\\Models\\SiteTransfer::where('domain','$BLOG')->latest('id')->first(); $T->finish(\$t, true); echo \$t->fresh()->status;")
expect "finished" "$out" done
end_scenario

# ---------------------------------------------------------------- pgvector
begin_scenario vector "a Laravel project on PostgreSQL with pgvector"
VEC=vec.firma.local
docker exec -i "$OLD" bash -s >"$ARTIFACTS/old-postgres.log" 2>&1 <<'SETUP' && ok "PostgreSQL with pgvector there" || bad "PostgreSQL there" "$(tail -5 "$ARTIFACTS/old-postgres.log")"
set -e
apt-get install -y -q postgresql postgresql-17-pgvector
pg_ctlcluster 17 main start || true
for i in $(seq 1 30); do runuser -u postgres -- psql -tAc 'select 1' >/dev/null 2>&1 && break; sleep 1; done
runuser -u postgres -- psql -q -c "CREATE ROLE vec LOGIN PASSWORD 'Vec-heslo-1'" -c "CREATE DATABASE vecdb OWNER vec"
runuser -u postgres -- psql -q -d vecdb -c "CREATE EXTENSION vector" -c "CREATE TABLE items (id int PRIMARY KEY, embedding vector(3))" \
  -c "INSERT INTO items VALUES (1, '[1,0,0]'), (2, '[0,1,0]'), (3, '[0.9,0.1,0]')" -c "CREATE INDEX items_hnsw ON items USING hnsw (embedding vector_l2_ops)" \
  -c "ALTER TABLE items OWNER TO vec"
mkdir -p /var/www/vec/public /var/www/vec/storage /var/www/vec/vendor
echo '<?php // artisan' >/var/www/vec/artisan
printf 'APP_NAME=Vectors\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_PORT=5432\nDB_DATABASE=vecdb\nDB_USERNAME=vec\nDB_PASSWORD=Vec-heslo-1\n' >/var/www/vec/.env
echo '<?php echo "vec";' >/var/www/vec/public/index.php
SETUP
probe=$(tinker "$NEW" "echo json_encode($M->probeSite('$DIP', 22, 'root', '$VEC', '/var/www/vec/public'));")
contains "the project's database from its .env" "$probe" '"databases":[{"engine":"postgresql","name":"vecdb"}]'
tinker "$NEW" "\$p = $M->probeSite('$DIP', 22, 'root', '$VEC', '/var/www/vec/public'); $M->begin(['host' => '$DIP', 'port' => 22, 'user' => 'root'], \$p, ['$VEC'], ['clients' => false]); echo 'ok';" >/dev/null
if await_status 600 "$VEC" synced; then bad "copied without pgvector here"; else ok "without pgvector here the copy stops"; fi
contains "and says what to do" "$(field "$VEC" error)" "pgvector"
tinker "$NEW" "app(App\\Actions\\Server\\ManagePgvector::class)->install(); echo 'ok';" >/dev/null
eventually 600 "pgvector installed here" bash -c "docker exec $NEW php /opt/wspanel/dev/agent-call.php pgvector.status | grep -q '\"installed\":true'"
tinker "$NEW" "$T->retry(App\\Models\\SiteTransfer::where('domain','$VEC')->latest('id')->first()); echo 'ok';" >/dev/null
if await_status 900 "$VEC" synced; then ok "copied once pgvector is here"; else bad "the copy with pgvector" "$(field "$VEC" error)"; fi
db=$(tinker "$NEW" "echo App\\Models\\Database::acrossClients()->where('engine','postgresql')->whereHas('site', fn (\$q) => \$q->where('domain','$VEC'))->value('name');")
[[ -n $db ]] && ok "the database here: $db" || bad "the database here" "$db"
expect "the nearest vectors through the HNSW index" "$(docker exec "$NEW" runuser -u postgres -- psql -tAq -d "$db" -c "SET enable_seqscan = off; SELECT id FROM items ORDER BY embedding OPERATOR(public.<->) '[1,0,0]' LIMIT 2" | tr '\n' ' ')" "1 3 "
expect "the extension lives in public" "$(docker exec "$NEW" runuser -u postgres -- psql -tAq -d "$db" -c "SELECT n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname = 'vector'")" public
expect "the panel knows the database uses pgvector" "$(tinker "$NEW" "echo (int) App\\Models\\Database::acrossClients()->where('name','$db')->value('pgvector');")" 1
check "the project's .env names the new database" docker exec "$NEW" grep -qE "^DB_DATABASE=\"?$db\"?$" /srv/sites/$VEC/shared/.env
end_scenario

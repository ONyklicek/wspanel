#!/usr/bin/env bash
# Taking over the sites of the server WSPanel is installed on (install.sh
# --takeover, Server → Přenos webů → Tento server), end to end with Docker:
# a Debian 13 whose Apache (with Debian's PHP-FPM, MariaDB and Redis) serves
# a WordPress-like site on ports 80 and 443.
#
#   the installer refusing such a server without --takeover (Apache keeps
#   serving), the install with it (Apache keeps 80/443, the panel and its
#   edge wait on other ports; a second run keeps it so), the site copied
#   from this server itself and answering on the edge's port, the takeover
#   (Apache stopped, a last sync, the edge on 80/443), the rollback (Apache
#   again), the takeover again and its end.
#
#   make agent-build && dev/takeover-e2e/run.sh [--keep]
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
ROOT=$PWD
ARCH=${ARCH:-amd64}
# shellcheck source=../mirror-e2e/lib.sh
source "$ROOT/dev/mirror-e2e/lib.sh"

KEEP=0
WEB=apache
for arg in "$@"; do
	case $arg in
	--keep) KEEP=1 ;;
	--web=apache | --web=nginx) WEB=${arg#--web=} ;;
	*) die "unknown option: $arg" ;;
	esac
done
[[ -x $ROOT/build/panel-agent-linux-$ARCH ]] || die "build the agent first: make agent-build"
C=wsp-takeover-$WEB
P=$C S=$C
RUN=$(date -u +%Y%m%dT%H%M%SZ)
ARTIFACTS=$ROOT/var/takeover-e2e/$RUN-$WEB
# The old web server: its unit, the Server header it answers with, its name
# (the site's data says "Ahoj z Apache" either way).
if [[ $WEB == nginx ]]; then UNIT=nginx HDR="Server: nginx" NAME=nginx; else UNIT=apache2 HDR="Server: Apache" NAME=Apache; fi
mkdir -p "$ARTIFACTS"
BLOG=blog.firma.local

end_scenario() {
	if ((SCENARIO_FAILED)); then
		docker exec "$C" journalctl -u panel-agent --no-pager -n 200 >"$ARTIFACTS/$SCENARIO-agent.log" 2>&1
		docker exec "$C" bash -c 'tail -100 /srv/panel/shared/storage/logs/laravel*.log; systemctl --failed --no-pager' >"$ARTIFACTS/$SCENARIO-panel.log" 2>&1
	fi
}
finish() {
	local rc=$?
	write_junit "$ARTIFACTS/junit.xml"
	((KEEP)) || docker rm -f "$C" >/dev/null 2>&1
	summary || rc=1
	printf 'results: %s\n' "$ARTIFACTS"
	exit "$rc"
}
trap finish EXIT
trap 'exit 130' INT TERM

tinker() { docker exec -i "$C" runuser -u panel -- php /srv/panel/current/artisan tinker --no-ansi 2>&1 <<<"$1" | sed -e 's/^= //' | grep -v '^$' | tail -1; }
# old_site: what answers plain HTTP on port 80 for the site (its body and Server header).
old_site() { docker exec "$C" curl -s --max-time 10 -D - -H "Host: $BLOG" http://127.0.0.1/; }
# edge PORT PATH: the site through the panel's edge on that HTTPS port.
edge() { docker exec "$C" curl -sk --max-time 15 --resolve "$BLOG:$1:127.0.0.1" "https://$BLOG:$1$2"; }
field() { tinker "echo App\\Models\\SiteTransfer::query()->where('domain','$BLOG')->latest('id')->value('$1');"; }
await_status() { # await_status SECS STATUS
	local end=$((SECONDS + $1)) st
	while ((SECONDS < end)); do
		st=$(field status)
		[[ $st == "$2" ]] && return 0
		[[ $st == failed ]] && { log "failed: $(field error)"; return 1; }
		sleep 5
	done
	return 1
}
phase() { tinker "echo app(App\\Actions\\Server\\ManageTakeover::class)->run()['phase'] ?? 'none';"; }
await_phase() { # await_phase SECS PHASE
	local end=$((SECONDS + $1)) ph
	while ((SECONDS < end)); do
		ph=$(phase)
		[[ $ph == "$2" ]] && return 0
		[[ $ph == failed ]] && { log "failed: $(tinker "echo app(App\\Actions\\Server\\ManageTakeover::class)->run()['error'] ?? '';")"; return 1; }
		sleep 5
	done
	return 1
}
install_panel() { # install_panel EXTRA-ARGS… → the installer's exit code
	docker exec "$C" /opt/wspanel/provision/install.sh --db=mariadb --php=8.4 --local-certs --mail=capture \
		--agent-bin=/opt/wspanel/build/panel-agent-linux-"$ARCH" --panel-source=/opt/wspanel/panel --allow-unenforced-socket-bind "$@"
}
# upgrade_panel: the installer again with the choices it saved (what ./install offers on an upgrade).
upgrade_panel() {
	local flags
	# shellcheck disable=SC2207 # one flag per line, none with spaces (bash 3 on macOS has no mapfile)
	flags=($(docker exec "$C" cat /etc/wspanel/install.flags))
	docker exec "$C" /opt/wspanel/provision/install.sh --agent-bin=/opt/wspanel/build/panel-agent-linux-"$ARCH" --panel-source=/opt/wspanel/panel "${flags[@]}"
}
M="app(\\App\\Actions\\Server\\ManageImport::class)"
K="app(\\App\\Actions\\Server\\ManageTakeover::class)"

# ---------------------------------------------------------------- the server as it is
begin_scenario old-server "Debian 13 with $NAME, PHP-FPM, MariaDB and Redis serving a site"
docker build -q -t "$IMAGE" -f "$ROOT/dev/Dockerfile" "$ROOT/dev" >/dev/null || die "image"
docker rm -f "$C" >/dev/null 2>&1
docker run -d --name "$C" --hostname "$C" --privileged --cgroupns=host --tmpfs /run --tmpfs /run/lock --tmpfs /tmp \
	-v /sys/fs/cgroup:/sys/fs/cgroup:rw -v "$ROOT:/opt/wspanel:ro" "$IMAGE" >/dev/null || die "container"
wait_until 60 docker exec "$C" systemctl is-system-running --quiet --wait
docker exec -i "$C" bash -s >"$ARTIFACTS/old-server.log" 2>&1 <<'SETUP' || die "the old server"
set -e
apt-get update -q
apt-get install -y -q php8.4-fpm php8.4-mysql mariadb-server redis-server rsync cron
systemctl enable --now mariadb php8.4-fpm redis-server
for i in $(seq 1 30); do mysql -NBe 'select 1' >/dev/null 2>&1 && break; sleep 1; done
id jan >/dev/null 2>&1 || useradd -m -s /bin/bash jan
mkdir -p /var/www/blog/wp-content/uploads
mysql -e "CREATE DATABASE IF NOT EXISTS blogdb; CREATE USER IF NOT EXISTS 'blog'@'localhost' IDENTIFIED BY 'Blog-heslo-1'; GRANT ALL ON blogdb.* TO 'blog'@'localhost';
  CREATE TABLE IF NOT EXISTS blogdb.wp_posts (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(80)); INSERT INTO blogdb.wp_posts (title) VALUES ('Ahoj z Apache');"
cat >/var/www/blog/wp-config.php <<'EOF'
<?php
define( 'DB_NAME', 'blogdb' );
define( 'DB_USER', 'blog' );
define( 'DB_PASSWORD', 'Blog-heslo-1' );
define( 'DB_HOST', 'localhost' );
EOF
cat >/var/www/blog/index.php <<'EOF'
<?php
require __DIR__.'/wp-config.php';
$db = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME, DB_USER, DB_PASSWORD);
echo json_encode(['db' => DB_NAME, 'posts' => $db->query('SELECT title FROM wp_posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'upload' => trim(@file_get_contents(__DIR__.'/wp-content/uploads/a.txt'))]);
EOF
echo first-upload >/var/www/blog/wp-content/uploads/a.txt
chown -R jan: /var/www/blog
redis-cli SET greeting z-redisu >/dev/null
SETUP
if [[ $WEB == nginx ]]; then
	docker exec -i "$C" bash -s >>"$ARTIFACTS/old-server.log" 2>&1 <<'SETUP' || die "nginx"
set -e
apt-get install -y -q nginx
cat >/etc/nginx/sites-available/blog <<'EOF'
server {
    listen 80;
    server_name blog.firma.local www.blog.firma.local;
    root /var/www/blog;
    index index.php;
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
}
EOF
ln -sf /etc/nginx/sites-available/blog /etc/nginx/sites-enabled/blog
systemctl enable --now nginx
systemctl restart php8.4-fpm nginx
SETUP
else
	docker exec -i "$C" bash -s >>"$ARTIFACTS/old-server.log" 2>&1 <<'SETUP' || die "Apache"
set -e
apt-get install -y -q apache2
a2enmod -q proxy_fcgi setenvif ssl
cat >/etc/apache2/sites-available/blog.conf <<'EOF'
<VirtualHost *:80>
    ServerName blog.firma.local
    ServerAlias www.blog.firma.local
    DocumentRoot /var/www/blog
    DirectoryIndex index.php
    <FilesMatch \.php$>
        SetHandler "proxy:unix:/run/php/php8.4-fpm.sock|fcgi://localhost"
    </FilesMatch>
</VirtualHost>
EOF
a2ensite -q blog default-ssl
systemctl enable --now apache2
systemctl restart php8.4-fpm apache2
SETUP
fi
out=$(old_site)
contains "$NAME serves the site" "$out" '"posts":["Ahoj z Apache"]'
contains "it is $NAME that answers" "$out" "$HDR"
end_scenario

# ---------------------------------------------------------------- the guard
begin_scenario guard "a usual install refuses a server whose web server serves sites"
out=$(install_panel 2>&1)
rc=$?
expect "the installer stops" "$([[ $rc -ne 0 ]] && echo stopped)" stopped
contains "and says why" "$out" "$UNIT.service"
contains "and what to do" "$out" "--takeover"
check "nothing of the panel was installed" docker exec "$C" bash -c '! test -e /etc/panel-agent/agent.json && ! dpkg -s frankenphp >/dev/null 2>&1'
contains "$NAME still serves the site" "$(old_site)" '"posts":["Ahoj z Apache"]'
end_scenario

# ---------------------------------------------------------------- the install
begin_scenario install "--takeover: the panel beside $NAME"
if install_panel --takeover >"$ARTIFACTS/install.log" 2>&1; then ok "installed"; else
	tail -30 "$ARTIFACTS/install.log"
	die "the install failed"
fi
contains "the installer says how to go on" "$(tail -8 "$ARTIFACTS/install.log")" "Převzít provoz"
out=$(old_site)
contains "$NAME still serves the site on port 80" "$out" '"posts":["Ahoj z Apache"]'
contains "it is still $NAME" "$out" "$HDR"
check "Debian's PHP-FPM pool the site uses is kept" docker exec "$C" test -f /etc/php/8.4/fpm/pool.d/www.conf
check "$NAME is neither masked nor disabled" docker exec "$C" bash -c "[[ \$(systemctl is-enabled $UNIT) == enabled ]]"
check "the edge keeps off 80 and 443" docker exec "$C" bash -c '! ss -Hltnp "( sport = :80 or sport = :443 )" | grep -q frankenphp'
check "the panel answers on 8443 (at the server's address)" docker exec "$C" bash -c 'ip=$(hostname -I | cut -d" " -f1); [[ $(curl -sk -o /dev/null -w "%{http_code}" https://$ip:8443/login) == 200 ]]'
contains "the panel's port is kept for upgrades" "$(docker exec "$C" cat /etc/wspanel/install.flags)" "--panel-port=8443"
state=$(docker exec "$C" cat /var/lib/panel-agent/takeover.json)
contains "the takeover waits" "$state" '"state": "pending"'
contains "for $NAME" "$state" "\"$UNIT.service\""
check "the firewall lets the copies be checked on 8444" docker exec "$C" bash -c 'ufw status | grep -q "^8444/tcp"'
if upgrade_panel >"$ARTIFACTS/reinstall.log" 2>&1; then ok "a second run (an upgrade) goes through"; else bad "a second run" "$(tail -5 "$ARTIFACTS/reinstall.log")"; fi
contains "and leaves $NAME serving" "$(old_site)" '"posts":["Ahoj z Apache"]'
check "and the edge aside" docker exec "$C" bash -c '! ss -Hltnp "sport = :443" | grep -q frankenphp'
end_scenario

# ---------------------------------------------------------------- the copy
begin_scenario copy "the site copied from this server itself"
probe=$(tinker "echo json_encode($K->probe());")
contains "the probe finds $NAME's site" "$probe" '"domain":"blog.firma.local","path":"\/var\/www\/blog"'
contains "with its database" "$probe" '"databases":[{"engine":"mariadb","name":"blogdb"}]'
contains "and the Redis" "$probe" '"redis_port":6379'
tinker "$M->begin(App\\Actions\\Server\\ManageTakeover::LOCAL, $K->probe(), ['$BLOG'], ['redis' => true]); echo 'ok';" >/dev/null
if await_status 900 synced; then ok "copied"; else bad "the copy" "$(field error)"; fi
expect "the source is this server" "$(field source)" "tento server"
out=$(edge 8444 /)
contains "the copy answers on the edge's port from its own database" "$out" '"posts":["Ahoj z Apache"],"upload":"first-upload"'
lacks "wp-config.php no longer names the original database" "$out" '"db":"blogdb"'
contains "$NAME still serves its own" "$(old_site)" "$HDR"
check "the edge answers the copy on 8444, not on 443" docker exec "$C" bash -c 'ss -Hltnp "sport = :8444" | grep -q frankenphp && ! ss -Hltnp "sport = :443" | grep -q frankenphp'
check "the copy belongs to the site's user" docker exec "$C" bash -c "! find /srv/sites/$BLOG -xdev ! -user web_blog_firma_local | grep -q ."
check "the Redis keys came" docker exec "$C" bash -c "pw=\$(sed -n 's/^requirepass //p' /etc/panel-sites/valkey-auth/web_blog_firma_local.conf); [[ \$(echo \"\$pw\" | runuser -u web_blog_firma_local -- valkey-cli --askpass --no-auth-warning -s /run/wspanel-valkey/web_blog_firma_local/valkey.sock GET greeting) == z-redisu ]]"
out=$(tinker "try { app(App\\Actions\\Server\\ManageTransfer::class)->finish(App\\Models\\SiteTransfer::where('domain','$BLOG')->first()); echo 'finished'; } catch (Throwable \$e) { echo 'refused'; }")
expect "it is not finished on its own (the takeover does that)" "$out" refused
end_scenario

# ---------------------------------------------------------------- the comparison
begin_scenario compare "a copy that answers otherwise than $NAME stops the takeover before $NAME does"
out=$(tinker "echo json_encode($K->check()['sites'][0]);")
contains "$NAME has no HTTPS for the site: asked over HTTP" "$out" '"old":{"ms":'
contains "and the answers agree" "$out" '"ok":true'
contains "the old answer is plain HTTP" "$out" '"scheme":"http"'
# Apache now sends the home page elsewhere; the copy (its files synced, not Apache's vhost) does not.
since=$(docker exec "$C" systemctl show -p ActiveEnterTimestamp --value $UNIT)
if [[ $WEB == nginx ]]; then
	docker exec "$C" bash -c "sed -i 's|    index index.php;|    index index.php;\n    location = / { return 302 /cs/; }|' /etc/nginx/sites-available/blog && systemctl reload nginx"
else
	docker exec "$C" bash -c "sed -i 's|DirectoryIndex index.php|DirectoryIndex index.php\n    RedirectMatch 302 ^/\$ /cs/|' /etc/apache2/sites-available/blog.conf && systemctl reload apache2"
fi
tinker "$K->switchOver(); echo 'ok';" >/dev/null
if await_phase 900 failed; then ok "the takeover stopped"; else bad "the takeover went on" "$(phase)"; fi
err=$(tinker "echo $K->run()['error'];")
contains "it says which site and why" "$err" "původní server vrací HTTP 302, panel HTTP 200"
expect "in the comparison" "$(tinker "echo $K->run()['failed_in'];")" checking
expect "$NAME was never stopped" "$(docker exec "$C" systemctl show -p ActiveEnterTimestamp --value $UNIT)" "$since"
contains "$NAME serves the site meanwhile" "$(old_site)" "$HDR"
docker exec "$C" bash -c "sed -i '/RedirectMatch 302/d; /return 302/d' /etc/apache2/sites-available/blog.conf /etc/nginx/sites-available/blog 2>/dev/null; systemctl reload $UNIT"
end_scenario

# ---------------------------------------------------------------- the takeover
begin_scenario switch "the takeover: $NAME stops, a last sync, the edge on 80 and 443"
docker exec "$C" bash -c "mysql -e \"INSERT INTO blogdb.wp_posts (title) VALUES ('Po kopii')\"; echo second-upload >/var/www/blog/wp-content/uploads/a.txt"
tinker "$K->switchOver(); echo 'ok';" >/dev/null
if await_phase 900 done; then ok "taken over"; else bad "the takeover" "$(phase)"; fi
expect "with nothing to warn about" "$(tinker "echo json_encode($K->run()['warnings']);")" '[]'
down=$(tinker "echo $K->downtime();")
if [[ $down =~ ^[0-9]+$ ]] && ((down < 120)); then ok "the sites were down for ${down} s"; else bad "the downtime" "$down"; fi
out=$(tinker "echo json_encode($K->lastCheck());")
contains "the site was asked again on 443" "$out" '"port":443'
contains "and answers" "$out" '"ok":true'
out=$(edge 443 /)
contains "the edge serves the site on 443 with what changed after the copy" "$out" '"posts":["Ahoj z Apache","Po kopii"],"upload":"second-upload"'
check "port 80 is the edge's (a redirect to HTTPS)" docker exec "$C" bash -c "[[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: $BLOG' http://127.0.0.1/) == 308 ]]"
check "$NAME is stopped and masked" docker exec "$C" bash -c "! systemctl is-active --quiet $UNIT && [[ \$(systemctl is-enabled $UNIT) == masked ]]"
expect "the site is finished" "$(field status)" done
contains "the agent knows" "$(docker exec "$C" cat /var/lib/panel-agent/takeover.json)" '"state": "switched"'
end_scenario

# ---------------------------------------------------------------- the way back
begin_scenario rollback "the rollback: $NAME serves again, the copy stays"
tinker "$K->rollback(); echo 'ok';" >/dev/null
eventually 60 "$NAME serves the site again" bash -c "docker exec $C curl -s -D - -H 'Host: $BLOG' http://127.0.0.1/ | grep -q '$HDR'"
check "the edge is aside again" docker exec "$C" bash -c 'ss -Hltnp "sport = :8444" | grep -q frankenphp && ! ss -Hltnp "sport = :443" | grep -q frankenphp'
contains "the copy still answers on 8444" "$(edge 8444 /)" '"posts":["Ahoj z Apache","Po kopii"]'
expect "ready to be taken over again" "$(field status)" synced
end_scenario

# ---------------------------------------------------------------- again, and the end
begin_scenario finish "taken over again, then finished"
tinker "$K->switchOver(); echo 'ok';" >/dev/null
if await_phase 900 done; then ok "taken over again"; else bad "the second takeover" "$(phase)"; fi
contains "the edge serves the site" "$(edge 443 /)" '"posts":["Ahoj z Apache","Po kopii"]'
tinker "$K->finish(); echo 'ok';" >/dev/null
check "the takeover is over" docker exec "$C" bash -c '! test -e /var/lib/panel-agent/takeover.json'
check "the checking port is closed" docker exec "$C" bash -c '! ufw status | grep -q "^8444/tcp"'
check "$NAME stays masked" docker exec "$C" bash -c "[[ \$(systemctl is-enabled $UNIT) == masked ]]"
if upgrade_panel >"$ARTIFACTS/upgrade.log" 2>&1; then ok "an upgrade after the takeover goes through"; else bad "the upgrade" "$(tail -5 "$ARTIFACTS/upgrade.log")"; fi
contains "and the site is still served" "$(edge 443 /)" '"posts":["Ahoj z Apache","Po kopii"]'
end_scenario

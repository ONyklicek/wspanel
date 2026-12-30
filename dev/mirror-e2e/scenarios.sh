# shellcheck shell=bash disable=SC2016
# The scenarios. Each starts from the baseline (cluster.sh) and leaves the
# cluster in whatever state it tested; the next one restores the baseline.
# pairing and replication always run first: every other scenario needs a
# paired mirror with data.
#
# macOS runs this with bash 3.2: there "$(cmd "$x" "{a,b}")" brace-expands
# the JSON into separate words. Take such output into a variable first
# (o=$(cmd ...); contains NAME "$o" TEXT), as below.

CORE=(pairing replication)
# A code in the right shape (it decodes) that no primary issued.
WELLFORMED_CODE=WSPM1-AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA-AAAAAAAAAAAAAAAAAAAAAAAA
SCENARIOS=(
	wrong-role guard floating-ip windns settings source-guard network-disks local-disk fresh-standby
	partition witness-down standby-down flapping agent-restart reboot certificates promote-by-hand auto-return
	switchover-under-load failover-under-load failover-and-back fenced-reboot power-cut isolation promotion-race
	switchover-incomplete switchover-unsafe switchover-every-layer failover-every-layer storage-move two-primaries switchover-cycles app-slots root-write-on-standby site-domains deleted-site game-servers site-local version unpair
)

describe() {
	case $1 in
	pairing) echo "pairing code, refusals, the mirror port open for the standby only" ;;
	replication) echo "every layer copied: files, MariaDB, PostgreSQL, Valkey; deletes follow" ;;
	wrong-role) echo "every change of role refused where it does not apply, and nothing changes" ;;
	guard) echo "the standby refuses every change of the service, allows the node's own" ;;
	floating-ip) echo "who holds the address, served through it, conflicts, validation" ;;
	windns) echo "Windows DNS points at the floating IP and keeps away from other names" ;;
	settings) echo "both nodes must agree (failover time, floating IP, version)" ;;
	source-guard) echo "an emptied folder on the primary never empties the copy" ;;
	network-disks) echo "a site's network disk: not in the snapshot, not copied, and never deleted from through the standby" ;;
	local-disk) echo "a site's folder on the primary's own disk: not copied, a takeover works without it, back with its data untouched" ;;
	fresh-standby) echo "a standby whose system took the site's numbers, without the tools of a network disk and the primary's printers: a takeover finds everything ready" ;;
	partition) echo "nodes cut apart while both see the witness: no takeover" ;;
	witness-down) echo "the primary down and no witness: no takeover" ;;
	standby-down) echo "the standby fails: the primary serves on without a break" ;;
	flapping) echo "a primary link that drops for seconds, again and again: no change of role" ;;
	agent-restart) echo "an agent restart neither moves the floating IP nor the role" ;;
	certificates) echo "a browser that verifies certificates: no TLS error during a takeover, also with a dead network disk; an internal certificate renewed on the other server stays trusted" ;;
	promote-by-hand) echo "a planned takeover started on the standby: the old primary rejoins by itself, both ways" ;;
	auto-return) echo "the main server fails, comes back, rejoins and gets the service back without a click; not after a planned switchover" ;;
	reboot) echo "a quick reboot of the primary: it serves again, no takeover" ;;
	switchover-under-load) echo "planned switchovers both ways while writing: nothing acknowledged is lost" ;;
	failover-under-load) echo "the primary fails while writing: how much is lost, within bounds" ;;
	fenced-reboot) echo "a fenced node rebooted stays fenced: no sites, read-only, no floating IP" ;;
	power-cut) echo "both nodes lose power, only the primary comes back: it serves after the failover time" ;;
	switchover-cycles) echo "five switchovers in a row, the copy identical after each" ;;
	app-slots) echo "worker, Node and Python sites: the slot that serves comes along in a switchover, back and in a failover" ;;
	site-domains) echo "one Laravel site on two domains: the app routes by the domain it was called on, also after a switchover" ;;
	root-write-on-standby) echo "a root session writes on the standby's replica: detected, seeded again, kept in a dump" ;;
	failover-and-back) echo "the primary fails, the standby takes over, the old one returns, rejoins, switch back" ;;
	isolation) echo "the primary loses its network: it fences itself, the standby takes over" ;;
	promotion-race) echo "the old primary comes back in the middle of a promotion" ;;
	switchover-incomplete) echo "a switchover the standby never completes: the primary serves again" ;;
	switchover-unsafe) echo "a copy that breaks before, or after, the primary stops: nothing is switched, nothing is lost" ;;
	switchover-every-layer) echo "MongoDB, dedicated MariaDB and PostgreSQL, files and Valkey written seconds before a switchover: there, back and there again" ;;
	storage-move) echo "the databases moved to another disk on the primary and on the standby, under load: no takeover, no new filling, nothing lost" ;;
	failover-every-layer) echo "the primary dies while MongoDB and dedicated servers are written: at most a second is lost" ;;
	two-primaries) echo "the mirror's link down while the primary serves: no promotion without a confirmation" ;;
	deleted-site) echo "a site deleted on the other node does not come back" ;;
	game-servers) echo "game servers stay on their node across switchovers" ;;
	site-local) echo "a site left out of the mirror: not copied, parked on the other node, back with its data (switchover, failover, rejoin)" ;;
	version) echo "another WSPanel version blocks the automatic takeover" ;;
	rolling-upgrade) echo "from a published release: the standby, then the primary, upgraded while the sites are asked (--from)" ;;
	unpair) echo "leaving the mirror: replication stops, the floating IP goes" ;;
	esac
}

# ---------------------------------------------------------------- core

scenario_pairing() {
	local code out
	code=$(agent "$P" mirror.init "{\"address\":\"$PIP\",\"peer_address\":\"$SIP\"}" | jqr "$P" .code)
	contains "the primary shows a pairing code" "$code" "WSPM1-"
	o=$(agent_out "$S" mirror.join "{\"primary\":\"$PIP\",\"code\":\"WSPM1-AAAA-BBBB\",\"address\":\"$SIP\"}")
	contains "a damaged code is refused" "$o" "damaged"
	o=$(agent_out "$S" mirror.join "{\"primary\":\"$PIP\",\"code\":\"$WELLFORMED_CODE\",\"address\":\"$SIP\"}")
	lacks "a well-formed code of another primary is refused" "$o" '"role":"standby"'
	expect "the refused standby stays outside a mirror" "$(role "$S")" ""
	expect "and the primary still waits for its standby" "$(mget "$P" '.peer // "none"')" none
	out=$(agent "$S" mirror.join "{\"primary\":\"$PIP\",\"code\":\"$code\",\"address\":\"$SIP\"}")
	contains "the standby pairs" "$out" '"role":"standby"'
	o=$(agent_out "$S" mirror.join "{\"primary\":\"$PIP\",\"code\":\"$code\",\"address\":\"$SIP\"}")
	contains "the code is used up" "$o" "already in a mirror"
	eventually 90 "the primary sees the standby" mget_is "$P" '.status.peer.role' standby
	expect "the mirror port is open only for the standby" "$(on "$P" ufw status | grep -c "7443/tcp.*ALLOW.*$SIP")" 1
	expect "and not for anyone else" "$(on "$P" ufw status | grep "7443/tcp" | grep -vc "$SIP")" 0
	# A client without the mirror's certificate gets no answer from the port.
	never 6 "a client without the mirror's certificate is refused" docker exec "$S" bash -c "curl -sk --max-time 3 https://$PIP:7443/ | grep -q ."
	for c in "$P" "$S"; do
		agent "$c" mirror.settings "{\"witness\":[\"$DIP:22\"],\"failover_after\":$FAILOVER,\"sync_every\":30,\"auto_failover\":true}" >/dev/null &&
			ok "$c: witness $DIP:22, automatic failover after ${FAILOVER}s" || bad "$c: settings"
		contains "$c: floating IP set" "$(agent_out "$c" mirror.vip_set "{\"address\":\"$VIP\"}")" "\"address\":\"$VIP\""
	done
	for c in "$P" "$S"; do
		eventually 30 "$c: the first primary is the main server" mget_is "$c" .home "$(mget "$P" .node_id)"
	done
	# The scenarios bring the nodes back by hand; auto-return sets it again.
	agent "$P" mirror.settings '{"home":""}' >/dev/null
	eventually 30 "the standby takes over the choice of none" mget_is "$S" '.home // ""' ""
	eventually 30 "the primary holds the floating IP" holds "$P"
	expect "each node keeps its own panel" "$(mget "$S" .status.peer.panel_url)" "https://$P.firma.local"
}

scenario_replication() {
	seed_data
	agent "$S" mirror.sync_now >/dev/null
	local l
	for l in version state accounts sites mariadb postgresql kv vip settings; do
		eventually 600 "layer $l in order" layer_ok "$S" "$l"
	done
	eventually 600 "the site's files arrived" docker exec "$S" test -f /srv/sites/shop.firma.local/current/public/index.html
	eventually 300 "the site's Valkey replica runs" docker exec "$S" systemctl is-active --quiet wspanel-mirror-kv-web_shop_firma_local.service
	expect "site user with the primary's uid" "$(on "$S" id -u web_shop_firma_local)" "$(on "$P" id -u web_shop_firma_local)"
	expect "site files copied" "$(on "$S" cat /srv/sites/shop.firma.local/current/public/index.html 2>/dev/null)" hello-from-primary

	write_row "$P" replicated
	eventually 30 "MariaDB replicates within seconds" has_row "$S" replicated
	eventually 30 "PostgreSQL replicates within seconds" pg_has_row "$S" replicated
	sql "$P" "UPDATE t SET v = 'updated' WHERE v = 'seed'"
	eventually 30 "an update replicates" has_row "$S" updated
	sql "$P" "DELETE FROM t WHERE v = 'updated'"
	eventually 30 "a delete replicates" lacks_row "$S" updated
	expect "the MariaDB replica is read-only" "$(on "$S" mariadb -N -e 'SELECT @@read_only')" 1
	expect "PostgreSQL is a hot standby" "$(on "$S" runuser -u postgres -- psql -tAq -c 'SELECT pg_is_in_recovery()')" t
	eventually 30 "Valkey replicates" valkey_is "$S" kv greeting before
	# The key browser on the standby: it reads the replica, which keeps it read-only.
	contains "key browser on the standby reads the replica" "$(agent "$S" kv.exec '{"domain":"shop.firma.local","line":"GET greeting"}')" before
	contains "a write from the standby's console is refused by the replica" "$(agent "$S" kv.exec '{"domain":"shop.firma.local","line":"SET browser x"}')" READONLY
	contains "a key edit on the standby is refused" "$(agent_out "$S" kv.edit '{"domain":"shop.firma.local","id":"Z3JlZXRpbmc=","action":"delete"}')" "serving server"
	contains "the primary's browser sees the same key" "$(agent "$P" kv.scan '{"domain":"shop.firma.local","match":"greeting"}')" '"key":"greeting"'

	# Files: a change and a delete follow on the next cycle.
	docker exec "$P" bash -c "echo v2 | runuser -u web_shop_firma_local -- tee /srv/sites/shop.firma.local/current/public/v.txt" >/dev/null
	agent "$S" mirror.sync_now >/dev/null
	eventually 180 "a new file follows" docker exec "$S" grep -qx v2 /srv/sites/shop.firma.local/current/public/v.txt
	docker exec "$P" rm /srv/sites/shop.firma.local/current/public/v.txt
	agent "$S" mirror.sync_now >/dev/null
	eventually 180 "a deleted file goes" absent "$S" /srv/sites/shop.firma.local/current/public/v.txt

	expect "the standby serves no sites" "$(on "$S" bash -c 'ls /etc/panel-proxy/sites/*.caddy 2>/dev/null | wc -l')" 0
	expect "a tunnel refuses other users" "$(on "$S" runuser -u nobody -- bash -c 'exec 3<>/dev/tcp/127.0.0.1/17306 && echo open' 2>/dev/null)" ""
	lacks "the standby lists no game server of the primary's" "$(agent "$S" game.list 2>/dev/null)" '"id"'
	wait_synced "$S"
	assert_consistent "$P" "$S"
}

# ---------------------------------------------------------------- roles

scenario_wrong_role() {
	local pid sid
	pid=$(mget "$P" .node_id)
	sid=$(mget "$S" .node_id)
	contains "the primary cannot be promoted" "$(agent_out "$P" mirror.promote "{\"confirm\":\"$pid\"}")" "only a standby"
	contains "a switchover starts on the primary, not the standby" "$(agent_out "$S" mirror.switchover)" "starts on the primary"
	contains "the primary cannot rejoin" "$(agent_out "$P" mirror.rejoin)" "only a fenced node"
	contains "a serving node cannot be unfenced" "$(agent_out "$P" mirror.unfence)" "not fenced"
	o=$(agent_out "$P" mirror.init "{\"address\":\"$PIP\",\"peer_address\":\"$SIP\"}")
	contains "a paired node cannot pair again (init)" "$o" "already in a mirror"
	o=$(agent_out "$S" mirror.join "{\"primary\":\"$PIP\",\"code\":\"$WELLFORMED_CODE\",\"address\":\"$SIP\"}")
	contains "a paired node cannot join another" "$o" "already in a mirror"
	contains "a promotion needs the node's own id" "$(agent_out "$S" mirror.promote "{\"confirm\":\"$pid\"}")" "this node's id"
	contains "leaving needs the node's own id" "$(agent_out "$P" mirror.unpair "{\"confirm\":\"$sid\"}")" "this node's id"
	contains "a pairing code exists only while waiting for a standby" "$(agent_out "$P" mirror.pairing_code)" "waiting for its standby"
	expect "nothing changed: the primary" "$(role "$P")" primary
	expect "nothing changed: the standby" "$(role "$S")" standby
	check "the floating IP did not move" holds "$P"
}

# ---------------------------------------------------------------- the standby

scenario_guard() {
	local op params
	while IFS='|' read -r op params; do
		contains "refused on the standby: $op" "$(agent_out "$S" "$op" "$params")" "managed on the serving server"
	done <<'EOF'
site.create|{"domain":"new.firma.local","framework":"laravel","php_version":"8.4"}
site.delete|{"domain":"shop.firma.local","confirm":"shop.firma.local"}
site.disable|{"domain":"shop.firma.local"}
db.create|{"engine":"mariadb","name":"other"}
db.drop|{"engine":"mariadb","name":"shop","confirm":"shop"}
db.password|{"engine":"mariadb","name":"shop","password":"Abcdefgh12345678"}
dns.zone_create|{"zone":"example.org"}
client.create|{"name":"x"}
cron.add|{"domain":"shop.firma.local","schedule":"* * * * *","command":"true"}
deploy.run|{"domain":"shop.firma.local"}
server.backup|{}
EOF
	o=$(agent_out "$S" site.create '{"domain":"x.firma.local","framework":"laravel","php_version":"8.4"}')
	contains "the refusal names the primary's panel" "$o" "https://$P.firma.local"
	expect "the replicated database is still there" "$(on "$S" mariadb -N -e "SHOW DATABASES LIKE 'shop'")" shop
	check "the site is still there" docker exec "$S" test -f /srv/sites/shop.firma.local/current/public/index.html
	check "reading works on the standby (mirror.status)" agent "$S" mirror.status
	check "reading works on the standby (db.list)" agent "$S" db.list '{"engine":"mariadb"}'
	check "the node itself is managed (sys.resources)" agent "$S" sys.resources
	contains "the primary is unaffected (site.health)" "$(agent_out "$P" site.health '{"domain":"shop.firma.local"}')" "shop.firma.local"
	eventually 120 "replication still runs" layer_ok "$S" mariadb
}

# ---------------------------------------------------------------- the floating IP

scenario_floating_ip() {
	for bad_addr in "$DIP:in use by another device" "172.30.42.0:the network's or the broadcast" "172.30.42.255:the network's or the broadcast" \
		"$PIP:this server's own address" "$SIP:the other server's address" "10.9.9.9:in none of this server's networks"; do
		contains "refused: ${bad_addr%%:*}" "$(agent_out "$P" mirror.vip_set "{\"address\":\"${bad_addr%%:*}\"}")" "${bad_addr#*:}"
	done
	expect "the setting is unchanged after refusals" "$(mget "$P" .vip.address)" "$VIP"
	expect "held as a host address of its own" "$(on "$P" ip -4 -o addr show | grep " $VIP/" | grep -o "$VIP/[0-9]*")" "$VIP/32"
	expect "the primary's own address stays its primary one" "$(on "$P" ip -4 -o addr show eth0 | head -1 | grep -o "$PIP")" "$PIP"
	check "the standby does not hold it" not_holds "$S"
	expect "exactly one machine holds it" "$(holders)" 1
	eventually 30 "the site answers on the floating IP from a third machine" served_at "$VIP"
	contains "the standby sees who holds it" "$(mget "$S" .status.peer.vip)" "$VIP"
	# Traffic to the standby keeps working on its own address (the mirror).
	eventually 60 "the mirror link is unaffected" layer_ok "$S" state

	# A stranger takes the address: the holder reports it, keeps it, announces again.
	docker exec "$D" ip addr add "$VIP/32" dev eth0
	eventually 90 "the holder reports the conflict" mget_has "$P" '[.status.events[].message]|join(" ")' 'konflikt adres'
	expect "a stranger does not make it step down" "$(role "$P")" primary
	check "it keeps the address" holds "$P"
	docker exec "$D" ip addr del "$VIP/32" dev eth0
	eventually 60 "the site answers on the floating IP again" served_at "$VIP"

	# The ARP caches learn the holder: the third machine's entry is the primary's MAC.
	local pmac
	pmac=$(on "$P" cat /sys/class/net/eth0/address)
	docker exec "$D" ping -c1 -W2 "$VIP" >/dev/null 2>&1 || true
	contains "a LAN client resolves it to the primary's MAC" "$(on "$D" ip neigh show "$VIP")" "$pmac"
}

scenario_windns() {
	local c pub
	for c in "$P" "$S"; do
		pub=$(agent "$c" mirror.windns_set "{\"host\":\"$DIP\",\"user\":\"wspanel-dns\",\"zones\":[\"firma.local\"],\"extra\":[\"www.firma.local\"]}" | jqr "$c" .public_key)
		contains "$c: a key of its own" "$pub" "ssh-ed25519"
		docker exec -i "$D" bash -c "grep -qxF '$pub' /etc/wspanel-dns.keys || echo '$pub' >> /etc/wspanel-dns.keys"
		contains "$c trusts the Windows host key" "$(agent "$c" mirror.windns_trust)" "ssh-ed25519"
	done
	contains "the connection works" "$(agent "$P" mirror.windns_test)" '"zone":"firma.local"'
	# Records nobody asked about stay as they are.
	docker exec "$D" bash -c 'f=/var/lib/fake-dns/firma.local.json; [[ -s $f ]] || echo "{}" > $f; jq ".\"dc1/A\"={ttl:3600,values:[\"172.30.42.5\"]}" $f > $f.t && mv $f.t $f'
	eventually 120 "the sites point at the floating IP" dns_is shop "$VIP"
	eventually 60 "so do the extra names" dns_is www "$VIP"
	expect "the panels' own names are not touched" "$(dns_a "$P")$(dns_a "$S")" ""
	expect "other records stay" "$(dns_a dc1)" "$DIP"
	eventually 60 "the layer reports it" layer_ok "$P" windns
	expect "the standby writes nothing" "$(mget "$S" '.status.layers.windns.detail // ""')" ""
}

scenario_settings() {
	eventually 60 "in agreement at first" layer_ok "$S" settings
	agent "$S" mirror.settings '{"failover_after":45}' >/dev/null
	eventually 60 "a different failover time is reported" mget_has "$S" '.status.layers.settings.error // ""' 'doba přepnutí'
	eventually 60 "on the primary too" mget_has "$P" '.status.layers.settings.error // ""' 'doba přepnutí'
	agent "$S" mirror.settings "{\"failover_after\":$FAILOVER}" >/dev/null
	agent "$S" mirror.vip_remove >/dev/null
	eventually 60 "a missing floating IP is reported" mget_has "$S" '.status.layers.settings.error // ""' 'plovoucí IP'
	agent "$S" mirror.vip_set "{\"address\":\"$VIP\"}" >/dev/null
	eventually 60 "in agreement again" layer_ok "$S" settings
	contains "the last witness cannot go while automatic failover is on" "$(agent_out "$P" mirror.settings '{"witness":[]}')" "needs a witness"
	expect "the refused change changed nothing" "$(mget "$P" '.witness | length')" 1
}

# ---------------------------------------------------------------- protecting the copy

scenario_source_guard() {
	# The primary's site folder disappears (a mount that did not come up).
	docker exec "$P" bash -c 'mkdir -p /srv/off && mv /srv/sites/shop.firma.local /srv/sites/old.firma.local /srv/off/'
	agent "$S" mirror.sync_now >/dev/null
	eventually 180 "the standby refuses that copy" mget_has "$S" '.status.layers.sites.error // ""' 'unmounted or wiped'
	check "and keeps its copy of the site" docker exec "$S" test -f /srv/sites/shop.firma.local/current/public/index.html
	check "of both sites" docker exec "$S" test -f /srv/sites/old.firma.local/current/public/index.html
	docker exec "$P" bash -c 'mv /srv/off/* /srv/sites/ && rmdir /srv/off'
	agent "$S" mirror.sync_now >/dev/null
	eventually 180 "back in order once the folder is back" layer_ok "$S" sites
	check "nothing was lost" docker exec "$S" test -f /srv/sites/shop.firma.local/current/public/index.html
}

# A NAS stands in as a tmpfs, mounted as the agent does it: at the stage below
# its state and bound into the site. The standby has one mounted too.
scenario_network_disks() {
	local stage=/var/lib/panel-agent/mnt/shop.firma.local/nas site=/srv/sites/shop.firma.local/mounts/nas c
	for c in "$P" "$S"; do
		docker exec "$c" bash -c "mkdir -p $stage $site && mount -t tmpfs -o size=300m nas $stage && mount --bind $stage $site"
	done
	docker exec "$P" bash -c "head -c 200M /dev/urandom >$stage/big.bin"
	docker exec "$S" bash -c "echo keep >$stage/only-here.txt"
	check "the primary's disk is mounted in the site" docker exec "$P" test -f "$site/big.bin"
	docker exec "$P" bash -c "echo after-disk >/srv/sites/shop.firma.local/current/public/disk.txt"
	agent "$S" mirror.sync_now >/dev/null
	never 90 "the disk is not in the primary's snapshot" snapshot_over "$P" 150
	eventually 120 "the site's files are copied meanwhile" docker exec "$S" grep -qx after-disk /srv/sites/shop.firma.local/current/public/disk.txt
	check "the disk's files are not copied" absent "$S" "$site/big.bin"
	expect "nothing is deleted on the standby's disk" "$(on "$S" cat "$site/only-here.txt" 2>/dev/null)" keep
	check "the copy is in order" layer_ok "$S" sites
	for c in "$P" "$S"; do docker exec "$c" bash -c "umount $site; umount $stage; rmdir $site $stage"; done
	docker exec "$P" rm -f /srv/sites/shop.firma.local/current/public/disk.txt
	wait_synced "$S"
}
snapshot_over() { [[ $(docker exec "$1" du -sm /var/lib/panel-agent/mirror/out 2>/dev/null | cut -f1) -gt $2 ]]; } # snapshot_over NODE MB

scenario_local_disk() {
	local site=/srv/sites/shop.firma.local/mounts/data unit=wspanel-mount-web_shop_firma_local.data.service u=web_shop_firma_local
	# As on a real server, where systemd shares the root mount: a disk mounted
	# later reaches the running services. In a container it does not.
	docker exec "$P" bash -c "mount --make-rshared / && systemctl restart panel-agent"
	wait_until 60 docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	eventually 60 "the primary serves" is_role "$P" primary
	docker exec "$P" bash -c "mkdir -p /mnt/data && mount -t tmpfs -o size=300m,mode=755 disk /mnt/data && mkdir /mnt/data/shop && echo old >/mnt/data/shop/old.txt"
	contains "a folder with foreign files is not taken over silently" "$(agent "$P" site.mount '{"domain":"shop.firma.local","action":"add","mount":{"name":"data","type":"local","path":"/mnt/data/shop"}}' 2>&1)" "do not belong to the site"
	docker exec "$P" bash -c "mkdir -p /mnt/data/deep/dir && chown $u /mnt/data/deep/dir && touch /mnt/data/deep/dir/x"
	contains "nor when they are deeper in it" "$(agent "$P" site.mount '{"domain":"shop.firma.local","action":"add","mount":{"name":"data","type":"local","path":"/mnt/data/deep"}}' 2>&1)" "do not belong to the site"
	contains "nor is one on the system disk" "$(agent "$P" site.mount '{"domain":"shop.firma.local","action":"add","mount":{"name":"data","type":"local","path":"/mnt/other"}}' 2>&1)" "system disk"
	agent "$P" site.mount '{"domain":"shop.firma.local","action":"add","take_over":true,"mount":{"name":"data","type":"local","path":"/mnt/data/shop"}}' >/dev/null
	expect "nobody but the site gets into the folder" "$(on "$P" stat -c '%U %a' /mnt/data/shop)" "$u 700"
	check "the site reads what was there" docker exec "$P" runuser -u $u -- grep -qx old $site/old.txt
	check "not even the client's other sites" bash -c "! docker exec $P setpriv --reuid=65534 --regid=\$(docker exec $P stat -c %g /mnt/data/shop) --clear-groups cat /mnt/data/shop/old.txt 2>/dev/null"
	check "and writes to the disk" docker exec "$P" runuser -u $u -- sh -c "echo new >$site/new.txt"
	expect "the file is on the disk" "$(on "$P" cat /mnt/data/shop/new.txt)" new
	docker exec "$P" bash -c "head -c 200M /dev/urandom >/mnt/data/shop/big.bin"
	agent "$S" mirror.sync_now >/dev/null; wait_synced "$S"
	check "the copy is in order" layer_ok "$S" sites
	check "the data is not copied" absent "$S" "$site/big.bin"
	agent "$P" mirror.switchover >/dev/null
	eventually 60 "a takeover works without the disk" is_role "$S" primary
	check "the site is served" served_at "$VIP"
	check "writing beside the missing disk fails" bash -c "! docker exec $S runuser -u $u -- sh -c 'echo x >$site/x.txt' 2>/dev/null"
	eventually 60 "the old primary is the standby" is_role "$P" standby
	agent "$P" mirror.sync_now >/dev/null; wait_synced "$P"
	expect "the disk is untouched after the rejoin" "$(on "$P" bash -c 'cd /mnt/data/shop && ls | tr "\n" " "; cat old.txt new.txt | tr "\n" " "')" "big.bin new.txt old.txt old new "
	eventually 120 "ready to switch back" mget_is "$P" .readiness.ready true
	agent "$S" mirror.switchover >/dev/null
	eventually 60 "back on the main server" is_role "$P" primary
	eventually 30 "the disk is connected again by itself" docker exec "$P" runuser -u $u -- grep -qx new $site/new.txt
	eventually 60 "the other one is the standby" is_role "$S" standby
	agent "$P" site.mount '{"domain":"shop.firma.local","action":"remove","mount":{"name":"data"}}' >/dev/null
	expect "disconnecting leaves the files" "$(on "$P" cat /mnt/data/shop/old.txt)" old
	check "and stops the unit" bash -c "! docker exec $P systemctl is-active -q $unit"
	docker exec "$P" umount /mnt/data
	wait_synced "$S"
}

# What a newly installed server lacks: the number of the site's user is
# somebody else's there, and nothing the primary's settings brought is installed.
scenario_fresh_standby() {
	local u=web_shop_firma_local uid gid new disk=/srv/sites/shop.firma.local/mounts/smb
	docker exec "$D" bash -c 'command -v smbd >/dev/null || DEBIAN_FRONTEND=noninteractive apt-get install -y -q samba >/dev/null
		id nas >/dev/null 2>&1 || useradd -m nas; printf "nas-secret\nnas-secret\n" | smbpasswd -s -a nas >/dev/null
		mkdir -p /srv/share && chown nas /srv/share && echo from-the-nas >/srv/share/hello.txt
		grep -q "^\[e2e\]" /etc/samba/smb.conf || printf "[e2e]\npath=/srv/share\nread only=no\n" >>/etc/samba/smb.conf
		pgrep -x smbd >/dev/null || smbd -D'
	docker exec "$S" bash -c 'DEBIAN_FRONTEND=noninteractive apt-get purge -y -q cifs-utils cups cups-daemon >/dev/null 2>&1; rm -rf /etc/cups; systemctl reset-failed 2>/dev/null || true'
	check "the standby has no tool for SMB disks" absent "$S" /usr/sbin/mount.cifs
	for c in "$P" "$S"; do docker exec "$c" bash -c 'mount --make-rshared / && systemctl restart panel-agent'; done
	for c in "$P" "$S"; do wait_until 60 docker exec "$c" php /opt/wspanel/dev/agent-call.php agent.ping; done
	eventually 60 "the primary serves" is_role "$P" primary

	uid=$(on "$P" id -u $u)
	gid=$(on "$P" id -g $u)
	docker exec "$S" bash -c "systemctl stop panel-agent 'wspanel-mirror-kv-*'; pkill -9 -u $u; userdel $u; groupdel $u 2>/dev/null
		groupmod -g 7999 \$(getent group $gid | cut -d: -f1) 2>/dev/null; groupadd -g $gid taken; useradd -r -M -u $uid -g $gid taken; rm -rf /srv/sites/shop.firma.local; systemctl start panel-agent"
	expect "the site's number belongs to somebody else on the standby" "$(on "$S" id -un "$uid")" taken

	agent "$P" site.mount '{"domain":"shop.firma.local","action":"add","mount":{"name":"smb","type":"smb","host":"'"$DIP"'","share":"e2e","user":"nas"},"password":"nas-secret"}' >/dev/null
	eventually 30 "the site reads its network disk on the primary" docker exec "$P" runuser -u $u -- grep -qx from-the-nas $disk/hello.txt
	printer "$P"
	agent "$P" cups.printer_add '{"name":"Zebra","uri":"socket://'"$DIP"':9101","model":"drv:///sample.drv/zebra.ppd","info":"Store \"2\"","location":"Hall"}' >/dev/null
	agent "$P" site.printing '{"domain":"shop.firma.local","printers":["Labels","Zebra"]}' >/dev/null
	contains "copying of printers is not the standby's to set" "$(agent_out "$S" mirror.settings '{"printers":true}')" "set on the primary"
	never 40 "printers are not copied unless chosen" has_cups "$S"
	agent "$P" mirror.settings '{"printers":true}' >/dev/null
	agent "$S" mirror.sync_now >/dev/null
	eventually 240 "the standby installs printing" has_cups "$S"
	eventually 60 "and sets up the primary's printers" has_printer "$S"
	wait_synced "$S"
	expect "with their driver" "$(on "$S" sha256sum /etc/cups/ppd/Zebra.ppd | cut -c1-64)" "$(on "$P" sha256sum /etc/cups/ppd/Zebra.ppd | cut -c1-64)"
	contains "and description" "$(on "$S" lpoptions -p Zebra)" "Hall"
	check "the standby has the tool for SMB disks" docker exec "$S" test -x /usr/sbin/mount.cifs
	new=$(on "$S" id -u $u)
	[[ -n $new && $new != "$uid" ]] && ok "the site's user has another number there ($new, on the primary $uid)" || bad "the site's user has another number there" "$new"

	agent "$P" mirror.switchover >/dev/null
	eventually 60 "a takeover" is_role "$S" primary
	eventually 120 "the site is served" served_at "$VIP"
	expect "the site reaches its Valkey" "$(valkey "$S" valkey GET greeting)" before
	contains "the port guard knows the user by the number it has here" "$(on "$S" nft list ruleset)" "$new"
	eventually 60 "the network disk is mounted" docker exec "$S" runuser -u $u -- grep -qx from-the-nas $disk/hello.txt
	check "and the site writes to it" docker exec "$S" runuser -u $u -- sh -c "echo new >$disk/new.txt"
	eventually 60 "the site prints" prints "$S"
	check "also with a driver" docker exec "$S" bash -c "echo x | runuser -u $u -- lp -d Zebra"
	check "nobody else prints" bash -c "! docker exec $S bash -c 'echo x | runuser -u taken -- lp -d Zebra' 2>/dev/null"
	expect "nothing failed" "$(on "$S" systemctl list-units --failed --no-legend --plain 'wspanel-*')" ""

	# The new primary decides now; a printer removed there goes on the other too.
	expect "the choice came along" "$(mget "$S" .printers)" true
	agent "$S" cups.printer_remove '{"name":"Zebra"}' >/dev/null
	eventually 60 "the old primary is the standby" is_role "$P" standby
	wait_synced "$P"
	eventually 120 "a removed printer goes on the standby" lacks_printer "$P" Zebra
	check "the others stay" has_printer "$P"
	eventually 120 "ready to switch back" mget_is "$P" .readiness.ready true
	agent "$S" mirror.switchover >/dev/null
	eventually 60 "back on the main server" is_role "$P" primary
	eventually 120 "served there" served_at "$VIP"
	eventually 60 "the network disk is there" docker exec "$P" runuser -u $u -- grep -qx new $disk/new.txt
	agent "$P" site.mount '{"domain":"shop.firma.local","action":"remove","mount":{"name":"smb"}}' >/dev/null
	agent "$P" site.printing '{"domain":"shop.firma.local","printers":[]}' >/dev/null
	agent "$P" mirror.settings '{"printers":false}' >/dev/null
	# The same numbers again: the scenarios after this one compare them.
	docker exec "$S" bash -c "systemctl stop panel-agent 'wspanel-mirror-kv-*'; userdel taken; groupdel taken 2>/dev/null
		for _ in 1 2 3 4 5 6 7 8 9 10; do pkill -9 -u $u; sleep 1; userdel $u 2>/dev/null && break; done; groupdel $u 2>/dev/null; systemctl start panel-agent"
	wait_until 60 docker exec "$S" php /opt/wspanel/dev/agent-call.php agent.ping
	wait_synced "$S"
	expect "with its number free the site's user has the primary's" "$(on "$S" id -u $u)" "$uid"
}
lacks_printer() { ! docker exec "$1" lpstat -v "$2" >/dev/null 2>&1; } # lacks_printer NODE NAME

# The scheduler's locks as a server leaves them that goes down, or is copied,
# in the middle of its tasks: each would keep its task from running for a day.
hold_schedule() { panel_php "$1" 'foreach (app(Illuminate\Console\Scheduling\Schedule::class)->events() as $e) { $e->mutex->create($e); }' >/dev/null; } # hold_schedule NODE
panel_php() { docker exec "$1" runuser -u panel -- php /srv/panel/current/artisan tinker --execute="$2"; } # panel_php NODE CODE
alerts_ran_since() { [[ $(panel_php "$1" 'echo Illuminate\Support\Carbon::parse(App\Models\Setting::get("alerts.checked_at") ?? 0)->getTimestamp();' | tail -1) -gt $2 ]]; } # alerts_ran_since NODE TIME
told() { panel_php "$1" 'echo App\Models\NotificationLog::query()->where("why", "takeover")->pluck("title")->implode("; ");'; } # told NODE

scenario_auto_return() {
	local id at
	id=$(mget "$P" .node_id)
	agent "$P" mirror.settings "{\"home\":\"$id\",\"return_after\":60}" >/dev/null
	eventually 30 "the other node learns which is the main one" mget_is "$S" .home "$id"
	write_row "$P" before-outage
	hold_schedule "$P"
	wait_synced "$S"
	docker stop "$P" >/dev/null
	eventually 240 "the standby takes over" is_role "$S" primary
	at=$(date +%s)
	eventually 60 "the site is served" served_at "$VIP"
	write_row "$S" during-outage
	eventually 180 "its panel watches for problems, whatever ran on the old primary" alerts_ran_since "$S" "$at"
	contains "and says that it took over" "$(told "$S")" "Provoz převzal server"
	expect "the return is due" "$(mget "$S" .return.due)" true
	docker start "$P" >/dev/null
	eventually 240 "the main server rejoins by itself" is_role "$P" standby
	check "the other one serves meanwhile" is_role "$S" primary
	eventually 240 "the return is announced" mget_has "$S" '.return.at // ""' 20
	eventually 240 "the main server gets the service back" is_role "$P" primary
	at=$(date +%s)
	eventually 60 "the site is served from it" served_at "$VIP"
	eventually 180 "its panel watches for problems too" alerts_ran_since "$P" "$at"
	contains "and says that the service is back" "$(told "$P")" "Provoz je zpět na hlavním serveru"
	eventually 60 "the other one is the standby again" is_role "$S" standby
	check "what was written during the outage is there" has_row "$P" during-outage
	eventually 240 "in order again" mget_is "$S" .readiness.ready true

	agent "$P" mirror.switchover >/dev/null
	eventually 60 "a planned switchover" is_role "$S" primary
	eventually 240 "the main server is its standby" mget_is "$P" .readiness.ready true
	never 100 "nobody takes the service back from where it was put" is_role "$P" primary
	agent "$S" mirror.switchover >/dev/null
	eventually 60 "back by hand" is_role "$P" primary
	agent "$P" mirror.settings '{"home":""}' >/dev/null
	eventually 60 "the other one is the standby" is_role "$S" standby
	wait_synced "$S"
}

# ---------------------------------------------------------------- not an outage

scenario_partition() {
	# The primary drops every IP packet from the standby, its host still
	# answers ARP: alive, only unreachable (a firewall, a broken path).
	block "$P" INPUT -s "$SIP" -j DROP
	never $((FAILOVER * 2 + 20)) "the standby does not take over" is_role "$S" primary
	expect "the primary still serves" "$(role "$P")" primary
	contains "the standby says why" "$(events "$S")" "odpovídá (ARP"
	check "the floating IP stays on the primary" holds "$P"
	expect "one holder" "$(holders)" 1
	check "the site is served all along" served_at "$VIP"
	unblock_all
	eventually 90 "the link comes back, nothing changed" mget_is "$S" '.status.peer.role' primary
	expect "the standby is still the standby" "$(role "$S")" standby
}

scenario_witness_down() {
	docker exec "$D" pkill -x sshd || true
	docker stop "$P" >/dev/null
	never $((FAILOVER * 2 + 20)) "no takeover without a witness" is_role "$S" primary
	contains "the standby says it may be the one cut off" "$(events "$S")" "ani žádný svědek"
	check "the standby does not hold the floating IP" not_holds "$S"
	docker exec "$D" /usr/sbin/sshd
	docker start "$P" >/dev/null
	eventually 240 "the primary is back" docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	eventually 120 "and serves again" served_at "$VIP"
	expect "it is still the primary" "$(role "$P")" primary
	eventually 30 "the site's application can write" app_write "$P" after-witness-down
}

scenario_agent_restart() {
	docker exec "$P" systemctl restart panel-agent
	eventually 60 "the agent is back" docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	check "the floating IP stayed (never released)" holds "$P"
	expect "still the primary" "$(role "$P")" primary
	check "the site was served throughout" served_at "$VIP"
	docker exec "$S" systemctl restart panel-agent
	eventually 60 "the standby's agent is back" docker exec "$S" php /opt/wspanel/dev/agent-call.php agent.ping
	expect "still the standby" "$(role "$S")" standby
	check "it does not take the floating IP" not_holds "$S"
	eventually 120 "it syncs again" layer_ok "$S" state
}

scenario_reboot() {
	# Longer than a container restart, shorter than a failover.
	for c in "$P" "$S"; do agent "$c" mirror.settings '{"failover_after":180}' >/dev/null; done
	# A database slower than the rest, as after a reboot of a real server: the
	# sites wait for it. Without a delay here it is up before anybody asks.
	docker exec "$P" bash -c "mkdir -p /etc/systemd/system/mariadb.service.d && printf '[Service]\nExecStartPre=/bin/sleep 12\n' >/etc/systemd/system/mariadb.service.d/e2e-slow.conf"
	docker restart -t 30 "$P" >/dev/null
	# Without a pause: the gap this looks for lasted about three seconds.
	local end=$((SECONDS + 240))
	until served_at "$PIP" || ((SECONDS > end)); do sleep 0.2; done
	check "from the first page it serves, the site can write" app_write "$P" first-page
	docker exec "$P" bash -c "rm /etc/systemd/system/mariadb.service.d/e2e-slow.conf; systemctl daemon-reload"
	eventually 240 "the primary is back" docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	contains "it noted that a command shut it down" "$(agent_out "$P" sys.boot)" '"shutdowns":[{"boot_id"'
	contains "it waited for the standby before serving (the start gate)" "$(events "$P")" "po startu čeká na potvrzení zrcadla"
	eventually 60 "the standby confirmed: it serves again" is_role "$P" primary
	contains "and says so" "$(events "$P")" "zrcadlo potvrdilo"
	eventually 90 "it takes the floating IP again" holds "$P"
	expect "the standby did not take over" "$(role "$S")" standby
	expect "one holder" "$(holders)" 1
	eventually 120 "the site is served again" served_at "$VIP"
	check "the site's application can write again" app_write "$P" after-reboot
	eventually 120 "the standby syncs again" layer_ok "$S" state
}

scenario_standby_down() {
	local t0
	t0=$(date +%s)
	docker stop "$S" >/dev/null && ok "the standby is down"
	never $((FAILOVER * 2 + 20)) "the primary does not fence itself (it sees the witness)" is_role "$P" fenced
	check "it keeps the floating IP" holds "$P"
	outage_at_most "$t0" 0 "the site was served without a break"
	write_row "$P" "while-standby-down" && ok "writes go on"
	docker start "$S" >/dev/null
	eventually 240 "the standby is back" docker exec "$S" php /opt/wspanel/dev/agent-call.php agent.ping
	expect "as the standby" "$(role "$S")" standby
	wait_synced "$S"
	check "it caught up with what it missed" has_row "$S" while-standby-down
	assert_consistent "$P" "$S"
}

scenario_flapping() {
	local t0 i
	t0=$(date +%s)
	for i in 1 2 3 4; do
		docker network disconnect "$NET" "$P"
		sleep 5
		docker network connect --ip "$PIP" "$NET" "$P"
		sleep 12
	done
	ok "the primary's link dropped 4 times for 5 s"
	never 20 "the standby never took over" is_role "$S" primary
	expect "the primary is still the primary" "$(role "$P")" primary
	lacks "it never fenced itself" "$(monitor_lines "$t0" | awk '{print $2}' | sort -u | tr '\n' ' ')" fenced
	eventually 60 "it holds the floating IP" holds "$P"
	eventually 60 "the site is served" served_at "$VIP"
	eventually 120 "the copy goes on" layer_ok "$S" state
}

# ---------------------------------------------------------------- under load

scenario_switchover_under_load() {
	local t0 lost
	t0=$(date +%s)
	start_writer "$P" load1 600
	sleep 8
	contains "a switchover to the standby while writing" "$(agent "$P" mirror.switchover)" '"switched":true'
	stop_writer "$P" load1
	log "acknowledged on the old primary: $(acked "$P" load1) rows"
	(($(acked "$P" load1) > 20)) && ok "the writer wrote ($(acked "$P" load1) rows)" || bad "the writer wrote" "$(acked "$P" load1) rows"
	lost=$(lost_rows "$P" load1 "$S")
	expect "MariaDB: nothing acknowledged is lost in a planned switchover" "$lost" 0
	expect "PostgreSQL: nothing acknowledged is lost" "$(pg_lost_rows "$P" load1 "$S")" 0
	outage_at_most "$t0" 90 "the switchover's outage is short"
	mac_changes_at_most "$t0" 1 "clients moved to the new node once"

	t0=$(date +%s)
	start_writer "$S" load2 600
	sleep 8
	wait_synced "$P"
	contains "and back while writing" "$(agent "$S" mirror.switchover)" '"switched":true'
	stop_writer "$S" load2
	expect "MariaDB: nothing lost on the way back" "$(lost_rows "$S" load2 "$P")" 0
	expect "PostgreSQL: nothing lost on the way back" "$(pg_lost_rows "$S" load2 "$P")" 0
	outage_at_most "$t0" 90 "the switchback's outage is short"
	mac_changes_at_most "$t0" 1 "clients moved back once"
	wait_synced "$S"
	assert_consistent "$P" "$S"
}

scenario_failover_under_load() {
	local t0 lost
	t0=$(date +%s)
	start_writer "$P" crash 600
	sleep 10
	docker kill "$P" >/dev/null && ok "the primary dies (SIGKILL) while writing"
	eventually $((FAILOVER * 3 + 60)) "the standby takes over" is_role "$S" primary
	eventually 240 "and serves" served_at "$VIP"
	outage_at_most "$t0" $((FAILOVER * 3 + 120)) "the outage stays within the failover time"
	mac_changes_at_most "$t0" 1 "clients moved once"
	docker start "$P" >/dev/null
	eventually 240 "the old primary is back (fenced)" is_role "$P" fenced
	eventually 60 "it learnt that the other took over" mget_is "$P" .fenced replaced
	never 20 "it never served after its start" bash -c "[[ \$(docker exec $P bash -c 'ls /etc/panel-proxy/sites/*.caddy 2>/dev/null | wc -l') != 0 ]]"
	lost=$(lost_rows "$P" crash "$S")
	log "acknowledged $(acked "$P" crash) rows, lost in MariaDB: $lost, in PostgreSQL: $(pg_lost_rows "$P" crash "$S")"
	(($(acked "$P" crash) > 20)) && ok "the writer wrote ($(acked "$P" crash) rows)" || bad "the writer wrote"
	((lost <= 10)) && ok "MariaDB: at most a second of acknowledged writes lost ($lost rows)" || bad "MariaDB loss" "$lost rows (> 10, 1 s at 10/s)"
	lost=$(pg_lost_rows "$P" crash "$S")
	((lost <= 10)) && ok "PostgreSQL: at most a second lost ($lost rows)" || bad "PostgreSQL loss" "$lost rows (> 10)"
	write_row "$S" "after-crash" && ok "the new primary takes writes"
}

scenario_fenced_reboot() {
	docker stop "$P" >/dev/null
	eventually $((FAILOVER * 3 + 60)) "the standby takes over" is_role "$S" primary
	docker start "$P" >/dev/null
	eventually 240 "the old primary comes back fenced" is_role "$P" fenced
	docker restart -t 30 "$P" >/dev/null && ok "the fenced node reboots"
	eventually 240 "its agent is back" docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	expect "it is still fenced" "$(role "$P")" fenced
	eventually 60 "no site is on its edge after the boot" no_edges "$P"
	eventually 90 "its MariaDB is read-only after the boot" read_only_is "$P" 1
	never 30 "it never takes the floating IP" holds "$P"
	never 10 "its mail does not run" docker exec "$P" systemctl is-active --quiet postfix
	never 10 "its sites' units do not run" docker exec "$P" bash -c "systemctl list-units --state=running 'wspanel-*' --no-legend --plain | awk '{print \$1}' | grep -v -e '^wspanel-mirror-' -e '^wspanel-site-guard' -e '^wspanel-game' | grep -q ."
	expect "one holder" "$(holders)" 1
}

scenario_power_cut() {
	local t0
	docker kill "$P" "$S" >/dev/null && ok "both nodes lose power"
	docker start "$P" >/dev/null
	t0=$(date +%s)
	eventually 240 "the primary's agent is back" docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	expect "it does not serve at once (the standby may have taken over)" "$(role "$P")" fenced
	check "no site is on its edge meanwhile" no_edges "$P"
	eventually $((FAILOVER * 2 + 60)) "the standby stays silent: after the failover time it serves" is_role "$P" primary
	(($(date +%s) - t0 >= FAILOVER)) && ok "not before the failover time ($(($(date +%s) - t0))s)" || bad "it waited the failover time" "$(($(date +%s) - t0))s"
	contains "and says why" "$(events "$P")" "zrcadlo neodpovídá, svědek ano"
	eventually 60 "it holds the floating IP" holds "$P"
	eventually 120 "the site is served" served_at "$VIP"
	eventually 30 "the site's application can write" app_write "$P" after-power-cut
	docker start "$S" >/dev/null
	eventually 240 "the standby is back as the standby" is_role "$S" standby
	wait_synced "$S"
	assert_consistent "$P" "$S"
}

scenario_switchover_cycles() {
	local i from to
	for i in 1 2 3 4 5; do
		if ((i % 2)); then from=$P to=$S; else from=$S to=$P; fi
		write_row "$from" "cycle-$i"
		# A change of the edge's configuration just before: the new primary
		# must serve the current blocks, not old ones it kept aside.
		agent "$from" site.edge "{\"domain\":\"shop.firma.local\",\"headers\":[{\"name\":\"X-E2E-Cycle\",\"value\":\"$i\"}]}" >/dev/null
		wait_synced "$to"
		contains "switchover $i: $from → $to" "$(agent "$from" mirror.switchover)" '"switched":true'
		expect "switchover $i: $to serves" "$(role "$to")" primary
		eventually 60 "switchover $i: $to holds the floating IP" holds "$to"
		eventually 120 "switchover $i: served" served_at "$VIP"
		check "switchover $i: the last write is there" has_row "$to" "cycle-$i"
		expect "switchover $i: the edge's latest configuration came along" \
			"$(docker exec "$D" curl -skI --max-time 5 --resolve "shop.firma.local:443:$VIP" https://shop.firma.local/index.html | tr -d '\r' | sed -n 's/^x-e2e-cycle: //Ip')" "$i"
		wait_synced "$from"
		assert_consistent "$to" "$from"
	done
}

# Sites with a process of their own have two slots and the edge reads the
# serving one from a file: both must be right on whichever node serves.
APPS="wk nd py"
app_get() { docker exec "$D" curl -sk --max-time 5 --resolve "$1.firma.local:443:$2" "https://$1.firma.local/"; } # app_get SITE IP
app_answers() { [[ $(app_get "$1" "$2") == "$1-app" ]]; }
app_slot() { docker exec "$1" jq -r '.slot // "" | if . == "" then "a" else . end' "/var/lib/panel-agent/sites/$2.firma.local.json"; }
app_units() { docker exec "$1" bash -c "systemctl list-units --state=active --no-legend --plain 'wspanel-web_$2_firma_local-app*' | awk '{print \$1}'"; }
app_unit_is() { [[ $(app_units "$1" "$2") == "$3" ]]; }
apps_serve_on() { # apps_serve_on NODE SLOT WHEN
	local n unit up
	for n in $APPS; do
		unit="wspanel-web_${n}_firma_local-app.service"
		[[ $2 == b ]] && unit="wspanel-web_${n}_firma_local-appb.service"
		eventually 120 "$3: $n is served through the floating IP" app_answers "$n" "$VIP"
		expect "$3: $n keeps its slot" "$(app_slot "$1" "$n")" "$2"
		# The slot left behind finishes first; then one process is left.
		eventually 60 "$3: $n runs in that slot only" app_unit_is "$1" "$n" "$unit"
		up=$(docker exec "$1" cat "/etc/panel-proxy/sites/$n.firma.local.upstream")
		check "$3: $n's address for the edge is that slot's ($up)" docker exec "$1" grep -rqF -- "${up#127.0.0.1:}" "/etc/systemd/system/$unit" "/etc/panel-sites/"
	done
}
apps_restart() { # apps_restart NODE: each goes through its other slot
	local n o
	for n in $APPS; do
		o=$(agent_out "$1" site.restart "{\"domain\":\"$n.firma.local\"}")
		contains "$n restarts through its other slot" "$o" "zero-downtime"
	done
}

# apps_create: a worker, a Node and a Python site on the primary, each
# answering <name>-app (once; a later scenario finds them there).
apps_create() {
	local o
	docker exec "$P" test -e /var/lib/panel-agent/sites/wk.firma.local.json && return
	o=$(agent_out "$P" node.install '{"version":"24"}'); log "Node: ${o:0:120}"
	o=$(agent_out "$P" python.install '{"version":"3.13"}'); log "Python: ${o:0:120}"
	agent "$P" site.create '{"domain":"wk.firma.local","mode":"worker","framework":"laravel"}' >/dev/null && ok "a worker site" || bad "site.create wk"
	agent "$P" site.create '{"domain":"nd.firma.local","mode":"node","framework":"node","node_version":"24"}' >/dev/null && ok "a Node site" || bad "site.create nd"
	agent "$P" site.create '{"domain":"py.firma.local","mode":"python","framework":"python","python_version":"3.13"}' >/dev/null && ok "a Python site" || bad "site.create py"
	on_i "$P" runuser -u web_wk_firma_local -- tee /srv/sites/wk.firma.local/current/public/frankenphp-worker.php >/dev/null <<'PHP'
<?php while (frankenphp_handle_request(function () { echo 'wk-app'; })) {}
PHP
	on_i "$P" runuser -u web_nd_firma_local -- tee /srv/sites/nd.firma.local/current/server.js >/dev/null <<'JS'
require('http').createServer((q, r) => r.end('nd-app')).listen(process.env.PORT, process.env.HOST)
JS
	on_i "$P" runuser -u web_py_firma_local -- tee /srv/sites/py.firma.local/current/app.py >/dev/null <<'PY'
import os
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
class H(BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200); self.send_header("Content-Length", "6"); self.end_headers(); self.wfile.write(b"py-app")
ThreadingHTTPServer((os.environ["HOST"], int(os.environ["PORT"])), H).serve_forever()
PY
}
scenario_app_slots() {
	local o n
	apps_create
	agent "$P" site.restart '{"domain":"wk.firma.local"}' >/dev/null 2>&1 # its first start: nothing ran before
	# From slot a, wherever an earlier scenario left them.
	for n in $APPS; do
		[[ $(app_slot "$P" "$n") == b ]] && agent "$P" site.restart "{\"domain\":\"$n.firma.local\"}" >/dev/null 2>&1
	done
	apps_restart "$P"
	apps_serve_on "$P" b "on the primary"

	wait_synced "$S"
	for n in $APPS; do expect "the standby runs no process of $n" "$(app_units "$S" "$n")" ""; done
	o=$(agent_out "$P" mirror.switchover)
	contains "a switchover with the sites in slot b" "$o" '"switched":true'
	apps_serve_on "$S" b "after the switchover"
	for n in $APPS; do expect "the old primary runs no process of $n" "$(app_units "$P" "$n")" ""; done

	# The other slot from here on: what the old primary has on disk is old.
	apps_restart "$S"
	apps_serve_on "$S" a "restarted on the new primary"
	wait_synced "$P"
	o=$(agent_out "$S" mirror.switchover)
	contains "and back with the sites in slot a" "$o" '"switched":true'
	apps_serve_on "$P" a "after the way back"

	apps_restart "$P"
	apps_serve_on "$P" b "before the outage"
	wait_synced "$S"
	docker kill "$P" >/dev/null && ok "the primary dies"
	eventually $((FAILOVER * 3 + 60)) "the standby takes over" is_role "$S" primary
	apps_serve_on "$S" b "after the failover"
}

scenario_root_write_on_standby() {
	# MariaDB's read_only does not bind root (and MariaDB has no
	# super_read_only): a root session on the standby writes into the replica.
	docker exec "$S" mariadb shop -e "INSERT INTO t (v) VALUES ('root-on-standby')" && ok "root writes on the standby"
	write_row "$P" "after-root-write"
	eventually 180 "the standby notices the write outside replication" events_have "$S" "zapisoval mimo replikaci"
	wait_synced "$S"
	ok "replication runs again"
	check "the primary's newer write arrived" has_row "$S" after-root-write
	check "the replica is the primary's again (the local row is gone)" lacks_row "$S" root-on-standby
	check "the local row is kept in the dump made before seeding" docker exec "$S" bash -c "zcat \$(ls -t /var/backups/wspanel/mirror/mariadb-before-seed-*.sql.gz | head -1) | grep -q root-on-standby"
	assert_consistent "$P" "$S"
	write_row "$P" "later"
	eventually 30 "and it keeps replicating" has_row "$S" later
}

scenario_site_domains() {
	# A real Laravel (composer create-project) on aaa.firma.local with the
	# alias ccc.firma.local and the redirect host www.aaa.firma.local; its
	# routes are bound to a domain each (Route::domain).
	agent "$P" site.create '{"domain":"aaa.firma.local","framework":"laravel","php_version":"8.4"}' >/dev/null && ok "the site aaa.firma.local" || bad "site.create aaa.firma.local"
	o=$(agent_out "$P" site.edge '{"domain":"aaa.firma.local","aliases":["ccc.firma.local"],"redirect_hosts":["www.aaa.firma.local"]}')
	contains "its alias and redirect host" "$o" '"aliases":["ccc.firma.local"]'
	if docker exec "$P" runuser -u web_aaa_firma_local -- env HOME=/tmp/lara-home COMPOSER_HOME=/tmp/lara-composer \
		bash -c 'cd /srv/sites/aaa.firma.local/releases && composer create-project laravel/laravel lara --no-interaction --prefer-dist -q' >/dev/null 2>&1; then
		ok "a fresh Laravel ($(on "$P" php /srv/sites/aaa.firma.local/releases/lara/artisan --version))"
	else
		bad "composer create-project laravel/laravel"
		return
	fi
	docker exec -i "$P" runuser -u web_aaa_firma_local -- bash -c 'cat >> /srv/sites/aaa.firma.local/releases/lara/routes/web.php' <<'ROUTES'

// e2e: routing by the domain the site was called on.
$who = fn (string $app) => fn () => response()->json([
    'app' => $app, 'host' => request()->getHost(), 'secure' => request()->isSecure(),
    'ip' => request()->ip(), 'url' => url('/x'), 'aaa' => route('aaa.whoami'), 'ccc' => route('ccc.whoami'),
]);
Route::domain('aaa.firma.local')->get('/whoami', $who('aaa'))->name('aaa.whoami');
Route::domain('ccc.firma.local')->get('/whoami', $who('ccc'))->name('ccc.whoami');
Route::domain('aaa.firma.local')->get('/only-aaa', fn () => 'only-aaa');
ROUTES
	docker exec "$P" runuser -u web_aaa_firma_local -- ln -sfn releases/lara /srv/sites/aaa.firma.local/current
	domain_checks "$P"
	wait_synced "$S"
	contains "switch over to the standby" "$(agent "$P" mirror.switchover)" '"switched":true'
	domain_checks "$S"
	wait_synced "$P"
	contains "and back" "$(agent "$S" mirror.switchover)" '"switched":true'
	domain_checks "$P"
}
whoami_is() { # whoami_is HOST APP: the host's /whoami answers from that route
	docker exec "$D" curl -sk --max-time 5 --resolve "$1:443:$VIP" "https://$1/whoami" | grep -q "\"app\":\"$2\""
}
# domain_checks NODE: what a LAN client sees through the floating IP, NODE serving.
domain_checks() {
	local o
	eventually 60 "[$1] aaa.firma.local is served" whoami_is aaa.firma.local aaa
	o=$(docker exec "$D" curl -sk --max-time 5 --resolve "aaa.firma.local:443:$VIP" https://aaa.firma.local/whoami)
	contains "[$1] the main domain reaches its route" "$o" '"app":"aaa","host":"aaa.firma.local"'
	contains "[$1] Laravel sees https" "$o" '"secure":true'
	contains "[$1] and the client's address" "$o" "\"ip\":\"$DIP\""
	contains "[$1] url() is on the domain called" "$o" '"url":"https:\/\/aaa.firma.local\/x"'
	contains "[$1] route() builds the other domain's address" "$o" '"ccc":"https:\/\/ccc.firma.local\/whoami"'
	o=$(docker exec "$D" curl -sk --max-time 5 --resolve "ccc.firma.local:443:$VIP" https://ccc.firma.local/whoami)
	contains "[$1] the alias reaches its own route" "$o" '"app":"ccc","host":"ccc.firma.local"'
	contains "[$1] url() follows the alias" "$o" '"url":"https:\/\/ccc.firma.local\/x"'
	expect "[$1] a route of one domain is not on the other" "$(docker exec "$D" curl -sk -o /dev/null -w '%{http_code}' --max-time 5 --resolve "ccc.firma.local:443:$VIP" https://ccc.firma.local/only-aaa)" 404
	expect "[$1] and is on its own" "$(docker exec "$D" curl -sk --max-time 5 --resolve "aaa.firma.local:443:$VIP" https://aaa.firma.local/only-aaa)" only-aaa
	expect "[$1] the redirect host answers 308 to the main domain, path kept" \
		"$(docker exec "$D" curl -sk -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 5 --resolve "www.aaa.firma.local:443:$VIP" 'https://www.aaa.firma.local/whoami?q=1')" \
		"308 https://aaa.firma.local/whoami?q=1"
	# A client's own forwarding headers never pass for the truth.
	o=$(docker exec "$D" curl -sk --max-time 5 -H 'X-Forwarded-For: 6.6.6.6' -H 'X-Forwarded-Host: evil.example' -H 'X-Forwarded-Proto: http' \
		--resolve "aaa.firma.local:443:$VIP" https://aaa.firma.local/whoami)
	contains "[$1] a spoofed X-Forwarded-For is ignored (the real client's address)" "$o" "\"ip\":\"$DIP\""
	contains "[$1] a spoofed X-Forwarded-Host is ignored" "$o" '"host":"aaa.firma.local"'
	contains "[$1] a spoofed X-Forwarded-Proto is ignored" "$o" '"secure":true'
	expect "[$1] an unknown host gets nothing" "$(docker exec "$D" curl -sk -o /dev/null -w '%{http_code}' --max-time 5 --resolve "nobody.firma.local:443:$VIP" https://nobody.firma.local/ 2>/dev/null)" 000
}

# ---------------------------------------------------------------- failovers

scenario_promote_by_hand() {
	local from=$P to=$S i id kv=wspanel-web_shop_firma_local-valkey.service
	for i in there back; do
		wait_synced "$to"
		# Runs, but would not start with the system (started by hand).
		docker exec "$from" systemctl disable -q "$kv"
		id=$(mget "$to" .node_id)
		agent "$to" mirror.promote "{\"confirm\":\"$id\"}" >/dev/null
		expect "$i: the standby took over" "$(role "$to")" primary
		eventually 90 "$i: the old primary is its standby, nobody clicked anything" is_role "$from" standby
		contains "$i: and says so" "$(events "$from")" "připojeno zpět jako zrcadlo"
		eventually 30 "$i: the site's Valkey runs" docker exec "$to" systemctl is-active -q "$kv"
		check "$i: and will start with the system" docker exec "$to" systemctl is-enabled -q "$kv"
		check "$i: it does not run on the standby" bash -c "! docker exec $from systemctl is-active -q $kv"
		from=$S to=$P
	done
	eventually 120 "the site is served" served_at "$VIP"
}

# The site as a browser sees it that trusts the primary's root certificate only.
tls_get() { docker exec "$D" curl -s -o /dev/null -w '%{http_code}/%{exitcode}' --max-time 3 --cacert /root/primary-ca.crt --resolve "shop.firma.local:443:$VIP" https://shop.firma.local/index.html; }
tls_trusted() { [[ $(tls_get) == 200/0 ]]; }
renew_internal() { # renew_internal NODE: as when the certificate runs out
	docker exec "$1" bash -c 'rm -rf /var/lib/panel-proxy/caddy/certificates/{local,sites}/shop.firma.local; systemctl restart panel-proxy'
}
NAS_UNIT=wspanel-mount-web_shop_firma_local-e2e.service
scenario_certificates() {
	eventually 60 "the sites have the mirror's shared CA" docker exec "$P" test -e /etc/panel-proxy/pki-sites.caddy
	docker exec "$P" cat /var/lib/panel-proxy/caddy/pki/authorities/local/root.crt | docker exec -i "$D" tee /root/primary-ca.crt >/dev/null
	eventually 30 "the site's certificate is trusted on the primary" tls_trusted
	# A network disk that never answers: its unit hangs until it times out.
	docker exec "$P" bash -c "printf '[Unit]\nDescription=e2e: a NAS that is down\n[Service]\nType=oneshot\nRemainAfterExit=yes\nTimeoutStartSec=60\nExecStart=/usr/bin/sleep 300\n[Install]\nWantedBy=multi-user.target\n' >/etc/systemd/system/$NAS_UNIT; systemctl daemon-reload; systemctl enable -q $NAS_UNIT"
	wait_synced "$S"
	docker exec "$D" bash -c 'rm -f /root/tls-stop /root/tls-seen'
	docker exec -d "$D" bash -c "while [[ ! -e /root/tls-stop ]]; do curl -s -o /dev/null -w '%{exitcode}\n' --max-time 1 --cacert /root/primary-ca.crt --resolve shop.firma.local:443:$VIP https://shop.firma.local/index.html >>/root/tls-seen; sleep 0.2; done"
	local t0=$SECONDS
	contains "a switchover with a dead network disk" "$(agent "$P" mirror.switchover)" '"switched":true'
	((SECONDS - t0 < 45)) && ok "the disk does not hold it up ($((SECONDS - t0))s)" || bad "the disk does not hold it up" "$((SECONDS - t0))s"
	eventually 30 "served by the other server, the certificate trusted" tls_trusted
	docker exec "$D" touch /root/tls-stop
	expect "no TLS error on the way (35: refused, 60: not trusted)" "$(docker exec "$D" grep -cE '^(35|60)$' /root/tls-seen)" 0
	renew_internal "$S"
	eventually 30 "renewed on the other server: still trusted" tls_trusted
	docker exec "$S" bash -c "systemctl disable -q --now $NAS_UNIT; rm -f /etc/systemd/system/$NAS_UNIT; systemctl daemon-reload"
	docker exec "$P" bash -c "systemctl disable -q --now $NAS_UNIT; rm -f /etc/systemd/system/$NAS_UNIT; systemctl daemon-reload"
	wait_synced "$P"
	contains "back" "$(agent "$S" mirror.switchover)" '"switched":true'
	eventually 30 "trusted back on the primary" tls_trusted
	renew_internal "$P"
	eventually 30 "and renewed there" tls_trusted
}

# watched NODE [KEY]: the key the node reports to a monitoring with, as its
# panel reads it; with KEY it is set first.
watched() {
	docker exec -i "$1" runuser -u panel -- php -d display_errors=stderr -- "${2:-}" <<'PHP'
<?php
chdir('/srv/panel/current');
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (($argv[1] ?? '') !== '') {
    App\Services\Notify\MonitoringExport::enable('https://monitoring.invalid', $argv[1], []);
}
echo Illuminate\Support\Facades\Crypt::decryptString(App\Models\Setting::get('monitor.key'));
PHP
}

# printer NODE: printing with one printer, which every node has of its own.
has_cups() { docker exec "$1" systemctl is-active --quiet cups; }
has_printer() { docker exec "$1" lpstat -v Labels >/dev/null 2>&1; }
printer() {
	agent "$1" cups.install >/dev/null
	eventually 180 "$1 has printing" has_cups "$1"
	agent "$1" cups.printer_add '{"name":"Labels","uri":"socket://'"$DIP"':9100","model":"raw"}' >/dev/null
	eventually 60 "$1 has a printer" has_printer "$1"
}
# prints NODE: the site's user may print there, and CUPS knows the password
# the site signs in with (its .env, the way rawilk/laravel-printing does).
prints() {
	docker exec "$1" bash -c 'echo label | runuser -u web_shop_firma_local -- lp -d Labels' >/dev/null 2>&1 &&
		docker exec "$1" php -r '
			preg_match("/^CUPS_SERVER_PASSWORD=\"?([^\"\n]+)/m", file_get_contents("/srv/sites/shop.firma.local/shared/.env"), $pw);
			preg_match("/^web_shop_firma_local:(.+)$/m", file_get_contents("/etc/cups/wspanel-print.passwd"), $hash);
			exit(isset($pw[1], $hash[1]) && hash_equals($hash[1], crypt($pw[1], $hash[1])) ? 0 : 1);'
}
no_prints() { ! prints "$1"; }

scenario_failover_and_back() {
	local before
	printer "$P"
	printer "$S"
	agent "$P" site.printing '{"domain":"shop.firma.local","printers":["Labels"]}' >/dev/null
	check "the site prints on the primary" prints "$P"
	check "and not on the standby" no_prints "$S"
	expect "the primary has a monitoring key" "$(watched "$P" key-of-the-primary-01)" key-of-the-primary-01
	expect "the standby has its own" "$(watched "$S" key-of-the-standby-01)" key-of-the-standby-01
	agent "$S" mirror.sync_now >/dev/null
	sleep 5
	wait_synced "$S"
	write_row "$P" "before-outage"
	eventually 30 "the last write reached the standby" has_row "$S" before-outage
	before=$(rows "$P")
	docker stop "$P" >/dev/null && ok "the primary is down"
	eventually $((FAILOVER * 3 + 60)) "the standby promotes itself" is_role "$S" primary
	eventually 60 "the new primary holds the floating IP" holds "$S"
	eventually 240 "the site is served through the floating IP" served_at "$VIP"
	expect "MariaDB takes writes" "$(on "$S" mariadb -N -e 'SELECT @@read_only')" 0
	expect "PostgreSQL promoted" "$(on "$S" runuser -u postgres -- psql -tAq -c 'SELECT pg_is_in_recovery()')" f
	expect "no replicated row is lost" "$(rows "$S")" "$before"
	write_row "$S" "on-new-primary" && ok "a write on the new primary" || bad "a write on the new primary"
	check "the site's application can write on the new primary" app_write "$S" app-on-new-primary
	expect "Valkey data kept" "$(valkey "$S" valkey GET greeting)" before
	expect "the site's temp folder is there (uploads, sessions)" "$(on "$S" stat -c '%U %a' /srv/sites/shop.firma.local/tmp 2>&1)" "web_shop_firma_local 700"
	check "and PHP can write a session into it" docker exec "$S" runuser -u web_shop_firma_local -- php -d session.save_path=/srv/sites/shop.firma.local/tmp -r 'session_start(); $_SESSION["x"]=1; session_write_close(); exit(is_file(session_save_path()."/sess_".session_id()) ? 0 : 1);'
	eventually 60 "the site prints on the new primary" prints "$S"
	expect "it reports to the monitoring under its own key" "$(watched "$S")" key-of-the-standby-01
	expect "it keeps its own panel domain" "$(on "$S" jq -r .panel_domain /etc/panel-agent/agent.json)" "$S.firma.local"
	expect "and its own APP_URL" "$(on "$S" sed -n 's/^APP_URL=//p' /srv/panel/shared/.env)" "https://$S.firma.local"
	contains "the panel's users came along" "$(on "$S" sqlite3 /srv/panel/shared/database.sqlite 'SELECT count(*) FROM users')" ""
	expect "Windows DNS stays on the floating IP" "$(dns_a shop)" "$VIP"

	docker start "$P" >/dev/null
	eventually 240 "the old primary steps down" is_role "$P" fenced
	eventually 60 "it serves no sites" no_edges "$P"
	expect "its stopped workers do not count as failed" "$(on "$P" systemctl list-units --failed --no-legend --plain 'wspanel-web_*')" ""
	eventually 90 "its MariaDB is read-only" read_only_is "$P" 1
	never 30 "it never takes the floating IP" holds "$P"
	expect "one holder" "$(holders)" 1

	contains "it rejoins as the standby" "$(agent "$P" mirror.rejoin)" '"role":"standby"'
	local backup
	backup=$(on "$P" bash -c 'ls -d /var/backups/wspanel/mirror/rejoin-* | tail -1')
	check "its state is saved before the rejoin" docker exec "$P" bash -c "ls $backup/before-rejoin-*.wspbak"
	wait_synced "$P"
	ok "rejoined: every layer in order"
	eventually 60 "the new primary's write reached it" has_row "$P" on-new-primary
	assert_consistent "$S" "$P"
	check "PostgreSQL's data of the old primary is kept aside" docker exec "$P" bash -c 'ls -d /var/lib/postgresql/*/main.before-rejoin-*'

	before=$(rows "$S")
	contains "a planned switchover back" "$(agent "$S" mirror.switchover)" '"switched":true'
	expect "the old primary is primary again" "$(role "$P")" primary
	expect "and the other its standby" "$(role "$S")" standby
	eventually 60 "the site prints on it again" prints "$P"
	expect "it has its own monitoring key again" "$(watched "$P")" key-of-the-primary-01
	expect "nothing of the other counts as failed" "$(on "$S" systemctl list-units --failed --no-legend --plain 'wspanel-web_*')" ""
	eventually 60 "the floating IP is back" holds "$P"
	eventually 60 "the other let go of it" not_holds "$S"
	eventually 240 "served through the floating IP" served_at "$VIP"
	expect "no write lost in the switchover" "$(rows "$P")" "$before"
}

scenario_isolation() {
	# The primary's link goes (a cable, a switch port): no ARP either.
	docker network disconnect "$NET" "$P"
	eventually $((FAILOVER)) "the cut-off primary fences itself" mget_is "$P" '.role' fenced
	check "and lets go of the floating IP" not_holds "$P"
	eventually $((FAILOVER * 3 + 60)) "the standby takes over" is_role "$S" primary
	eventually 60 "and holds the floating IP" holds "$S"
	eventually 240 "the site is served" served_at "$VIP"
	docker network connect --ip "$PIP" "$NET" "$P"
	never 45 "the old primary stays fenced (a newer epoch serves)" is_role "$P" primary
	expect "one holder" "$(holders)" 1
}

scenario_promotion_race() {
	# The primary's agent and edge are down (the standby sees nothing), its
	# host is up. The administrator promotes the standby by hand; while that
	# runs (minutes), the old primary's agent comes back as a primary.
	docker exec "$P" systemctl stop panel-agent panel-proxy
	eventually 60 "the standby sees the primary down" mget_is "$S" '.status.peer_up' false
	local id
	id=$(mget "$S" .node_id)
	docker exec -d "$S" php /opt/wspanel/dev/agent-call.php mirror.promote "{\"confirm\":\"$id\"}"
	eventually 60 "the promotion runs" mget_is "$S" '.status.action' promoting
	docker exec "$P" systemctl start panel-agent
	eventually 60 "the returning primary steps down at once" is_role "$P" fenced
	eventually 5 "it lets go of the floating IP at once" not_holds "$P"
	eventually 600 "the promotion completes" is_role "$S" primary
	eventually 60 "the new primary holds the floating IP" holds "$S"
	expect "one holder" "$(holders)" 1
	expect "the old one is still fenced" "$(role "$P")" fenced
	docker exec "$P" systemctl start panel-proxy
}

scenario_switchover_incomplete() {
	# The standby fences the primary for a switchover, then its agent dies
	# before taking over: nobody would serve.
	docker exec -d "$P" php /opt/wspanel/dev/agent-call.php mirror.switchover
	eventually 60 "the primary is fenced for the switchover" mget_is "$P" '.fenced' switchover
	docker exec "$S" systemctl kill -s KILL panel-agent
	docker exec "$S" systemctl start panel-agent
	eventually 60 "the standby is back as a standby" is_role "$S" standby
	eventually 240 "the primary serves again by itself" is_role "$P" primary
	eventually 60 "with the floating IP" holds "$P"
	eventually 120 "and the site" served_at "$VIP"
	contains "and says why" "$(events "$P")" "plánované přepnutí nedoběhlo"
	expect "MariaDB takes writes again" "$(on "$P" mariadb -N -e 'SELECT @@read_only')" 0
	check "the site's application can write again" app_write "$P" after-incomplete-switchover
}

# break_rsync NODE WHEN: its rsync fails always, or only once the primary is
# fenced for a switchover (WHEN: always | fenced).
break_rsync() {
	docker exec -i "$1" bash -c 'cat >/usr/bin/rsync.e2e-new && cp -a /usr/bin/rsync /usr/bin/rsync.e2e-orig && chmod 755 /usr/bin/rsync.e2e-new && mv /usr/bin/rsync.e2e-new /usr/bin/rsync' <<EOF
#!/bin/bash
if [[ $2 == always ]] || php /opt/wspanel/dev/agent-call.php mirror.status | grep -q '"fenced":"switchover"'; then
	echo 'e2e: broken' >&2
	exit 23
fi
exec /usr/bin/rsync.e2e-orig "\$@"
EOF
}
mend_rsync() { docker exec "$1" bash -c '[[ ! -e /usr/bin/rsync.e2e-orig ]] || mv /usr/bin/rsync.e2e-orig /usr/bin/rsync'; }
rows_equal() { [[ $(lost_rows "$P" "$1" "$S") == 0 && $(pg_lost_rows "$P" "$1" "$S") == 0 ]]; }

scenario_switchover_unsafe() {
	local o t0 before
	# Broken before: the primary is never stopped.
	before=$(events "$P" | grep -c "přestal obsluhovat weby (switchover)")
	break_rsync "$S" always
	start_writer "$P" unsafe 900
	sleep 3
	o=$(agent_out "$P" mirror.switchover)
	contains "a switchover onto a broken copy is refused" "$o" "nothing was switched"
	contains "and says what is wrong" "$o" "sites"
	expect "the primary is still the primary" "$(role "$P")" primary
	expect "the standby is still the standby" "$(role "$S")" standby
	expect "its databases take writes" "$(on "$P" mariadb -N -e 'SELECT @@read_only')" 0
	expect "it was not stopped even for a moment" "$(events "$P" | grep -c "přestal obsluhovat weby (switchover)")" "$before"
	eventually 90 "the primary's panel sees that the copy is not in order" mget_is "$P" '.status.peer.readiness.ready' false
	mend_rsync "$S"
	wait_synced "$S"
	eventually 120 "and that it is again" mget_is "$P" '.status.peer.readiness.ready' true

	# Broken after the primary stopped: it serves again at once.
	break_rsync "$S" fenced
	t0=$(date +%s)
	o=$(agent_out "$P" mirror.switchover)
	contains "a last sync that fails ends the switchover" "$o" "the last sync"
	expect "the primary had stopped for it" "$(events "$P" | grep -c "přestal obsluhovat weby (switchover)")" $((before + 1))
	eventually 20 "it serves again right away" is_role "$P" primary
	expect "the standby did not take over" "$(role "$S")" standby
	eventually 30 "MariaDB takes writes again" read_only_is "$P" 0
	eventually 30 "with the floating IP" holds "$P"
	eventually 60 "and the site" served_at "$VIP"
	check "the site's application writes" app_write "$P" after-unsafe
	outage_at_most "$t0" 90 "the outage of the refused switchover is short"
	mend_rsync "$S"
	wait_synced "$S"
	stop_writer "$P" unsafe
	(($(acked "$P" unsafe) > 20)) && ok "the writer wrote ($(acked "$P" unsafe) rows)" || bad "the writer wrote"
	expect "MariaDB: nothing acknowledged is lost on the primary" "$(lost_rows "$P" unsafe "$P")" 0
	eventually 60 "nor missing on the standby" rows_equal unsafe
	assert_consistent "$P" "$S"
}

# mongo_js NODE JS: as that node's administrator; mongo_app: as the site's
# own account, the way its application connects.
mongo_js() {
	docker exec -i "$1" bash -c 'mongosh --quiet --norc "mongodb://wspanel:$(cat /var/lib/panel-agent/mongodb-admin.pw)@127.0.0.1:27017/shopm?authSource=admin" --file /dev/stdin' <<<"$2"
}
mongo_app() {
	docker exec -i "$1" mongosh --quiet --norc "mongodb://shopm:$MONGO_PW@127.0.0.1:27017/shopm?authSource=shopm" --file /dev/stdin <<<"$2"
}
# ded NODE SQL: the dedicated database, the way the site's .env says.
ded() {
	docker exec -i "$1" bash -c '
		envv() { sed -n "s/^$1=\"\{0,1\}\([^\"]*\)\"\{0,1\}\$/\1/p" /srv/sites/ded.firma.local/shared/.env; }
		s=$(envv DB_SOCKET)
		if [[ -n $s ]]; then a=(--socket="$s"); else a=(-h "$(envv DB_HOST)" -P "$(envv DB_PORT)"); fi
		mariadb -N "${a[@]}" -u "$(envv DB_USERNAME)" -p"$(envv DB_PASSWORD)" "$(envv DB_DATABASE)"' <<<"$2"
}
# dedpg NODE SQL: the site's dedicated PostgreSQL ($DEDPG), as its owner.
dedpg() {
	docker exec -i "$1" setpriv --reuid="wsd_$DEDPG" --regid="wsd_$DEDPG" --init-groups --reset-env -- \
		psql -XqAt -v ON_ERROR_STOP=1 -h "/run/wspanel-db/$DEDPG" -p $((6000 + DEDPG)) -d dedpg <<<"$2"
}
write_layers() { # write_layers NODE TAG
	dedpg "$1" "INSERT INTO t (v) VALUES ('$2')" && ok "$2: dedicated PostgreSQL written" || bad "$2: dedicated PostgreSQL written"
	mongo_js "$1" "db.t.insertOne({v: '$2'})" >/dev/null && ok "$2: MongoDB written" || bad "$2: MongoDB written"
	ded "$1" "INSERT INTO t (v) VALUES ('$2')" && ok "$2: dedicated MariaDB written" || bad "$2: dedicated MariaDB written"
	docker exec "$1" bash -c "echo $2 | runuser -u web_shop_firma_local -- tee /srv/sites/shop.firma.local/shared/storage/$2.txt" >/dev/null && ok "$2: a file written" || bad "$2: a file written"
	valkey "$1" valkey SET "$2" "$2" >/dev/null && ok "$2: Valkey written" || bad "$2: Valkey written"
}
have_layers() { # have_layers NODE TAG
	expect "$2: MongoDB is there" "$(mongo_js "$1" "print(db.t.countDocuments({v: '$2'}))" 2>&1 | tail -1)" 1
	expect "$2: the application's MongoDB account works" "$(mongo_app "$1" "print(db.t.countDocuments({v: '$2'}))" 2>&1 | tail -1)" 1
	expect "$2: the dedicated database is there" "$(ded "$1" "SELECT count(*) FROM t WHERE v = '$2'" 2>&1 | tail -1)" 1
	expect "$2: the dedicated PostgreSQL is there" "$(dedpg "$1" "SELECT count(*) FROM t WHERE v = '$2'" 2>&1 | tail -1)" 1
	expect "$2: with the application's password" "$(dedpg "$1" "SELECT rolpassword FROM pg_authid WHERE rolname = 'dedpg'" 2>&1 | tail -1)" "$DEDPG_HASH"
	expect "$2: the file is there" "$(docker exec "$1" cat "/srv/sites/shop.firma.local/shared/storage/$2.txt" 2>&1)" "$2"
	expect "$2: Valkey is there" "$(valkey "$1" valkey GET "$2" 2>&1 | tail -1)" "$2"
}

# setup_layers: MongoDB and two dedicated servers, once.
setup_layers() {
	local o i dedmy
	[[ -z ${DEDPG:-} ]] || return 0
	# After an upgrade to a release line that is not out yet (--from): its apt
	# channel does not exist, and apt-get update fails on it.
	for i in "$P" "$S"; do on "$i" bash -c 'grep -rlZ "github.io/wspanel" /etc/apt/sources.list.d | xargs -0 -r rm -f'; done
	o=$(agent_out "$P" engine.install '{"engine":"mongodb"}')
	contains "MongoDB on the primary" "$o" '"installed":true'
	o=$(agent "$P" db.create '{"engine":"mongodb","name":"shopm"}')
	MONGO_PW=$(jqr "$P" .password <<<"$o")
	agent "$P" site.create '{"domain":"ded.firma.local","framework":"laravel","php_version":"8.4"}' >/dev/null && ok "a site with a server of its own" || bad "site.create ded"
	o=$(agent_out "$P" db.instance_create '{"domain":"ded.firma.local","engine":"mariadb","memory_mb":256}')
	contains "its dedicated MariaDB" "$o" '"engine":"mariadb"'
	o=$(jqr "$P" .id <<<"$o")
	dedmy=$o DEDMY=$o
	agent "$P" db.create "{\"engine\":\"mariadb\",\"name\":\"ded\",\"domain\":\"ded.firma.local\",\"instance\":$o}" >/dev/null && ok "its database" || bad "db.create ded"
	ded "$P" "CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(40))" && ok "a table in it" || bad "a table in it"
	# On another site: a site's .env names one database.
	agent "$P" site.create '{"domain":"dedpg.firma.local","framework":"laravel","php_version":"8.4"}' >/dev/null && ok "another such site" || bad "site.create dedpg"
	o=$(agent_out "$P" db.instance_create '{"domain":"dedpg.firma.local","engine":"postgresql","memory_mb":256}')
	contains "its dedicated PostgreSQL" "$o" '"engine":"postgresql"'
	DEDPG=$(jqr "$P" .id <<<"$o")
	agent "$P" db.create "{\"engine\":\"postgresql\",\"name\":\"dedpg\",\"domain\":\"dedpg.firma.local\",\"instance\":$DEDPG}" >/dev/null && ok "its database" || bad "db.create dedpg"
	dedpg "$P" 'SET ROLE dedpg; CREATE TABLE t (id serial PRIMARY KEY, v text)' && ok "a table in it" || bad "a table in it"
	DEDPG_HASH=$(dedpg "$P" "SELECT rolpassword FROM pg_authid WHERE rolname = 'dedpg'")
	# Stopped while it starts (a reboot, then the fence): MariaDB would hang.
	i=$dedmy
	check "a dedicated MariaDB stopped while it starts does not hang" docker exec "$P" timeout 30 bash -c \
		"for k in 1 2 3; do systemctl restart wspanel-db-$i && sleep 0.1 && systemctl stop wspanel-db-$i || exit 1; done; systemctl start wspanel-db-$i"
	eventually 30 "and serves again" ded "$P" "SELECT 1"
	agent "$S" mirror.sync_now >/dev/null
	eventually 900 "the standby installs MongoDB and replicates it" layer_ok "$S" mongodb
	eventually 300 "and the dedicated servers" layer_ok "$S" instances
	eventually 300 "the software is the same" layer_ok "$S" software
	eventually 300 "the standby is ready" mget_is "$S" .readiness.ready true
}

scenario_switchover_every_layer() {
	local o i from to
	setup_layers
	write_layers "$P" live
	eventually 10 "MongoDB follows within seconds" mongo_has "$S" live
	eventually 10 "the dedicated PostgreSQL too" dedpg_has "$S" live
	eventually 10 "and the dedicated MariaDB" ded_has "$S" live
	contains "the standby's MongoDB refuses writes" "$(mongo_app "$S" "db.t.insertOne({v: 'no'})" 2>&1)" "not primary"
	agent "$S" mirror.sync_now >/dev/null
	eventually 400 "no dumps are kept of what is replicated" no_dumps "$S"

	# Each time written seconds before the switchover: a regular dump would
	# be minutes old.
	from=$P to=$S
	for i in 1 2 3; do
		write_layers "$from" "layer$i"
		o=$(agent_out "$from" mirror.switchover)
		contains "switchover $i: $from → $to" "$o" '"switched":true'
		lacks "switchover $i: the old primary follows" "$o" rejoin_error
		expect "switchover $i: taken over without a problem" "$(events "$to" | grep "tento server je teď primár" | tail -1 | sed -n 's/.*problémy: //p')" ""
		expect "switchover $i: $to serves" "$(role "$to")" primary
		have_layers "$to" "layer$i"
		if ((i > 1)); then have_layers "$to" layer1; fi
		wait_synced "$from"
		eventually 600 "switchover $i: the other copies again" mget_is "$from" .readiness.ready true
		if [[ $from == "$P" ]]; then from=$S to=$P; else from=$P to=$S; fi
	done
}

mongo_has() { [[ $(mongo_js "$1" "db.getMongo().setReadPref('secondaryPreferred'); print(db.t.countDocuments({v: '$2'}))" 2>&1 | tail -1) == 1 ]]; }
dedpg_has() { [[ $(dedpg "$1" "SELECT count(*) FROM t WHERE v = '$2'" 2>&1 | tail -1) == 1 ]]; }
ded_root() { docker exec -i "$1" mariadb -N --socket="/run/wspanel-db/$DEDMY/mysqld.sock" ded <<<"$2"; } # over the server's own socket
ded_has() { [[ $(ded_root "$1" "SELECT count(*) FROM t WHERE v = '$2'" 2>&1 | tail -1) == 1 ]]; }
no_dumps() { [[ -z $(docker exec "$1" bash -c 'ls /var/lib/panel-agent/mirror/dumps 2>/dev/null') ]]; }

# Three writers, each noting (on disk) what its server acknowledged.
# Every start counts from a number of its own: the rows of an earlier scenario
# neither collide with the new ones nor stand in for lost ones.
LAYER_ROUND=0
start_layer_writers() { # start_layer_writers NODE
	local from=$((++LAYER_ROUND * 10000))
	docker exec "$1" bash -c 'rm -f /root/acked-lm /root/acked-lp /root/acked-ly'
	docker exec -d "$1" bash -c "mongosh --quiet --norc 'mongodb://shopm:$MONGO_PW@127.0.0.1:27017/shopm?authSource=shopm' --eval '
		const fs = require(\"fs\");
		for (let i = $from; i < $from + 6000; i++) { db.w.insertOne({_id: i}); fs.appendFileSync(\"/root/acked-lm\", i + \"\\n\"); sleep(100); }'"
	docker exec -d "$1" bash -c "for ((i = $from; i < $from + 6000; i++)); do
		setpriv --reuid=wsd_$DEDPG --regid=wsd_$DEDPG --init-groups --reset-env -- psql -Xq -v ON_ERROR_STOP=1 -h /run/wspanel-db/$DEDPG -p $((6000 + DEDPG)) -d dedpg -c \"INSERT INTO t (v) VALUES ('w-\$i')\" && echo \$i >> /root/acked-lp
		sleep 0.1; done"
	docker exec -d "$1" bash -c "for ((i = $from; i < $from + 6000; i++)); do
		mariadb --socket=/run/wspanel-db/$DEDMY/mysqld.sock ded -e \"INSERT INTO t (v) VALUES ('w-\$i')\" && echo \$i >> /root/acked-ly
		sleep 0.1; done"
}
# layer_loss NAME ACKED HAVE: numbers acknowledged but missing.
layer_loss() {
	local n lost
	n=$(grep -c . <<<"$2" || true)
	lost=$(comm -23 <(sort <<<"$2") <(sort <<<"$3") | grep -c . || true)
	((n > 20)) && ok "$1: written ($n)" || bad "$1: written" "$n (> 20)"
	((lost <= 10)) && ok "$1: at most a second lost ($lost of $n)" || bad "$1: loss" "$lost of $n"
}

scenario_failover_every_layer() {
	local o
	setup_layers
	wait_synced "$S"
	eventually 300 "the standby is ready" mget_is "$S" .readiness.ready true
	write_layers "$P" before-crash
	wait_synced "$S"
	start_layer_writers "$P"
	sleep 15
	docker kill "$P" >/dev/null && ok "the primary dies (SIGKILL) while all are written"
	eventually $((FAILOVER * 3 + 120)) "the standby takes over" is_role "$S" primary
	eventually 240 "and serves" served_at "$VIP"
	expect "taken over without a problem" "$(events "$S" | grep "tento server je teď primár" | tail -1 | sed -n 's/.*problémy: //p')" ""
	have_layers "$S" before-crash
	docker start "$P" >/dev/null
	eventually 240 "the old primary is back (fenced)" is_role "$P" fenced
	layer_loss MongoDB "$(docker exec "$P" cat /root/acked-lm)" "$(mongo_js "$S" "db.w.find().forEach(d => print(d._id))")"
	layer_loss "dedicated PostgreSQL" "$(docker exec "$P" cat /root/acked-lp)" "$(dedpg "$S" "SELECT substr(v, 3) FROM t WHERE v LIKE 'w-%'")"
	layer_loss "dedicated MariaDB" "$(docker exec "$P" cat /root/acked-ly)" "$(ded_root "$S" "SELECT substr(v, 3) FROM t WHERE v LIKE 'w-%'")"
	write_layers "$S" after-crash
	contains "the old primary rejoins" "$(agent "$P" mirror.rejoin)" '"role":"standby"'
	eventually 600 "and is filled again" mget_is "$P" .readiness.ready true
	eventually 30 "MongoDB there" mongo_has "$P" after-crash
	eventually 30 "the dedicated PostgreSQL there" dedpg_has "$P" after-crash
	eventually 30 "the dedicated MariaDB there" ded_has "$P" after-crash
	check "what it had alone is kept" docker exec "$P" bash -c 'ls -d /var/lib/mongodb.before-rejoin-*'
	o=$(agent_out "$S" mirror.switchover)
	contains "and the switchover back" "$o" '"switched":true'
	have_layers "$P" after-crash
}

# ---------------------------------------------------------------- another disk

# second_disk NODE: a filesystem of its own at /data, as a server's other disk.
second_disk() {
	docker exec "$1" bash -c 'mountpoint -q /data && exit 0
		command -v mkfs.ext4 >/dev/null || { apt-get update -q; apt-get install -y -q e2fsprogs; } >/dev/null 2>&1
		mount --make-rshared / && mkdir -p /data && truncate -s 12G /data.img && mkfs.ext4 -q -m 1 /data.img &&
		echo "/data.img /data ext4 loop,discard 0 2" >>/etc/fstab && systemctl daemon-reload && mount /data && systemctl restart panel-agent'
	wait_until 120 docker exec "$1" php /opt/wspanel/dev/agent-call.php agent.ping
}
STORES="mariadb postgresql mongodb db_instances"
fillings() { events "$S" | grep -c "plnění\|naplní" || true; } # how many times the standby's replicas were filled
# move_stores NODE DISK WHEN: every database of the node, one after another.
move_stores() {
	local k o
	for k in $STORES; do
		o=$(agent_out "$1" storage.move "{\"kind\":\"$k\",\"disk\":\"$2\"}")
		contains "$3: $k" "$o" '"stopped_seconds"'
		log "$o"
	done
}
on_data() { # on_data NODE: the kinds that are on the other disk, connected
	agent "$1" storage.status | jqr "$1" '[.places[] | select(.service and .moved and .connected and .disk == "/data") | .kind] | sort | join(" ")'
}
# layers_kept NODE WHEN: every acknowledged write is there.
layers_kept() {
	local n k have
	for k in lm lp ly; do
		case $k in
		lm) have=$(mongo_js "$1" "db.getMongo().setReadPref('secondaryPreferred'); db.w.find().forEach(d => print(d._id))") ;;
		lp) have=$(dedpg "$1" "SELECT substr(v, 3) FROM t WHERE v LIKE 'w-%'") ;;
		ly) have=$(ded_root "$1" "SELECT substr(v, 3) FROM t WHERE v LIKE 'w-%'") ;;
		esac
		n=$(docker exec "$P" bash -c "wc -l </root/acked-$k")
		((n > 20)) && ok "$2: $k written ($n)" || bad "$2: $k written" "$n"
		expect "$2: $k, acknowledged and missing" "$(comm -23 <(docker exec "$P" cat "/root/acked-$k" | sort) <(sort <<<"$have") | grep -c . || true)" 0
	done
}
stop_layer_writers() { docker exec "$1" bash -c 'pkill -f "acked-l[mpy]"; sleep 1; ! pgrep -f "acked-l[mpy]"' >/dev/null; }

scenario_storage_move() {
	local t0 before o
	setup_layers
	check "another disk on the primary" second_disk "$P"
	check "another disk on the standby" second_disk "$S"
	wait_synced "$S"
	eventually 300 "the standby is ready" mget_is "$S" .readiness.ready true
	before=$(fillings)

	t0=$(date +%s)
	start_writer "$P" move 1200
	start_layer_writers "$P"
	sleep 5
	move_stores "$P" /data "the primary, while written to"
	expect "the primary has them there" "$(on_data "$P")" "db_instances mariadb mongodb postgresql"
	expect "it is still the primary" "$(role "$P")" primary
	expect "and the standby the standby" "$(role "$S")" standby
	outage_at_most "$t0" 5 "the site was served all along"
	mac_changes_at_most "$t0" 0 "the floating IP stayed"

	move_stores "$S" /data "the standby, while it replicates"
	expect "the standby has them there" "$(on_data "$S")" "db_instances mariadb mongodb postgresql"
	stop_writer "$P" move
	check "the writers stop" stop_layer_writers "$P"
	wait_synced "$S"
	eventually 300 "the standby is ready again" mget_is "$S" .readiness.ready true
	expect "no replica was filled again" "$(fillings)" "$before"
	(($(acked "$P" move) > 20)) && ok "the shared databases were written ($(acked "$P" move) rows)" || bad "the shared databases were written"
	for o in "$P" "$S"; do
		expect "$o: MariaDB, acknowledged and missing" "$(lost_rows "$P" move "$o")" 0
		expect "$o: PostgreSQL, acknowledged and missing" "$(pg_lost_rows "$P" move "$o")" 0
		layers_kept "$o" "$o"
	done
	assert_consistent "$P" "$S"

	write_layers "$P" moved
	contains "a switchover with the data there" "$(agent_out "$P" mirror.switchover)" '"switched":true'
	have_layers "$S" moved
	wait_synced "$P"
	eventually 600 "the old primary copies" mget_is "$P" .readiness.ready true
	contains "and back" "$(agent_out "$S" mirror.switchover)" '"switched":true'
	have_layers "$P" moved
	wait_synced "$S"
	eventually 600 "the standby is ready" mget_is "$S" .readiness.ready true

	# The primary dies while the standby's databases are on the way.
	write_layers "$P" dying
	wait_synced "$S"
	(agent_out "$S" storage.move '{"kind":"mariadb","disk":""}' >"$ARTIFACTS/move-dying.txt"; agent_out "$S" storage.move '{"kind":"db_instances","disk":""}' >>"$ARTIFACTS/move-dying.txt") &
	docker kill "$P" >/dev/null && ok "the primary dies while the standby moves its databases"
	wait $!
	contains "the move ends" "$(cat "$ARTIFACTS/move-dying.txt")" '"stopped_seconds"'
	eventually $((FAILOVER * 3 + 120)) "the standby takes over after it" is_role "$S" primary
	eventually 240 "and serves" served_at "$VIP"
	have_layers "$S" dying
	docker start "$P" >/dev/null
	eventually 240 "the old primary is back (fenced)" is_role "$P" fenced
	expect "with its databases connected after the start" "$(on_data "$P")" "db_instances mariadb mongodb postgresql"
	contains "a move on a fenced server is refused" "$(agent_out "$P" storage.move '{"kind":"mariadb","disk":""}')" "taken out of the mirror"
}

scenario_two_primaries() {
	local id o
	id=$(mget "$S" .node_id)
	block "$S" OUTPUT -d "$PIP" -p tcp --dport 7443 -j DROP
	block "$P" OUTPUT -d "$SIP" -p tcp --dport 7443 -j DROP
	eventually 60 "the mirror's link is down" mget_is "$S" '.status.peer_up' false
	check "the primary still serves" served_at "$VIP"
	o=$(agent_out "$S" mirror.promote "{\"confirm\":\"$id\"}")
	contains "a promotion beside a serving primary is refused" "$o" "still answers"
	expect "nothing changed" "$(role "$P") $(role "$S")" "primary standby"
	unblock_all
	eventually 60 "the link is back" mget_is "$S" '.status.peer_up' true
	wait_synced "$S"
	assert_consistent "$P" "$S"
}

scenario_deleted_site() {
	contains "switch over to the standby" "$(agent "$P" mirror.switchover)" '"switched":true'
	expect "it serves" "$(role "$S")" primary
	agent "$S" site.delete '{"domain":"old.firma.local","confirm":"old.firma.local"}' >/dev/null && ok "a site deleted there" || bad "site.delete on the new primary"
	wait_synced "$P"
	contains "switch back" "$(agent "$S" mirror.switchover)" '"switched":true'
	expect "the first node serves again" "$(role "$P")" primary
	check "the deleted site's edge block did not come back" absent "$P" /etc/panel-proxy/sites/old.firma.local.caddy
	check "nor its state" absent "$P" /var/lib/panel-agent/sites/old.firma.local.json
	check "its configuration was moved aside" docker exec "$P" bash -c 'ls -d /var/backups/wspanel/mirror/stale-sites-*/old.firma.local'
	check "the other site serves" served_at "$VIP"
	never 10 "the deleted site is not served" old_site_served
}

scenario_game_servers() {
	# Each node has a game server of its own (state and panel row; the game
	# itself is not needed for what the mirror does with it).
	add_game "$P" 900 "game-of-primary" 25900
	add_game "$S" 901 "game-of-standby" 25910
	docker exec "$P" sqlite3 /srv/panel/shared/database.sqlite "INSERT OR REPLACE INTO settings (key, value) VALUES ('feature.games', 'true')"
	docker exec "$S" sqlite3 /srv/panel/shared/database.sqlite "INSERT OR REPLACE INTO settings (key, value) VALUES ('feature.games', 'false')"
	agent "$S" mirror.sync_now >/dev/null
	wait_synced "$S"
	check "the primary's game state is not copied" absent "$S" /var/lib/panel-agent/games/900.json
	contains "switch over to the standby" "$(agent "$P" mirror.switchover)" '"switched":true'
	expect "its panel keeps its own game server" "$(game_rows "$S")" "901:game-of-standby"
	expect "and its module as it was: off" "$(games_module "$S")" false
	check "its game state is intact" docker exec "$S" grep -q game-of-standby /var/lib/panel-agent/games/901.json
	expect "the other node's game is still its own" "$(game_rows "$P")" "900:game-of-primary"
	wait_synced "$P"
	contains "switch back" "$(agent "$S" mirror.switchover)" '"switched":true'
	expect "the first node keeps its game server" "$(game_rows "$P")" "900:game-of-primary"
	expect "and the module on" "$(games_module "$P")" true
	expect "and the second its own" "$(game_rows "$S")" "901:game-of-standby"
}
add_game() { # add_game NODE ID NAME PORT
	docker exec "$1" bash -c "install -d -m 0700 /var/lib/panel-agent/games && cat > /var/lib/panel-agent/games/$2.json <<EOF
{\"id\":$2,\"name\":\"$3\",\"game\":\"minecraft\",\"flavor\":\"paper\",\"version\":\"1.21.10\",\"port\":$4,\"rcon_port\":$(($4 + 1)),\"rcon_password\":\"e2e\",\"memory_mb\":512}
EOF
chmod 0600 /var/lib/panel-agent/games/$2.json"
	docker exec "$1" sqlite3 /srv/panel/shared/database.sqlite "INSERT OR REPLACE INTO game_servers (id, name, game, flavor, version, port, memory_mb, cpu_percent, status, created_at, updated_at) VALUES ($2, '$3', 'minecraft', 'paper', '1.21.10', $4, 512, 0, 'active', datetime('now'), datetime('now'))"
}
games_module() { docker exec "$1" sqlite3 /srv/panel/shared/database.sqlite "SELECT value FROM settings WHERE key = 'feature.games'"; } # games_module NODE
game_rows() { docker exec "$1" sqlite3 /srv/panel/shared/database.sqlite "SELECT id || ':' || name FROM game_servers ORDER BY id" | paste -sd, -; }

scenario_site_local() {
	local L=loc.firma.local U=web_loc_firma_local o pid
	agent "$P" site.create "{\"domain\":\"$L\",\"framework\":\"laravel\",\"php_version\":\"8.4\"}" >/dev/null && ok "the site $L" || bad "site.create $L"
	agent "$P" db.create "{\"engine\":\"mariadb\",\"name\":\"locdb\",\"domain\":\"$L\"}" >/dev/null && ok "its MariaDB database" || bad "db.create locdb"
	loc_sql "$P" "CREATE TABLE t (v VARCHAR(40)); INSERT INTO t VALUES ('first');"
	docker exec "$P" bash -c "echo local-on-primary | runuser -u $U -- tee /srv/sites/$L/current/public/index.html" >/dev/null
	eventually 120 "[$P] $L is served" local_served
	wait_synced "$S"
	check "copied to the standby while it is in the mirror" docker exec "$S" test -d "/srv/sites/$L"
	check "its database too" db_exists "$S" locdb

	o=$(agent_out "$P" site.mirror "{\"domain\":\"$L\",\"mirrored\":false,\"databases\":[{\"engine\":\"postgresql\",\"name\":\"shoppg\"}]}")
	contains "a PostgreSQL database keeps it in the mirror (refused)" "$o" "MariaDB databases"
	o=$(agent_out "$S" site.mirror "{\"domain\":\"$L\",\"mirrored\":false,\"databases\":[]}")
	contains "the standby refuses to change it" "$o" "standby"
	pid=$(mget "$P" .node_id)
	o=$(agent_out "$P" site.mirror "{\"domain\":\"$L\",\"mirrored\":false,\"databases\":[{\"engine\":\"mariadb\",\"name\":\"locdb\"}]}")
	contains "left out of the mirror, belongs to $P" "$o" "\"node\":\"$pid\""
	wait_synced "$S"
	eventually 60 "the standby's copy of its files went" absent "$S" "/srv/sites/$L"
	eventually 60 "and of its database" not_db_exists "$S" locdb
	contains "the replica ignores its database" "$(on "$S" mariadb -N -e 'SELECT @@replicate_wild_ignore_table')" "locdb.%"
	loc_sql "$P" "INSERT INTO t VALUES ('while-left-out');"
	write_row "$P" "shared-while-left-out"
	eventually 60 "the other sites' data still replicate" has_row "$S" shared-while-left-out
	never 15 "its database does not come back on the standby" db_exists "$S" locdb
	check "replication runs" layer_ok "$S" mariadb
	expect "the standby knows nothing of it (no state, no files)" "$(mget "$S" '[.node_sites[] | select(.domain == "loc.firma.local")] | length')" 0
	expect "the primary lists it as its own" "$(mget "$P" '.node_sites[] | select(.domain == "loc.firma.local") | .here')" true

	# A switchover: the other node parks it, its own keeps everything.
	contains "switch over to the standby" "$(agent "$P" mirror.switchover)" '"switched":true'
	expect "the standby serves" "$(role "$S")" primary
	check "the new primary parks it" docker exec "$S" test -f "/var/lib/panel-agent/sites-elsewhere/$L.json"
	check "without a state of its own" absent "$S" "/var/lib/panel-agent/sites/$L.json"
	check "without an edge block" absent "$S" "/etc/panel-proxy/sites/$L.caddy"
	check "without a pool" docker exec "$S" bash -c "! ls /etc/php/*/fpm/pool.d/$U.conf 2>/dev/null | grep -q ."
	check "the other sites are served" served_at "$VIP"
	never 15 "it is not served on the other node" local_served
	o=$(agent_out "$S" site.health "{\"domain\":\"$L\"}")
	contains "its operations are refused there" "$o" "runs only on the other server"
	expect "listed there as the other node's" "$(mget "$S" '.node_sites[] | select(.domain == "loc.firma.local") | .here')" false
	o=$(agent_out "$S" site.create "{\"domain\":\"$L\",\"framework\":\"php\",\"php_version\":\"8.4\"}")
	contains "its domain stays taken there" "$o" "exists on the other server"
	wait_synced "$P"
	check "its own node keeps its files (a standby now)" docker exec "$P" grep -q local-on-primary "/srv/sites/$L/current/public/index.html"
	expect "and its database" "$(loc_sql "$P" "SELECT COUNT(*) FROM t")" 2
	check "the other node's data reach it" has_row "$P" shared-while-left-out

	contains "switch back" "$(agent "$S" mirror.switchover)" '"switched":true'
	expect "its node serves again" "$(role "$P")" primary
	eventually 120 "[$P] it is served again, with its files" local_served
	check "its parked copy over here went" absent "$P" "/var/lib/panel-agent/sites-elsewhere/$L.json"
	check "its application writes its database" app_write_loc "$P" back-home
	expect "with everything it had" "$(loc_sql "$P" "SELECT COUNT(*) FROM t")" 3

	# A failover and a rejoin: the old primary's database is seeded again
	# from the new one, its own site's database stays.
	wait_synced "$S" # a replica being seeded is never promoted (unseededReplicas)
	docker stop "$P" >/dev/null && ok "its node goes down"
	eventually $((FAILOVER * 3 + 60)) "the standby promotes itself" is_role "$S" primary
	check "and parks it" docker exec "$S" test -f "/var/lib/panel-agent/sites-elsewhere/$L.json"
	write_row "$S" "on-new-primary"
	docker start "$P" >/dev/null
	eventually 240 "the old primary steps down" is_role "$P" fenced
	contains "it rejoins as the standby" "$(agent "$P" mirror.rejoin)" '"role":"standby"'
	wait_synced "$P"
	eventually 60 "the new primary's write reached it" has_row "$P" on-new-primary
	expect "its own site's database survived the seed" "$(loc_sql "$P" "SELECT COUNT(*) FROM t")" 3
	check "and its files" docker exec "$P" grep -q local-on-primary "/srv/sites/$L/current/public/index.html"
	contains "switch back" "$(agent "$S" mirror.switchover)" '"switched":true'
	eventually 120 "[$P] served again after the failover" local_served
	check "its application writes" app_write_loc "$P" after-failover

	# Back into the mirror: copied again (the replica is seeded again).
	o=$(agent_out "$P" site.mirror "{\"domain\":\"$L\",\"mirrored\":true}")
	contains "back into the mirror" "$o" "\"node\":\"\""
	wait_synced "$S"
	eventually 300 "its database is on the standby again" db_exists "$S" locdb
	wait_synced "$S"
	expect "with every row" "$(loc_sql "$S" "SELECT COUNT(*) FROM t")" 4
	check "and its files" docker exec "$S" grep -q local-on-primary "/srv/sites/$L/current/public/index.html"
	expect "the replica ignores nothing" "$(on "$S" mariadb -N -e 'SELECT @@replicate_wild_ignore_table')" ""

	agent "$P" site.delete "{\"domain\":\"$L\",\"confirm\":\"$L\"}" >/dev/null
	agent "$P" db.drop '{"engine":"mariadb","name":"locdb","confirm":"locdb"}' >/dev/null
	wait_synced "$S"
}
loc_sql() { docker exec "$1" mariadb -N locdb -e "$2"; }
db_exists() { [[ $(docker exec "$1" mariadb -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$2'") == 1 ]]; }
not_db_exists() { ! db_exists "$@"; }
local_served() { docker exec "$D" curl -sk --max-time 5 --resolve "loc.firma.local:443:$VIP" https://loc.firma.local/index.html | grep -q local-on-primary; }
app_write_loc() { # app_write_loc NODE TEXT: as the site's own database account
	docker exec "$1" bash -c "envv() { sed -n \"s/^\$1=\\\"\\{0,1\\}\\([^\\\"]*\\)\\\"\\{0,1\\}\$/\\1/p\" /srv/sites/loc.firma.local/shared/.env; }
		mariadb -h \"\$(envv DB_HOST)\" -P \"\$(envv DB_PORT)\" -u \"\$(envv DB_USERNAME)\" -p\"\$(envv DB_PASSWORD)\" locdb -e \"INSERT INTO t VALUES ('$2')\""
}

# ---------------------------------------------------------------- an upgrade, one node after the other

node_version() { mget "$1" .version; }
upgrade_node() { # upgrade_node NODE: to the bundle, with the saved choices
	docker cp -q "$BUNDLE" "$1:/root/bundle.tar.gz" &&
		docker exec "$1" bash -c 'rm -rf /root/wspanel && tar -C /root -xzf /root/bundle.tar.gz && cd /root/wspanel && ./install --yes' >"$ARTIFACTS/$1-upgrade.log" 2>&1
}
# upgrade_asked NODE NAME: the upgrade while every kind of site is asked
# through the floating IP. A reload of the edge may close a few connections
# it has just taken; nothing else may fail.
upgrade_asked() {
	local pid line rc t=$SECONDS
	docker exec "$D" rm -f /tmp/stop
	docker exec "$D" python3 /tmp/probe.py /tmp/stop "$VIP" cl.firma.local=cl-app wk.firma.local=wk-app nd.firma.local=nd-app py.firma.local=py-app >"$ARTIFACTS/$1-probe.txt" &
	pid=$!
	sleep 4
	upgrade_node "$1"
	rc=$?
	sleep 12 # what the new agent does right after its start is asked too
	docker exec "$D" touch /tmp/stop
	wait "$pid"
	expect "$2 upgraded ($((SECONDS - t))s)" "$rc" 0
	((rc == 0)) || tail -30 "$ARTIFACTS/$1-upgrade.log"
	expect "$2: four sites were asked" "$(grep -c . "$ARTIFACTS/$1-probe.txt")" 4
	while read -r line; do
		log "$line"
		if awk '{ split($3, g, "="); split($4, d, "="); exit !(g[2] < 3 && d[2] <= 6 && $5 == "errors=none") }' <<<"$line"; then
			ok "$2: ${line%% *} answered all the time"
		else
			bad "$2: ${line%% *} answered all the time" "$line"
		fi
	done <"$ARTIFACTS/$1-probe.txt"
	wait_until 240 docker exec "$1" php /opt/wspanel/dev/agent-call.php agent.ping || die "the agent of $1 after its upgrade"
	expect "$2: nothing failed" "$(docker exec "$1" systemctl --failed --no-legend --plain | cut -d' ' -f1)" ""
}
still_a_standby() { # still_a_standby WHEN
	local n
	expect "$1: roles unchanged" "$(role "$P") $(role "$S")" "primary standby"
	check "$1: the primary holds the floating IP" holds "$P"
	check "$1: the standby serves no sites" no_edges "$S"
	for n in $APPS; do expect "$1: the standby runs no process of $n" "$(app_units "$S" "$n")" ""; done
	expect "$1: the MariaDB replica is read-only" "$(on "$S" mariadb -N -e 'SELECT @@read_only')" 1
	expect "$1: PostgreSQL is a hot standby" "$(on "$S" runuser -u postgres -- psql -tAq -c 'SELECT pg_is_in_recovery()')" t
}

# The handbook's order: the standby first, then the primary.
# Databases made on the published release, before its upgrade: MongoDB "oldm"
# (as the application) and the dedicated PostgreSQL $OLDPG.
oldm() { docker exec "$1" mongosh --quiet --norc "mongodb://oldm:$OLDM_PW@127.0.0.1:27017/oldm?authSource=oldm" --eval "$2" 2>&1 | tail -1; }
oldpg() {
	docker exec -i "$1" setpriv --reuid="wsd_$OLDPG" --regid="wsd_$OLDPG" --init-groups --reset-env -- \
		psql -XqAt -v ON_ERROR_STOP=1 -h "/run/wspanel-db/$OLDPG" -p $((6000 + OLDPG)) -d oldpg <<<"$2" 2>&1 | tail -1
}
old_databases() {
	local o
	contains "MongoDB on $FROM" "$(agent_out "$P" engine.install '{"engine":"mongodb"}')" '"installed":true'
	o=$(agent "$P" db.create '{"engine":"mongodb","name":"oldm"}')
	OLDM_PW=$(jqr "$P" .password <<<"$o")
	contains "a row in it" "$(oldm "$P" "print(db.t.insertOne({v: 'old'}).acknowledged)")" true
	agent "$P" site.create '{"domain":"oldpg.firma.local","framework":"laravel","php_version":"8.4"}' >/dev/null && ok "a site for a dedicated server" || bad "site.create oldpg"
	o=$(agent_out "$P" db.instance_create '{"domain":"oldpg.firma.local","engine":"postgresql","memory_mb":256}')
	contains "a dedicated PostgreSQL on $FROM" "$o" '"engine":"postgresql"'
	OLDPG=$(jqr "$P" .id <<<"$o")
	agent "$P" db.create "{\"engine\":\"postgresql\",\"name\":\"oldpg\",\"domain\":\"oldpg.firma.local\",\"instance\":$OLDPG}" >/dev/null && ok "its database" || bad "db.create oldpg"
	expect "a row in it" "$(oldpg "$P" "SET ROLE oldpg; CREATE TABLE t (v text); INSERT INTO t VALUES ('old') RETURNING v")" old
	agent "$S" mirror.sync_now >/dev/null
	eventually 900 "the $FROM standby has MongoDB" docker exec "$S" systemctl is-active mongod
}

scenario_rolling_upgrade() {
	local to n
	to=$(tar -xzOf "$BUNDLE" wspanel/VERSION)
	expect "both servers run $FROM" "$(node_version "$P") $(node_version "$S")" "$FROM $FROM"
	docker cp -q "$HERE/probe.py" "$D:/tmp/probe.py"
	apps_create
	agent "$P" site.create '{"domain":"cl.firma.local","framework":"php","php_version":"8.4"}' >/dev/null && ok "a PHP-FPM site" || bad "site.create cl"
	on "$P" rm -f /srv/sites/cl.firma.local/current/public/index.html
	on_i "$P" runuser -u web_cl_firma_local -- tee /srv/sites/cl.firma.local/current/public/index.php >/dev/null <<<'<?php echo "cl-app";'
	agent "$P" site.restart '{"domain":"wk.firma.local"}' >/dev/null 2>&1 # its first start: nothing ran before
	for n in nd py; do agent "$P" site.restart "{\"domain\":\"$n.firma.local\"}" >/dev/null 2>&1; done
	for n in cl $APPS; do eventually 120 "$n is served through the floating IP" app_answers "$n" "$VIP"; done
	old_databases
	wait_synced "$S"

	upgrade_asked "$S" "the standby"
	expect "the versions differ" "$(node_version "$P") $(node_version "$S")" "$FROM $to"
	eventually 90 "the standby says so" mget_has "$S" '.status.layers.version.error // ""' 'upgrade the older one'
	# What changes on the old primary meanwhile still arrives.
	write_row "$P" mixed-versions
	agent "$P" site.create '{"domain":"mix.firma.local","framework":"php","php_version":"8.4"}' >/dev/null && ok "a site made on the $FROM primary" || bad "site.create mix"
	wait_synced "$S"
	check "the row reached the $to standby" has_row "$S" mixed-versions
	check "the new site reached it" on "$S" test -d /srv/sites/mix.firma.local
	assert_consistent "$P" "$S"
	still_a_standby "mixed versions"

	start_writer "$P" upgrade 1200
	upgrade_asked "$P" "the primary"
	stop_writer "$P" upgrade
	expect "both servers run $to" "$(node_version "$P") $(node_version "$S")" "$to $to"
	wait_synced "$S"
	for n in version settings; do eventually 180 "layer $n in order again" layer_ok "$S" "$n"; done
	still_a_standby "after both"
	# Copied by dumps so far, replicas from here on.
	eventually 600 "MongoDB from $FROM replicates" layer_ok "$S" mongodb
	eventually 600 "the dedicated PostgreSQL from $FROM replicates" layer_ok "$S" instances
	expect "MongoDB from $FROM kept its data" "$(oldm "$P" "print(db.t.countDocuments({v: 'old'}))")" 1
	expect "the dedicated PostgreSQL from $FROM kept its data" "$(oldpg "$P" "SELECT count(*) FROM t WHERE v = 'old'")" 1
	oldm "$P" "db.t.insertOne({v: 'new'})" >/dev/null
	oldpg "$P" "INSERT INTO t VALUES ('new')" >/dev/null
	sleep 2
	n=$(acked "$P" upgrade)
	((n > 20)) && ok "the writer wrote ($n rows)" || bad "the writer wrote" "$n rows"
	expect "MariaDB: every acknowledged row is on the standby" "$(lost_rows "$P" upgrade "$S")" 0
	expect "PostgreSQL: every acknowledged row is on the standby" "$(pg_lost_rows "$P" upgrade "$S")" 0
	assert_consistent "$P" "$S"

	docker kill "$P" >/dev/null && ok "the upgraded primary dies"
	eventually $((FAILOVER * 3 + 60)) "the standby takes over by itself" is_role "$S" primary
	for n in cl $APPS; do eventually 120 "after the failover: $n is served through the floating IP" app_answers "$n" "$VIP"; done
	expect "after the failover: MongoDB from $FROM, old and new" "$(oldm "$S" "print(db.t.find().toArray().map(d => d.v).sort().join())")" new,old
	expect "after the failover: the dedicated PostgreSQL from $FROM, old and new" "$(oldpg "$S" "SELECT string_agg(v, ',' ORDER BY v) FROM t")" new,old
}

scenario_version() {
	[[ -x $OTHER_AGENT ]] || {
		bad "an agent of another version is built" "$OTHER_AGENT (run.sh builds it)"
		return
	}
	docker cp "$OTHER_AGENT" "$S:/usr/sbin/panel-agent.e2e-other"
	docker exec "$S" bash -c 'cp -a /usr/sbin/panel-agent /usr/sbin/panel-agent.e2e-orig && install -m 0755 /usr/sbin/panel-agent.e2e-other /usr/sbin/panel-agent && systemctl restart panel-agent'
	eventually 60 "the standby runs another version" versions_differ
	eventually 90 "the standby says so" mget_has "$S" '.status.layers.version.error // ""' 'upgrade the older one'
	check "once: the settings are in agreement" layer_ok "$S" settings
	docker stop "$P" >/dev/null
	never $((FAILOVER * 2 + 20)) "no automatic takeover across versions" is_role "$S" primary
	contains "the standby says why" "$(events "$S")" "sjednoťte verze"
	local id
	id=$(mget "$S" .node_id)
	contains "a manual promotion asks for confirmation" "$(agent_out "$S" mirror.promote "{\"confirm\":\"$id\"}")" "allow_version_mismatch"
	expect "and changed nothing" "$(role "$S")" standby
	docker start "$P" >/dev/null
	eventually 240 "the primary is back" docker exec "$P" php /opt/wspanel/dev/agent-call.php agent.ping
	restore_agent_binary
	eventually 120 "same version again: in agreement" layer_ok "$S" version
}

scenario_unpair() {
	local sid pid
	sid=$(mget "$S" .node_id)
	pid=$(mget "$P" .node_id)
	contains "the standby leaves the mirror" "$(agent "$S" mirror.unpair "{\"confirm\":\"$sid\"}")" '"changed":true'
	eventually 120 "its MariaDB takes writes" read_only_is "$S" 0
	check "its copy stays" docker exec "$S" test -f /srv/sites/shop.firma.local/current/public/index.html
	contains "the primary leaves the mirror" "$(agent "$P" mirror.unpair "{\"confirm\":\"$pid\"}")" '"changed":true'
	eventually 30 "it lets go of the floating IP" not_holds "$P"
	expect "the mirror port is closed" "$(on "$P" ufw status | grep -c '7443/tcp')" 0
	eventually 60 "the site is served on the server's own address" served_at "$PIP"
	expect "nobody holds the floating IP" "$(holders)" 0
}

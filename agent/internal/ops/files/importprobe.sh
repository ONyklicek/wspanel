# WSPanel: what this server hosts, for a move to WSPanel (run over SSH by
# the new server's agent; it only reads). One fact per line, tab separated:
#   PANEL name | DUMP method | PG 0/1 | RSYNC 0/1 | REDIS port
#   SITE account domain docroot php | ALIAS domain alias
#   DB domain engine name config | FW domain laravel project
#   MAIL domain count | CRON account base64(line)
#
#   bash -s -- list                  every site the panel knows
#   bash -s -- site <domain> <path>  one site of a server without a panel
export LC_ALL=C PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
T=$(printf '\t')

out() { local IFS="$T"; printf '%s\n' "$*"; }

# The database a site's configuration names (WordPress, Laravel/.env, Joomla).
cfgdb() { # domain docroot
	local d=$2 p n c f
	p=$(dirname "$d")
	if [ -f "$d/wp-config.php" ]; then
		n=$(sed -n "s/.*define( *['\"]DB_NAME['\"] *, *['\"]\([^'\"]*\)['\"].*/\1/p" "$d/wp-config.php" | head -1)
		[ -n "$n" ] && out DB "$1" mariadb "$n" "$d/wp-config.php"
	fi
	for f in "$d/.env" "$p/.env"; do
		[ -f "$f" ] || continue
		n=$(sed -n "s/^DB_DATABASE=[\"']\{0,1\}\([^\"'# ]*\).*/\1/p" "$f" | head -1)
		c=$(sed -n "s/^DB_CONNECTION=[\"']\{0,1\}\([a-z]*\).*/\1/p" "$f" | head -1)
		if [ -n "$n" ]; then
			if [ "$c" = pgsql ]; then out DB "$1" postgresql "$n" "$f"; else out DB "$1" mariadb "$n" "$f"; fi
		fi
		break
	done
	if [ -f "$d/configuration.php" ]; then
		n=$(sed -n "s/.*public \$db *= *'\([^']*\)'.*/\1/p" "$d/configuration.php" | head -1)
		[ -n "$n" ] && out DB "$1" mariadb "$n" "$d/configuration.php"
	fi
	[ "$(basename "$d")" = public ] && [ -f "$p/artisan" ] && out FW "$1" laravel "$p"
}

crons() { # account
	crontab -l -u "$1" 2>/dev/null | grep -v '^[[:space:]]*#' | grep -v '^[[:space:]]*$' | grep -v '^[A-Z_]*=' | while IFS= read -r line; do
		out CRON "$1" "$(printf '%s' "$line" | base64 | tr -d '\n')"
	done
}

maildirs() { # domain dir-with-one-folder-per-mailbox
	[ -d "$2" ] && out MAIL "$1" "$(find "$2" -mindepth 1 -maxdepth 1 -type d 2>/dev/null | wc -l)"
}

facts() {
	command -v rsync >/dev/null && out RSYNC 1 || out RSYNC 0
	if [ "$(id -u)" = 0 ] && command -v pg_dump >/dev/null && runuser -u postgres -- psql -tAc 'select 1' >/dev/null 2>&1; then out PG 1; else out PG 0; fi
	local m=""
	if [ "$(id -u)" = 0 ]; then
		if mysql -NBe 'select 1' >/dev/null 2>&1; then m=root
		elif [ -f /etc/mysql/debian.cnf ] && mysql --defaults-file=/etc/mysql/debian.cnf -NBe 'select 1' >/dev/null 2>&1; then m=debian
		elif [ -f /etc/psa/.psa.shadow ] && MYSQL_PWD="$(cat /etc/psa/.psa.shadow)" mysql -uadmin -NBe 'select 1' >/dev/null 2>&1; then m=plesk
		elif [ -f /usr/local/directadmin/conf/my.cnf ] && mysql --defaults-extra-file=/usr/local/directadmin/conf/my.cnf -NBe 'select 1' >/dev/null 2>&1; then m=directadmin
		fi
	fi
	out DUMP "${m:-app}"
	local r
	for r in 6379 6380; do
		if (exec 3<>/dev/tcp/127.0.0.1/$r) 2>/dev/null; then out REDIS "$r"; break; fi
	done
}

mysqlq() { # the panel's own database, as root
	if mysql -NBe 'select 1' >/dev/null 2>&1; then mysql -NB "$@"
	elif [ -f /etc/mysql/debian.cnf ]; then mysql --defaults-file=/etc/mysql/debian.cnf -NB "$@"
	fi
}

list() {
	if [ -d /var/cpanel/userdata ]; then
		out PANEL cpanel
		for dir in /var/cpanel/userdata/*/; do
			u=$(basename "$dir")
			[ "$u" = nobody ] && continue
			for f in "$dir"*; do
				b=$(basename "$f")
				case "$b" in main | cache | *.cache | *_SSL | *.yaml | *.json | *.db | *.stor) continue ;; esac
				[ -f "$f" ] || continue
				root=$(sed -n 's/^documentroot: *//p' "$f" | head -1)
				[ -n "$root" ] || continue
				php=$(sed -n 's/^phpversion: *ea-php\([0-9]\)\([0-9]\{1,2\}\).*/\1.\2/p' "$f" | head -1)
				out SITE "$u" "$b" "$root" "$php"
				for a in $(sed -n 's/^serveralias: *//p' "$f"); do out ALIAS "$b" "$a"; done
				cfgdb "$b" "$root"
				maildirs "$b" "/home/$u/mail/$b"
			done
			crons "$u"
		done
	elif [ -d /usr/local/psa ]; then
		out PANEL plesk
		plesk db -Ne "select d.name, s.login, h.www_root from domains d join hosting h on h.dom_id = d.id join sys_users s on s.id = h.sys_user_id" 2>/dev/null |
			while IFS="$T" read -r dom u root; do
				out SITE "$u" "$dom" "$root" ""
				cfgdb "$dom" "$root"
				maildirs "$dom" "/var/qmail/mailnames/$dom"
				crons "$u"
			done
		plesk db -Ne "select a.name, d.name from domain_aliases a join domains d on d.id = a.dom_id" 2>/dev/null |
			while IFS="$T" read -r a dom; do out ALIAS "$dom" "$a"; done
	elif [ -d /usr/local/directadmin/data/users ]; then
		out PANEL directadmin
		for ud in /usr/local/directadmin/data/users/*/; do
			u=$(basename "$ud")
			[ -f "$ud/domains.list" ] || continue
			while read -r dom; do
				[ -n "$dom" ] || continue
				root=/home/$u/domains/$dom/public_html
				out SITE "$u" "$dom" "$root" ""
				[ -f "$ud/domains/$dom.pointers" ] && sed -n 's/=.*//p' "$ud/domains/$dom.pointers" | while read -r a; do out ALIAS "$dom" "$a"; done
				cfgdb "$dom" "$root"
				maildirs "$dom" "/home/$u/imap/$dom"
			done <"$ud/domains.list"
			crons "$u"
		done
	elif [ -d /usr/local/hestia/data/users ]; then
		out PANEL hestia
		for ud in /usr/local/hestia/data/users/*/; do
			u=$(basename "$ud")
			[ -f "$ud/web.conf" ] || continue
			while IFS= read -r line; do
				dom=$(printf '%s' "$line" | sed -n "s/.*DOMAIN='\([^']*\)'.*/\1/p")
				[ -n "$dom" ] || continue
				root=/home/$u/web/$dom/public_html
				cd=$(printf '%s' "$line" | sed -n "s/.*CUSTOM_DOCROOT='\([^']*\)'.*/\1/p")
				[ -n "$cd" ] && root=$cd
				out SITE "$u" "$dom" "$root" ""
				printf '%s' "$line" | sed -n "s/.*ALIAS='\([^']*\)'.*/\1/p" | tr ',' '\n' | while read -r a; do [ -n "$a" ] && out ALIAS "$dom" "$a"; done
				cfgdb "$dom" "$root"
				maildirs "$dom" "/home/$u/mail/$dom"
			done <"$ud/web.conf"
			crons "$u"
		done
	elif [ -d /usr/local/ispconfig ]; then
		out PANEL ispconfig
		mysqlq dbispconfig -e "select domain, system_user, concat(document_root, '/', web_folder) from web_domain where type = 'vhost' and active = 'y'" 2>/dev/null |
			while IFS="$T" read -r dom u root; do
				out SITE "$u" "$dom" "$root" ""
				cfgdb "$dom" "$root"
				crons "$u"
			done
		mysqlq dbispconfig -e "select a.domain, p.domain from web_domain a join web_domain p on p.domain_id = a.parent_domain_id where a.type in ('alias', 'subdomain') and a.active = 'y'" 2>/dev/null |
			while IFS="$T" read -r a dom; do out ALIAS "$dom" "$a"; done
	else
		out PANEL none
		vhosts
	fi
	facts
}

# A server without a panel: the sites its Apache and nginx serve (name,
# aliases, documents, the PHP-FPM socket's version), the files' owner as
# the account.
vhosts() {
	local f seen=" " accts=" " dom root php alias tmp
	tmp=$(mktemp) || return
	for f in /etc/apache2/sites-enabled/* /etc/httpd/conf.d/*.conf; do
		[ -f "$f" ] || continue
		awk 'tolower($1) == "<virtualhost" { n = ""; r = ""; a = ""; p = "" }
			tolower($1) == "servername" { n = $2 }
			tolower($1) == "serveralias" { for (i = 2; i <= NF; i++) a = a " " $i }
			tolower($1) == "documentroot" { r = $2; gsub(/"/, "", r) }
			/php[0-9]+\.[0-9]+-fpm/ { if (match($0, /php[0-9]+\.[0-9]+-fpm/)) p = substr($0, RSTART + 3, RLENGTH - 7) }
			tolower($1) == "</virtualhost>" { if (n != "" && r != "") print n "\t" r "\t" p "\t" a }' "$f"
	done >"$tmp" 2>/dev/null
	for f in /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf; do
		[ -f "$f" ] || continue
		awk '{ sub(/#.*/, "") }
			/^[ \t]*server[ \t]*\{/ && depth == 0 { in_s = 1; n = ""; r = ""; p = "" }
			in_s && $1 == "server_name" { for (i = 2; i <= NF; i++) { v = $i; sub(/;$/, "", v); if (v != "" && v != "_") n = n " " v } }
			in_s && $1 == "root" && depth == 1 { r = $2; sub(/;$/, "", r) }
			in_s && /php[0-9]+\.[0-9]+-fpm/ { if (match($0, /php[0-9]+\.[0-9]+-fpm/)) p = substr($0, RSTART + 3, RLENGTH - 7) }
			{ o = gsub(/\{/, "{"); c = gsub(/\}/, "}"); depth += o - c
			  if (in_s && depth == 0) { in_s = 0; split(n, w, " "); if (w[1] != "" && r != "") { a = ""; for (i = 2; i in w; i++) a = a " " w[i]; print w[1] "\t" r "\t" p "\t" a } } }' "$f"
	done >>"$tmp" 2>/dev/null
	while IFS="$T" read -r dom root php alias; do
		case "$dom" in localhost | *.localhost | localhost.* | "*"* | [0-9]*.[0-9]*.[0-9]*.[0-9]*) continue ;; esac
		case "$seen" in *" $dom "*) continue ;; esac
		[ -d "$root" ] || continue
		seen="$seen$dom "
		u=$(stat -c %U "$root")
		out SITE "$u" "$dom" "$root" "$php"
		for a in $alias; do out ALIAS "$dom" "$a"; done
		cfgdb "$dom" "$root"
		case "$accts" in *" $u "*) ;; *) accts="$accts$u "; [ "$u" != root ] && crons "$u" ;; esac
	done <"$tmp"
	rm -f "$tmp"
}

case "${1:-}" in
list) list ;;
site)
	out PANEL none
	[ -d "$3" ] || { echo "no such folder: $3" >&2; exit 3; }
	out SITE "$(stat -c %U "$3")" "$2" "$3" ""
	cfgdb "$2" "$3"
	crons "$(stat -c %U "$3")"
	facts
	;;
*) echo "usage: list | site <domain> <path>" >&2; exit 2 ;;
esac

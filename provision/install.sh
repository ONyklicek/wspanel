#!/usr/bin/env bash
# WSPanel provisioning for Debian 13 (trixie). Runs natively on the host; no Docker.
#
#   install.sh --db=mariadb,postgres --php=8.3,8.4 --panel-domain=panel.example.com \
#              --acme-email=admin@example.com --agent-bin=./panel-agent-linux-amd64 \
#              [--node=22,24] [--python=3.13] [--panel-source=./panel] [--ssh-port=22] [--no-root-ssh] [--local-certs]
#              [--panel-port=8443] [--clients=yes] [--mail-hosting=yes] [--games=yes]
#              [--storage=auto|none|/srv] [--takeover [--takeover-ports=8080,8444]]
#
# Panel address:
#   --panel-domain=panel.example.com             own hostname, port 443, Let's Encrypt
#   --panel-domain=example.com --panel-port=8443 a port of a domain the sites use too
#   --panel-port=8443 (no --panel-domain)        the server's IP address and that port,
#                                                with the panel's own CA certificate
#
# A server whose web server (Apache, nginx) already serves sites on 80/443:
#   --takeover  that web server keeps serving them; the panel's edge waits on
#               --takeover-ports (8080,8444) and its panel on --panel-port
#               (8443 when not given) until Server → Přenos webů → Tento
#               server has copied the sites and switched over (with a way back).
#   Without it such a server is refused: the install would stop its sites.
#
# --db accepts: none | mariadb | postgres | mariadb,postgres
# Safe to re-run: every step is idempotent.
set -euo pipefail
# Run as root over a non-login SSH command, PATH may lack the sbin dirs
# (sysctl, useradd, nft, ufw): this script never depends on the caller's.
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

# FrankenPHP: the project's own packages (frankenphp.dev, "Linux packages"):
# one apt repository per PHP version, signed by its own key (fingerprint
# checked here). The PHP of the panel, the proxy and every site in FrankenPHP
# mode; its extensions are php-zts-* packages, configured in /etc/php-zts.
FRANKENPHP_PHP="85"
declare -A FRANKENPHP_KEY_FPR=(
  [84]="84C55642FCEBE5C81B8ECAF984A79E3970A7B254"
  [85]="71531E1582BE72B3E0479B8BC290E47D98B7D254"
)
# The extensions the panel's sites get (what FrankenPHP's static build had;
# the rest is in php-zts-cli itself). More: apt install php-zts-<name>.
FRANKENPHP_EXTENSIONS=(amqp apcu ast bcmath brotli bz2 curl dba deepclone fileinfo ftp gd gettext gmp igbinary imagick
  intl ldap lz4 memcached msgpack mysqli parallel pdo-mysql pdo-pgsql pdo-sqlite pgsql protobuf redis
  shmop soap sqlite3 ssh2 sysvmsg sysvsem sysvshm tidy xlswriter xsl xz yaml zip zstd)
FNM_VERSION="v1.39.0"
declare -A FNM_ASSET=([x86_64]="fnm-linux.zip" [aarch64]="fnm-arm64.zip")
declare -A FNM_SHA256=(
  [x86_64]="7807664f39d39fc518da1c35ba0181e4b3267603c4b1dedeb4b5fc6ae440a224"
  [aarch64]="4eaff58b2c5bf30d0934027572dd0b5bbb60d2a1af309230b53662d4b1d45599"
)
PMA_VERSION="5.2.3"
PMA_SHA256="57881348297c4412f86c410547cf76b4d8a236574dd2c6b7d6a2beebe7fc44e3"
ADMINER_VERSION="6.2.0"
ADMINER_SHA256="9047c00dfc8258c6046c6720d7d201eaa0ca016fa0fc554bf0c4c137306e1c16"
MAILPIT_VERSION="v1.33.0"
declare -A MAILPIT_ASSET=([x86_64]="mailpit-linux-amd64.tar.gz" [aarch64]="mailpit-linux-arm64.tar.gz")
declare -A MAILPIT_SHA256=(
  [x86_64]="d0ec50080cbf3e7c1fa2cda2ee68125d7894175811084b1f8f47c6cfc6f487c8"
  [aarch64]="1d27c819e1a5dd2761ed9fd07022443e35a47793b2e92de5b49cf3656a649ef9"
)
PANEL_PHP="8.4" # the panel itself always runs on this version

DB="none"
PHP_VERSIONS="8.4"
NODE_VERSIONS="22,24"
PYTHON_VERSIONS="none"
PANEL_DOMAIN=""
PANEL_PORT=443
CLIENTS=no
GAMES=no
MAIL_HOSTING=no
MAIL_HOST_ARG=""
XHPROF=no
REDIS=no
KV="" # valkey | redis | both; empty = what this server has (upgrade), else valkey
ACME_EMAIL=""
AGENT_BIN=""
PANEL_SOURCE=""
LOCAL_CERTS=0
SSH_PORT=22
PUBLIC_SSH_PORT=""   # as clients see it (port forwarding / NAT); defaults to --ssh-port
PUBLIC_HTTPS_PORT=443
PUBLIC_IPV4=""       # server's public addresses for suggested DNS records; detected when empty
PUBLIC_IPV6=""
ROOT_LOGIN="prohibit-password"
SSH_KEY=""          # a public key for root (added to /root/.ssh/authorized_keys)
SSH_PASSWORD="no"   # yes: administrators (root too) also log in with a password; no: keys only
UNENFORCED_BIND=false
TAKEOVER=no
TAKEOVER_PORTS="8080,8444"
PANEL_ALLOW=""      # comma-separated IPs/CIDRs allowed to open the panel; empty = keep current (public on first install)
DNS_SERVER="none"   # powerdns: this server is authoritative DNS for zones managed in the panel
STORAGE=auto        # where the data goes on a new server: auto (the disk with room for it), none, or a mount point (/srv)
MAIL_DEFAULT="send" # new sites: send (Postfix) | capture (Mailpit, nothing leaves the server)
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

. "$HERE/runtimes.sh"

log() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
die() { printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }
# gh_release_get <owner/repo> <tag> <asset> <out>: a release asset from
# GitHub. github.com/…/releases/download sometimes answers 504 for a while;
# the same file then still comes through the API (by the asset's id).
gh_release_get() {
  local repo=$1 tag=$2 asset=$3 out=$4 api id
  curl -fsSL --retry 3 --retry-delay 5 --retry-all-errors -o "$out" \
    "https://github.com/$repo/releases/download/$tag/$asset" && return 0
  echo "github.com did not serve $asset, trying the API" >&2
  api="$(curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors "https://api.github.com/repos/$repo/releases/tags/$tag")" || return 1
  # The asset's API url comes right before its name in each asset object.
  id="$(grep -oE '"url": *"[^"]*/releases/assets/[0-9]+"|"name": *"[^"]*"' <<<"$api" \
    | awk -v want="\"$asset\"" '/releases\/assets/ { u = $0; next } { n = $0; sub(/^"name": */, "", n); if (n == want && u != "") { sub(/.*\/assets\//, "", u); sub(/"$/, "", u); print u; exit } }')"
  [[ -n "$id" ]] || return 1
  curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -H "Accept: application/octet-stream" -o "$out" \
    "https://api.github.com/repos/$repo/releases/assets/$id"
}

for arg in "$@"; do
  case "$arg" in
    --db=*) DB="${arg#*=}" ;;
    --php=*) PHP_VERSIONS="${arg#*=}" ;;
    --node=*) NODE_VERSIONS="${arg#*=}" ;; # Node majors for SSR sites, "none" to skip
    --python=*) PYTHON_VERSIONS="${arg#*=}" ;; # Python versions for Python sites (uv); "none" = later from Server → Moduly
    --panel-domain=*) PANEL_DOMAIN="${arg#*=}" ;;
    --panel-port=*) PANEL_PORT="${arg#*=}" ;;
    --clients=*) CLIENTS="${arg#*=}" ;; # yes: hosting clients with packages (Server → Moduly later)
    --games=*) GAMES="${arg#*=}" ;; # yes: game servers in the menu (Java and the games come with the first server)
    --redis=*) REDIS="${arg#*=}" ;; # older form of --kv=both
    --kv=*) KV="${arg#*=}" ;; # the sites' key-value server: valkey (Debian), redis (Redis 8, packages.redis.io) or both
    --xhprof=*) XHPROF="${arg#*=}" ;; # yes: XHProf + XHGui, switchable per site (Server → Moduly later)
    --mail-hosting=*) MAIL_HOSTING="${arg#*=}" ;; # yes: mailboxes, IMAP/POP3, antispam (Server → Moduly later)
    --mail-host=*) MAIL_HOST_ARG="${arg#*=}" ;; # the mail server's name (MX, IMAP, SMTP); default: the panel domain. A mirror: the same on both nodes
    --storage=*) STORAGE="${arg#*=}" ;; # auto | none | /srv: the disk for databases, mail, backups and sites (a new server only)
    --acme-email=*) ACME_EMAIL="${arg#*=}" ;;
    --agent-bin=*) AGENT_BIN="${arg#*=}" ;;
    --panel-source=*) PANEL_SOURCE="${arg#*=}" ;;
    --ssh-port=*) SSH_PORT="${arg#*=}" ;;
    --public-ssh-port=*) PUBLIC_SSH_PORT="${arg#*=}" ;;     # dev container: 2222
    --public-https-port=*) PUBLIC_HTTPS_PORT="${arg#*=}" ;; # dev container: 8443
    --public-ipv4=*) PUBLIC_IPV4="${arg#*=}" ;; # behind NAT: the public address
    --public-ipv6=*) PUBLIC_IPV6="${arg#*=}" ;;
    --allow-unenforced-socket-bind) UNENFORCED_BIND=true ;; # dev containers only (no cgroup BPF)
    --no-root-ssh) ROOT_LOGIN="no" ;; # another admin account (sudo) needs a key: checked below
    --ssh-key=*) SSH_KEY="${arg#*=}" ;; # "ssh-ed25519 AAAA… comment": root logs in with it
    --ssh-password=*) SSH_PASSWORD="${arg#*=}" ;; # yes: administrators with a password too (fail2ban guards it)
    --mail=*) MAIL_DEFAULT="${arg#*=}" ;;
    --dns=*) DNS_SERVER="${arg#*=}" ;;
    --panel-allow=*) PANEL_ALLOW="${arg#*=}" ;; # e.g. 10.8.0.0/24,203.0.113.7 ; "any" = public again
    --local-certs) LOCAL_CERTS=1 ;; # the panel on the server's own CA; each site has its own setting
    --takeover|--takeover=yes) TAKEOVER=yes ;; # sites served here already: the panel takes them over later
    --takeover=no) TAKEOVER=no ;;
    --takeover-ports=*) TAKEOVER_PORTS="${arg#*=}" ;; # the edge's HTTP,HTTPS ports until the switch
    -h|--help) sed -n '2,10p' "$0"; exit 0 ;;
    *) die "unknown argument: $arg" ;;
  esac
done

# ---------------------------------------------------------------- checks
[[ $EUID -eq 0 ]] || die "run as root"
# The server's own name must resolve (Debian: "127.0.1.1 <name>" in
# /etc/hosts). Some VPS images lack the line: sudo then warns on every call
# ("unable to resolve host") and mail stumbles over it.
own="$(hostname 2>/dev/null || true)"
if [[ -n $own ]] && ! getent hosts "$own" >/dev/null 2>&1; then
  short="${own%%.*}"
  if [[ $short != "$own" ]]; then printf '127.0.1.1\t%s %s\n' "$own" "$short"; else printf '127.0.1.1\t%s\n' "$own"; fi >> /etc/hosts
  echo "Added the server's name $own to /etc/hosts (127.0.1.1)." >&2
fi
. /etc/os-release
[[ "${ID:-}" == "debian" && "${VERSION_CODENAME:-}" == "trixie" ]] || die "Debian 13 (trixie) required, found ${PRETTY_NAME:-unknown}"
[[ "$CLIENTS" == yes || "$CLIENTS" == no ]] || die "--clients must be yes or no"
[[ "$GAMES" == yes || "$GAMES" == no ]] || die "--games must be yes or no"
[[ "$MAIL_HOSTING" == yes || "$MAIL_HOSTING" == no ]] || die "--mail-hosting must be yes or no"
[[ "$XHPROF" == yes || "$XHPROF" == no ]] || die "--xhprof must be yes or no"
[[ "$REDIS" == yes || "$REDIS" == no ]] || die "--redis must be yes or no"
if [[ -z $KV ]]; then
  # Not chosen: --redis=yes (older) means both; an upgrade keeps what is here.
  has_valkey=no; has_redis=no
  dpkg-query -W -f='${Status}' valkey-server 2>/dev/null | grep -q "ok installed" && has_valkey=yes
  [[ -f /etc/apt/sources.list.d/redis.sources ]] && has_redis=yes
  if [[ $REDIS == yes || ($has_valkey == yes && $has_redis == yes) ]]; then KV=both
  elif [[ $has_redis == yes ]]; then KV=redis
  else KV=valkey
  fi
fi
[[ "$KV" == valkey || "$KV" == redis || "$KV" == both ]] || die "--kv must be valkey, redis or both"
# WSL is not a supported server: its kernel does not enforce the sites' port
# rules and it shares the host's network with Windows. On Windows WSPanel runs
# in a Linux VM (Hyper-V, https://onyklicek.github.io/wspanel/en/installation/hyper-v).
if grep -qi microsoft /proc/sys/kernel/osrelease 2>/dev/null; then
  die "WSL is not supported: install WSPanel in a Linux virtual machine (Hyper-V: https://onyklicek.github.io/wspanel/en/installation/hyper-v)"
fi
[[ "$PANEL_PORT" =~ ^[0-9]+$ && $PANEL_PORT -ge 1 && $PANEL_PORT -le 65535 ]] || die "invalid --panel-port"
# A download that fails once (a mirror or FrankenPHP's repository answering
# 5xx for a moment) is retried, with growing pauses, instead of failing the
# whole installation; the panel's own apt runs (updates, Balíčky) too.
install -d -m 0755 /etc/apt/apt.conf.d
cat > /etc/apt/apt.conf.d/80wspanel-retries <<'CONF'
// Managed by the WSPanel installer: retry failed downloads.
Acquire::Retries "5";
CONF
# A server with Redis from before its signing key was replaced (2026-12-16):
# apt-get update may fail on the revoked one.
bash "$HERE/redis.sh" key
# ip(8) finds the server's addresses; a minimal system may not have it yet.
command -v ip >/dev/null || { apt-get update -q >/dev/null && apt-get install -y -q --no-install-recommends iproute2 >/dev/null; } || true

# ---------------------------------------------------------------- a server with sites
# The edge takes ports 80 and 443. A first install on a server whose web
# server serves sites there would stop them all: refused, unless --takeover
# keeps that web server serving until the panel has copied the sites and
# switches over (Server → Přenos webů → Tento server; the agent's
# takeover.*). Nothing is changed before these checks.
TAKEOVER_STATE=/var/lib/panel-agent/takeover.json
FIRST_INSTALL=1
[[ -f /etc/panel-agent/agent.json ]] && FIRST_INSTALL=0
TAKEOVER_STATUS="" # pending | switched (the agent's state), empty = none
TAKEOVER_SERVICES=()
TAKEOVER_KEEP_PORTS=()
TAKEOVER_CLOSED_PORTS=()
TAKEOVER_PANEL_PORT=0
[[ "$TAKEOVER_PORTS" =~ ^([0-9]+),([0-9]+)$ ]] || die "--takeover-ports: HTTP,HTTPS (e.g. 8080,8444)"
TAKEOVER_HTTP=${BASH_REMATCH[1]} TAKEOVER_HTTPS=${BASH_REMATCH[2]}
# What listens on a TCP port: one systemd unit per process (or "pid N (name)").
port_owners() { # port…
  local filter="" p pid unit
  for p in "$@"; do filter+="${filter:+ or }sport = :$p"; done
  for pid in $(ss -Hltnp "( $filter )" 2>/dev/null | grep -o 'pid=[0-9]*' | cut -d= -f2 | sort -u); do
    [[ "$(readlink "/proc/$pid/exe" 2>/dev/null)" == */frankenphp ]] && continue # the edge itself
    unit="$(grep -o '[^/]*\.service$' "/proc/$pid/cgroup" 2>/dev/null | head -1)"
    echo "${unit:-pid $pid ($(cat "/proc/$pid/comm" 2>/dev/null))}"
  done | sort -u
}
if [[ -f $TAKEOVER_STATE ]]; then
  TAKEOVER_STATUS="$(sed -n 's/.*"state": *"\([a-z]*\)".*/\1/p' "$TAKEOVER_STATE" | head -1)"
  TAKEOVER_HTTP="$(sed -n 's/.*"http_port": *\([0-9]*\).*/\1/p' "$TAKEOVER_STATE" | head -1)"
  TAKEOVER_HTTPS="$(sed -n 's/.*"https_port": *\([0-9]*\).*/\1/p' "$TAKEOVER_STATE" | head -1)"
  mapfile -t TAKEOVER_SERVICES < <(tr -d '\n' < "$TAKEOVER_STATE" | grep -o '"services": *\[[^]]*\]' | grep -o '"[^"]*\.service"' | tr -d '"')
  [[ $TAKEOVER_STATUS == pending || $TAKEOVER_STATUS == switched ]] || die "$TAKEOVER_STATE: unknown state"
  log "Taking over the sites of this server: $TAKEOVER_STATUS (${TAKEOVER_SERVICES[*]})"
elif ((FIRST_INSTALL)); then
  mapfile -t WEB_NOW < <(port_owners 80 443)
  if ((${#WEB_NOW[@]})); then
    [[ $TAKEOVER == yes ]] || die "ports 80/443 are in use by ${WEB_NOW[*]}: the sites it serves would stop. Install with --takeover: it keeps serving them until the panel copies them (Server → Přenos webů → Tento server) and switches over, with a way back"
    for u in "${WEB_NOW[@]}"; do
      [[ $u == *.service ]] || die "--takeover: ports 80/443 are held by $u, which is not a systemd service; stop it or run it as one"
    done
    for p in "$TAKEOVER_HTTP" "$TAKEOVER_HTTPS"; do
      [[ $p -ge 1 && $p -le 65535 && $p -ne 80 && $p -ne 443 && $p -ne $SSH_PORT ]] || die "--takeover-ports: $p"
      [[ -z "$(port_owners "$p")" ]] || die "--takeover-ports: $p is in use by $(port_owners "$p" | tr '\n' ' '); give two free ports"
    done
    TAKEOVER_SERVICES=("${WEB_NOW[@]}")
    TAKEOVER_STATUS=pending
    # The panel cannot have 443 either; the port is kept for upgrades (install.flags).
    [[ $PANEL_PORT -eq 443 ]] && PANEL_PORT=8443 && TAKEOVER_PANEL_PORT=1
    [[ $PANEL_PORT -ne $TAKEOVER_HTTP && $PANEL_PORT -ne $TAKEOVER_HTTPS ]] || die "--panel-port must differ from --takeover-ports"
    [[ -z "$(port_owners "$PANEL_PORT")" ]] || die "--panel-port $PANEL_PORT is in use by $(port_owners "$PANEL_PORT" | tr '\n' ' ')"
    # The services this server offers besides its sites stay reachable
    # through the firewall the install turns on, but only those meant for
    # the public (FTP, mail clients); a database or a cache listening on
    # every address (3306, 6379, …) stays closed, and is named.
    TAKEOVER_PUBLIC_PORTS=" 21 110 143 465 587 993 995 4190 "
    for p in $(ss -Hltn 2>/dev/null | awk '{print $4}' | grep -vE '^(127\.|\[::1\]|::1|\[::ffff:127\.)' | sed 's/.*://' | sort -un); do
      [[ $p == 80 || $p == 443 || $p == "$SSH_PORT" ]] && continue
      if [[ $TAKEOVER_PUBLIC_PORTS == *" $p "* ]]; then TAKEOVER_KEEP_PORTS+=("$p"); else TAKEOVER_CLOSED_PORTS+=("$p"); fi
    done
    ((${#TAKEOVER_CLOSED_PORTS[@]})) && log "Takeover: the firewall closes ports ${TAKEOVER_CLOSED_PORTS[*]} (open one with ufw allow <port>/tcp if it must be reachable)"
    log "Takeover: ${TAKEOVER_SERVICES[*]} keeps serving ports 80 and 443; the panel waits on $TAKEOVER_HTTP/$TAKEOVER_HTTPS and $PANEL_PORT"
  elif [[ $TAKEOVER == yes ]]; then
    log "--takeover: nothing serves ports 80/443 here, a usual install"
  fi
fi
if ((FIRST_INSTALL)); then
  # Mail received here (a public port 25): the install would make Postfix
  # send-only, and the mail would stop coming.
  if ss -Hltn 'sport = :25' 2>/dev/null | awk '{print $4}' | grep -qvE '^(127\.|\[::1\]|::1)'; then
    die "this server receives mail (port 25, $(port_owners 25 | tr '\n' ' ')): the install would turn it into outgoing mail only. Move the mail elsewhere first (mail hosting can be added in the panel later)"
  fi
  # The databases stay where they are: a MySQL server would be replaced by
  # MariaDB's packages, and the agent signs in as root over the socket.
  if [[ ",$DB," == *,mariadb,* ]] && command -v mysqld >/dev/null && ! mysqld --version 2>/dev/null | grep -qi mariadb; then
    die "this server runs MySQL, which installing MariaDB would replace: install with --db=postgres or none, or move the databases first"
  fi
  if [[ ",$DB," == *,mariadb,* ]] && command -v mariadb >/dev/null && systemctl is-active --quiet mariadb 2>/dev/null \
    && ! mariadb -NBe 'select 1' >/dev/null 2>&1; then
    die "MariaDB here does not let root in over its socket (unix_socket), which the panel uses: ALTER USER root@localhost IDENTIFIED VIA unix_socket OR mysql_native_password USING PASSWORD('…'), then install again"
  fi
fi
TAKEOVER_PANEL_TLS=false
if [[ -z "$PANEL_DOMAIN" ]]; then
  [[ $PANEL_PORT -ne 443 ]] || die "--panel-domain is required (or give --panel-port to reach the panel at the server's IP address)"
  PANEL_DOMAIN="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") print $(i + 1)}' || true)"
  [[ -n "$PANEL_DOMAIN" ]] || die "cannot find the server's IPv4 address; give --panel-domain"
fi
[[ "$PANEL_DOMAIN" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || die "invalid --panel-domain"
[[ $PANEL_PORT -ne 80 && $PANEL_PORT -ne $SSH_PORT ]] || die "--panel-port must not be 80 or the SSH port"
# An IP address has no public certificate: the panel uses its own CA (SSL → Kořenový certifikát).
PANEL_IS_IP=0
[[ "$PANEL_DOMAIN" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] && PANEL_IS_IP=1
# Hostname for mail and DNS (an IP address is not one).
MAIL_NAME="$PANEL_DOMAIN"
# Host names are case-insensitive; mail and DNS take them in lower case
# (VPS images name servers like "NyonVps").
[[ $PANEL_IS_IP -eq 1 ]] && MAIL_NAME="$(hostname -f 2>/dev/null || hostname)" && MAIL_NAME="${MAIL_NAME,,}"
if [[ -n "${MAIL_HOST_ARG:-}" ]]; then
  # One shared name for a mirror's two nodes (each has a panel domain of its own).
  [[ "$MAIL_HOST_ARG" =~ ^([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$ ]] || die "--mail-host must be a host name (mail.example.com)"
  MAIL_NAME="${MAIL_HOST_ARG,,}"
fi
[[ -n "$AGENT_BIN" && -x "$AGENT_BIN" ]] || die "--agent-bin must point to the built panel-agent binary"
[[ "$SSH_PORT" =~ ^[0-9]+$ && $SSH_PORT -ge 1 && $SSH_PORT -le 65535 ]] || die "invalid --ssh-port"
# Let's Encrypt refuses an account with an address in an internal domain: a
# panel on one gets no address by default, and the public sites still get
# their certificates.
if [[ -z "$ACME_EMAIL" && $LOCAL_CERTS -eq 0 && "$MAIL_NAME" == *.* && ! "$MAIL_NAME" =~ \.(lan|local|internal|intranet|home|home\.arpa|corp|private|test|example|invalid|localhost)$ ]]; then
  ACME_EMAIL="admin@${MAIL_NAME}"
fi
[[ "$MAIL_DEFAULT" == send || "$MAIL_DEFAULT" == capture ]] || die "--mail must be send or capture"
[[ "$STORAGE" == auto || "$STORAGE" == none || "$STORAGE" == /?* ]] || die "--storage must be auto, none or a mount point (/srv)"
[[ "$DNS_SERVER" == none || "$DNS_SERVER" == powerdns ]] || die "--dns must be none or powerdns"
[[ "$SSH_PASSWORD" == yes || "$SSH_PASSWORD" == no ]] || die "--ssh-password must be yes or no"
# has_key <user>: a key sshd would accept for the user: the files sshd reads
# for them (AuthorizedKeysFile as sshd -T resolves it, %h and %u expanded,
# relative to the home), each parsed by ssh-keygen like sshd parses it (key
# options, comments). Unreadable or unparsable: no key.
has_key() {
  local user=$1 home f
  home="$(getent passwd "$user" | cut -d: -f6)"
  [[ -n "$home" ]] || return 1
  for f in $(sshd -T -C "user=$user,host=localhost,addr=127.0.0.1" 2>/dev/null | awk '$1 == "authorizedkeysfile" { for (i = 2; i <= NF; i++) print $i }'); do
    f="${f//%h/$home}"; f="${f//%u/$user}"; f="${f//%%/%}"
    [[ $f == /* ]] || f="$home/$f"
    [[ -f "$f" ]] && ssh-keygen -l -f "$f" >/dev/null 2>&1 && return 0
  done
  return 1
}
# root_password_now: whether root can log in with a password as sshd is set
# up before this run (the provider's image, or WSPanel's earlier choice).
root_password_now() {
  local t
  t="$(sshd -T -C user=root,host=localhost,addr=127.0.0.1 2>/dev/null)" || return 1
  grep -qx 'passwordauthentication yes' <<<"$t" && grep -qx 'permitrootlogin yes' <<<"$t"
}
# Root without SSH needs another administrator who can get in: before anything changes.
if [[ "$ROOT_LOGIN" == no ]]; then
  ok_admin=""
  for u in $(getent group sudo | cut -d: -f4 | tr ',' ' '); do
    has_key "$u" && ok_admin="$u" && break
  done
  [[ -n "$ok_admin" ]] || die "--no-root-ssh: no other administrator (group sudo) has an SSH key; root would be the only way in"
fi
[[ -z "$PUBLIC_SSH_PORT" ]] && PUBLIC_SSH_PORT="$SSH_PORT"
[[ "$PUBLIC_SSH_PORT" =~ ^[0-9]+$ && "$PUBLIC_HTTPS_PORT" =~ ^[0-9]+$ ]] || die "invalid --public-*-port"
# Where browsers reach the panel: its own port, or the sites' (published) HTTPS port.
PANEL_PUBLIC_PORT="$PUBLIC_HTTPS_PORT"
[[ $PANEL_PORT -ne 443 ]] && PANEL_PUBLIC_PORT="$PANEL_PORT"
PANEL_URL="https://$PANEL_DOMAIN"
[[ "$PANEL_PUBLIC_PORT" != 443 ]] && PANEL_URL="$PANEL_URL:$PANEL_PUBLIC_PORT"
PANEL_ADDRESS="$PANEL_DOMAIN"
[[ $PANEL_PORT -ne 443 ]] && PANEL_ADDRESS="$PANEL_DOMAIN:$PANEL_PORT"
PANEL_TLS=""
[[ $PANEL_IS_IP -eq 1 || $LOCAL_CERTS -eq 1 ]] && PANEL_TLS="tls internal"
# Its domain waits with an internal certificate while another web server
# holds 80 and 443 (no ACME challenge reaches the edge); the agent's switch
# empties the file.
if [[ -n $TAKEOVER_STATUS && $PANEL_IS_IP -eq 0 && $LOCAL_CERTS -eq 0 ]]; then
  PANEL_TLS="import /etc/panel-proxy/panel-tls.caddy"
  TAKEOVER_PANEL_TLS=true
fi

DB_ENGINES=()
case "$DB" in
  none) ;;
  mariadb) DB_ENGINES=(mariadb) ;;
  postgres|postgresql) DB_ENGINES=(postgresql) ;;
  mariadb,postgres|postgres,mariadb|mariadb,postgresql|postgresql,mariadb) DB_ENGINES=(mariadb postgresql) ;;
  *) die "--db must be none, mariadb, postgres or mariadb,postgres" ;;
esac

# What the panel has added since: a list of agent.json.
existing_list() {
  [[ -f /etc/panel-agent/agent.json ]] || return 0
  tr -d '\n' < /etc/panel-agent/agent.json | grep -o "\"$1\": *\[[^]]*\]" | grep -o '"[^"]*"' | tail -n +2 | tr -d '"'
}

# A new server starts with versions that still get security fixes; older ones
# are added from the panel, which says what they are. A server that has the
# panel keeps what it has.
refuse_eol() {
  local kind=$1 v; shift
  [[ -f /etc/panel-agent/agent.json ]] && return 0
  for v in "$@"; do
    ! runtime_eol "$kind" "$v" || die "--$kind=$v: this version no longer gets security fixes. Leave it out; it can be added from the panel after the installation (Server → PHP, Server → Moduly)"
  done
}

IFS=',' read -r -a PHP_LIST <<< "$PHP_VERSIONS"
for v in "${PHP_LIST[@]}"; do
  runtime_known php "$v" || [[ " $(existing_list php_versions | tr '\n' ' ')" == *" $v "* ]] || die "unsupported PHP version: $v"
done
refuse_eol php "${PHP_LIST[@]}"
[[ " ${PHP_LIST[*]} " == *" $PANEL_PHP "* ]] || PHP_LIST+=("$PANEL_PHP")

# An upgrade keeps what was added from the panel since (Databáze → Servery →
# Doinstalovat engine, PHP versions): agent.json is rewritten below, and the
# flags saved at install time do not know about those.
for e in $(existing_list db_engines); do
  [[ "$e" =~ ^(mariadb|postgresql|mongodb)$ && " ${DB_ENGINES[*]} " != *" $e "* ]] && DB_ENGINES+=("$e")
done
# Any minor: a newer PHP the administrator added from the panel (Server → PHP)
# stays, and the apt pin below lets it through.
for v in $(existing_list php_versions); do
  [[ "$v" =~ ^(7\.4|[89]\.[0-9]{1,2})$ && " ${PHP_LIST[*]} " != *" $v "* ]] && PHP_LIST+=("$v")
done

NODE_LIST=()
if [[ "$NODE_VERSIONS" != "none" ]]; then
  IFS=',' read -r -a NODE_LIST <<< "$NODE_VERSIONS"
  for v in "${NODE_LIST[@]}"; do [[ "$v" =~ ^[0-9]{2}$ ]] || die "invalid Node major: $v"; done
  refuse_eol node "${NODE_LIST[@]}"
fi

PYTHON_LIST=()
if [[ "$PYTHON_VERSIONS" != "none" ]]; then
  IFS=',' read -r -a PYTHON_LIST <<< "$PYTHON_VERSIONS"
  for v in "${PYTHON_LIST[@]}"; do [[ "$v" =~ ^3\.[0-9]{1,2}$ ]] || die "invalid Python version: $v (e.g. 3.13)"; done
  refuse_eol python "${PYTHON_LIST[@]}"
fi

ARCH="$(uname -m)"
[[ $ARCH == x86_64 || $ARCH == aarch64 ]] || die "unsupported architecture: $ARCH"

export DEBIAN_FRONTEND=noninteractive
# Every apt-get of the installer (and of the scripts it runs: exported) waits
# for another apt (unattended upgrades, an update started by hand) instead of
# failing on its lock. Only here: the server's own apt stays as it is.
apt-get() { command apt-get -o DPkg::Lock::Timeout=900 "$@"; }
export -f apt-get

# apt-get update that a WSPanel repository out of reach (GitHub Pages down)
# does not stop: it is retried without that one source.
apt_update() {
  apt-get update -q && return 0
  local src=/etc/apt/sources.list.d/wspanel.sources rc=0
  [[ -f $src ]] || return 1
  log "The WSPanel apt repository did not answer; continuing without it"
  mv "$src" "$src.off"
  apt-get update -q || rc=$?
  mv "$src.off" "$src"
  return $rc
}

# ---------------------------------------------------------------- disks
# A separate /var of Debian's installer is small whatever the disk (about
# 13 GB of 500, never over 40), and / not much larger; the rest is /home or
# /srv. On a new server the folders that will grow are bound from the disk
# with room before any package fills them; see agent/internal/ops/storageauto.go.
if [[ ! -f /etc/panel-agent/agent.json ]]; then
  storage_out="$("$AGENT_BIN" -setup-storage="$STORAGE" 2>&1)" || die "--storage: $storage_out"
  while IFS= read -r line; do [[ -z "$line" ]] || log "Disks: $line"; done <<<"$storage_out"
fi

# ---------------------------------------------------------------- base packages
log "Base packages"
# A previous run cut off inside dpkg (an upgrade killed half-way) would stop
# every apt-get below with "dpkg was interrupted".
bash "$HERE/files/dpkg-recover"
# Apache never comes: the edge (panel-proxy) owns ports 80 and 443. sury's
# php8.x metapackages depend on "libapache2-mod-php8.x | php8.x-fpm | ..."
# and apt takes the first, so a server update that brought PHP 8.6 installed
# apache2, which started at once on port 80 and took every site down. With
# the pin apt takes another alternative; the mask keeps an Apache that came
# before (or some other way) from starting.
# The old web server of a takeover keeps its Apache (and updates of it)
# until the panel has taken its sites over; mod_php stays out all the same.
takeover_keeps() { [[ -n $TAKEOVER_STATUS && " ${TAKEOVER_SERVICES[*]} " == *" $1 "* ]]; }
no_apache="apache2 apache2-bin libapache2-mod-php*"
takeover_keeps apache2.service && no_apache="libapache2-mod-php*"
cat > /etc/apt/preferences.d/wspanel-no-apache <<PIN
# Managed by WSPanel (install.sh): the edge proxy owns ports 80 and 443.
Package: $no_apache
Pin: release *
Pin-Priority: -1
PIN
if ! takeover_keeps apache2.service && systemctl list-unit-files apache2.service >/dev/null 2>&1 \
  && [[ "$(systemctl is-enabled apache2.service 2>/dev/null)" != masked ]]; then
  systemctl disable --now apache2.service >/dev/null 2>&1 || true
  systemctl mask apache2.service >/dev/null 2>&1 || true
  log "Apache was installed (it takes port 80 from the edge): stopped and masked"
fi
# Nor a PHP newer than the newest the panel sets up, or than one added from
# the panel since. sury moves its unversioned metapackages (php-cli, php-intl:
# composer and Roundcube depend on them) to each new PHP, and an ordinary
# server update installed PHP 8.6, which the panel had not set up, and with it
# Apache. The agent writes the pin (/etc/apt/preferences.d/wspanel-php), the
# same one php.install raises for a newer version; see agent/internal/ops/phppin.go.
"$AGENT_BIN" -php-pin "${PHP_LIST[@]}" >/dev/null
apt_update
apt-get install -y -q --no-install-recommends \
  ca-certificates curl gnupg openssl acl sqlite3 unzip git rsync composer ufw nftables \
  openssh-server fail2ban mc nano xz-utils iproute2 quota logrotate brotli libatomic1
# Static files of the sites: nginx from Debian, run by its own unit as
# panel-static (the package's nginx.service would take port 80 from the edge;
# invoke-rc.d leaves a masked unit alone).
takeover_keeps nginx.service || systemctl mask nginx.service >/dev/null 2>&1 || true
apt-get install -y -q --no-install-recommends nginx libnginx-mod-http-brotli-static
takeover_keeps nginx.service || systemctl mask nginx.service >/dev/null 2>&1 || true

# ---------------------------------------------------------------- PHP (sury)
log "PHP ${PHP_LIST[*]} (packages.sury.org)"
# The keyring is sury's own package (updated through apt); the source is a
# deb822 file like every other (installs before 1.2.0 wrote php.list).
SURY_SRC=/etc/apt/sources.list.d/php.sources
if [[ ! -f $SURY_SRC ]]; then
  if ! dpkg-query -W -f='${Status}' debsuryorg-archive-keyring 2>/dev/null | grep -q 'ok installed'; then
    curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
    dpkg -i /tmp/debsuryorg-archive-keyring.deb
    rm -f /tmp/debsuryorg-archive-keyring.deb
  fi
  cat > "$SURY_SRC" <<EOF
# Managed by WSPanel (install.sh): PHP from packages.sury.org.
Types: deb
URIs: https://packages.sury.org/php/
Suites: $(. /etc/os-release && echo "${VERSION_CODENAME:-trixie}")
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
EOF
  rm -f /etc/apt/sources.list.d/php.list
  apt_update
fi
PHP_PKGS=()
for v in "${PHP_LIST[@]}"; do
  # Extensions Laravel and Symfony need or recommend.
  for ext in fpm cli common opcache intl bcmath mbstring xml curl zip gd sqlite3 redis apcu; do
    # From PHP 8.5 OPcache is part of PHP: sury has no php8.5-opcache.
    [[ $ext == opcache && ${v%%.*} -eq 8 && ${v#*.} -ge 5 ]] && continue
    PHP_PKGS+=("php${v}-${ext}")
  done
  [[ " ${DB_ENGINES[*]} " == *" mariadb "* ]] && PHP_PKGS+=("php${v}-mysql")
  [[ " ${DB_ENGINES[*]} " == *" postgresql "* ]] && PHP_PKGS+=("php${v}-pgsql")
done
apt-get install -y -q --no-install-recommends "${PHP_PKGS[@]}"
for v in "${PHP_LIST[@]}"; do
  install -m 0644 "$HERE/files/90-wspanel.ini" "/etc/php/$v/fpm/conf.d/90-wspanel.ini"
  install -m 0644 "$HERE/files/90-wspanel.ini" "/etc/php/$v/cli/conf.d/90-wspanel.ini"
  # Debian's default www pool is replaced by an idle pool (FPM needs >= 1
  # pool); the sites of a takeover's old web server still use it.
  [[ -n $TAKEOVER_STATUS ]] || rm -f "/etc/php/$v/fpm/pool.d/www.conf"
  sed "s|\$pool|$v|" "$HERE/files/00-wspanel-idle.conf" > "/etc/php/$v/fpm/pool.d/00-wspanel-idle.conf"
  install -d -m 0755 "/etc/systemd/system/php$v-fpm.service.d"
  install -C -m 0644 "$HERE/files/php-fpm-wspanel.conf" "/etc/systemd/system/php$v-fpm.service.d/wspanel.conf"
done
# Plain `php` (composer, the panel's artisan, XHGui) is the panel's PHP:
# sury's php-cli metapackage brings the newest PHP (8.6 since 2026-11),
# which Debian's composer does not survive. Set by hand, so a newer PHP
# installed later (by a package or from the panel) does not take it over.
update-alternatives --set php "/usr/bin/php$PANEL_PHP" >/dev/null
# A unit's MemoryLow protects it only as far as its slice is protected:
# system.slice (the edge, the web tier, PHP-FPM, the databases, the agent)
# against the games' own slice. Protection takes nothing away until memory
# runs short; then the kernel reclaims from the games first.
# system.slice's protection (the web tier's services and the databases'
# caches) is the agent's: panel-agent -tune-db below.
systemctl daemon-reload

# ---------------------------------------------------------------- databases
for engine in "${DB_ENGINES[@]}"; do
  log "Database engine: $engine"
  case "$engine" in
    mariadb) apt-get install -y -q mariadb-server ;;
    postgresql) apt-get install -y -q postgresql ;;
    # Added from the panel (Databáze → Servery): kept on upgrade, its PHP
    # extension also for PHP versions added since.
    mongodb)
      install -d -m 0700 /var/lib/panel-agent
      bash "$HERE/mongodb.sh" /var/lib/panel-agent/mongodb-admin.pw "${PHP_LIST[@]}"
      continue ;;
  esac
  systemctl enable --now "$engine"
done

# ---------------------------------------------------------------- FrankenPHP
# From FrankenPHP's own repository (pkg.henderkes.com), updated through apt
# like everything else. Its package brings a frankenphp.service of its own
# (a demo site on port 80): masked before the install, WSPanel runs
# FrankenPHP in its own units (panel, proxy, sites). Those restart after an
# update of FrankenPHP or PHP: the wspanel-agent package watches the files.
log "FrankenPHP (PHP 8.${FRANKENPHP_PHP#8}, pkg.henderkes.com)"
FP_KEY=/etc/apt/keyrings/frankenphp-php$FRANKENPHP_PHP.asc
FP_SRC=/etc/apt/sources.list.d/frankenphp.sources
if [[ ! -s $FP_KEY ]] || ! grep -qs "/api/packages/$FRANKENPHP_PHP/debian" "$FP_SRC"; then
  tmp="$(mktemp)"
  curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$tmp" \
    "https://pkg.henderkes.com/api/packages/$FRANKENPHP_PHP/debian/repository.key"
  # Only the pinned key goes into the keyring: apt accepts a signature by any
  # key in the file, so a download carrying an extra key must not add it.
  want="${FRANKENPHP_KEY_FPR[$FRANKENPHP_PHP]}"
  gnupg="$(mktemp -d)"
  GNUPGHOME="$gnupg" gpg --batch --quiet --import "$tmp" 2>/dev/null || true
  GNUPGHOME="$gnupg" gpg --batch --armor --export "$want" > "$tmp.pinned" 2>/dev/null || true
  fprs="$(GNUPGHOME="$gnupg" gpg --batch --with-colons --show-keys "$tmp.pinned" 2>/dev/null | awk -F: '/^pub/ { p = 1; next } p && /^fpr/ { print $10; p = 0 }')"
  rm -rf "${gnupg:?}"
  [[ "$fprs" == "$want" ]] || die "the FrankenPHP repository key does not have the fingerprint $want (found: ${fprs:-none})"
  install -d -m 0755 /etc/apt/keyrings
  install -m 0644 "$tmp.pinned" "$FP_KEY"
  rm -f "$tmp" "$tmp.pinned"
  cat > "$FP_SRC" <<SRC
# Managed by the WSPanel installer: FrankenPHP and its PHP (php-zts-*), from
# FrankenPHP's own packages (https://frankenphp.dev/docs/#linux-packages).
Types: deb
URIs: https://pkg.henderkes.com/api/packages/$FRANKENPHP_PHP/debian
Suites: php-zts
Components: main
Signed-By: $FP_KEY
SRC
  apt_update
fi
systemctl mask frankenphp.service >/dev/null 2>&1 || true
# Extensions a newer WSPanel adds to a running server: wspanel-agent's trigger
# (of the version still installed) would restart the edge for them, and every
# site would refuse connections meanwhile. The edge and the panel's router do
# not use them; a site in worker mode has them after its next restart or
# deploy. An update of FrankenPHP itself still restarts everything, below.
add_frankenphp_extensions() {
  local ext policy=/usr/sbin/policy-rc.d plan missing=() rc=0
  [[ "$(dpkg-query -W -f='${Status}' frankenphp 2>/dev/null)" == *"ok installed" && ! -e $policy ]] || return 0
  for ext in "${FRANKENPHP_EXTENSIONS[@]}"; do
    [[ "$(dpkg-query -W -f='${Status}' "php-zts-$ext" 2>/dev/null)" == *"ok installed" ]] || missing+=("php-zts-$ext")
  done
  [[ ${#missing[@]} -gt 0 ]] || return 0
  # Only when nothing that runs is replaced or removed.
  plan="$(apt-get install -s --no-install-recommends "${missing[@]}" 2>/dev/null)" || return 0
  ! grep -qE '^(Inst [^ ]+ \[|Remv )' <<<"$plan" || return 0
  log "FrankenPHP extensions: ${missing[*]#php-zts-}"
  # Holds only while this installer lives, whatever happens to it.
  cat > "$policy" <<POLICY
#!/bin/sh
# Managed by the WSPanel installer, removed right after its FrankenPHP step.
[ -d /proc/$$ ] || exit 0
case "\$1" in panel-web.service|panel-proxy.service|wspanel-*) exit 101 ;; esac
exit 0
POLICY
  chmod 0755 "$policy"
  apt-get install -y -q --no-install-recommends "${missing[@]}" || rc=$?
  rm -f "$policy"
  [[ $rc -eq 0 ]] || log "will be tried again with FrankenPHP itself"
}
add_frankenphp_extensions
# FrankenPHP's repository sits behind a CDN that answers 5xx (522) for one
# file or another for minutes at a time: apt's own retries are too quick for
# that, so the whole install is tried again after a pause.
for attempt in 1 2 3 4; do
  apt-get install -y -q --no-install-recommends frankenphp "${FRANKENPHP_EXTENSIONS[@]/#/php-zts-}" && break
  ((attempt < 4)) || die "FrankenPHP's packages could not be downloaded (pkg.henderkes.com); try the installation again later"
  log "FrankenPHP's repository did not serve every package; trying again in a minute ($attempt/3)"
  sleep 60
  apt_update || true
done
systemctl mask frankenphp.service >/dev/null 2>&1 || true
# 1.2.0-rc5 shipped its own FrankenPHP package: replaced by the above, and
# unused from now on. The wspanel package of 1.2.0-rc5 still depends on it
# (until apt brings the new one): then it stays until the next run.
if dpkg-query -W -f='${Status}' wspanel-frankenphp 2>/dev/null | grep -q 'ok installed'; then
  dpkg --purge wspanel-frankenphp >/dev/null 2>&1 \
    || log "wspanel-frankenphp (unused) stays until the wspanel package is updated"
fi
# Units and wrappers name /usr/bin/frankenphp; sites set up by 1.2.0 release
# candidates still name /usr/local/bin/frankenphp until they are saved again.
ln -sfn /usr/bin/frankenphp /usr/local/bin/frankenphp
# Worker-mode sites run FrankenPHP's own PHP (/etc/php-zts): the same tuning
# as PHP-FPM, or they keep the package's 128 MB OPcache and memory_limit.
install -d -m 0755 /etc/php-zts/conf.d
install -C -m 0644 "$HERE/files/90-wspanel.ini" /etc/php-zts/conf.d/90-wspanel.ini
# Its fixes with the daily unattended upgrades too (when those are on).
cat > /etc/apt/apt.conf.d/52wspanel-frankenphp <<'CONF'
// Managed by the WSPanel installer: FrankenPHP and PHP fixes from its
// repository come with the daily unattended upgrades (when those are on,
// Zabezpečení → Aktualizace); the panel and sites restart on them.
Unattended-Upgrade::Origins-Pattern { "origin=Static-PHP"; };
CONF

# ---------------------------------------------------------------- Node (fnm)
# System-wide installs in /opt/fnm, readable by every site user. The agent
# discovers versions from /opt/fnm/node-versions; sites pick a major.
# The panel's own assets are built with Node too: with --node=none one LTS
# major is still installed for that.
[[ ${#NODE_LIST[@]} -gt 0 ]] || NODE_LIST=(24)
if [[ ${#NODE_LIST[@]} -gt 0 ]]; then
  if [[ "$(/usr/local/bin/fnm --version 2>/dev/null || true)" != *"${FNM_VERSION#v}"* ]]; then
    log "fnm $FNM_VERSION"
    tmp="$(mktemp -d)"
    gh_release_get Schniz/fnm "$FNM_VERSION" "${FNM_ASSET[$ARCH]}" "$tmp/fnm.zip"
    echo "${FNM_SHA256[$ARCH]}  $tmp/fnm.zip" | sha256sum -c - || die "fnm checksum mismatch"
    unzip -q -o "$tmp/fnm.zip" -d "$tmp"
    install -m 0755 "$tmp/fnm" /usr/local/bin/fnm
    rm -rf "$tmp"
  fi
  install -d -m 0755 /opt/fnm
  for v in "${NODE_LIST[@]}"; do
    log "Node $v"
    FNM_DIR=/opt/fnm /usr/local/bin/fnm install "$v"
  done
  chmod -R a+rX /opt/fnm
fi

# ---------------------------------------------------------------- kernel
# App ports (Node SSR, Reverb) are allocated below 1024 so that only the unit
# granted CAP_NET_BIND_SERVICE for exactly that port can bind it. Containers
# often lower this to 0; the agent refuses to allocate ports if it is.
log "Kernel settings"
echo "net.ipv4.ip_unprivileged_port_start = 1024" > /etc/sysctl.d/90-wspanel.conf
sysctl -q -p /etc/sysctl.d/90-wspanel.conf

# ---------------------------------------------------------------- users
log "System users"
id panel-proxy &>/dev/null || useradd --system --user-group --no-create-home --home-dir /var/lib/panel-proxy --shell /usr/sbin/nologin panel-proxy
id panel-web &>/dev/null || useradd --system --user-group --no-create-home --home-dir /var/lib/panel-web --shell /usr/sbin/nologin panel-web
id panel-static &>/dev/null || useradd --system --user-group --no-create-home --home-dir /var/lib/panel-static --shell /usr/sbin/nologin panel-static
id dbtools &>/dev/null || useradd --system --user-group --no-create-home --home-dir /var/lib/wspanel-dbtools --shell /usr/sbin/nologin dbtools
getent group wspanel-ssh >/dev/null || groupadd --system wspanel-ssh
getent group wspanel-sftp >/dev/null || groupadd --system wspanel-sftp
id panel &>/dev/null || useradd --system --user-group --no-create-home --home-dir /srv/panel --shell /usr/sbin/nologin panel

# ---------------------------------------------------------------- directories
install -d -m 0751 -o root -g root /srv/sites
# CI build artifacts: the panel writes, the agent reads (and checks the owner).
install -d -m 0730 -o root -g panel /var/lib/wspanel-artifacts
install -d -m 0700 -o root -g root /srv/sites/.trash
install -d -m 0750 -o panel -g panel /srv/panel
# What is below /srv/panel is the panel user's, who could have put a link
# there: root changes no owner, mode or content in it. All of it is done as
# that user, whose reach ends where it did before.
in_panel() { (cd / && runuser -u panel -- "$@"); }
in_panel install -d -m 0750 /srv/panel/releases /srv/panel/shared /srv/panel/tmp
# The web tier may traverse to the panel's public/ only (ACLs set per release below).
setfacl -m u:panel-web:x /srv/panel
in_panel setfacl -m u:panel-web:x /srv/panel/releases
install -d -m 0755 /etc/panel-proxy /etc/panel-proxy/sites /etc/panel-web /etc/panel-web/sites /etc/panel-sites
# Socket dirs of worker-mode sites live under here (one per site, via tmpfiles.d).
echo "d /run/wspanel-sites 0755 root root -" > /etc/tmpfiles.d/wspanel.conf
systemd-tmpfiles --create /etc/tmpfiles.d/wspanel.conf
install -d -m 0700 /etc/panel-agent
# Database dumps: root-written, readable by the panel (downloads).
install -d -m 0750 -o root -g panel /var/backups/wspanel

# ---------------------------------------------------------------- disk quotas
# Clients' disk limits are group quotas on the filesystem of the sites.
# shellcheck source=quota.sh
source "$HERE/quota.sh"
QUOTA_STATE=$(enable_group_quota /srv/sites)
log "Client disk quotas: $QUOTA_STATE"

# ---------------------------------------------------------------- mail
# Outgoing only: Postfix on loopback relays the sites' mail (directly or via a
# smarthost set in the panel), OpenDKIM signs it. Nothing is received from
# outside. Mailpit catches mail of sites in "capture" mode (tests, staging).
log "Mail (Postfix, OpenDKIM, Mailpit)"
echo "postfix postfix/main_mailer_type select Internet Site" | debconf-set-selections
echo "postfix postfix/mailname string $MAIL_NAME" | debconf-set-selections
DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends postfix opendkim libsasl2-modules sasl2-bin
# Every site has its own SMTP login (created by the agent) and may send only as
# its own domain: over SMTP via reject_sender_login_mismatch, with sendmail via
# local_login_sender_maps. OpenDKIM signs by that verified envelope sender.
install -d -m 0755 /etc/postfix/sasl
printf 'pwcheck_method: auxprop\nauxprop_plugin: sasldb\nmech_list: PLAIN LOGIN\nsasldb_path: /etc/sasldb2\n' > /etc/postfix/sasl/smtpd.conf
[[ -f /etc/sasldb2 ]] || install -m 0640 -o root -g sasl /dev/null /etc/sasldb2
adduser --quiet postfix sasl
for m in wspanel_sender_logins wspanel_login_senders; do
  [[ -f /etc/postfix/$m ]] || printf '# Managed by WSPanel agent.\n' > "/etc/postfix/$m"
  postmap "/etc/postfix/$m"
done
install -d -m 0755 /usr/lib/wspanel
install -m 0755 "$HERE/postfix-base.sh" /usr/lib/wspanel/postfix-base.sh
/usr/lib/wspanel/postfix-base.sh "$MAIL_NAME"
install -d -m 0755 /etc/opendkim
install -d -m 0750 -o opendkim -g opendkim /etc/opendkim/keys
[[ -f /etc/opendkim/KeyTable ]] || printf '# Managed by WSPanel agent.\n' > /etc/opendkim/KeyTable
[[ -f /etc/opendkim/SigningTable ]] || printf '# Managed by WSPanel agent.\n' > /etc/opendkim/SigningTable
cat > /etc/opendkim.conf <<'CONF'
# Managed by WSPanel install.sh. Signing only; keys are created by the panel agent.
Syslog                  yes
UMask                   007
Mode                    s
Canonicalization        relaxed/simple
OversignHeaders         From
Socket                  inet:8891@127.0.0.1
PidFile                 /run/opendkim/opendkim.pid
UserID                  opendkim
KeyTable                refile:/etc/opendkim/KeyTable
SigningTable            refile:/etc/opendkim/SigningTable
# Sign by the envelope sender (checked by Postfix against the site's login),
# not by the From header a site could set to anything.
SenderMacro             mail_addr
InternalHosts           127.0.0.1, ::1
# Mailbox users sending from their programs (submission/smtps, mail hosting)
# connect from anywhere: those listeners mark the mail as originating.
MacroList               daemon_name|ORIGINATING
TrustAnchorFile         /usr/share/dns/root.key
CONF
systemctl enable opendkim postfix >/dev/null
systemctl restart opendkim postfix

# `mailpit version` also checks GitHub for updates and its exit code follows that.
if [[ "$(/usr/local/bin/mailpit version 2>/dev/null || true)" != *"${MAILPIT_VERSION}"* ]]; then
  tmp="$(mktemp -d)"
  gh_release_get axllent/mailpit "$MAILPIT_VERSION" "${MAILPIT_ASSET[$ARCH]}" "$tmp/mailpit.tgz"
  echo "${MAILPIT_SHA256[$ARCH]}  $tmp/mailpit.tgz" | sha256sum -c - >/dev/null || die "mailpit checksum mismatch"
  tar -xzf "$tmp/mailpit.tgz" -C "$tmp" mailpit
  install -m 0755 "$tmp/mailpit" /usr/local/bin/mailpit
  rm -rf "$tmp"
fi
id mailpit &>/dev/null || useradd --system --user-group --no-create-home --home-dir /var/lib/mailpit --shell /usr/sbin/nologin mailpit
# The web UI sits behind the panel login (edge forward_auth) and, since site
# processes can reach loopback too, additionally behind basic auth whose
# credentials only the edge proxy knows.
install -d -m 0750 -o root -g mailpit /etc/mailpit
if [[ ! -f /etc/mailpit/ui-auth ]]; then
  MAILPIT_UI_PASS="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
  printf 'panel:%s\n' "$(openssl passwd -apr1 "$MAILPIT_UI_PASS")" > /etc/mailpit/ui-auth
  printf '%s' "$(printf 'panel:%s' "$MAILPIT_UI_PASS" | base64 -w0)" > /etc/mailpit/ui-basic
  chmod 0640 /etc/mailpit/ui-auth; chgrp mailpit /etc/mailpit/ui-auth; chmod 0600 /etc/mailpit/ui-basic
fi
install -m 0644 "$HERE/files/mailpit.service" /etc/systemd/system/mailpit.service
systemctl daemon-reload
systemctl enable mailpit >/dev/null
systemctl restart mailpit

# Mail hosting (optional): the script the agent also runs when it is added later.
install -d -m 0755 /usr/lib/wspanel
install -m 0755 "$HERE/mail-hosting.sh" /usr/lib/wspanel/mail-hosting.sh
install -d -m 0755 /usr/lib/wspanel/files/webmail
install -m 0644 "$HERE"/files/webmail/* /usr/lib/wspanel/files/webmail/
install -m 0755 "$HERE/files/dmarc-receive" /usr/lib/wspanel/files/dmarc-receive
# ClamAV for incoming mail (optional, switched on in the panel).
install -m 0755 "$HERE/clamav.sh" /usr/lib/wspanel/clamav.sh
install -m 0755 "$HERE/mongodb.sh" /usr/lib/wspanel/mongodb.sh
install -m 0755 "$HERE/mongodb-mirror.sh" /usr/lib/wspanel/mongodb-mirror.sh
# The OPcache report the agent reads through each version's idle pool.
install -d -m 0755 /usr/lib/wspanel/files
install -m 0644 "$HERE/files/opcache-status.php" /usr/lib/wspanel/files/opcache-status.php
# Continuous profiling (Excimer) and tracing (opentelemetry hooks), loaded only
# by the pools of sites that have them on.
install -m 0644 "$HERE/files/observe.php" /usr/lib/wspanel/files/observe.php
rm -f /usr/lib/wspanel/files/excimer-prepend.php
# Sites debugging with Xdebug join this group for a while (sshd Match block).
groupadd -f wspanel-xdebug
# Microsoft's ODBC driver for the PHP MSSQL drivers (Server → PHP, on demand).
install -m 0755 "$HERE/mssql-odbc.sh" /usr/lib/wspanel/mssql-odbc.sh
# RabbitMQ (Server → Moduly, on demand): a virtual host per site.
install -m 0755 "$HERE/rabbitmq.sh" /usr/lib/wspanel/rabbitmq.sh
# Printing, CUPS (Server → Moduly, on demand): printers for the sites.
install -m 0755 "$HERE/cups.sh" /usr/lib/wspanel/cups.sh
# Meilisearch (Server → Moduly, on demand): one instance per site.
install -m 0755 "$HERE/meilisearch.sh" /usr/lib/wspanel/meilisearch.sh
# Typesense (Server → Moduly, on demand): one instance per site.
install -m 0755 "$HERE/typesense.sh" /usr/lib/wspanel/typesense.sh
# pgvector (Server → Moduly, on demand): Debian's package, per database from the panel.
install -m 0755 "$HERE/pgvector.sh" /usr/lib/wspanel/pgvector.sh
# OpenSearch (Server → Moduly, on demand): one server, a user per site.
install -m 0755 "$HERE/opensearch.sh" /usr/lib/wspanel/opensearch.sh
# XHProf + XHGui (optional): the script the agent also runs when added later.
install -m 0755 "$HERE/xhprof.sh" /usr/lib/wspanel/xhprof.sh
install -m 0755 "$HERE/panel-upgrade.sh" /usr/lib/wspanel/panel-upgrade.sh
install -m 0644 "$HERE/files/wspanel-archive-keyring.asc" /usr/lib/wspanel/wspanel-archive-keyring.asc
install -d -m 0755 /usr/lib/wspanel/files/xhgui /usr/lib/wspanel/files/xhgui/xhgui /usr/lib/wspanel/files/xhgui/collector
install -m 0644 "$HERE"/files/xhgui/*.php /usr/lib/wspanel/files/xhgui/
install -m 0644 "$HERE"/files/xhgui/xhgui/composer.* /usr/lib/wspanel/files/xhgui/xhgui/
install -m 0644 "$HERE"/files/xhgui/collector/composer.* /usr/lib/wspanel/files/xhgui/collector/
rm -rf /etc/panel-web/xhgui # viewers moved onto the sites' own domains
# The sites' key-value servers (--kv): Valkey from Debian, Redis 8 from
# packages.redis.io, or both. Binaries only; each site runs its own. Either
# can be added or taken away later in Server → Moduly.
install -m 0755 "$HERE/redis.sh" /usr/lib/wspanel/redis.sh
install -m 0755 "$HERE/valkey.sh" /usr/lib/wspanel/valkey.sh
if [[ $KV == valkey || $KV == both ]]; then
  log "Valkey"
  /usr/lib/wspanel/valkey.sh install
fi
if [[ $KV == redis || $KV == both || -f /etc/apt/sources.list.d/redis.sources ]]; then
  log "Redis 8"
  /usr/lib/wspanel/redis.sh install
fi
if [[ $MAIL_HOSTING == yes || -f /etc/wspanel/mail/hosting ]]; then
  log "Mail hosting (Dovecot, Rspamd)"
  PANEL_DOMAIN="$PANEL_DOMAIN" PANEL_PORT="$PANEL_PORT" /usr/lib/wspanel/mail-hosting.sh "$MAIL_NAME" "$PANEL_PHP"
fi
if [[ $XHPROF == yes || -f /usr/share/wspanel-xhgui/prepend.php ]]; then
  log "XHProf + XHGui"
  /usr/lib/wspanel/xhprof.sh "${PHP_LIST[@]}"
fi

# ---------------------------------------------------------------- DNS (optional)
# Authoritative only (no recursion), zones in SQLite, managed by the agent over
# the API on loopback. Zones can also live at Cloudflare (panel, API token).
# Added later in Server → Moduly as well: then it stays on upgrades.
install -m 0755 "$HERE/dns.sh" /usr/lib/wspanel/dns.sh
[[ -f /etc/powerdns/pdns.d/wspanel.conf ]] && DNS_SERVER=powerdns
PDNS_API_KEY=""
if [[ "$DNS_SERVER" == powerdns ]]; then
  log "DNS server (PowerDNS)"
  /usr/lib/wspanel/dns.sh install "$MAIL_NAME"
  PDNS_API_KEY="$(sed -n 's/^api-key=//p' /etc/powerdns/pdns.d/wspanel.conf)"
fi

# ---------------------------------------------------------------- agent
log "Agent"
DEB_ARCH="$(dpkg --print-architecture)"
AGENT_DEB="$(ls "$(dirname "$AGENT_BIN")"/wspanel-agent_*_"$DEB_ARCH".deb 2>/dev/null | head -1 || true)"
agent_packaged() { dpkg-query -W -f='${Status}' wspanel-agent 2>/dev/null | grep -q 'ok installed'; }
if [[ -n "$AGENT_DEB" ]]; then
  # A release bundle: the agent as the wspanel-agent package, so that apt
  # brings its fixes. Installed from the bundle itself, nothing downloaded.
  dpkg -i "$AGENT_DEB" >/dev/null
  # Installed through apt before (the wspanel package), now from a bundle: that
  # package wants its own agent version exactly, and left in place it would
  # break apt (every install and update after). The bundle is the installer
  # from now on; apt keeps bringing the agent.
  if dpkg-query -W -f='${Status}' wspanel 2>/dev/null | grep -q 'ok installed' \
    && [[ "$(dpkg-query -W -f='${Version}' wspanel)" != "$(dpkg-deb -f "$AGENT_DEB" Version)" ]]; then
    log "Installing from the bundle instead of apt: the wspanel package (an older installer) goes"
    dpkg --remove wspanel >/dev/null
  fi
elif [[ "$(readlink -f "$AGENT_BIN")" == /usr/sbin/panel-agent ]] && agent_packaged; then
  : # installed through apt (wspanel-install): the package is in place already
else
  # From source (dev): the binaries as they are, in the same places.
  install -m 0755 "$AGENT_BIN" /usr/sbin/panel-agent
  CLI_BIN="$(dirname "$AGENT_BIN")/$(basename "$AGENT_BIN" | sed 's/^panel-agent/wspanel/')"
  [[ -x "$CLI_BIN" ]] && install -m 0755 "$CLI_BIN" /usr/bin/wspanel
fi
# The old places, which timers and units written before still name.
ln -sfn /usr/sbin/panel-agent /usr/local/sbin/panel-agent
[[ -x /usr/bin/wspanel ]] && ln -sfn /usr/bin/wspanel /usr/local/bin/wspanel

# The apt repository of the release this bundle is (GitHub Pages of its
# repository): one channel per minor version (1.2, or 1.2-pre for release
# candidates), so apt brings fixes of this line only; the next line comes
# with the installer, together with its panel. Picked up by unattended
# upgrades as well. The wspanel-archive-keyring package sets apt up (key,
# source, unattended upgrades) and brings a new key when there is one.
# WSPANEL_APT_URI: a mirror (or a test repository).
KEYRING_DEB="$(ls "$(dirname "$AGENT_BIN")"/wspanel-archive-keyring_*_all.deb 2>/dev/null | head -1 || true)"
keyring_packaged() { dpkg-query -W -f='${Status}' wspanel-archive-keyring 2>/dev/null | grep -q 'ok installed'; }
bundle_version="$(cat "$HERE/../VERSION" 2>/dev/null || true)"
if agent_packaged && [[ "$bundle_version" =~ ^([0-9]+)\.([0-9]+)\.[0-9]+(-.+)?$ ]]; then
  suite="${BASH_REMATCH[1]}.${BASH_REMATCH[2]}"; [[ -n "${BASH_REMATCH[3]}" ]] && suite+="-pre"
  if [[ -n "$KEYRING_DEB" ]]; then
    WSPANEL_CHANNEL="$suite" dpkg -i "$KEYRING_DEB" >/dev/null
  fi
  SRC=/etc/apt/sources.list.d/wspanel.sources
  if keyring_packaged && [[ -f $SRC ]]; then
    sed -i -E "s/^Suites: .*/Suites: $suite/" "$SRC"
    [[ -n "${WSPANEL_APT_URI:-}" ]] && sed -i -E "s|^URIs: .*|URIs: $WSPANEL_APT_URI|" "$SRC"
  fi
fi
json_list() { local out="" x; for x in "$@"; do out+="${out:+,}\"$x\""; done; printf '[%s]' "$out"; }
cat > /etc/panel-agent/agent.json <<JSON
{
  "socket": "/run/panel-agent.sock",
  "socket_group": "panel",
  "allowed_users": ["panel"],
  "sites_root": "/srv/sites",
  "trash_dir": "/srv/sites/.trash",
  "php_versions": $(json_list "${PHP_LIST[@]}"),
  "default_php_version": "$PANEL_PHP",
  "db_engines": $(json_list "${DB_ENGINES[@]}"),
  "panel_domain": "$PANEL_DOMAIN",
  "panel_port": $PANEL_PORT,
  "protected_ports": [$SSH_PORT, 80, 443$([[ $PANEL_PORT -ne 443 ]] && echo ", $PANEL_PORT")$([[ -n $TAKEOVER_STATUS ]] && echo ", $TAKEOVER_HTTP, $TAKEOVER_HTTPS")],
  "mail_default": "$MAIL_DEFAULT",
  "mail_host": "$MAIL_NAME",
  "powerdns_api": "$([[ -n "$PDNS_API_KEY" ]] && echo http://127.0.0.1:8081)",
  "powerdns_key": "$PDNS_API_KEY",
  "allow_unenforced_socket_bind": $UNENFORCED_BIND
}
JSON
chmod 0600 /etc/panel-agent/agent.json
# The shared database servers' memory for this server's RAM (their packages
# size it for any machine: 128 MB, and a shop's orders then come from the
# disk on every page). A server whose settings changed restarts once, for a
# few seconds; afterwards only a change of the RAM restarts it again.
mapfile -t DB_TUNED < <(/usr/sbin/panel-agent -config /etc/panel-agent/agent.json -tune-db)
for unit in "${DB_TUNED[@]}"; do
  log "Database server ${unit%.service}: memory and caches sized for this server (restart)"
  systemctl restart "$unit"
done
# DB admin access: on Debian both engines authenticate root/postgres over the
# local socket (unix_socket / peer), so no admin password is stored at all.
cat > /etc/panel-agent/db.conf <<CONF
# Only readable by root. Used by the agent's db.* operations (phase 4).
mariadb_socket=/run/mysqld/mysqld.sock
postgres_os_user=postgres
CONF
chmod 0600 /etc/panel-agent/db.conf

# ---------------------------------------------------------------- Python (uv)
# Only when asked for: uv (pinned in the agent, sha256-checked) and CPython
# builds in /opt/uv/python, the same way Server → Moduly installs them later.
if [[ ${#PYTHON_LIST[@]} -gt 0 ]]; then
  log "Python ${PYTHON_LIST[*]} (uv)"
  /usr/sbin/panel-agent -config /etc/panel-agent/agent.json -python-install "$(IFS=,; echo "${PYTHON_LIST[*]}")"
fi
# The unit: wspanel-agent's (/usr/lib/systemd/system; changes with
# systemctl edit panel-agent), or for an agent from source one in /etc.
if agent_packaged; then
  if grep -qs '^Description=WSPanel privileged agent' /etc/systemd/system/panel-agent.service; then
    rm -f /etc/systemd/system/panel-agent.service # an older installer's copy
  fi
else
  install -m 0644 "$HERE/files/panel-agent.service" /etc/systemd/system/panel-agent.service
fi

# ---------------------------------------------------------------- proxy
log "Reverse proxy"
# The edge's ports (imported into its global options) and, while a
# takeover waits, the panel's certificate; the agent rewrites both at the
# switch and its rollback.
if [[ $TAKEOVER_STATUS == pending ]]; then
  printf '# Managed by WSPanel agent (takeover): another web server has 80 and 443 until the switch.\nhttp_port %s\nhttps_port %s\n' "$TAKEOVER_HTTP" "$TAKEOVER_HTTPS"
else
  printf '# Managed by WSPanel agent (takeover): the edge on 80 and 443.\n'
fi > /etc/panel-proxy/ports.caddy
if [[ $TAKEOVER_PANEL_TLS == true ]]; then
  if [[ $TAKEOVER_STATUS == pending ]]; then
    printf "# Managed by WSPanel agent (takeover): no public certificate until the switch.\ntls internal\n"
  else
    printf "# Managed by WSPanel agent (takeover): the panel's own certificate.\n"
  fi > /etc/panel-proxy/panel-tls.caddy
fi
chmod 0640 /etc/panel-proxy/ports.caddy /etc/panel-proxy/panel-tls.caddy 2>/dev/null || true
chgrp panel-proxy /etc/panel-proxy/ports.caddy /etc/panel-proxy/panel-tls.caddy 2>/dev/null || true
if [[ $TAKEOVER_STATUS == pending && ! -f $TAKEOVER_STATE ]]; then
  install -d -m 0700 /var/lib/panel-agent
  units=""; for u in "${TAKEOVER_SERVICES[@]}"; do units+="${units:+, }\"$u\""; done
  printf '{\n  "state": "pending",\n  "http_port": %s,\n  "https_port": %s,\n  "services": [%s],\n  "panel_tls": %s,\n  "since": "%s"\n}\n' \
    "$TAKEOVER_HTTP" "$TAKEOVER_HTTPS" "$units" "$TAKEOVER_PANEL_TLS" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$TAKEOVER_STATE"
  chmod 0600 "$TAKEOVER_STATE"
fi
# Installed with --local-certs up to 1.29.2: the edge had every certificate
# from its own CA. The sites keep it, now by their own setting (and before the
# edge can load a configuration without the option).
if grep -qsE '^[[:space:]]*local_certs[[:space:]]*$' /etc/panel-proxy/Caddyfile; then
  /usr/sbin/panel-agent -config /etc/panel-agent/agent.json -keep-local-certs
fi
no_email=()
[[ -n "$ACME_EMAIL" ]] || no_email=(-e '/^\temail __ACME_EMAIL__$/d')
sed "${no_email[@]}" -e "s|__PANEL_ADDRESS__|$PANEL_ADDRESS|" -e "s|__PANEL_TLS__|$PANEL_TLS|" -e "s|__ACME_EMAIL__|$ACME_EMAIL|" \
  -e "s|__MAILPIT_BASIC__|$(cat /etc/mailpit/ui-basic)|" \
  "$HERE/files/Caddyfile.tmpl" > /etc/panel-proxy/Caddyfile
chmod 0640 /etc/panel-proxy/Caddyfile; chgrp panel-proxy /etc/panel-proxy/Caddyfile
# Panel access list (also editable in the panel). Deploy webhooks and the CI
# API stay public; loopback is always allowed (SSH tunnel).
if [[ -n "$PANEL_ALLOW" ]]; then
  if [[ "$PANEL_ALLOW" == any ]]; then
    printf '# Managed by WSPanel agent (panel.access). Public.\n' > /etc/panel-proxy/panel-access.caddy
  else
    [[ "$PANEL_ALLOW" =~ ^[0-9a-fA-F:.,/]+$ ]] || die "invalid --panel-allow"
    {
      printf '# Managed by WSPanel agent (panel.access). Who may open the panel.\n'
      printf '@panel_outsider {\n\tnot remote_ip 127.0.0.1/8 ::1 %s\n\tnot path /hooks/deploy/* /api/deploy/*\n}\n' "${PANEL_ALLOW//,/ }"
      printf 'respond @panel_outsider 404 {\n\tclose\n}\n'
    } > /etc/panel-proxy/panel-access.caddy
  fi
fi
[[ -f /etc/panel-proxy/panel-access.caddy ]] || printf '# Managed by WSPanel agent (panel.access). Public.\n' > /etc/panel-proxy/panel-access.caddy
chmod 0640 /etc/panel-proxy/panel-access.caddy; chgrp panel-proxy /etc/panel-proxy/panel-access.caddy
cp "$HERE/files/web-Caddyfile.tmpl" /etc/panel-web/Caddyfile
bash "$HERE/files/install-unit" "$HERE/files/panel-proxy.service" /etc/systemd/system/panel-proxy.service
bash "$HERE/files/install-unit" "$HERE/files/panel-web.service" /etc/systemd/system/panel-web.service
install -d -m 0755 /etc/panel-static
install -C -m 0644 "$HERE/files/static-nginx.conf" /etc/panel-static/nginx.conf
bash "$HERE/files/install-unit" "$HERE/files/panel-static.service" /etc/systemd/system/panel-static.service
install -m 0644 "$HERE/files/panel-pool.conf" "/etc/php/$PANEL_PHP/fpm/pool.d/panel.conf"

# ---------------------------------------------------------------- panel app
if [[ -n "$PANEL_SOURCE" ]]; then
  log "Panel application"
  [[ -f "$PANEL_SOURCE/artisan" ]] || die "--panel-source does not look like the Laravel panel"
  release="/srv/panel/releases/$(date -u +%Y%m%d%H%M%S)"
  in_panel mkdir -m 0750 "$release"
  # Root reads the source, the panel user writes it (in_panel).
  # Anchored (./vendor, not vendor): an unanchored name also dropped
  # resources/views/vendor, the panel's published and adjusted package views.
  tar -C "$PANEL_SOURCE" --anchored --exclude=./.git --exclude=./vendor --exclude=./node_modules --exclude=./.env \
    --exclude=./storage --exclude='./database/*.sqlite' -cf - . | in_panel tar -C "$release" --no-same-owner --no-overwrite-dir -xpf -
  # Persistent state lives in shared/.
  in_panel install -d -m 0750 /srv/panel/shared/storage
  for d in app app/public app/private framework framework/cache framework/cache/data framework/sessions framework/views logs; do
    in_panel install -d -m 0750 "/srv/panel/shared/storage/$d"
  done
  # The panel's settings are the panel user's file: read and written as that
  # user, and a value is only ever text (never part of a sed script).
  panel_env() { in_panel sed -n "s/^$1=//p" /srv/panel/shared/.env 2>/dev/null | tail -1; }
  set_panel_env() {
    [[ "$2" != *$'\n'* ]] || die "$1: a value of one line"
    ENV_KEY="$1" ENV_VALUE="$2" in_panel bash -c '
      set -euo pipefail
      umask 077
      file=/srv/panel/shared/.env
      new="$(mktemp "$file.XXXXXX")"
      trap "rm -f \"\$new\"" EXIT
      awk "index(\$0, ENVIRON[\"ENV_KEY\"] \"=\") == 1 { if (!done) print ENVIRON[\"ENV_KEY\"] \"=\" ENVIRON[\"ENV_VALUE\"]; done = 1; next }
        { print }
        END { if (!done) print ENVIRON[\"ENV_KEY\"] \"=\" ENVIRON[\"ENV_VALUE\"] }" "$file" > "$new"
      mv -fT "$new" "$file"'
  }
  if [[ ! -f /srv/panel/shared/.env ]]; then
    in_panel bash -c 'umask 077; cat > /srv/panel/shared/.env' < "$PANEL_SOURCE/.env.example"
    in_panel sed -i -e "s|^APP_ENV=.*|APP_ENV=production|" -e "s|^APP_DEBUG=.*|APP_DEBUG=false|" \
      -e "s|^APP_URL=.*|APP_URL=$PANEL_URL|" \
      -e "s|^DB_CONNECTION=.*|DB_CONNECTION=sqlite|" -e "s|^# *DB_DATABASE=.*|DB_DATABASE=/srv/panel/shared/database.sqlite|" \
      -e "s|^AGENT_SOCKET=.*|AGENT_SOCKET=/run/panel-agent.sock|" /srv/panel/shared/.env
    set_panel_env DB_DATABASE /srv/panel/shared/database.sqlite
    set_panel_env AGENT_SOCKET /run/panel-agent.sock
  fi
  # The panel's log: a file per day for two weeks, without debug messages
  # (installs before 1.7 kept one file for ever, at Laravel's defaults).
  in_panel sed -i -e "s|^LOG_STACK=single$|LOG_STACK=daily|" -e "s|^LOG_LEVEL=debug$|LOG_LEVEL=info|" /srv/panel/shared/.env
  [[ -n "$(panel_env LOG_DAILY_DAYS)" ]] || set_panel_env LOG_DAILY_DAYS 14
  # Public URL and SSH port (shown with links and SFTP logins), kept in sync.
  set_panel_env APP_URL "$PANEL_URL"
  set_panel_env PANEL_PORT "$PANEL_PORT"
  set_panel_env PANEL_CLIENTS "$([[ $CLIENTS == yes ]] && echo true || echo false)"
  set_panel_env PANEL_GAMES "$([[ $GAMES == yes ]] && echo true || echo false)"
  set_panel_env PANEL_MAIL_HOST "$MAIL_NAME"
  set_panel_env PANEL_SITES_HTTPS_PORT "$PUBLIC_HTTPS_PORT"
  set_panel_env PANEL_SSH_PORT "$PUBLIC_SSH_PORT"
  # The public addresses (suggested DNS records point to them). Without a
  # flag, an upgrade keeps what the panel has (Server → Systém sets them);
  # an address missing or internal is looked for again: the route's source,
  # and behind NAT (an internal source) the address the internet sees.
  private_ipv4() { [[ "$1" =~ ^(10\.|127\.|169\.254\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.) ]]; }
  outside_ip() { curl "-$1" -fsS --max-time 5 https://cloudflare.com/cdn-cgi/trace 2>/dev/null | sed -n 's/^ip=//p' | head -1 || true; }
  if [[ -z "$PUBLIC_IPV4" ]]; then
    PUBLIC_IPV4="$(panel_env PANEL_PUBLIC_IPV4)"
    [[ "$PUBLIC_IPV4" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || PUBLIC_IPV4=""
    if [[ -z "$PUBLIC_IPV4" ]] || private_ipv4 "$PUBLIC_IPV4"; then
      found="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") print $(i + 1)}' || true)"
      if [[ -z "$found" ]] || private_ipv4 "$found"; then
        outside="$(outside_ip 4)"
        [[ "$outside" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] && ! private_ipv4 "$outside" && found="$outside"
      fi
      [[ -n "$found" ]] && PUBLIC_IPV4="$found"
    fi
  fi
  if [[ -z "$PUBLIC_IPV6" ]]; then
    PUBLIC_IPV6="$(panel_env PANEL_PUBLIC_IPV6)"
    [[ "$PUBLIC_IPV6" =~ ^[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*$ ]] || PUBLIC_IPV6=""
    [[ -n "$PUBLIC_IPV6" ]] || PUBLIC_IPV6="$(ip -6 route get 2606:4700::1111 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") print $(i + 1)}' || true)"
  fi
  if private_ipv4 "$PUBLIC_IPV4"; then
    log "Pozor: veřejná IPv4 se nezjistila (server je za NATem bez přístupu ven?): navrhované DNS záznamy by mířily na $PUBLIC_IPV4. Nastavte ji v Server → Systém → Veřejná adresa."
  fi
  # The release this is and where newer ones come from (a bundle from the
  # release workflow carries both; a run from source leaves them as they are).
  bundle_version="$(cat "$HERE/../VERSION" 2>/dev/null || true)"
  [[ "$bundle_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] && set_panel_env PANEL_VERSION "$bundle_version"
  bundle_repo="$(cat "$HERE/../REPO" 2>/dev/null || true)"
  [[ "$bundle_repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] && set_panel_env PANEL_RELEASE_REPO "$bundle_repo"
  # How the next version comes: apt (wspanel-update) or a release bundle (get.sh).
  [[ -n "${WSPANEL_VIA_APT:-}" ]] && set_panel_env PANEL_INSTALL_METHOD apt
  [[ -z "${WSPANEL_VIA_APT:-}" && "$bundle_version" =~ ^[0-9] ]] && set_panel_env PANEL_INSTALL_METHOD bundle
  # The same, root's own copy. What runs as root to upgrade or roll back
  # (panel-upgrade.sh, wspanel-rollback) reads it here and never from the
  # panel's .env: the panel user writes that file, and a repository named
  # there would be a release of anyone's, run as root.
  set_release() {
    install -d -m 0755 /etc/wspanel
    touch /etc/wspanel/release.conf
    chown root:root /etc/wspanel/release.conf
    chmod 0644 /etc/wspanel/release.conf
    if grep -q "^$1=" /etc/wspanel/release.conf; then
      sed -i "s|^$1=.*|$1=$2|" /etc/wspanel/release.conf
    else
      echo "$1=$2" >> /etc/wspanel/release.conf
    fi
  }
  [[ "$bundle_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] && set_release PANEL_VERSION "$bundle_version"
  [[ "$bundle_repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] && set_release PANEL_RELEASE_REPO "$bundle_repo"
  [[ -n "${WSPANEL_VIA_APT:-}" ]] && set_release PANEL_INSTALL_METHOD apt
  [[ -z "${WSPANEL_VIA_APT:-}" && "$bundle_version" =~ ^[0-9] ]] && set_release PANEL_INSTALL_METHOD bundle
  set_panel_env PANEL_PUBLIC_IPV4 "$PUBLIC_IPV4"
  set_panel_env PANEL_PUBLIC_IPV6 "$PUBLIC_IPV6"
  [[ "$(panel_env APP_LOCALE)" == cs* ]] || set_panel_env APP_LOCALE cs
  # Notifications by e-mail go through the local Postfix: PHP mail() runs
  # sendmail as the panel user (the FPM pool disables proc_open, which
  # Symfony's sendmail transport needs).
  set_panel_env MAIL_MAILER local
  set_panel_env MAIL_FROM_ADDRESS "\"wspanel@$MAIL_NAME\""
  set_panel_env MAIL_FROM_NAME "\"WSPanel\""
  [[ -f /srv/panel/shared/database.sqlite ]] || in_panel install -m 0600 /dev/null /srv/panel/shared/database.sqlite
  # The handbook shown in the panel (Dokumentace): the bundle's docs/, or
  # docs-site/ of a source checkout (its pages, toc and pictures only).
  # The panel user's, like the rest of the release (it removes old releases).
  # Gathered in a directory of root's, written by the panel user (in_panel).
  docs="$(mktemp -d)"
  if [[ -f "$HERE/../docs-site/.vitepress/toc.json" ]]; then
    rsync -a --prune-empty-dirs --exclude=/node_modules/ --exclude=/.vitepress/cache/ --exclude=/.vitepress/dist/ --exclude=/developers/ --exclude=/en/developers/ \
      --include='*/' --include='*.md' --include='/.vitepress/toc.json' --include='/public/img/*' --exclude='*' \
      "$HERE/../docs-site/" "$docs/"
  elif [[ -f "$HERE/../docs/.vitepress/toc.json" ]]; then
    rsync -a "$HERE/../docs/" "$docs/"
  fi
  if [[ -f "$docs/.vitepress/toc.json" ]]; then
    in_panel rm -rf -- "$release/resources/docs"
    in_panel mkdir -p "$release/resources/docs"
    tar -C "$docs" -cf - . | in_panel tar -C "$release/resources/docs" --no-same-owner --no-overwrite-dir -xpf -
  fi
  rm -rf "$docs"
  in_panel ln -sfn /srv/panel/shared/.env "$release/.env"
  in_panel rm -rf "$release/storage" && in_panel ln -sfn /srv/panel/shared/storage "$release/storage"

  as_panel() { runuser -u panel -- env HOME=/srv/panel/tmp COMPOSER_HOME=/srv/panel/tmp/composer "$@"; }
  (cd "$release" && as_panel composer install --no-dev --optimize-autoloader --no-interaction --no-progress)
  # Panel theme (Tailwind via Vite), built with the newest installed Node.
  node_bin="$(ls -d /opt/fnm/node-versions/v*/installation/bin | sort -V | tail -1)"
  (cd "$release" && as_panel env PATH="$node_bin:/usr/bin:/bin" npm ci --no-audit --no-fund --loglevel=error \
    && as_panel env PATH="$node_bin:/usr/bin:/bin" npm run build >/dev/null && as_panel rm -rf node_modules)
  [[ "$(panel_env APP_KEY)" == base64:* ]] || (cd "$release" && as_panel php artisan key:generate --force)
  (cd "$release" && as_panel php artisan migrate --force && as_panel php artisan optimize)
  in_panel setfacl -m u:panel-web:x "$release"
  # -P: a symlink the build left in public/ is not followed.
  in_panel setfacl -R -P -m u:panel-web:rX,d:u:panel-web:rX "$release/public"
  ln -sfn "$release" /srv/panel/current.tmp && mv -Tf /srv/panel/current.tmp /srv/panel/current
  # Keep the last 5 releases. /srv/panel is the panel user's, so root deletes
  # nothing there by path: a name with a newline, or releases/ swapped for a
  # symlink between the listing and the rm, would aim root's rm -rf anywhere
  # ("ls releases/*/ | xargs rm -rf" followed a planted link to /usr). The
  # panel user removes its own old releases, which it could do anyway; only
  # names the installer gives (a UTC timestamp) are considered.
  current_release="$(basename "$(readlink -f /srv/panel/current)")"
  find /srv/panel/releases -mindepth 1 -maxdepth 1 -type d -regextype posix-extended -regex '.*/[0-9]{14}' -printf '%f\n' |
    sort -r | tail -n +6 | while IFS= read -r old_release; do
      [[ "$old_release" =~ ^[0-9]{14}$ && "$old_release" != "$current_release" ]] || continue
      # Best effort: a release left by an older installer may hold files of
      # root's (its docs), which stay; the upgrade goes on either way.
      runuser -u panel -- rm -rf -- "/srv/panel/releases/$old_release" 2>/dev/null \
        || log "old panel release $old_release not fully removed (files of root's in it); it can be deleted by hand"
    done
  install -m 0644 "$HERE/files/panel-scheduler.service" /etc/systemd/system/panel-scheduler.service
  install -m 0644 "$HERE/files/panel-queue.service" /etc/systemd/system/panel-queue.service
fi

# ---------------------------------------------------------------- phpMyAdmin + Adminer
# Served at /dbtools/ on the panel domain by their own FPM pool (user dbtools).
# Sign-in only through one-time tokens from the agent; config outside the web root.
log "phpMyAdmin $PMA_VERSION, Adminer $ADMINER_VERSION"
TOOLS=/usr/share/wspanel-dbtools/dbtools
install -d -m 0755 /usr/share/wspanel-dbtools "$TOOLS"
install -d -m 0750 -o root -g dbtools /etc/wspanel-dbtools
install -d -m 0700 -o dbtools -g dbtools /var/lib/wspanel-dbtools /var/lib/wspanel-dbtools/tmp /var/lib/wspanel-dbtools/sessions /var/lib/wspanel-dbtools/pma-tmp
echo "d /run/wspanel-dbtools 0700 dbtools dbtools -" > /etc/tmpfiles.d/wspanel-dbtools.conf
systemd-tmpfiles --create /etc/tmpfiles.d/wspanel-dbtools.conf
if [[ "$(cat "$TOOLS/pma/RELEASE-DATE-$PMA_VERSION" 2>/dev/null)" == "" ]]; then
  tmp="$(mktemp -d)"
  curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$tmp/pma.tar.xz" "https://files.phpmyadmin.net/phpMyAdmin/$PMA_VERSION/phpMyAdmin-$PMA_VERSION-all-languages.tar.xz"
  echo "$PMA_SHA256  $tmp/pma.tar.xz" | sha256sum -c - || die "phpMyAdmin checksum mismatch"
  tar -xJf "$tmp/pma.tar.xz" -C "$tmp"
  rm -rf "$TOOLS/pma" && mv "$tmp/phpMyAdmin-$PMA_VERSION-all-languages" "$TOOLS/pma"
  rm -rf "$TOOLS/pma/setup" "$TOOLS/pma/examples" "$TOOLS/pma/test" "$TOOLS/pma/config.sample.inc.php"
  sed -i "s|'configFile' => ROOT_PATH . 'config.inc.php'|'configFile' => '/etc/wspanel-dbtools/pma.config.inc.php'|" "$TOOLS/pma/libraries/vendor_config.php"
  grep -q "/etc/wspanel-dbtools/pma.config.inc.php" "$TOOLS/pma/libraries/vendor_config.php" || die "could not relocate phpMyAdmin config"
  rm -rf "$tmp"
fi
install -m 0644 "$HERE/files/dbtools/pma-signon.php" "$TOOLS/pma/wspanel-signon.php"
if [[ "$(sha256sum "$TOOLS/adminer/adminer.php" 2>/dev/null || true)" != "$ADMINER_SHA256 "* ]]; then
  install -d -m 0755 "$TOOLS/adminer"
  gh_release_get vrana/adminer "v$ADMINER_VERSION" "adminer-$ADMINER_VERSION.php" "$TOOLS/adminer/adminer.php.new"
  echo "$ADMINER_SHA256  $TOOLS/adminer/adminer.php.new" | sha256sum -c - || die "Adminer checksum mismatch"
  mv "$TOOLS/adminer/adminer.php.new" "$TOOLS/adminer/adminer.php"
fi
install -m 0644 "$HERE/files/dbtools/adminer-index.php" "$TOOLS/adminer/index.php"
install -m 0644 "$HERE/files/dbtools/adminer-signon.php" "$TOOLS/adminer/wspanel-signon.php"
chown -R root:root /usr/share/wspanel-dbtools && chmod -R a+rX,go-w /usr/share/wspanel-dbtools
install -m 0644 "$HERE/files/dbtools/token.php" /etc/wspanel-dbtools/token.php
if [[ ! -f /etc/wspanel-dbtools/pma.config.inc.php ]]; then
  sed "s|__BLOWFISH_HEX__|$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')|" "$HERE/files/dbtools/pma-config.inc.php.tmpl" > /etc/wspanel-dbtools/pma.config.inc.php
fi
# Settings added after a server's config was written (it is never rewritten:
# it holds the server's blowfish secret).
for setting in "ExecTimeLimit'] = 1800" "PmaNoRelation_DisableWarning'] = true"; do
  grep -qF "\$cfg['${setting%%\'*}']" /etc/wspanel-dbtools/pma.config.inc.php \
    || printf "\$cfg['%s;\n" "$setting" >> /etc/wspanel-dbtools/pma.config.inc.php
done
chown root:dbtools /etc/wspanel-dbtools/pma.config.inc.php && chmod 0640 /etc/wspanel-dbtools/pma.config.inc.php
install -m 0644 "$HERE/files/dbtools/dbtools-pool.conf" "/etc/php/$PANEL_PHP/fpm/pool.d/dbtools.conf"

# ---------------------------------------------------------------- SSH / SFTP
log "SSH (keys only) and fail2ban"
install -d -m 0755 /etc/ssh/authorized_keys /etc/panel-sites/bin
SSH_KEY_RE='^(ssh-(ed25519|rsa)|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) [A-Za-z0-9+/]+=*( [^[:cntrl:]]*)?$'
if [[ -n "$SSH_KEY" ]]; then
  [[ "$SSH_KEY" =~ $SSH_KEY_RE ]] && ssh-keygen -l -f <(printf '%s\n' "$SSH_KEY") >/dev/null 2>&1 \
    || die "--ssh-key: a public SSH key (ssh-ed25519 AAAA… comment)"
  install -d -m 0700 /root/.ssh
  touch /root/.ssh/authorized_keys && chmod 0600 /root/.ssh/authorized_keys
  grep -qxF "$SSH_KEY" /root/.ssh/authorized_keys || printf '%s\n' "$SSH_KEY" >> /root/.ssh/authorized_keys
fi
sudo_with_key=""
for u in $(getent group sudo | cut -d: -f4 | tr ',' ' '); do
  has_key "$u" && sudo_with_key="$u" && break
done
# Administrators log in with keys; their password only by choice
# (--ssh-password=yes). Never a lock-out, never more than the server allowed:
# with no administrator's key, root keeps its password only when it could log
# in with it before this run (a fresh server whose provider set a root
# password); a server already on keys only stays so, with a warning.
ROOT_PASSWORD=0
NO_ADMIN_KEY=0
if [[ "$SSH_PASSWORD" == yes ]]; then
  [[ "$ROOT_LOGIN" == no ]] || ROOT_LOGIN="yes"
elif [[ "$ROOT_LOGIN" == no ]]; then
  [[ -n "$sudo_with_key" ]] || die "--no-root-ssh: no other administrator (group sudo) has an SSH key; root would be the only way in"
elif ! has_key root && [[ -z "$sudo_with_key" ]]; then
  NO_ADMIN_KEY=1
  if root_password_now; then
    ROOT_PASSWORD=1
    ROOT_LOGIN="yes"
  fi
fi
sed -e "s|__ROOT_LOGIN__|$ROOT_LOGIN|" -e "s|__PASSWORD__|$SSH_PASSWORD|" "$HERE/files/sshd-wspanel.conf.tmpl" > /etc/ssh/sshd_config.d/50-wspanel.conf
if ((ROOT_PASSWORD)); then
  printf '\n# No administrator has an SSH key yet: root keeps its password (add a key\n# to /root/.ssh/authorized_keys and run the installer again).\nMatch User root\n\tPasswordAuthentication yes\n' >> /etc/ssh/sshd_config.d/50-wspanel.conf
fi
if [[ "$SSH_PORT" != 22 ]]; then
  echo "Port $SSH_PORT" > /etc/ssh/sshd_config.d/40-wspanel-port.conf
fi
install -m 0644 "$HERE/files/profile-wspanel.sh" /etc/profile.d/wspanel.sh
# Same PATH for non-login SSH commands, via pam_env (idempotent block).
sed -i '/^# >>> WSPanel/,/^# <<< WSPanel/d' /etc/security/pam_env.conf
cat "$HERE/files/pam_env-wspanel.conf" >> /etc/security/pam_env.conf
sed -e "s|__SSH_PORT__|$SSH_PORT|" "$HERE/files/fail2ban-wspanel.conf.tmpl" > /etc/fail2ban/jail.d/wspanel.conf
sshd -t || die "sshd config invalid"
systemctl reload ssh 2>/dev/null || systemctl restart ssh
systemctl enable --now fail2ban
systemctl restart fail2ban

# ---------------------------------------------------------------- firewall
log "Firewall (UFW)"
ufw default deny incoming >/dev/null
ufw default allow outgoing >/dev/null
ufw allow "$SSH_PORT/tcp" comment ssh >/dev/null
ufw allow 80/tcp comment http >/dev/null
ufw allow 443/tcp comment https >/dev/null
# HTTP/3 is off (see the edge's Caddyfile): its port closed again.
ufw --force delete allow 443/udp >/dev/null 2>&1 || true
if [[ $PANEL_PORT -ne 443 ]]; then
  ufw allow "$PANEL_PORT/tcp" comment panel >/dev/null
  ufw allow "$PANEL_PORT/udp" comment panel-http3 >/dev/null
fi
if [[ $TAKEOVER_STATUS == pending ]]; then
  # The copied sites can be checked here before the switch (https://domain:port).
  ufw allow "$TAKEOVER_HTTPS/tcp" comment takeover >/dev/null
  for p in "${TAKEOVER_KEEP_PORTS[@]}"; do
    ufw allow "$p/tcp" comment kept >/dev/null
  done
fi
if [[ "$DNS_SERVER" == powerdns ]]; then
  ufw allow 53/udp comment dns >/dev/null
  ufw allow 53/tcp comment dns >/dev/null
fi
ufw --force enable >/dev/null

# ---------------------------------------------------------------- start
log "Starting services"
systemctl daemon-reload
# refresh_unit starts a stopped unit. A running one is reloaded (FPM and the
# Caddy tiers re-read their configuration and keep serving), and restarted
# only when its program or its unit file changed since it started: a restart
# of FPM or of the edge drops every site's requests in flight, and an
# upgrade used to do that each time.
refresh_unit() {
  local unit=$1 pid exe started f changed=0
  if ! systemctl is-active --quiet "$unit"; then
    systemctl restart "$unit"
    return
  fi
  # PHP-FPM's reload executes its binary again (a PHP update included) and
  # re-reads every pool, keeping the listening sockets; its drop-in only sets
  # memory protection, which daemon-reload applies to the running service.
  if [[ $unit == php*-fpm.service ]]; then
    systemctl reload "$unit"
    return
  fi
  pid="$(systemctl show -p MainPID --value "$unit")"
  exe="$(readlink "/proc/$pid/exe" 2>/dev/null || true)"
  [[ $exe == *" (deleted)" ]] && changed=1
  started="$(date -d "$(systemctl show -p ActiveEnterTimestamp --value "$unit")" +%s 2>/dev/null || echo 0)"
  for f in $(systemctl show -p FragmentPath -p DropInPaths --value "$unit"); do
    [[ -f $f && $(stat -c %Y "$f") -ge $started ]] && changed=1
  done
  if ((changed)); then
    systemctl restart "$unit"
  else
    systemctl reload "$unit"
  fi
}
for v in "${PHP_LIST[@]}"; do
  "php-fpm$v" -t
  systemctl enable "php$v-fpm"
  refresh_unit "php$v-fpm.service"
done
# No shared Valkey: every site gets its own (Další → Valkey), with its own
# port, password and memory. The package stays for the binaries only.
systemctl disable --now valkey-server >/dev/null 2>&1 || true
systemctl mask valkey-server >/dev/null 2>&1 || true
frankenphp validate --config /etc/panel-web/Caddyfile --adapter caddyfile
frankenphp validate --config /etc/panel-proxy/Caddyfile --adapter caddyfile
# The static file server first: the agent's start (below) hands it the
# sites' files once it may read them, and the web tier reaches it from the
# start. Its unit tests the configuration (as panel-static: a test as root
# would leave root's temp dirs in its runtime dir) before it starts or reloads.
systemctl enable panel-static panel-web panel-proxy panel-agent
refresh_unit panel-static.service
refresh_unit panel-web.service
refresh_unit panel-proxy.service
systemctl restart panel-agent
if [[ -f /etc/systemd/system/panel-scheduler.service ]]; then
  systemctl enable panel-scheduler
  systemctl restart panel-scheduler
fi
# Long panel operations (a staging copy, moving a site) run here, not in a
# request; a restart lets the running one finish first (queue:work stops
# between jobs on SIGTERM, up to its timeout).
if [[ -f /etc/systemd/system/panel-queue.service ]]; then
  systemctl daemon-reload
  systemctl enable panel-queue
  systemctl restart panel-queue
fi
# The webmail calls the panel over the edge; with its own CA (local certs,
# an IP address) it trusts that root. The CA exists once the proxy ran,
# which on a first install is after mail-hosting.sh.
if [[ -d /etc/roundcube ]]; then
  for _ in $(seq 1 20); do
    [[ -s /var/lib/panel-proxy/caddy/pki/authorities/local/root.crt ]] && break
    sleep 0.5
  done
  if [[ -s /var/lib/panel-proxy/caddy/pki/authorities/local/root.crt ]]; then
    install -m 0644 /var/lib/panel-proxy/caddy/pki/authorities/local/root.crt /etc/roundcube/wspanel-edge-root-ca.crt
  fi
fi

# The choices of this run, for the next upgrade ("./install" offers to keep
# them). Left out: paths of this bundle (the next one has its own) and what
# the panel manages from then on (who may open it: replaying the list from
# the install would undo a change made in Firewall → Přístup k panelu, and
# the public addresses, set on Server → Systém).
install -d -m 0755 /etc/wspanel
saved=()
for arg in "$@"; do
  case "$arg" in --agent-bin=*|--panel-source=*|--panel-allow=*|--public-ipv4=*|--public-ipv6=*) ;; *) saved+=("$arg") ;; esac
done
((TAKEOVER_PANEL_PORT)) && saved+=("--panel-port=$PANEL_PORT")
printf '%s\n' "${saved[@]}" > /etc/wspanel/install.flags
chmod 0600 /etc/wspanel/install.flags

log "Done. Panel: $PANEL_URL"
if [[ $TAKEOVER_STATUS == pending ]]; then
  printf '\n\033[1;33mTakeover:\033[0m %s still serves the sites on ports 80 and 443.\n' "${TAKEOVER_SERVICES[*]}"
  printf '     In the panel: Server → Přenos webů → Tento server copies them (check each at https://<domain>:%s),\n' "$TAKEOVER_HTTPS"
  printf '     then Převzít provoz switches over; Vrátit zpět brings %s back.\n' "${TAKEOVER_SERVICES[*]}"
fi
if ((ROOT_PASSWORD)); then
  printf '\n\033[1;33mSSH:\033[0m no administrator has an SSH key, so root still logs in with its password.\n'
  printf '     Safer: put your public key into /root/.ssh/authorized_keys (or install --ssh-key="ssh-ed25519 …")\n'
  printf '     and run the installer again: then SSH takes keys only.\n'
elif ((NO_ADMIN_KEY)); then
  printf '\n\033[1;31mSSH:\033[0m no administrator has an SSH key WSPanel could find, and root had no password login before:\n'
  printf '     nothing was relaxed. Make sure you can still log in (a key in a place sshd reads, or the provider'"'"'s console);\n'
  printf '     a password for administrators only by choice: install --ssh-password=yes.\n'
fi
# What to set at the registrar or DNS provider, checked in public DNS now.
(cd /srv/panel/current && runuser -u panel -- php artisan panel:dns-records 2>/dev/null) || true
if [[ -n "$PANEL_SOURCE" && -z "${WSPANEL_ADMIN_BY_INSTALLER:-}" ]] && [[ "$(runuser -u panel -- php /srv/panel/current/artisan tinker --execute 'echo App\Models\User::count();' 2>/dev/null | tail -1)" == 0 ]]; then
  log "Create the admin account: cd /srv/panel/current && runuser -u panel -- php artisan wire:user"
fi
exit 0

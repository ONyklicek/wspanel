#!/usr/bin/env bash
# WSPanel mail hosting: mailboxes (IMAP/POP3, Sieve), inbound mail for the
# panel's mail domains, submission for mail clients, spam filtering.
# Run by install.sh --mail-hosting=yes, or later by the agent (mail.install,
# Server → Moduly). Idempotent.
#
#   mail-hosting.sh <mail host name> [php version for the webmail pool]
#
# Postfix keeps sending the sites' mail as before (OpenDKIM signs it); it now
# also accepts mail for the domains in /etc/postfix/wspanel_vdomains and hands
# it to Dovecot over LMTP. Mailboxes live in /etc/dovecot/wspanel/users (the
# agent writes it; passwords arrive hashed from the panel).
set -euo pipefail
# The agent runs this with umask 077: configs the daemons read as their own
# users (Valkey as _rspamd, Roundcube…) would be root-only. Secrets get their
# modes explicitly below.
umask 022

# mail-hosting.sh --remove <mail host name>: takes mail hosting away again
# (the agent first checks that no mail domain is left). Postfix goes back to
# sending the sites' mail only; the system's PHP stays.
if [[ "${1:-}" == --remove ]]; then
  MAIL_HOST=${2:?usage: mail-hosting.sh --remove <mail host name>}
  export DEBIAN_FRONTEND=noninteractive
  rm -f /etc/wspanel/mail/hosting
  systemctl disable --now dovecot rspamd rspamd-valkey postsrsd roundcube-gc.timer roundcube-cleandb.timer >/dev/null 2>&1 || true
  # Postfix: what hosting added goes, the rest is the sites' sending again.
  postconf -X virtual_mailbox_domains virtual_mailbox_maps virtual_alias_maps virtual_transport \
    smtpd_sasl_exceptions_networks smtpd_discard_ehlo_keyword_address_maps smtpd_helo_required disable_vrfy_command \
    smtpd_tls_cert_file smtpd_tls_key_file smtpd_tls_mandatory_protocols smtpd_tls_protocols \
    sender_canonical_maps sender_canonical_classes recipient_canonical_maps recipient_canonical_classes transport_maps \
    sender_dependent_default_transport_maps
  for s in submission/inet smtps/inet wspanel-dmarc/unix wspanel-relay/unix wspanel-relays/unix; do
    postconf -M "$s" >/dev/null 2>&1 && postconf -MX "$s"
  done
  /usr/lib/wspanel/postfix-base.sh "$MAIL_HOST"
  rm -f /etc/postfix/wspanel_{vdomains,vmailboxes,valiases,mailbox_senders,srs_exclude,transport,loopback_sasl,loopback_ehlo,sender_transport,sender_sasl}{,.db}
  systemctl disable --now wspanel-mailfetch.timer >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/wspanel-mailfetch.{service,timer}
  rm -rf /var/lib/wspanel-mailfetch
  systemctl restart postfix
  sed -i '/^MacroList[[:space:]]*daemon_name|ORIGINATING$/d' /etc/opendkim.conf
  systemctl restart opendkim
  # Webmail.
  rm -f /etc/php/*/fpm/pool.d/webmail.conf /etc/panel-web/webmail.caddy /etc/tmpfiles.d/wspanel-webmail.conf
  for unit in $(systemctl list-units --type=service --all --plain --no-legend 'php*-fpm.service' | awk '{print $1}'); do
    systemctl reload "$unit" 2>/dev/null || true
  done
  systemctl reload panel-web 2>/dev/null || true
  rm -rf /etc/systemd/system/roundcube-gc.service.d /etc/systemd/system/roundcube-cleandb.service.d /etc/systemd/system/rspamd-valkey.service
  systemctl daemon-reload
  # Firewall, fail2ban.
  if command -v ufw >/dev/null; then
    for p in 25 465 587 993 995 4190; do ufw delete allow "$p/tcp" >/dev/null 2>&1 || true; done
  fi
  rm -f /etc/fail2ban/jail.d/wspanel-mail.conf
  systemctl reload fail2ban 2>/dev/null || true
  # Antivirus for incoming mail has nothing to scan any more.
  [[ -x /usr/lib/wspanel/clamav.sh ]] && dpkg-query -W -f='${Status}' clamav-daemon 2>/dev/null | grep -q 'ok installed' \
    && /usr/lib/wspanel/clamav.sh disable >/dev/null 2>&1 || true
  apt-get purge -y -q -o DPkg::Lock::Timeout=900 \
    dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved rspamd postsrsd \
    roundcube-core roundcube-sqlite3 roundcube-plugins >/dev/null
  # The purge leaves the preseeded templates without their questions: a
  # later install could not preseed Roundcube again.
  /usr/share/debconf/fix_db.pl >/dev/null 2>&1 || true
  rm -rf /etc/dovecot /etc/rspamd /etc/roundcube /var/lib/rspamd /var/lib/wspanel-webmail /var/lib/roundcube \
    /usr/share/roundcube /var/mail/vmail /etc/wspanel/mail/rspamd-controller.pw
  userdel webmail >/dev/null 2>&1 || true
  userdel vmail >/dev/null 2>&1 || true
  echo "mail hosting removed"
  exit 0
fi

MAIL_HOST=${1:?mail host name}
MAIL_HOST=${MAIL_HOST,,} # host names are case-insensitive
PHP=${2:-8.4}
[[ "$PHP" =~ ^[0-9]\.[0-9]$ ]] || { echo "invalid PHP version" >&2; exit 2; }
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FILES="$HERE/files"; [[ -d "$FILES/webmail" ]] || FILES=/usr/lib/wspanel/files
[[ "$MAIL_HOST" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || { echo "invalid mail host name" >&2; exit 2; }
export DEBIAN_FRONTEND=noninteractive

# Roundcube from Debian (security updates with the system), without its
# web server and database helpers: WSPanel serves it and keeps its SQLite.
# A server whose mail hosting was taken away before (templates left without
# questions) is repaired first, or the preseeding below is refused.
/usr/share/debconf/fix_db.pl >/dev/null 2>&1 || true
echo "roundcube-core roundcube/dbconfig-install boolean false" | debconf-set-selections
echo "roundcube-core roundcube/reconfigure-webserver multiselect" | debconf-set-selections
apt-get install -y -q --no-install-recommends \
  dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved rspamd postsrsd \
  roundcube-core roundcube-sqlite3 roundcube-plugins "php$PHP-fpm" "php$PHP-sqlite3" "php$PHP-intl" "php$PHP-mbstring" "php$PHP-xml" "php$PHP-curl" "php$PHP-zip" "php$PHP-gd" sqlite3 >/dev/null

# ---------------------------------------------------------------- mailbox store
getent passwd vmail >/dev/null || useradd --system --home-dir /var/mail/vmail --shell /usr/sbin/nologin vmail
install -d -o vmail -g vmail -m 0750 /var/mail/vmail
install -d -o root -g dovecot -m 0750 /etc/dovecot/wspanel
for f in users blocked; do
  [[ -f /etc/dovecot/wspanel/$f ]] || install -o root -g dovecot -m 0640 /dev/null /etc/dovecot/wspanel/$f
done

# Each mail domain's delivery script (the agent writes it: sender lists, spam
# into Junk); compiled where the delivery process (vmail) may write.
install -d -o vmail -g vmail -m 0755 /var/mail/vmail/.wspanel-domains
rm -f /etc/dovecot/wspanel/spam.sieve /etc/dovecot/wspanel/spam.svbin

# Moving a message into Junk teaches Rspamd spam, moving it out teaches ham
# (IMAPSieve, so it works from any mail client and from the webmail).
install -d -m 0755 /etc/dovecot/wspanel/pipe
cat >/etc/dovecot/wspanel/pipe/wspanel-learn <<'LEARN'
#!/bin/sh
# Managed by WSPanel. $1: spam|ham, the message on stdin. The controller's
# password is read from a header file, never from the command line.
case "$1" in spam|ham) ;; *) exit 1 ;; esac
exec /usr/bin/curl -fsS -m 30 -H @/var/mail/vmail/.wspanel-learn/rspamd.header \
  --data-binary @- "http://127.0.0.1:11334/learn$1" >/dev/null 2>&1
LEARN
chmod 0755 /etc/dovecot/wspanel/pipe/wspanel-learn
# The scripts compile where the imap process (vmail) may write the binaries.
LEARN=/var/mail/vmail/.wspanel-learn
install -d -o vmail -g vmail -m 0750 "$LEARN"
rm -f /etc/dovecot/wspanel/learn-spam.sieve /etc/dovecot/wspanel/learn-ham.sieve
cat >"$LEARN/learn-spam.sieve" <<'SIEVE'
require ["vnd.dovecot.pipe", "copy", "imapsieve"];
pipe :copy "wspanel-learn" ["spam"];
SIEVE
cat >"$LEARN/learn-ham.sieve" <<'SIEVE'
require ["vnd.dovecot.pipe", "copy", "imapsieve", "environment", "variables"];
if environment :matches "imap.mailbox" "*" {
  set "mailbox" "${1}";
}
if string "${mailbox}" "Trash" {
  stop;
}
pipe :copy "wspanel-learn" ["ham"];
SIEVE
# Modes set explicitly: a file left by a run under umask 077 keeps its mode.
chown root:vmail "$LEARN"/learn-spam.sieve "$LEARN"/learn-ham.sieve
chmod 0640 "$LEARN"/learn-spam.sieve "$LEARN"/learn-ham.sieve

# ---------------------------------------------------------------- TLS
# The agent keeps these in step with the edge's certificate for the mail host
# (mail.certs); until it has one, a self-signed pair.
install -d -m 0750 -o root -g root /etc/wspanel/mail
if [[ ! -f /etc/wspanel/mail/cert.pem ]]; then
  openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=$MAIL_HOST" \
    -keyout /etc/wspanel/mail/key.pem -out /etc/wspanel/mail/cert.pem 2>/dev/null
  chmod 0600 /etc/wspanel/mail/key.pem
fi

# ---------------------------------------------------------------- Dovecot 2.4
[[ -f /etc/dovecot/dovecot.conf.debian ]] || cp -a /etc/dovecot/dovecot.conf /etc/dovecot/dovecot.conf.debian
cat >/etc/dovecot/dovecot.conf <<'CONF'
# Managed by WSPanel (mail-hosting.sh). The original is dovecot.conf.debian.
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
protocols = imap pop3 lmtp sieve

mail_driver = maildir
mail_home = /var/mail/vmail/%{user | domain}/%{user | username}
mail_path = ~/Maildir
mail_uid = vmail
mail_gid = vmail

namespace inbox {
  inbox = yes
  mailbox Drafts {
    special_use = \Drafts
    auto = subscribe
  }
  mailbox Sent {
    special_use = \Sent
    auto = subscribe
  }
  mailbox Trash {
    special_use = \Trash
    auto = subscribe
  }
  mailbox Junk {
    special_use = \Junk
    auto = subscribe
    sieve_script learn_spam {
      type = before
      cause = copy
      path = /var/mail/vmail/.wspanel-learn/learn-spam.sieve
    }
  }
}
imapsieve_from Junk {
  sieve_script learn_ham {
    type = before
    cause = copy
    path = /var/mail/vmail/.wspanel-learn/learn-ham.sieve
  }
}

# Mailboxes: address:{SHA512-CRYPT}hash::::::<extra fields> (written by the agent).
auth_mechanisms = plain login
auth_allow_cleartext = no
# Blocked mailboxes (written by the agent): no login of any kind, the
# webmail's master login included. Mail still arrives.
passdb blocked {
  driver = passwd-file
  passwd_file_path = /etc/dovecot/wspanel/blocked
  deny = yes
}
# The webmail's master user: acts for a mailbox the panel signed in (SASL
# authorization id), from the loopback only.
passdb master {
  driver = passwd-file
  passwd_file_path = /etc/dovecot/wspanel/master-users
  master = yes
  # The mailbox it acts for must exist and pass the passdbs (blocked = denied).
  result_success = continue
}
passdb wspanel {
  driver = passwd-file
  passwd_file_path = /etc/dovecot/wspanel/users
}
userdb wspanel {
  driver = passwd-file
  passwd_file_path = /etc/dovecot/wspanel/users
}

# Per mailbox: userdb_quota/user/quota_storage_size=<N>M.
mail_plugins {
  quota = yes
}
quota user {
  storage_size = 1G
}
protocol imap {
  mail_plugins {
    imap_quota = yes
    imap_sieve = yes
  }
}
sieve_plugins {
  sieve_imapsieve = yes
  sieve_extprograms = yes
}
sieve_global_extensions {
  vnd.dovecot.pipe = yes
}
sieve_pipe_bin_dir = /etc/dovecot/wspanel/pipe

# Sieve: the domain's script first (sender lists, spam to Junk), then the
# mailbox's own filters, then the autoreply.
protocol lmtp {
  mail_plugins {
    sieve = yes
  }
  auth_username_format = %{user | lower}
}
sieve_script domain {
  type = before
  path = /var/mail/vmail/.wspanel-domains/%{user | domain}.sieve
}
sieve_script personal {
  type = personal
  path = ~/sieve
  active_path = ~/.dovecot.sieve
}
# The autoreply set in the panel, after the mailbox's own filters (webmail).
sieve_script autoreply {
  type = after
  path = ~/wspanel-autoreply.sieve
}

ssl = required
ssl_server_cert_file = /etc/wspanel/mail/cert.pem
ssl_server_key_file = /etc/wspanel/mail/key.pem
ssl_min_protocol = TLSv1.2

service imap-login {
  inet_listener imap {
    port = 0
  }
}
service pop3-login {
  inet_listener pop3 {
    port = 0
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    user = postfix
    group = postfix
    mode = 0600
  }
  # External mailboxes: getmail (as vmail) delivers what it downloads here.
  unix_listener wspanel-fetch-lmtp { # /run/dovecot/wspanel-fetch-lmtp
    user = vmail
    group = vmail
    mode = 0600
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    user = postfix
    group = postfix
    mode = 0660
  }
}
CONF
doveconf -n >/dev/null

# ---------------------------------------------------------------- Rspamd
install -d /etc/rspamd/local.d
cat >/etc/rspamd/local.d/worker-proxy.inc <<'RSPAMD'
# Managed by WSPanel: milter for Postfix on the loopback only.
bind_socket = "127.0.0.1:11332";
milter = yes;
timeout = 120s;
upstream "local" {
  default = yes;
  self_scan = yes;
}
RSPAMD
cat >/etc/rspamd/local.d/actions.conf <<'RSPAMD'
# Managed by WSPanel.
reject = 15;
add_header = 6;
greylist = null;
# Greylisting when switched on in the panel (agent, mail.json).
.include(try=true; priority=10; duplicate=replace) "$LOCAL_CONFDIR/local.d/wspanel-actions.inc"
RSPAMD
cat >/etc/rspamd/local.d/milter_headers.conf <<'RSPAMD'
# Managed by WSPanel: X-Spam: Yes on spam (Sieve moves it to Junk). Every
# Authentication-Results that arrives with a message is dropped, so the one
# Sieve reads (an allowed sender needs spf=pass) is Rspamd's own.
use = ["x-spam-status", "x-spamd-bar", "authentication-results"];
extended_spam_headers = false;
skip_local = false;
routines {
  authentication-results {
    remove = 0;
  }
}
RSPAMD
rm -f /etc/rspamd/local.d/settings.conf
# The controller (learning, statistics) is password-only, from every address:
# Debian trusts the loopback by default, which would hand it to every site user.
install -d /etc/rspamd/override.d
# Versions before 1.33 passed these two passwords as arguments: replaced once.
if [[ ! -e /etc/wspanel/mail/passwords-renewed ]]; then
  rm -f /etc/wspanel/mail/rspamd-controller.pw /etc/wspanel/mail/webmail-master.pw
  touch /etc/wspanel/mail/passwords-renewed
fi
if [[ ! -s /etc/wspanel/mail/rspamd-controller.pw ]]; then
  ( umask 077; head -c 32 /dev/urandom | base64 | tr -d '/+=\n' > /etc/wspanel/mail/rspamd-controller.pw )
fi
# On standard input, never as an argument: every user of the server sees those.
# (rspamadm pw takes it as an argument or from a terminal only, its Lua does.)
RSPAMD_HASH="$({ cat /etc/wspanel/mail/rspamd-controller.pw; echo; } \
  | rspamadm lua <(echo 'io.write(require("rspamd_cryptobox").pbkdf(io.read("*l")), "\n")') | tail -1)"
[[ "$RSPAMD_HASH" == \$* ]] || { echo "rspamadm made no hash of the controller's password" >&2; exit 1; }
cat >/etc/rspamd/override.d/worker-controller.inc <<RSPAMD
# Managed by WSPanel.
count = 1;
bind_socket = "127.0.0.1:11334";
password = "$RSPAMD_HASH";
enable_password = "$RSPAMD_HASH";
secure_ip = [];
static_dir = "\${WWWDIR}";
RSPAMD
chown root:_rspamd /etc/rspamd/override.d/worker-controller.inc && chmod 0640 /etc/rspamd/override.d/worker-controller.inc
# Spam learning from Dovecot (runs as vmail) reads it as a header.
rm -f /etc/dovecot/wspanel/rspamd-learn.header
install -o root -g vmail -m 0640 /dev/null /var/mail/vmail/.wspanel-learn/rspamd.header
printf 'Password: %s\n' "$(cat /etc/wspanel/mail/rspamd-controller.pw)" > /var/mail/vmail/.wspanel-learn/rspamd.header
chmod 0644 /etc/rspamd/local.d/*
rspamadm configtest >/dev/null
# configtest (as root) may leave compiled caches Rspamd itself must open.
chown -R _rspamd:_rspamd /var/lib/rspamd

# Rspamd keeps its statistics (Bayes, learned spam/ham), reply tracking and
# rate limits in a key-value server: its own instance on a socket only Rspamd
# can open. Valkey, or Redis on a server that has only Redis (install.sh
# --kv=redis); what it runs on stays (the agent moves it when one of them is
# taken away, /etc/wspanel/mail/rspamd-kv).
real_redis() { [[ -x /usr/bin/redis-server ]] && [[ "$(readlink -f /usr/bin/redis-server)" != *valkey* ]]; }
KV_FOR_MAIL=$(cat /etc/wspanel/mail/rspamd-kv 2>/dev/null || true)
case "$KV_FOR_MAIL" in
  redis) real_redis || KV_FOR_MAIL="" ;;
  valkey) [[ -x /usr/bin/valkey-server ]] || KV_FOR_MAIL="" ;;
  *) KV_FOR_MAIL="" ;;
esac
if [[ -z $KV_FOR_MAIL ]]; then
  if [[ -x /usr/bin/valkey-server ]]; then KV_FOR_MAIL=valkey
  elif real_redis; then KV_FOR_MAIL=redis
  else
    apt-get install -y -q --no-install-recommends valkey-server valkey-tools >/dev/null
    systemctl disable --now valkey-server >/dev/null 2>&1 || true
    systemctl mask valkey-server >/dev/null 2>&1 || true
    KV_FOR_MAIL=valkey
  fi
fi
echo "$KV_FOR_MAIL" > /etc/wspanel/mail/rspamd-kv
KV_BIN=/usr/bin/valkey-server
[[ $KV_FOR_MAIL == redis ]] && KV_BIN=/usr/bin/redis-server
install -d -o _rspamd -g _rspamd -m 0700 /var/lib/rspamd/valkey
cat >/etc/rspamd/valkey.conf <<'VALKEY'
# Managed by WSPanel (mail-hosting.sh): Rspamd's own Valkey, no TCP.
port 0
unixsocket /run/rspamd-valkey/valkey.sock
unixsocketperm 700
dir /var/lib/rspamd/valkey
maxmemory 256mb
maxmemory-policy volatile-ttl
save 900 1
appendonly no
VALKEY
chown root:_rspamd /etc/rspamd/valkey.conf && chmod 0640 /etc/rspamd/valkey.conf
cat >/etc/systemd/system/rspamd-valkey.service <<UNIT
# Managed by WSPanel (mail-hosting.sh).
[Unit]
Description=Valkey for Rspamd (WSPanel)
Before=rspamd.service
[Service]
User=_rspamd
Group=_rspamd
RuntimeDirectory=rspamd-valkey
RuntimeDirectoryMode=0700
ExecStart=$KV_BIN /etc/rspamd/valkey.conf --supervised systemd
Type=notify
NoNewPrivileges=yes
ProtectSystem=strict
ReadWritePaths=/var/lib/rspamd/valkey
PrivateTmp=yes
[Install]
WantedBy=multi-user.target rspamd.service
UNIT
chmod 0644 /etc/systemd/system/rspamd-valkey.service
systemctl daemon-reload
systemctl enable --now rspamd-valkey >/dev/null 2>&1
cat >/etc/rspamd/local.d/redis.conf <<'RSPAMD'
# Managed by WSPanel.
servers = "/run/rspamd-valkey/valkey.sock";
RSPAMD
cat >/etc/rspamd/local.d/classifier-bayes.conf <<'RSPAMD'
# Managed by WSPanel: learn from what users move into and out of Junk.
backend = "redis";
autolearn = true;
RSPAMD

# Signing stays with OpenDKIM (it already holds the sites' keys).
cat >/etc/rspamd/local.d/dkim_signing.conf <<'RSPAMD'
enabled = false;
RSPAMD
chmod 0644 /etc/rspamd/local.d/*

# ---------------------------------------------------------------- Postfix
for f in wspanel_vdomains wspanel_vmailboxes wspanel_valiases wspanel_mailbox_senders; do
  [[ -f /etc/postfix/$f ]] || install -m 0644 /dev/null /etc/postfix/$f
  postmap /etc/postfix/$f
done
postconf -e \
  "inet_interfaces=all" \
  "myhostname=$MAIL_HOST" \
  "virtual_mailbox_domains=hash:/etc/postfix/wspanel_vdomains" \
  "virtual_mailbox_maps=hash:/etc/postfix/wspanel_vmailboxes" \
  "virtual_alias_maps=hash:/etc/postfix/wspanel_valiases" \
  "virtual_transport=lmtp:unix:private/dovecot-lmtp" \
  "smtpd_relay_restrictions=check_client_access cidr:/etc/postfix/wspanel_loopback_sasl, reject_unauth_destination" \
  "smtpd_recipient_restrictions=check_client_access cidr:/etc/postfix/wspanel_loopback_sasl, reject_non_fqdn_recipient, reject_unknown_recipient_domain, reject_unauth_destination" \
  "smtpd_sasl_exceptions_networks=!127.0.0.0/8, ![::1]/128, 0.0.0.0/0, [::]/0" \
  "smtpd_discard_ehlo_keyword_address_maps=cidr:/etc/postfix/wspanel_loopback_ehlo" \
  "smtpd_helo_required=yes" \
  "disable_vrfy_command=yes" \
  "smtpd_tls_security_level=may" \
  "smtpd_tls_cert_file=/etc/wspanel/mail/cert.pem" \
  "smtpd_tls_key_file=/etc/wspanel/mail/key.pem" \
  "smtpd_tls_mandatory_protocols=>=TLSv1.2" \
  "smtpd_tls_protocols=>=TLSv1.2" \
  "message_size_limit=52428800" \
  "smtpd_milters=inet:127.0.0.1:11332, inet:127.0.0.1:8891" \
  "non_smtpd_milters=inet:127.0.0.1:8891" \
  "milter_default_action=accept"

# SRS (PostSRSd): mail forwarded to another server (a mailbox's forwarding,
# an alias) leaves with the sender rewritten to SRS0=…@$MAIL_HOST, so it
# passes SPF there; bounces to that address are turned back to the original
# sender. Senders of this server's own domains are never rewritten: the agent
# keeps them in wspanel_srs_exclude (a regexp map of addresses to themselves),
# which Postfix asks first.
# The secret is the package's (/etc/postsrsd.secret, made on install).
sed -i -E \
  -e "s/^#?SRS_DOMAIN=.*/SRS_DOMAIN=$MAIL_HOST/" \
  -e "s/^#?SRS_LISTEN_ADDR=.*/SRS_LISTEN_ADDR=127.0.0.1/" \
  /etc/default/postsrsd
grep -q '^SRS_DOMAIN=' /etc/default/postsrsd || echo "SRS_DOMAIN=$MAIL_HOST" >> /etc/default/postsrsd
[[ -f /etc/postfix/wspanel_srs_exclude ]] || install -m 0644 /dev/null /etc/postfix/wspanel_srs_exclude
systemctl enable postsrsd >/dev/null 2>&1
systemctl restart postsrsd
postconf -e \
  "sender_canonical_maps=regexp:/etc/postfix/wspanel_srs_exclude, tcp:127.0.0.1:10001" \
  "sender_canonical_classes=envelope_sender" \
  "recipient_canonical_maps=tcp:127.0.0.1:10002" \
  "recipient_canonical_classes=envelope_recipient, header_recipient"

# Port 25 is public now, but the sites' SMTP logins (sasldb) stay a loopback
# thing: AUTH is not offered outside, and even a login that succeeds from
# outside relays nothing (only loopback clients get permit_sasl_authenticated).
# Mailboxes send through 587/465 below. Sites keep talking plain SMTP on the
# loopback: STARTTLS is not offered there (the certificate is for the mail host,
# not 127.0.0.1, and a verifying client would refuse it).
cat >/etc/postfix/wspanel_loopback_sasl <<'CIDR'
# Managed by WSPanel.
127.0.0.0/8 permit_sasl_authenticated
[::1]/128 permit_sasl_authenticated
CIDR
cat >/etc/postfix/wspanel_loopback_ehlo <<'CIDR'
# Managed by WSPanel.
127.0.0.0/8 starttls
[::1]/128 starttls
CIDR

# DMARC aggregate reports (dmarc-reports@<mail domain>, transport map
# written by the agent): to the panel's spool, read by the panel.
install -d -m 0755 /usr/lib/wspanel
install -m 0755 "$FILES/dmarc-receive" /usr/lib/wspanel/dmarc-receive
[[ -f /etc/postfix/wspanel_transport ]] || install -m 0644 /dev/null /etc/postfix/wspanel_transport
postmap /etc/postfix/wspanel_transport
postconf -e "transport_maps=hash:/etc/postfix/wspanel_transport"
postconf -M -e "wspanel-dmarc/unix=wspanel-dmarc unix - n n - 2 pipe flags=Rq user=panel argv=/usr/lib/wspanel/dmarc-receive"

# Submission (587, STARTTLS) and SMTPS (465) for mailbox users: Dovecot SASL,
# a mailbox may send only as itself (or its aliases).
postconf -M -e "submission/inet=submission inet n - y - - smtpd"
postconf -P -e \
  "submission/inet/syslog_name=postfix/submission" \
  "submission/inet/smtpd_tls_security_level=encrypt" \
  "submission/inet/smtpd_sasl_auth_enable=yes" \
  "submission/inet/milter_macro_daemon_name=ORIGINATING" \
  "submission/inet/smtpd_sasl_exceptions_networks=" \
  "submission/inet/smtpd_discard_ehlo_keyword_address_maps=" \
  "submission/inet/smtpd_sasl_type=dovecot" \
  "submission/inet/smtpd_sasl_path=private/auth" \
  "submission/inet/smtpd_client_restrictions=permit_sasl_authenticated,reject" \
  "submission/inet/smtpd_relay_restrictions=permit_sasl_authenticated,reject" \
  "submission/inet/smtpd_recipient_restrictions=permit_sasl_authenticated,reject" \
  "submission/inet/smtpd_sender_login_maps=hash:/etc/postfix/wspanel_mailbox_senders" \
  "submission/inet/smtpd_sender_restrictions=reject_sender_login_mismatch,check_sender_access,hash:/etc/postfix/wspanel_sender_transport"
postconf -M -e "smtps/inet=smtps inet n - y - - smtpd"
postconf -P -e \
  "smtps/inet/syslog_name=postfix/smtps" \
  "smtps/inet/smtpd_tls_wrappermode=yes" \
  "smtps/inet/smtpd_sasl_auth_enable=yes" \
  "smtps/inet/milter_macro_daemon_name=ORIGINATING" \
  "smtps/inet/smtpd_sasl_exceptions_networks=" \
  "smtps/inet/smtpd_discard_ehlo_keyword_address_maps=" \
  "smtps/inet/smtpd_sasl_type=dovecot" \
  "smtps/inet/smtpd_sasl_path=private/auth" \
  "smtps/inet/smtpd_client_restrictions=permit_sasl_authenticated,reject" \
  "smtps/inet/smtpd_relay_restrictions=permit_sasl_authenticated,reject" \
  "smtps/inet/smtpd_recipient_restrictions=permit_sasl_authenticated,reject" \
  "smtps/inet/smtpd_sender_login_maps=hash:/etc/postfix/wspanel_mailbox_senders" \
  "smtps/inet/smtpd_sender_restrictions=reject_sender_login_mismatch,check_sender_access,hash:/etc/postfix/wspanel_sender_transport"

# External mailboxes (agent: mailfetch.go): a mailbox may send through its
# provider's SMTP with its own login. The agent writes which mailbox goes
# where and the logins (root only). The route is taken only by mail the
# mailbox sent after logging in on 587/465 (an access map read after
# reject_sender_login_mismatch, answering FILTER), never by mail that just
# carries its address (forwarded, or forged from outside). The provider's
# certificate is verified: the password is never sent to anyone else.
for f in wspanel_sender_transport wspanel_sender_sasl; do
  [[ -f /etc/postfix/$f ]] || install -m 0600 /dev/null /etc/postfix/$f
  postmap /etc/postfix/$f
done
chmod 0644 /etc/postfix/wspanel_sender_transport /etc/postfix/wspanel_sender_transport.db
postconf -X sender_dependent_default_transport_maps
for t in wspanel-relay wspanel-relays; do
  postconf -M -e "$t/unix=$t unix - - n - - smtp"
  postconf -P -e \
    "$t/unix/syslog_name=postfix/$t" \
    "$t/unix/smtp_tls_security_level=secure" \
    "$t/unix/smtp_tls_CApath=/etc/ssl/certs" \
    "$t/unix/smtp_host_lookup=dns,native" \
    "$t/unix/smtp_sasl_auth_enable=yes" \
    "$t/unix/smtp_sasl_password_maps=hash:/etc/postfix/wspanel_sender_sasl" \
    "$t/unix/smtp_sender_dependent_authentication=yes" \
    "$t/unix/smtp_sasl_security_options=noanonymous" \
    "$t/unix/smtp_sasl_tls_security_options=noanonymous"
done
postconf -P -e "wspanel-relays/unix/smtp_tls_wrappermode=yes"

# ---------------------------------------------------------------- webmail (Roundcube)
# One install for every mail domain: the edge serves webmail.<domain> (agent,
# per domain) and the plugin signs in "name" as name@<domain>.
getent passwd webmail >/dev/null || useradd --system --user-group --no-create-home --home-dir /var/lib/wspanel-webmail --shell /usr/sbin/nologin webmail
install -d -o webmail -g webmail -m 0700 /var/lib/wspanel-webmail /var/lib/wspanel-webmail/db /var/lib/wspanel-webmail/temp
echo "d /run/wspanel-webmail 0700 webmail webmail -" > /etc/tmpfiles.d/wspanel-webmail.conf
systemd-tmpfiles --create /etc/tmpfiles.d/wspanel-webmail.conf
if [[ ! -s /etc/wspanel/mail/webmail-master.pw ]]; then
  ( umask 077; head -c 32 /dev/urandom | base64 | tr -d '/+=\n' > /etc/wspanel/mail/webmail-master.pw )
fi
MASTER_PW="$(cat /etc/wspanel/mail/webmail-master.pw)"
# Dovecot's SHA512-CRYPT is crypt(3)'s; openssl reads the password from
# standard input (an argument is visible to every user of the server).
master_hash() { printf '%s\n' "$MASTER_PW" | openssl passwd -6 "$@" -stdin; }
old_hash="$(cut -d: -f2 /etc/dovecot/wspanel/master-users 2>/dev/null || true)"
old_salt="$(sed -nE 's/^\{SHA512-CRYPT\}\$6\$([./0-9A-Za-z]{1,16})\$.*/\1/p' <<<"$old_hash")"
if [[ -z "$old_salt" || "$old_hash" != "{SHA512-CRYPT}$(master_hash -salt "$old_salt")" ]]; then
  install -o root -g dovecot -m 0640 /dev/null /etc/dovecot/wspanel/master-users
  printf 'webmail:{SHA512-CRYPT}%s::::::allow_real_nets=127.0.0.1/32,::1/128\n' "$(master_hash)" > /etc/dovecot/wspanel/master-users
fi
# The key the webmail's password driver proves itself to the panel with: in
# the Roundcube config (webmail) and beside the panel's .env (its PHP sees
# only /srv/panel).
API_KEY_FILE=/etc/wspanel/mail/webmail-api.key
[[ -s $API_KEY_FILE ]] || ( umask 077; head -c 32 /dev/urandom | base64 | tr -d '/+=\n' > $API_KEY_FILE )
# As the panel user: the directory is that user's, root writes nothing in it.
(cd / && runuser -u panel -- bash -c 'umask 077; mkdir -p /srv/panel/shared
  cat > /srv/panel/shared/.webmail-api.key.new && mv -fT /srv/panel/shared/.webmail-api.key.new /srv/panel/shared/webmail-api.key') < $API_KEY_FILE
# The edge's internal CA root (public), for a panel without a public
# certificate: the webmail's driver verifies the panel against it.
EDGE_ROOT=/var/lib/panel-proxy/caddy/pki/authorities/local/root.crt
[[ -s $EDGE_ROOT ]] && install -m 0644 $EDGE_ROOT /etc/roundcube/wspanel-edge-root-ca.crt
# Where the webmail reaches the panel. install.sh passes it (on a first
# install the agent's config does not exist yet); later runs (the agent
# installing mail from Moduly) read it from that config.
if [[ -z "${PANEL_DOMAIN:-}" && -f /etc/panel-agent/agent.json ]]; then
  PANEL_DOMAIN=$(sed -nE 's/.*"panel_domain": *"([a-z0-9.-]+)".*/\1/p' /etc/panel-agent/agent.json || true)
fi
if [[ -z "${PANEL_PORT:-}" && -f /etc/panel-agent/agent.json ]]; then
  PANEL_PORT=$(sed -nE 's/.*"panel_port": *([0-9]+).*/\1/p' /etc/panel-agent/agent.json || true)
fi
[[ -z "${PANEL_DOMAIN:-}" || "$PANEL_DOMAIN" =~ ^[a-z0-9.-]+$ ]] || PANEL_DOMAIN=""
[[ -z "${PANEL_PORT:-}" || "$PANEL_PORT" =~ ^[0-9]+$ ]] || PANEL_PORT=""
DES_KEY_FILE=/etc/wspanel/mail/webmail-des.key
[[ -s $DES_KEY_FILE ]] || ( umask 077; head -c 18 /dev/urandom | base64 | tr -d '\n' > $DES_KEY_FILE )
[[ -f /etc/roundcube/config.inc.php.debian ]] || cp -a /etc/roundcube/config.inc.php /etc/roundcube/config.inc.php.debian
cat >/etc/roundcube/config.inc.php <<RCCONF
<?php
// Managed by WSPanel (mail-hosting.sh). The original is config.inc.php.debian.
\$config = [];
\$config['db_dsnw'] = 'sqlite:////var/lib/wspanel-webmail/db/roundcube.db?mode=0600';
// Dovecot and Postfix on the loopback (their certificate names the mail host).
\$tls = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
\$config['imap_host'] = 'ssl://127.0.0.1:993';
\$config['imap_conn_options'] = \$tls;
\$config['smtp_host'] = 'ssl://127.0.0.1:465';
\$config['smtp_conn_options'] = \$tls;
\$config['smtp_user'] = '%u';
\$config['smtp_pass'] = '%p';
\$config['managesieve_host'] = 'tls://127.0.0.1:4190';
\$config['managesieve_conn_options'] = \$tls;
\$config['managesieve_vacation'] = 0; // the autoreply is set in the panel
\$config['des_key'] = '$(cat $DES_KEY_FILE)';
\$config['wspanel_master_user'] = 'webmail';
\$config['wspanel_master_password'] = '$MASTER_PW';
\$config['plugins'] = ['wspanel', 'archive', 'zipdownload', 'managesieve', 'markasjunk', 'password'];
// Password change through the panel (driver: plugins/password/drivers/wspanel.php).
\$config['password_driver'] = 'wspanel';
\$config['password_confirm_current'] = true;
\$config['password_minimum_length'] = 10;
\$config['password_force_save'] = false;
\$config['wspanel_panel_host'] = '${PANEL_DOMAIN:-$MAIL_HOST}';
\$config['wspanel_panel_port'] = ${PANEL_PORT:-443};
\$config['wspanel_panel_key'] = '$(cat $API_KEY_FILE)';
\$config['product_name'] = 'Webmail';
\$config['skin'] = 'elastic';
\$config['language'] = 'cs_CZ';
\$config['identities_level'] = 1; // own address only (Postfix enforces it too)
\$config['junk_mbox'] = 'Junk';
\$config['temp_dir'] = '/var/lib/wspanel-webmail/temp/';
\$config['log_driver'] = 'syslog';
\$config['syslog_id'] = 'roundcube';
\$config['enable_installer'] = false;
\$config['use_https'] = true;
\$config['ip_check'] = true;
\$config['session_samesite'] = 'Lax';
\$config['x_frame_options'] = 'sameorigin';
\$config['login_rate_limit'] = 5;
\$config['max_message_size'] = '25M';
\$config['support_url'] = '';
RCCONF
chown root:webmail /etc/roundcube/config.inc.php && chmod 0640 /etc/roundcube/config.inc.php
# The Debian DB helper file is not used (and is www-data's).
install -d -m 0755 /usr/share/roundcube/plugins/wspanel
install -m 0644 "$FILES/webmail/wspanel.php" /usr/share/roundcube/plugins/wspanel/wspanel.php
ln -sfn /usr/share/roundcube/plugins/wspanel /var/lib/roundcube/plugins/wspanel
install -m 0644 "$FILES/webmail/password-driver.php" /usr/share/roundcube/plugins/password/drivers/wspanel.php
if [[ ! -s /var/lib/wspanel-webmail/db/roundcube.db ]]; then
  runuser -u webmail -- sqlite3 /var/lib/wspanel-webmail/db/roundcube.db < /usr/share/roundcube/SQL/sqlite.initial.sql
else
  runuser -u webmail -- php /usr/share/roundcube/bin/updatedb.sh --package=roundcube --dir=/usr/share/roundcube/SQL >/dev/null
fi
chmod 0600 /var/lib/wspanel-webmail/db/roundcube.db
# Debian's cleanup timers (gc: expired sessions, caches, temp files;
# cleandb: records marked as deleted) run as www-data, which cannot read
# this setup: here as webmail, which can. cleandb failed every night with
# "Failed to connect to database" before it had this too. A package upgrade
# or a restored server enabling the timers then still works.
for unit in roundcube-gc roundcube-cleandb; do
  install -d -m 0755 "/etc/systemd/system/$unit.service.d"
  cat >"/etc/systemd/system/$unit.service.d/wspanel.conf" <<'UNIT'
# Managed by WSPanel (mail-hosting.sh): Roundcube runs as webmail here.
[Service]
User=webmail
Group=webmail
ReadWritePaths=
ReadWritePaths=/var/lib/wspanel-webmail
UNIT
done
systemctl daemon-reload
for unit in roundcube-gc roundcube-cleandb; do
  systemctl reset-failed "$unit.service" >/dev/null 2>&1 || true
  [[ -f "/usr/lib/systemd/system/$unit.timer" ]] && systemctl enable --now "$unit.timer" >/dev/null 2>&1 || true
done
sed "s/__PHP__/$PHP/g" "$FILES/webmail/webmail-pool.conf" > "/etc/php/$PHP/fpm/pool.d/webmail.conf"
sed "s/__PHP__/$PHP/g" "$FILES/webmail/webmail.caddy" > /etc/panel-web/webmail.caddy
"php-fpm$PHP" -t 2>/dev/null
systemctl reload "php$PHP-fpm" 2>/dev/null || systemctl restart "php$PHP-fpm"
# A refused configuration must not pass unseen: the web tier would go on with
# the old one, and would not start again after a restart.
if systemctl is-active -q panel-web; then
  systemctl reload panel-web || { rm -f /etc/panel-web/webmail.caddy; echo "the web tier refused the webmail's configuration" >&2; exit 1; }
fi

# OpenDKIM signs what mailbox users send (marked ORIGINATING above).
if ! grep -q '^MacroList' /etc/opendkim.conf; then
  echo 'MacroList               daemon_name|ORIGINATING' >> /etc/opendkim.conf
  systemctl restart opendkim
fi

# ---------------------------------------------------------------- firewall, fail2ban
if command -v ufw >/dev/null; then
  for p in 25 465 587 993 995 4190; do ufw allow "$p/tcp" comment mail >/dev/null; done
fi
cat >/etc/fail2ban/jail.d/wspanel-mail.conf <<'F2B'
# Managed by WSPanel.
[postfix-sasl]
enabled = true
backend = systemd
[dovecot]
enabled = true
backend = systemd
F2B

systemctl enable --now dovecot rspamd >/dev/null 2>&1
systemctl restart dovecot rspamd postfix
systemctl reload fail2ban 2>/dev/null || true
touch /etc/wspanel/mail/hosting
echo "mail hosting ready for $MAIL_HOST"

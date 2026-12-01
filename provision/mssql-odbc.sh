#!/usr/bin/env bash
# Microsoft's ODBC driver for SQL Server (msodbcsql18) and sqlcmd, which the
# PHP drivers sqlsrv / pdo_sqlsrv need, from Microsoft's own repository. The
# panel runs it only after the administrator accepted Microsoft's licence.
# SQL Server itself is not installed: sites connect to a server elsewhere.
#
#   mssql-odbc.sh install
#   mssql-odbc.sh test <host> <port> <user> <database> <encrypt: strict|yes|no> [trust]
#       (password on stdin; prints the server's version)
set -euo pipefail
umask 022

KEY=/etc/apt/keyrings/microsoft-prod.asc
# Microsoft signs its Debian 13 repository with its 2025 key (also its
# "rolling" key); the fingerprint is checked before the key is trusted.
KEY_URL=https://packages.microsoft.com/keys/microsoft-2025.asc
KEY_FPR=AA86F75E427A19DD33346403EE4D7792F748182B
SQLCMD=/opt/mssql-tools18/bin/sqlcmd

install_driver() {
  # A failed install takes the repository away again: a source apt cannot
  # verify would break every apt-get update on the server.
  trap 'if ! dpkg-query -W -f "\${db:Status-Status}" msodbcsql18 2>/dev/null | grep -qx installed; then rm -f /etc/apt/sources.list.d/microsoft-prod.sources /etc/apt/preferences.d/wspanel-microsoft; fi' EXIT
  . /etc/os-release
  local ver=${VERSION_ID:-13}
  if [[ ! -s $KEY ]] || ! gpg --show-keys --with-colons "$KEY" 2>/dev/null | grep -q "^fpr:*$KEY_FPR:"; then
    install -d -m 0755 /etc/apt/keyrings
    curl -fsSL --retry 8 --retry-delay 10 --retry-all-errors -o "$KEY.tmp" "$KEY_URL"
    gpg --show-keys --with-colons "$KEY.tmp" 2>/dev/null | grep -q "^fpr:*$KEY_FPR:" || { rm -f "$KEY.tmp"; echo "the Microsoft key has not the expected fingerprint $KEY_FPR" >&2; exit 1; }
    mv "$KEY.tmp" "$KEY"
  fi
  cat >/etc/apt/sources.list.d/microsoft-prod.sources <<EOF
# Managed by WSPanel (mssql-odbc.sh): msodbcsql18 and mssql-tools18 only.
Types: deb
URIs: https://packages.microsoft.com/debian/$ver/prod
Suites: ${VERSION_CODENAME:-trixie}
Components: main
Architectures: amd64 arm64
Signed-By: $KEY
EOF
  # Only the ODBC driver and the tools come from Microsoft's repository,
  # nothing it might publish over Debian's own packages.
  cat >/etc/apt/preferences.d/wspanel-microsoft <<'EOF'
# Managed by WSPanel (mssql-odbc.sh).
Package: *
Pin: origin packages.microsoft.com
Pin-Priority: 1

Package: msodbcsql18 mssql-tools18
Pin: origin packages.microsoft.com
Pin-Priority: 500
EOF
  for attempt in 1 2 3; do
    apt-get update -q >/dev/null &&
      ACCEPT_EULA=Y DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends msodbcsql18 mssql-tools18 unixodbc >/dev/null && break
    [[ $attempt == 3 ]] && { echo "installing msodbcsql18 failed" >&2; exit 1; }
    sleep 20
  done
}

case ${1:-} in
  install)
    if dpkg-query -W -f '${db:Status-Status}' msodbcsql18 2>/dev/null | grep -qx installed && [[ -x $SQLCMD ]]; then
      exit 0
    fi
    install_driver
    ;;
  test)
    host=${2:?host} port=${3:?port} user=${4:?user} db=${5:?database} encrypt=${6:?encrypt} trust=${7:-}
    [[ -x $SQLCMD ]] || { echo "the MSSQL driver is not installed" >&2; exit 1; }
    IFS= read -r SQLCMDPASSWORD || true
    export SQLCMDPASSWORD
    args=(-S "tcp:$host,$port" -U "$user" -d "$db" -l 10 -b -h -1 -W -Q "SET NOCOUNT ON; SELECT @@VERSION")
    case $encrypt in strict) args+=(-Ns) ;; yes) args+=(-Nm) ;; no) args+=(-No) ;; *) echo "encrypt: strict, yes or no" >&2; exit 1 ;; esac
    [[ $trust == trust ]] && args+=(-C)
    exec "$SQLCMD" "${args[@]}"
    ;;
  *)
    echo "usage: mssql-odbc.sh install | test <host> <port> <user> <database> <encrypt> [trust]" >&2
    exit 2
    ;;
esac

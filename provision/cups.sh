#!/usr/bin/env bash
# CUPS as an optional print server (Server → Moduly), Debian's own packages.
# The sites print through it (lp, IPP) to the printers the panel gives them;
# a printer may also be shared to the office network. The agent writes
# cupsd.conf (Server → Tisk) and restarts CUPS after this script.
#
#   cups.sh install
#   cups.sh --remove     (the agent first checks that no site prints)
#
# Idempotent.
set -euo pipefail
umask 022
export DEBIAN_FRONTEND=noninteractive

if [[ "${1:-}" == --remove ]]; then
  systemctl disable --now cups.service cups.socket cups.path cups-browsed.service >/dev/null 2>&1 || true
  # What install brought (and the drivers added later); the libraries go with apt's autoremove.
  mapfile -t pkgs < <(dpkg-query -W -f='${Package} ${Status}\n' cups cups-daemon cups-client cups-common cups-core-drivers cups-server-common cups-ppdc \
    cups-filters cups-filters-core-drivers cups-browsed avahi-daemon libnss-mdns libpam-pwdfile 'printer-driver-*' 2>/dev/null | awk '/ok installed/ {print $1}')
  ((${#pkgs[@]} == 0)) || apt-get purge -y -q -o DPkg::Lock::Timeout=900 "${pkgs[@]}" >/dev/null
  rm -rf /etc/cups /var/spool/cups /var/cache/cups /etc/pam.d/cups
  echo "cups removed"
  exit 0
fi
[[ "${1:-}" == install ]] || { echo "usage: cups.sh install | --remove" >&2; exit 2; }

# cups: the server, lp/lpstat and the filters; no drivers (printers that speak
# IPP Everywhere need none, the rest are added from Server → Tisk). Avahi
# finds printers on the network (dnssd) and is what lpinfo asks; nss-mdns
# resolves the .local names their addresses carry. pam_pwdfile: the sites'
# CUPS passwords (for rawilk/laravel-printing), apart from the system's.
for attempt in 1 2 3; do
  apt-get update -q >/dev/null && apt-get install -y -q -o DPkg::Lock::Timeout=900 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold --no-install-recommends \
    cups cups-client cups-filters avahi-daemon libnss-mdns libpam-pwdfile >/dev/null && break
  [[ $attempt == 3 ]] && { echo "installing cups failed" >&2; exit 1; }
  sleep 20
done
# cups-browsed would add every printer it sees on the network by itself: the
# panel adds printers, nothing else does.
systemctl disable --now cups-browsed.service >/dev/null 2>&1 || true
systemctl enable cups.service avahi-daemon.service >/dev/null 2>&1 || true
systemctl restart cups.service
for _ in $(seq 1 30); do
  lpstat -r >/dev/null 2>&1 && break
  sleep 1
done
lpstat -r >/dev/null 2>&1 || { echo "cupsd does not answer" >&2; exit 1; }
echo "cups installed"

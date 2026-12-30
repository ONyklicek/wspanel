#!/usr/bin/env bash
# The runtime versions the panel sets up and until when each gets security
# fixes (endoflife.date, 2026-12). Sourced by both installers: they offer only
# the supported ones. The rest can be added from the panel, which says that
# they are out of support. PHP and Python: the same lists as the agent's
# InstallablePHP and InstallablePython (a test compares them); Node: LTS lines.
RUNTIMES='
php 7.4 2022-11-28
php 8.0 2023-11-26
php 8.1 2025-12-31
php 8.2 2026-12-31
php 8.3 2027-12-31
php 8.4 2028-12-31
php 8.5 2029-12-31
php 8.6 2030-12-31
node 14 2023-04-30
node 16 2023-09-11
node 18 2025-04-30
node 20 2026-04-30
node 22 2027-04-30
node 24 2028-04-30
node 26 2029-04-30
python 3.8 2024-10-07
python 3.9 2025-10-31
python 3.10 2026-10-01
python 3.11 2027-10-31
python 3.12 2028-10-31
python 3.13 2029-10-31
python 3.14 2030-10-31
python 3.15 2031-10-31
'

# runtime_known <kind> <version>
runtime_known() { grep -q "^$1 ${2//./\\.} " <<<"$RUNTIMES"; }

# runtime_eol <kind> <version>: no more security fixes as of today.
runtime_eol() {
  local end
  end="$(awk -v k="$1" -v v="$2" '$1 == k && $2 "" == v "" { print $3 }' <<<"$RUNTIMES")"
  [[ -n "$end" && "$end" < "$(date +%F)" ]]
}

# runtimes_offered <kind>: what a new server is offered, oldest first. Not one
# whose support ends within a month either.
runtimes_offered() {
  awk -v k="$1" -v min="$(date -d '+30 days' +%F)" '$1 == k && $3 > min { print $2 }' <<<"$RUNTIMES"
}

#!/bin/bash
# Run the real stop loop with a controlled scan and no process signals.
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
export fixture
cat > "$fixture/monitor_nchan" <<'STUBS'
ps() { cat "$fixture/scan"; }
grep() { cat; } # Supply the matched paths, including an empty scan, without grep -P.
pkill() { printf '%s\n' "$*" >> "$fixture/signals"; }
STUBS
# shellcheck disable=SC2016 # Expand fixture paths when the monitor runs.
sed -e 's|/var/run/|$fixture/|g' \
    -e 's|/var/local/emhttp/|$fixture/|g' \
    -e 's|/tmp/|$fixture/|g' "$root/sbin/monitor_nchan" >> "$fixture/monitor_nchan"
echo 42 > "$fixture/monitor_nchan.pid"

publisher=/usr/local/emhttp/plugins/dynamix/nchan/update
for action in stop kill; do
  : > "$fixture/scan"
  : > "$fixture/signals"
  bash "$fixture/monitor_nchan" "$action"
  [[ ! -s $fixture/signals && ! -s $fixture/nchan_list.tmp ]] || {
    echo "Empty $action scan produced a target" >&2
    exit 1
  }

  printf '%s\n' '/usr/local/emhttp/.*/nchan/.*' "$publisher" > "$fixture/scan"
  bash "$fixture/monitor_nchan" "$action"
  [[ $(<"$fixture/signals") == "--ns 42 -f $publisher" ]]
  [[ $(<"$fixture/nchan_list.tmp") == "$publisher" ]]
done

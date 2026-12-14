#!/bin/bash
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
export fixture
export PATH="$fixture:$PATH"

# Run the startup script with all daemon and filesystem effects confined to the fixture.
sed -e "s|/var/run/apcupsd.pid|$fixture/apcupsd.pid|" \
    -e "s|/var/lock/apcupsd|$fixture/apcupsd.lock|" \
    -e "s|/etc/rc.d/rc.runlog|$fixture/rc.runlog|" \
    -e "s|/etc/apcupsd/powerfail /etc/nologin|$fixture/powerfail $fixture/nologin|" \
    -e "s|/sbin/apcupsd|$fixture/apcupsd|" \
    "$root/etc/rc.d/rc.apcupsd" > "$fixture/rc.apcupsd"

cat > "$fixture/rc.runlog" <<'EOF'
BASENAME=rc.apcupsd
log() { printf '%s\n' "$1"; }
EOF
cat > "$fixture/pgrep" <<'EOF'
#!/bin/bash
[[ $* == "-x -F $fixture/apcupsd.pid apcupsd" && $(<"$fixture/apcupsd.pid") == 42 ]]
EOF
cat > "$fixture/apcupsd" <<'EOF'
#!/bin/bash
case "$outcome" in
  success) printf '42\n' > "$fixture/apcupsd.pid" ;;
  failed) exit 1 ;;
  missing-process) exit 0 ;;
esac
EOF
chmod +x "$fixture/pgrep" "$fixture/apcupsd"

for outcome in failed missing-process; do
  printf '41\n' > "$fixture/apcupsd.pid"
  if output=$(outcome="$outcome" bash "$fixture/rc.apcupsd" start); then
    printf 'Expected startup failure for %s\n' "$outcome" >&2
    exit 1
  fi
  [[ $output == *Failed.* && ! -e $fixture/apcupsd.lock ]]
done

output=$(outcome=success bash "$fixture/rc.apcupsd" start)
[[ $output == *Started.* && -f $fixture/apcupsd.lock ]]
output=$(outcome=failed bash "$fixture/rc.apcupsd" start)
[[ $output == *'Already started.'* ]]

printf 'apcupsd startup tests passed\n'

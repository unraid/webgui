#!/bin/bash
set -euo pipefail
repo=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
# Replace only the CLI transport; exercise the actual wrapper's argument handling.
sed "s|/usr/bin/docker|$tmp/fake-docker|" "$repo/emhttp/plugins/dynamix.docker.manager/scripts/docker" > "$tmp/docker"
cat > "$tmp/fake-docker" <<'SH'
#!/bin/bash
printf '%s\n' "$@"
SH
cat > "$tmp/docker-cpu-isolation" <<'SH'
#!/bin/bash
[[ $1 == default ]] || exit 2
[[ ${POLICY_FAIL:-0} == 0 ]] || exit 1
printf '%s' "${CPUSET:-}"
SH
chmod +x "$tmp/docker" "$tmp/fake-docker" "$tmp/docker-cpu-isolation"
export CPUSET='0,1,2,3'
managed='net.unraid.docker.managed=dockerman'

compare() {
  local expected=$1
  shift
  local actual
  actual=$("$tmp/docker" "$@")
  [[ $actual == "$expected" ]] || { printf 'Expected:\n%s\nActual:\n%s\n' "$expected" "$actual" >&2; exit 1; }
}

compare "$(printf '%s\n' create -l "$managed" "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" -- image
compare "$(printf '%s\n' run -d -l "$managed" "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image --cpuset-cpus)" run -d -l "$managed" -- image --cpuset-cpus
compare "$(printf '%s\n' run -d -l "$managed" --cpuset-cpus 6,7 -- image)" run -d -l "$managed" --cpuset-cpus 6,7 -- image
compare "$(printf '%s\n' create -l "$managed" --cpuset-cpus=6,7 -- image)" create -l "$managed" --cpuset-cpus=6,7 -- image
compare "$(printf '%s\n' create -l "$managed" --cpuset-cpus= "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" --cpuset-cpus= -- image
compare "$(printf '%s\n' create -l "$managed" --cpuset-cpus '' "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" --cpuset-cpus '' -- image
compare "$(printf '%s\n' create -l "$managed" --label --cpuset-cpus=6,7 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" --label --cpuset-cpus=6,7 -- image
compare "$(printf '%s\n' create -l "$managed" -l --cpuset-cpus=6,7 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" -l --cpuset-cpus=6,7 -- image
compare "$(printf '%s\n' create -l "$managed" --cpuset-cpus=3 -- image)" create -l "$managed" --cpuset-cpus=3 -- -- image
CPUSET='' compare "$(printf '%s\n' create -l "$managed" -- image)" create -l "$managed" -- -- image
compare "$(printf '%s\n' create -l "$managed" -e --cpuset-cpus=3 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" -e --cpuset-cpus=3 -- image
compare "$(printf '%s\n' create -- image)" create -- image
compare "$(printf '%s\n' start container)" start container
CPUSET='' compare "$(printf '%s\n' create -l "$managed" -- image)" create -l "$managed" -- image
if POLICY_FAIL=1 "$tmp/docker" create -l "$managed" -- image >/dev/null; then
  echo 'Invalid CPU policy must not start an unrestricted container' >&2
  exit 1
fi
echo 'Docker CPU isolation wrapper tests passed'

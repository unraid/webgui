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
compare "$(printf '%s\n' create -l "$managed" --health-cmd --cpuset-cpus=3 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" create -l "$managed" --health-cmd --cpuset-cpus=3 -- image
compare "$(printf '%s\n' run -d -l "$managed" -ite --cpuset-cpus=3 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" run -d -l "$managed" -ite --cpuset-cpus=3 -- image
compare "$(printf '%s\n' create -- image)" create -- image
compare "$(printf '%s\n' start container)" start container
CPUSET='' compare "$(printf '%s\n' create -l "$managed" -- image)" create -l "$managed" -- image
if POLICY_FAIL=1 "$tmp/docker" create -l "$managed" -- image >/dev/null; then
  echo 'Invalid CPU policy must not start an unrestricted container' >&2
  exit 1
fi
# Docker 29.8.2 source also registers hidden/deprecated, newly introduced
# and OS-filtered flags; these are not all visible in the local --help.
for flag in --dns-opt --net --net-alias --kernel-memory --umask --cpu-count --cpu-percent --io-maxbandwidth --io-maxiops --config --context --host --log-level --tlscacert --tlscert --tlskey -H; do
  compare "$(printf '%s\n' run -d -l "$managed" "$flag" --cpuset-cpus=6,7 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" run -d -l "$managed" "$flag" --cpuset-cpus=6,7 -- image
done
# Audit the declared value-taking flags against the installed Docker 29 CLI.
# The fake transport never sends these sentinel values to a Docker daemon.
if command -v docker >/dev/null && command -v python3 >/dev/null &&
   [[ $(docker --version) == 'Docker version 29.'* ]]; then
  flags=$(docker run --help | python3 -c 'import re,sys
for line in sys.stdin:
    m = re.match(r"^\s*(?:-(\w),\s+)?(--[\w-]+) +([\w-]+) {2,}\S", line)
    if m:
        if m.group(1): print("-" + m.group(1))
        print(m.group(2))')
  [[ -n $flags ]]
  count=0
  while IFS= read -r flag; do
    [[ $flag == --cpuset-cpus ]] && continue
    compare "$(printf '%s\n' run -d -l "$managed" "$flag" --cpuset-cpus=6,7 "--cpuset-cpus=$CPUSET" "--label=net.unraid.docker.cpuset.default=$CPUSET" -- image)" run -d -l "$managed" "$flag" --cpuset-cpus=6,7 -- image
    count=$((count+1))
  done <<< "$flags"
  [[ $count -gt 50 ]]
  echo "Docker CLI value-taking option coverage: $count flags"
fi
echo 'Docker CPU isolation wrapper tests passed'

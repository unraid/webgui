#!/bin/bash
# Run the real docker_container_start() against a fake docker command that
# answers with the message texts of Docker 28 and Docker 29. No Docker needed.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
export fixture

# Load this one function only; do not run the service's setup or dispatch.
sed -n '/^docker_container_start(){$/,/^}$/p' "$root/etc/rc.d/rc.docker" > "$fixture/function"
[[ -s $fixture/function ]]

cat > "$fixture/stubs" <<'EOS'
DOCKER_ROOT=$fixture DOCKER_CPU_ISOLATION_READY=yes
log(){ printf 'log %s\n' "$1"; }
sleep(){ printf 'sleep %s\n' "$1"; }
docker_running(){ return 0; }
container_exist(){ return 0; }
container_running(){ return 1; }
container_paths_exist(){ return 0; }
container_add_route(){ printf 'route %s\n' "$1"; }
docker(){
  [[ $2 == good* ]] && echo "$2" && return 0
  echo 'Error response from daemon: port is already allocated' >&2
  echo "${prefix}failed to start containers: $2" >&2
  return 1
}
EOS
fail(){ printf '%s\n' "$@" >&2; exit 1; }

printf 'good1\nbad 30\ngood2 5\n' > "$fixture/unraid-autostart"
# Docker 28 starts its last line with "Error: ", Docker 29 does not.
for prefix in 'Error: ' ''; do
  out=$(prefix=$prefix bash -c '. "$fixture/function"; . "$fixture/stubs"; docker_container_start; wait')
  [[ $out == *'log bad: Error response from daemon: port is already allocated'* ]] || fail "prefix '$prefix': failure not logged" "$out"
  [[ $out != *'bad: started'* && $out != *'route bad'* && $out != *'sleep 30'* ]] || fail "prefix '$prefix': failed start handled as success" "$out"
  [[ $out == *'log good1: started successfully!'* && $out == *'route good1'* ]] || fail "prefix '$prefix': good1 not started" "$out"
  [[ $out == *'log good2: started successfully!'* && $out == *'sleep 5'* ]] || fail "prefix '$prefix': good2 not started or not waited for" "$out"
done
printf 'Docker start result tests passed\n'

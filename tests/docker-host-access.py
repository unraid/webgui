"""Exercise the real rc.docker network functions without Docker or root."""

import pathlib
import re
import shutil
import subprocess
import tempfile
import unittest


SOURCE = pathlib.Path(__file__).resolve().parents[1] / "etc/rc.d/rc.docker"
# Load function definitions only. Do not run the service's setup or dispatch.
FUNCTIONS = "\n".join(re.findall(r"^[a-z_]+\(\)\{\n.*?^\}", SOURCE.read_text(), re.M | re.S))
BASH = shutil.which("bash")

FIXTURE = r'''
SYSTEM=$1/net CONF6=$1/conf6 DOCKER_CFG=$1/no-config
NICS=br0 ACTIVE='br0 ' STOCK='bond br eth wlan' PORT=br0
DOCKER_ALLOW_ACCESS=yes DOCKER_NETWORK_TYPE='' DOCKER_CUSTOM_NETWORKS=''
DOCKER_USER_NETWORKS=preserve NETWORK_NAMES=br0 FAILURE=''
mkdir -p "$SYSTEM/br0" "$CONF6/shim-br0"
touch "$CONF6/shim-br0/disable_ipv6"
log(){ echo "log $*"; }
modprobe(){ :; }
docker_running(){ return 0; }
ls(){ echo br0; }
grep(){
  if [[ $1 == -P ]]; then shift; command grep -E "$@"; else command grep "$@"; fi
}
network(){ echo "$NETWORK_NAMES"; }
docker(){ [[ $1 == network && $2 == create ]] && echo br0; return 0; }
xargs(){ cat >/dev/null; }
add_entry(){ echo "remember $*"; }
del_entry(){ echo "forget $*"; }
ip(){
  case "$*" in
    '-4 -br addr show '*) echo 'br0 UP 192.0.2.10/24' ;;
    '-4 route show dev '*) echo '192.0.2.0/24 scope link' ;;
    '-4 route show to default '*) echo 'default via 192.0.2.1 dev br0' ;;
  esac
}
run(){
  echo "effect $*"
  case "$*" in
    'ip link add '*)
      [[ $FAILURE != add ]] || return 1
      mkdir -p "$SYSTEM/shim-br0"
      touch "$SYSTEM/shim-br0/ifalias"
      ;;
    'ip link set dev shim-br0 alias '*)
      [[ $FAILURE != alias && $FAILURE != alias-delete ]] || return 1
      printf '%s\n' "${@: -1}" >"$SYSTEM/shim-br0/ifalias"
      ;;
    'ip link delete dev '*)
      [[ $FAILURE != delete && $FAILURE != alias-delete ]] || return 1
      rm -r "$SYSTEM/${@: -1}"
      ;;
  esac
  return 0
}
link(){ mkdir -p "$SYSTEM/$1"; printf '%s\n' "$2" >"$SYSTEM/$1/ifalias"; }
'''


def exercise(commands, expected_status=0):
    with tempfile.TemporaryDirectory() as directory:
        result = subprocess.run(
            [BASH, "-c", FUNCTIONS + "\n" + FIXTURE + "\n" + commands, "fixture", directory],
            capture_output=True, text=True, timeout=5,
        )
        if result.returncode != expected_status:
            raise AssertionError(result.stdout + result.stderr)
        return result.stdout


class DockerHostAccess(unittest.TestCase):
    def test_successful_start_does_not_inherit_the_logger_exit_status(self):
        out = exercise(r'''
# rc.runlog's log() returns 1 when stdout is not a terminal.
log(){ echo "log $*"; return 1; }
docker_network_start
''')
        self.assertIn("log Network started.", out)

    def test_mixed_network_rebuild_reports_failure_and_preserves_rejected_template(self):
        out = exercise(r'''
make_template(){ printf '<Container><Network>%s</Network></Container>\n' "$2" >"$1"; }
make_template "$1/first.xml" eth0
make_template "$1/second.xml" eth0
docker_user_template(){ printf '%s/%s.xml\n' "$fixture_dir" "$1"; }
fixture_dir=$1
carrier(){ return 0; }
docker(){
  case "$1 $2" in
    'container ls'|'ps -a') printf 'first\nsecond\n' ;;
    'network create') echo br0 ;;
    'inspect --format='*) [[ $2 == *MacAddress* ]] && echo 'eth0;;' ;;
  esac
  return 0
}
rebuild_network_container(){
  echo "$1 $2 $3" >>"$fixture_dir/rebuilds"
  [[ $2 == br0 && $3 == eth0 && $4 == "$fixture_dir/$1.xml" ]] || return 1
  command grep -q '<Network>eth0</Network>' "$4" || return 1
  if [[ $1 == second ]]; then echo 'Extra Parameters need review'; return 1; fi
  make_template "$fixture_dir/$1.xml" "$2"
}
docker_network_start
status=$?
[[ $status == 2 ]] || exit 3
[[ $(cat "$1/rebuilds") == $'first br0 eth0\nsecond br0 eth0' ]] || exit 3
command grep -q '<Network>br0</Network>' "$1/first.xml" || exit 4
command grep -q '<Network>eth0</Network>' "$1/second.xml" || exit 5
exit "$status"
''', expected_status=2)
        self.assertIn("failed to rebuild container second: Extra Parameters need review", out)
        self.assertIn("Network recovery incomplete.", out)
        self.assertNotIn("Network started.", out)

    def test_partial_recovery_keeps_unrelated_autostart(self):
        exercise(r'''
DOCKER_ROOT=$1
DOCKER_CPU_ISOLATION_READY=yes
printf 'good 0\nfailed 0\n' >"$DOCKER_ROOT/unraid-autostart"
docker_network_start(){ declare -gA FAILED_NETWORK_RECOVERY=([failed]=1); return 2; }
container_exist(){ return 0; }
container_running(){ return 1; }
container_paths_exist(){ return 0; }
container_add_route(){ :; }
docker(){ [[ $1 == start ]] && echo "$2" >>"$DOCKER_ROOT/started"; }
docker_start_network_and_containers
status=$?
wait
[[ $status == 2 && $(cat "$DOCKER_ROOT/started") == good ]] || exit 3
rm "$DOCKER_ROOT/started"
docker_network_start(){ return 1; }
docker_start_network_and_containers
status=$?
wait
[[ $status == 1 && ! -e "$DOCKER_ROOT/started" ]] || exit 4
''')

    def test_stop_removes_owned_links_even_without_docker_network_records(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
link shim-br0.42 unraid-docker:shim-br0.42
link shim-br0.43 operator-managed
link shim-br0.44 ''
link shim-br0.45 unraid-docker:shim-br0
link shim-wlan0 unraid-docker:shim-wlan0
NETWORK_NAMES=''
docker_network_stop
for name in shim-br0 shim-br0.42; do
  [[ ! -e $SYSTEM/$name ]] || { echo "stale owned link $name"; exit 1; }
done
for name in shim-br0.43 shim-br0.44 shim-br0.45 shim-wlan0; do
  [[ -e $SYSTEM/$name ]] || { echo "removed foreign link $name"; exit 1; }
done
''')
        self.assertIn("forget shim-br0.42", out)
        self.assertNotIn("forget shim-br0.43", out)

    def test_failed_deletion_keeps_cleanup_state_and_reports_failure(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
FAILURE=delete
docker_network_stop
status=$?
[[ $status != 0 && -e $SYSTEM/shim-br0 ]] || exit 1
''')
        self.assertNotIn("forget shim-br0", out)
        self.assertNotIn("log Network stopped.", out)
        self.assertIn("failed to remove", out)

    def test_new_link_is_marked_before_it_is_brought_up(self):
        out = exercise("docker_network_start")
        effects = [line for line in out.splitlines() if line.startswith("effect ")]
        self.assertEqual(effects[:3], [
            "effect ip link add link br0 name shim-br0 type macvlan mode bridge",
            "effect ip link set dev shim-br0 alias unraid-docker:shim-br0",
            "effect ip link set shim-br0 up",
        ])

    def test_both_driver_cycles_recreate_the_shim_and_remove_it_on_stop(self):
        for drivers in (("", "1"), ("1", "")):
            with self.subTest(drivers=drivers):
                commands = "\n".join(
                    f"DOCKER_NETWORK_TYPE='{driver}'\n" + r'''
docker_network_start
[[ -e $SYSTEM/shim-br0 ]] || exit 1
docker_network_stop
[[ ! -e $SYSTEM/shim-br0 ]] || { echo 'stale shim after stop'; exit 1; }
'''
                    for driver in drivers
                )
                out = exercise(commands)
                self.assertIn("type macvlan mode bridge", out)
                self.assertIn("type ipvlan mode l2 bridge", out)

    def test_stop_keeps_wireless_and_vhost_address_cleanup(self):
        for network, link_name in (("wlan0", "shim-wlan0"), ("eth0", "vhost0")):
            with self.subTest(network=network):
                out = exercise(f"NETWORK_NAMES={network}\nlink {link_name} ''\n" + r'''
docker_network_stop
''')
                self.assertIn(f"effect ip -4 addr del 192.0.2.10/24 dev {link_name} metric 0", out)
                self.assertIn(f"forget {link_name}", out)
                self.assertNotIn("ip link delete", out)

    def test_stop_without_a_shim_has_no_link_effects(self):
        out = exercise("docker_network_stop")
        self.assertNotIn("effect ", out)
        self.assertIn("log Network stopped.", out)

    def test_disabling_host_access_removes_the_owned_link(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
DOCKER_ALLOW_ACCESS=''
docker_network_start
[[ ! -e $SYSTEM/shim-br0 ]] || { echo 'stale disabled shim'; exit 1; }
''')
        self.assertIn("forget shim-br0", out)

    def test_start_replaces_an_owned_shim_left_by_a_forced_stop(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
DOCKER_NETWORK_TYPE=1
docker_network_start
''')
        effects = [line for line in out.splitlines() if line.startswith("effect ")]
        self.assertEqual(effects[:4], [
            "effect ip link delete dev shim-br0",
            "effect ip link add link br0 name shim-br0 type ipvlan mode l2 bridge",
            "effect ip link set dev shim-br0 alias unraid-docker:shim-br0",
            "effect ip link set shim-br0 up",
        ])

    def test_start_does_not_configure_host_access_when_stale_shim_deletion_fails(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
FAILURE=delete
DOCKER_NETWORK_TYPE=1
docker_network_start
''', expected_status=1)
        self.assertIn("failed to remove", out)
        self.assertNotIn("effect ip -4 addr add", out)
        self.assertNotIn("created network shim-br0 for host access", out)

    def test_failed_cleanup_does_not_reconnect_existing_containers(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
FAILURE=delete
DOCKER_NETWORK_TYPE=1
docker_user_template(){ echo /no-template; }
docker(){
  case "$1 $2" in
    'container ls') echo existing-container ;;
    'inspect '*) echo 'br0;;192.0.2.20' ;;
  esac
  return 0
}
netrestore_connect(){ echo "RECONNECT $*"; }
docker_network_start
''', expected_status=1)
        self.assertNotIn("RECONNECT", out)
        self.assertNotIn("log Network started.", out)

    def test_dispatch_reports_cleanup_failure_and_still_stops_the_daemon(self):
        dispatch = '\ncase "$1" in\n' + SOURCE.read_text().split('\ncase "$1" in\n', 1)[1]
        for verb in ("start", "stop", "restart"):
            with self.subTest(verb=verb):
                out = exercise(r'''
docker_read_options(){ :; }
docker_container_stop(){ echo containers-stopped; }
docker_network_stop(){ echo cleanup-failed; return 1; }
docker_service_stop(){ echo daemon-stopped; }
docker_service_start(){ echo daemon-started; }
docker_network_start(){ echo cleanup-failed; return 1; }
docker_container_start(){ echo autostart; }
''' + f"\nset -- {verb}\n" + dispatch, expected_status=1)
                self.assertIn("cleanup-failed", out)
                self.assertNotIn("autostart", out)
                if verb != "start":
                    self.assertIn("daemon-stopped", out)
                    self.assertNotIn("daemon-started", out)

    def test_stop_and_restart_clean_owned_shims_when_daemon_is_already_down(self):
        dispatch = '\ncase "$1" in\n' + SOURCE.read_text().split('\ncase "$1" in\n', 1)[1]
        for verb in ("stop", "restart"):
            with self.subTest(verb=verb):
                out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
docker_running(){ return 1; }
docker_read_options(){ :; }
docker_container_stop(){ :; }
docker_service_stop(){ echo daemon-stopped; }
docker_service_start(){ echo daemon-started; }
docker_network_start(){ echo network-started; }
docker_container_start(){ :; }
sleep(){ :; }
''' + f"\nset -- {verb}\n" + dispatch)
                self.assertIn("effect ip link delete dev shim-br0", out)
                self.assertIn("daemon-stopped", out)
                if verb == "restart":
                    self.assertIn("network-started", out)

    def test_daemon_down_still_reports_a_real_link_deletion_failure(self):
        out = exercise(r'''
link shim-br0 unraid-docker:shim-br0
docker_running(){ return 1; }
FAILURE=delete
docker_network_stop
''', expected_status=1)
        self.assertIn("failed to remove", out)
        self.assertNotIn("forget shim-br0", out)

    def test_foreign_link_is_unchanged_with_host_access_enabled_or_disabled(self):
        for access in ("yes", ""):
            with self.subTest(access=access):
                out = exercise(f"DOCKER_ALLOW_ACCESS='{access}'\n" + r'''
link shim-br0 operator-managed
docker_network_start
[[ $(<"$SYSTEM/shim-br0/ifalias") == operator-managed ]] || exit 1
''')
                self.assertNotIn("effect ", out)
                self.assertNotIn("forget shim-br0", out)
                self.assertNotIn("remember shim-br0", out)

    def test_failed_creation_or_marking_does_not_configure_host_access(self):
        for failure in ("add", "alias"):
            with self.subTest(failure=failure):
                out = exercise(f"FAILURE={failure}\ndocker_network_start")
                self.assertNotIn("effect ip link set shim-br0 up", out)
                self.assertNotIn("effect ip -4 addr add", out)
                self.assertNotIn("remember shim-br0", out)

    def test_failed_marking_and_rollback_reports_the_remaining_link(self):
        out = exercise(r'''
FAILURE=alias-delete
docker_network_start
status=$?
[[ -e $SYSTEM/shim-br0 && ! -s $SYSTEM/shim-br0/ifalias ]] || exit 2
exit "$status"
''', expected_status=1)
        self.assertIn("failed to remove unmarked Docker bridge shim shim-br0", out)
        self.assertNotIn("effect ip link set shim-br0 up", out)
        self.assertNotIn("effect ip -4 addr add", out)
        self.assertNotIn("log Network started.", out)

    def test_failed_rollback_prevents_container_autostart(self):
        dispatch = '\ncase "$1" in\n' + SOURCE.read_text().split('\ncase "$1" in\n', 1)[1]
        for failure, status in (("alias-delete", 1), ("alias", 0)):
            with self.subTest(failure=failure):
                out = exercise(f"FAILURE={failure}\n" + r'''
# Keep the autostart marker observable through dispatch's output redirection.
# subprocess.run waits for EOF on this pipe, including the background child.
exec 3>&1
docker_read_options(){ :; }
docker_service_start(){ :; }
docker_container_start(){ echo autostart >&3; }
set -- start
''' + dispatch, expected_status=status)
                if status:
                    self.assertIn("failed to remove unmarked Docker bridge shim shim-br0", out)
                    self.assertNotIn("autostart", out)
                else:
                    self.assertIn("autostart", out)


if __name__ == "__main__":
    unittest.main()

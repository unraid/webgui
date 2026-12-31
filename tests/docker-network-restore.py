"""Exercise rc.docker's network restore with the real functions, without Docker or root."""

import pathlib
import re
import shutil
import subprocess
import tempfile
import unittest


SOURCE = pathlib.Path(__file__).resolve().parents[1] / "etc/rc.d/rc.docker"
FUNCTIONS = "\n".join(re.findall(r"^[a-z_]+\(\)\{\n.*?^\}", SOURCE.read_text(), re.M | re.S))
BASH = shutil.which("bash")

# Containers are described by the arrays NAMES, COMPOSE, NETWORKS (name;mac;priority;ips) and PRIORITY.
FIXTURE = r'''
SYSTEM=$1/net NICS= ACTIVE= STOCK='bond br eth wlan' PORT=br0
DOCKER_CUSTOM_NETWORKS='' DOCKER_USER_NETWORKS=preserve
mkdir -p "$SYSTEM" "$1/templates"
declare -A COMPOSE NETWORKS PRIORITY
log(){ :; }
modprobe(){ :; }
docker_running(){ return 0; }
container_exist(){ return 0; }
ls(){ :; }
docker(){
  local name=${@: -1}
  case "$*" in
    'container ls '*) printf '%s\n' "${NAMES[@]}" ;;
    *com.docker.compose.project*) echo "${COMPOSE[$name]}" ;;
    *'range $key,$value:=.NetworkSettings.Networks'*) printf '%s\n' "${NETWORKS[$name]}" ;;
    *'{{.GwPriority}}'*) echo "${PRIORITY[$name]}" ;;
    'network connect '*) echo "$*" >&3 ;;
  esac
}
curl(){
  while [[ $# -gt 0 ]]; do [[ $1 == --data ]] && echo "$2" >&3; shift; done
  printf '\n200'
}
template(){ printf '<Container>\n<Network>%s</Network>\n<MyIP>%s</MyIP>\n<MyMAC>%s</MyMAC>\n</Container>\n' "$2" "$3" "$4" >"$TEMPLATES/my-$1.xml"; }
TEMPLATES=$1/templates
'''


def restore(commands):
    with tempfile.TemporaryDirectory() as directory:
        functions = FUNCTIONS.replace(
            "/boot/config/plugins/dockerMan/templates-user", directory + "/templates")
        result = subprocess.run(
            [BASH, "-c", functions + "\n" + FIXTURE + "\n" + commands
             + "\ndocker_network_start 3>&1 >/dev/null", "fixture", directory],
            capture_output=True, text=True, timeout=5,
        )
        if result.returncode:
            raise AssertionError(result.stdout + result.stderr)
        return sorted(" ".join(line.split()) for line in result.stdout.splitlines())


class NetworkRestore(unittest.TestCase):
    def test_template_container_uses_its_template(self):
        self.assertEqual(restore('''
NAMES=(web); NETWORKS[web]='br0;;0;192.0.2.9'; template web br0 192.0.2.8
'''), ["network connect --ip 192.0.2.8 br0 web"])

    def test_leftover_template_does_not_change_a_compose_container(self):
        self.assertEqual(restore('''
NAMES=(web); COMPOSE[web]=stack; NETWORKS[web]='br0;;0;192.0.2.9'; template web br0 192.0.2.8
'''), ["network connect --ip 192.0.2.9 br0 web"])

    def test_container_after_a_template_container_on_the_same_network(self):
        self.assertEqual(restore('''
NAMES=(web db); template web br0 192.0.2.8
NETWORKS[web]='br0;;0;192.0.2.8'; NETWORKS[db]='br0;;0;192.0.2.9'
'''), ["network connect --ip 192.0.2.8 br0 web", "network connect --ip 192.0.2.9 br0 db"])

    def test_gateway_priority_is_kept(self):
        self.assertEqual(restore('''
NAMES=(web db); template web br0 192.0.2.8; PRIORITY[web]=5
NETWORKS[web]='br0;;5;192.0.2.8'; NETWORKS[db]='br0;;-1;192.0.2.9'
'''), ["network connect --ip 192.0.2.8 --gw-priority=5 br0 web",
       "network connect --ip 192.0.2.9 --gw-priority=-1 br0 db"])

    def test_gateway_priority_is_kept_with_a_fixed_mac(self):
        self.assertEqual(restore('''
NAMES=(db); NETWORKS[db]='br0;02:42:c0:00:02:09;7;192.0.2.9'
'''), ['{"Container":"db","EndpointConfig":{"IPAMConfig":{"IPv4Address":"192.0.2.9"},'
       '"MacAddress":"02:42:c0:00:02:09","GwPriority":7}}'])


if __name__ == "__main__":
    unittest.main()

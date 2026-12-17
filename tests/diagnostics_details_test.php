#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/emhttp/plugins/dynamix/include/DiagnosticsDetails.php';

function assertSameLines(array $expected, array $actual, string $message): void
{
  if ($expected !== $actual) {
    throw new RuntimeException(
      $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true)
    );
  }
}

function put(string $path, string $text, ?int $mtime = null): void
{
  @mkdir(dirname($path), 0755, true);
  file_put_contents($path, $text);
  if ($mtime !== null) touch($path, $mtime);
}

$root = sys_get_temp_dir() . '/diagnostics-details-' . getmypid();
$now = 1800000000;

put("$root/proc/self/mountinfo", str_repeat("22 1 0:21 / / rw - rootfs rootfs rw\n", 3));
put("$root/sys/fs/cgroup/cgroup.stat", "nr_descendants 41\nnr_dying_descendants 7\n");
assertSameLines(
  ['mountinfo lines: 3', 'cgroup nr_descendants: 41', 'cgroup nr_dying_descendants: 7'],
  diagnostics_details_mounts($root),
  'Mount table size and cgroup counts must be reported.'
);
assertSameLines(
  ['mountinfo lines: unavailable', 'cgroup.stat: unavailable'],
  diagnostics_details_mounts("$root/missing"),
  'Missing sources must be reported, not skipped.'
);

put("$root/etc/php-fpm.d/www.conf", "[www]\nuser = root\npm = ondemand\npm.max_children = 50\n;pm.start_servers = 9\nlisten = /var/run/php-fpm.sock\n"
  . "pm.status_listen = 192.0.2.20:9001\npm.status_path = /status-examplehost\nrequest_terminate_timeout = 60s\n");
put("$root/etc/php-fpm.d/example-payroll.conf", "[example-payroll]\npm = dynamic\npm.max_children = 5\n");
$fpm = diagnostics_details_phpfpm($root);
assertSameLines(
  [
    'pool 1: pm = dynamic',
    'pool 1: pm.max_children = 5',
    'pool 2: pm = ondemand',
    'pool 2: pm.max_children = 50',
    'pool 2: pm.status_listen = one address',
    'pool 2: pm.status_path = (set)',
    'pool 2: request_terminate_timeout = 60s',
  ],
  $fpm,
  'Only active pm settings are reported, per numbered pool file, listen addresses as their kind and free text as "(set)".'
);
if (preg_match('/192\.0\.2|9001|examplehost|payroll|www/', implode("\n", $fpm))) {
  throw new RuntimeException('php-fpm values and pool file names that can hold an address or a name must not be printed.');
}

foreach ([
  '/run/php-fpm-status.sock' => 'unix socket',
  '9001' => 'all interfaces',
  '0.0.0.0:9001' => 'all interfaces',
  '[::]:9001' => 'all interfaces',
  '*:9001' => 'all interfaces',
  '127.0.0.1:9001' => 'loopback',
  '127.0.0.2:9001' => 'loopback',
  '127.255.255.254' => 'loopback',
  '[::1]:9001' => 'loopback',
  '0:0:0:0:0:0:0:1' => 'loopback',
  '[::ffff:127.0.0.2]:9001' => 'loopback',
  'localhost' => 'loopback',
  '[0:0:0:0:0:0:0:0]:9001' => 'all interfaces',
  '198.51.100.1:9001' => 'one address',
  '[::ffff:192.0.2.20]:9001' => 'one address',
  '192.0.2.20' => 'one address',
  '[2001:db8::20]:9001' => 'one address',
  'tower.example.net:9001' => 'one address',
  '' => 'not set',
] as $value => $kind) {
  assertSameLines([$kind], [diagnostics_details_listen_kind((string)$value)], "Listen kind of '$value'.");
}

put("$root/proc/mounts", "/dev/sdx1 /boot vfat rw,noatime 0 0\n");
put("$root/proc/diskstats", "   8      16 sdx 100 0 2000 50 300 10 20480 900 0 0 0\n   8      17 sdx1 100 0 2000 50 300 10 20480 900 0 0 0\n");
assertSameLines(
  ['boot device writes since boot: 300 requests, 10 MiB'],
  diagnostics_details_boot_writes($root),
  'Boot device writes come from the whole-device diskstats line.'
);

put("$root/boot/config/plugins/example.plugin/history.db", 'x', $now - 600);
put("$root/boot/config/plugins/example.plugin/old.cfg", 'x', $now - 5 * 86400);
put("$root/boot/config/shares/exampleshare.cfg", 'x', $now - 60);
put("$root/boot/config/disk.cfg", 'x', $now - 60);
put("$root/boot/syslinux/syslinux.cfg", 'x', $now - 60);
put("$root/boot/examplehost.example.net-backup/2026/notes.txt", 'x', $now - 60);
put("$root/boot/changes.txt", 'x', $now - 60);
put("$root/boot/grub/grub.cfg", 'x', $now - 60);
put("$root/boot/efi/boot/bootx64.efi", 'x', $now - 60);
put("$root/boot/config/example-payroll/notes.txt", 'x', $now - 60);
put("$root/boot/logs/examplehost-old/syslog.txt", 'x', $now - 60);
$changes = diagnostics_details_boot_changes($root, $now);
sort($changes);
assertSameLines(
  [
    'boot files changed in last 24h: (other folder): 1',
    'boot files changed in last 24h: (top level): 1',
    'boot files changed in last 24h: EFI: 1',
    'boot files changed in last 24h: config/(other folder): 1',
    'boot files changed in last 24h: config/plugins/example.plugin: 1',
    'boot files changed in last 24h: config/shares: 1',
    'boot files changed in last 24h: config: 1',
    'boot files changed in last 24h: grub: 1',
    'boot files changed in last 24h: logs: 1',
    'boot files changed in last 24h: syslinux: 1',
  ],
  $changes,
  'Recent boot changes are counted per folder, without file names or names of folders Unraid does not create.'
);

put("$root/var/lib/pkgtools/packages/python3-3.12.8-x86_64-1", "FILE LIST:\nusr/bin/python3\n");
put("$root/var/lib/pkgtools/packages/python3-3.13.1-x86_64-1_example", "FILE LIST:\nusr/bin/python3\nusr/bin/pip3\n");
assertSameLines(
  ['python3: python3-3.12.8-x86_64-1, python3-3.13.1-x86_64-1_example', 'pip3: python3-3.13.1-x86_64-1_example', 'perl: no package record'],
  diagnostics_details_runtime_owners($root, ['python3', 'pip3', 'perl']),
  'Every package that provides a shared command is listed.'
);

@mkdir("$root/usr", 0755, true);
$dirs = diagnostics_details_system_dirs($root);
if (!preg_match('/^\/usr: \d+ uid=\d+ gid=\d+$/', $dirs[1]) || $dirs[4] !== '/root: unavailable') {
  throw new RuntimeException('System folder modes must be printed as octal with uid and gid: ' . var_export($dirs, true));
}

assertSameLines(
  [
    'containers: 4',
    'containers running: 2',
    'containers restarting: 1',
    'containers exited: 1',
    'containers other: 0',
    'containers unhealthy: 1',
    'containers healthy: 1',
    'highest restart counts: 1795 3 0',
  ],
  diagnostics_details_docker(
    ['Up 3 hours (healthy)', 'Up 5 minutes (unhealthy)', 'Restarting (1) 4 seconds ago', 'Exited (0) 2 days ago', ''],
    ['0', '1795', '3', '']
  ),
  'Container states and restart counts are counted without names.'
);

assertSameLines(
  ['containers: unknown, docker ps failed (exit 1)'],
  diagnostics_details_docker([], [], 1),
  'A failed docker ps must not be reported as zero containers.'
);

assertSameLines(
  ['containers: 1', 'containers running: 1', 'containers restarting: 0', 'containers exited: 0', 'containers other: 0',
    'containers unhealthy: 0', 'containers healthy: 0', 'highest restart counts: unknown, query failed (exit 123)'],
  diagnostics_details_docker(['Up 3 hours'], [], 0, 123),
  'A failed restart-count query must not be reported as "none".'
);

$lines = ['Up 3 hours', 'rc=0'];
if (diagnostics_details_pop_rc($lines) !== 0 || $lines !== ['Up 3 hours']) throw new RuntimeException('rc line must be split off.');
$lines = ['Up 3 hours'];
if (diagnostics_details_pop_rc($lines) !== 137) throw new RuntimeException('A missing rc line (shell killed) must count as a failure.');

// one failing helper gives one "unavailable" line; the exception message (it can hold a path) is not printed
assertSameLines(
  ['boot files changed in last 24h: unavailable (UnexpectedValueException)'],
  diagnostics_details_safe('boot files changed in last 24h', function () { throw new UnexpectedValueException('/boot/examplehost/secret'); }),
  'A helper that throws must give an unavailable line.'
);
assertSameLines(['x: unavailable (TypeError)'], diagnostics_details_safe('x', function (array $a) { return $a; }, 'not an array'), 'Errors count too.');

put("$root/var/log/syslog", "Jan  1 00:00:01 examplehost nginx: error\nJan  1 00:00:02 examplehost nginx: error\nJan  1 00:00:03 examplehost kernel: br-0: port 1 entered forwarding state\n");
assertSameLines(
  ['syslog lines from nginx: 2', 'syslog lines from kernel: 1'],
  diagnostics_details_syslog_sources("$root/var/log/syslog"),
  'Syslog lines are counted per program.'
);

put("$root/etc/nut/nut.conf", "MODE=netserver\n");
put("$root/etc/nut/ups.conf", "[ups]\ndriver = usbhid-ups\nport = auto\n");
put("$root/etc/nut/upsd.conf", "LISTEN 0.0.0.0 3493\n");
put("$root/etc/nut/upsd.users", "[admin]\npassword = example-secret\n");
$nut = diagnostics_details_nut($root);
assertSameLines(
  ['NUT mode: netserver', 'NUT drivers: usbhid-ups', 'NUT listens on: all interfaces'],
  $nut,
  'NUT mode, driver and listen scope are reported.'
);
if (strpos(implode("\n", $nut), 'example-secret') !== false) {
  throw new RuntimeException('NUT passwords must never be included.');
}
assertSameLines([], diagnostics_details_nut("$root/missing"), 'Servers without NUT get no NUT lines.');

// Whole assembly with the real docker commands, run like the diagnostics run() does
// (timeout -s9 in front, stderr merged), against a fake docker client.
put("$root/bin/docker", <<<'SH'
#!/bin/sh
if [ "$1" = ps ] && [ "$2" = -aq ]; then
  echo "WARNING: Error loading config file: /root/.docker/config.json" >&2
  [ -n "$FAKE_PS_FAIL" ] && exit 1
  printf 'aaaa\nbbbb\n'
elif [ "$1" = ps ]; then
  echo "WARNING: Error loading config file: /root/.docker/config.json" >&2
  printf 'Up 3 hours\nExited (0) 2 days ago\n'
elif [ "$1" = inspect ]; then
  [ -n "$FAKE_INSPECT_SLEEP" ] && sleep "$FAKE_INSPECT_SLEEP"
  [ -n "$FAKE_INSPECT_FAIL" ] && { echo "Error: No such object" >&2; exit 1; }
  printf '0\n5\n'
fi
SH
);
chmod("$root/bin/docker", 0755);
function fake_runner(string $root, string $env, int $limit): callable
{
  // the environment is set with putenv so every stage of a pipeline sees the fake docker, as on a server
  return function ($cmd, &$out, $timeout = 30) use ($root, $env, $limit) {
    $path = getenv('PATH');
    putenv("PATH=$root/bin:$path");
    foreach (['FAKE_PS_FAIL', 'FAKE_INSPECT_SLEEP', 'FAKE_INSPECT_FAIL'] as $k) putenv($k);
    if ($env !== '') putenv($env);
    exec("timeout -s9 " . min($timeout, $limit) . " $cmd 2>&1", $out, $rc);
    putenv("PATH=$path");
    return implode("\n", $out);
  };
}
function docker_lines(array $health): array
{
  return array_values(array_filter($health, function ($l) { return strpos($l, 'containers') === 0 || strpos($l, 'highest restart') === 0; }));
}

$health = diagnostics_details_health(fake_runner($root, '', 10), $root);
assertSameLines(
  ['containers: 2', 'containers running: 1', 'containers restarting: 0', 'containers exited: 1', 'containers other: 0',
    'containers unhealthy: 0', 'containers healthy: 0', 'highest restart counts: 5 0'],
  docker_lines($health),
  'A docker client warning on stderr must not be counted as a container.'
);

$t = microtime(true);
$health = diagnostics_details_health(fake_runner($root, 'FAKE_INSPECT_SLEEP=20', 2), $root);
$took = microtime(true) - $t;
if ($took > 8) throw new RuntimeException(sprintf('The timeout must cover docker inspect too; the query took %.1f s with a 2 s limit.', $took));
assertSameLines(['highest restart counts: unknown, query failed (exit 137)'], array_slice(docker_lines($health), -1), 'A killed restart query is unknown.');

$health = diagnostics_details_health(fake_runner($root, 'FAKE_INSPECT_FAIL=1', 10), $root);
assertSameLines(['highest restart counts: unknown, query failed (exit 123)'], array_slice(docker_lines($health), -1), 'A failed docker inspect is unknown, not "none".');
$health = diagnostics_details_health(fake_runner($root, 'FAKE_PS_FAIL=1', 10), $root);
assertSameLines(['highest restart counts: unknown, query failed (exit 1)'], array_slice(docker_lines($health), -1), 'A failed docker ps -aq is unknown, not "none".');

// An unreadable folder on /boot makes RecursiveDirectoryIterator throw; the other helpers must still report.
@mkdir("$root/boot/config/unreadable", 0755, true);
chmod("$root/boot/config/unreadable", 0);
if (is_readable("$root/boot/config/unreadable")) {
  echo "SKIP unreadable-folder case: running as root, which can read a mode 000 folder (run with a non-root user)\n";
} else {
  $health = diagnostics_details_health(fake_runner($root, '', 10), $root);
  if (!in_array('boot files changed in last 24h: unavailable (UnexpectedValueException)', $health, true)
    || !in_array('cgroup nr_dying_descendants: 7', $health, true) || !in_array('containers: 2', $health, true)) {
    throw new RuntimeException('One failing helper must not stop the others: ' . var_export($health, true));
  }
}
chmod("$root/boot/config/unreadable", 0755);

exec('rm -rf ' . escapeshellarg($root));
echo "diagnostics details tests passed\n";

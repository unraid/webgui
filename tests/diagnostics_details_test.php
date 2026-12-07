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

put("$root/etc/php-fpm.d/www.conf", "[www]\nuser = root\npm = ondemand\npm.max_children = 50\n;pm.start_servers = 9\nlisten = /var/run/php-fpm.sock\n");
assertSameLines(
  ['www.conf: pm = ondemand', 'www.conf: pm.max_children = 50'],
  diagnostics_details_phpfpm($root),
  'Only active pm settings are reported.'
);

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
$changes = diagnostics_details_boot_changes($root, $now);
sort($changes);
assertSameLines(
  [
    'boot files changed in last 24h: config/plugins/example.plugin: 1',
    'boot files changed in last 24h: config/shares: 1',
    'boot files changed in last 24h: config: 1',
  ],
  $changes,
  'Recent boot changes are counted per folder, without file names.'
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

exec('rm -rf ' . escapeshellarg($root));
echo "diagnostics details tests passed\n";

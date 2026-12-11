<?php
// Small read-only health details for diagnostics (system/health.txt).
// Every function takes a root prefix so it can be tested against fixture files.
// Nothing here opens a disk device, so spun-down disks stay asleep. No file names, container
// names or addresses are printed: counts, modes, package names, plugin folder names and syslog
// program names; a listen address is reduced to its kind (see diagnostics_details_listen_kind).

function diagnostics_details_read($file)
{
  $text = @file_get_contents($file);
  return $text === false ? null : $text;
}

// Runs one helper. An exception or error in it gives one "unavailable" line instead of stopping
// the diagnostics run (health.txt and everything collected after it would be lost). Only the
// class name is printed: an exception message can hold a path or a file name.
function diagnostics_details_safe($label, callable $fn, ...$args)
{
  try {
    $out = $fn(...$args);
    return is_array($out) ? $out : ["$label: unavailable (no result)"];
  } catch (Throwable $e) {
    return ["$label: unavailable (" . get_class($e) . ")"];
  }
}

// The kind of a listen setting, never the address itself: "unix socket", "loopback",
// "all interfaces" or "one address". Takes "addr", "addr:port", "[v6]:port" or a bare port
// (php-fpm listens on all addresses for a bare port).
function diagnostics_details_listen_kind($value)
{
  $v = trim((string)$value, " \t\"'");
  if ($v === '') return 'not set';
  if ($v[0] === '/') return 'unix socket';
  if (ctype_digit($v)) return 'all interfaces';
  if (preg_match('/^\[(.*)\](:\d+)?$/', $v, $m)) $v = $m[1];
  elseif (substr_count($v, ':') === 1) $v = explode(':', $v)[0];
  $v = strtolower($v);
  if ($v === '*') return 'all interfaces';
  if ($v === 'localhost') return 'loopback';
  // compare addresses by value, not by spelling: 127.0.0.0/8 is all loopback, and ::ffff:127.0.0.2
  // or 0:0:0:0:0:0:0:1 are the same addresses written another way
  $bin = @inet_pton($v);
  if ($bin === false) return 'one address';
  if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
  if ($bin === str_repeat("\0", strlen($bin))) return 'all interfaces';
  if (strlen($bin) === 4 ? $bin[0] === "\x7f" : $bin === str_repeat("\0", 15) . "\x01") return 'loopback';
  return 'one address';
}

// Splits off the "rc=N" line a shell wrapper prints last. A missing line means the shell was
// killed (run() uses timeout -s9), which counts as a failure, not as an empty result.
function diagnostics_details_pop_rc(array &$lines)
{
  $last = array_pop($lines);
  return preg_match('/^rc=(\d+)$/', trim((string)$last), $m) ? (int)$m[1] : 137;
}

// Mount table size and cgroup counts: a growing mount table or many dying cgroups
// make df, runc and docker slow.
function diagnostics_details_mounts($root = '')
{
  $out = [];
  $mountinfo = diagnostics_details_read("$root/proc/self/mountinfo");
  $out[] = 'mountinfo lines: ' . ($mountinfo === null ? 'unavailable' : substr_count($mountinfo, "\n"));
  $stat = diagnostics_details_read("$root/sys/fs/cgroup/cgroup.stat");
  if ($stat === null) {
    $out[] = 'cgroup.stat: unavailable';
  } else {
    foreach (explode("\n", trim($stat)) as $line) {
      if (preg_match('/^(nr_descendants|nr_dying_descendants) (\d+)$/', trim($line), $m)) $out[] = "cgroup $m[1]: $m[2]";
    }
  }
  return $out;
}

// php-fpm process manager settings (the "max_children" warning itself is in the syslog).
// Pool files are numbered in name order ("pool 1", "pool 2"), not named: whoever adds a pool
// chooses its file name.
function diagnostics_details_phpfpm($root = '')
{
  $out = [];
  $pool = 0;
  foreach (glob("$root/etc/php-fpm.d/*.conf") ?: [] as $file) {
    $pool++;
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
      if (!preg_match('/^\s*(pm(\.[a-z_]+)?|request_terminate_timeout)\s*=\s*(\S+)/', $line, $m)) continue;
      // pm.status_listen can be ip:port: print its kind only. Other values are printed when they
      // are a number, a duration or a pm mode, otherwise only that they are set.
      if (substr($m[1], -7) === '_listen') $value = diagnostics_details_listen_kind($m[3]);
      elseif (preg_match('/^(\d+[smhd]?|static|dynamic|ondemand)$/', $m[3])) $value = $m[3];
      else $value = '(set)';
      $out[] = "pool $pool: $m[1] = $value";
    }
  }
  return $out ?: ['php-fpm pool settings: unavailable'];
}

// Writes to the boot device since boot, from kernel counters (no device access).
function diagnostics_details_boot_writes($root = '')
{
  $mounts = diagnostics_details_read("$root/proc/mounts");
  if ($mounts === null || !preg_match('#^/dev/([a-z]+)\d*\s+/boot\s#m', $mounts, $m)) return ['boot device: unknown'];
  $dev = $m[1];
  $stats = diagnostics_details_read("$root/proc/diskstats");
  if ($stats !== null && preg_match('/^\s*\d+\s+\d+\s+' . preg_quote($dev, '/') . '\s+(.*)$/m', $stats, $s)) {
    $f = preg_split('/\s+/', trim($s[1]));
    // fields after the name: reads, reads merged, sectors read, ms reading, writes, writes merged, sectors written
    return ["boot device writes since boot: " . ($f[4] ?? '?') . " requests, " . (isset($f[6]) ? round($f[6] * 512 / 1048576, 1) : '?') . " MiB"];
  }
  return ['boot device writes: unavailable'];
}

// Files changed on the boot device in the last 24 hours, counted per folder (plugin folders by
// name, config folders by their first two path parts). No file names. Only folders the webGUI
// itself creates or reads are named: the top-level folders below and the config folders in
// $configKnown. Any other folder is counted as "(other folder)", since a user may name it after
// anything. The boot device is FAT, so names are matched without regard to case.
function diagnostics_details_boot_changes($root = '', $now = null, $days = 1,
  $known = ['config', 'syslinux', 'EFI', 'EFI-', 'grub', 'logs', 'previous', 'extra', 'plugins', 'packages', 'unRAID5'],
  $configKnown = ['plugins', 'plugins-nextboot', 'plugins-stale', 'plugins-error', 'plugins-removed', 'shares', 'pools',
    'ssl', 'ssh', 'wireguard', 'modprobe.d', 'rsyslog.d', 'udev', 'history', 'default'])
{
  $now = $now ?? time();
  $base = "$root/boot";
  if (!is_dir($base)) return ['boot changes: unavailable'];
  $top = array_combine(array_map('strtolower', $known), $known);
  $sub = array_combine(array_map('strtolower', $configKnown), $configKnown);
  $count = [];
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $file) {
    if (!$file->isFile() || $file->getMTime() < $now - $days * 86400) continue;
    $rel = explode('/', substr($file->getPathname(), strlen($base) + 1));
    $first = $top[strtolower($rel[0])] ?? null;
    $second = count($rel) > 2 && $first === 'config' ? ($sub[strtolower($rel[1])] ?? '(other folder)') : null;
    if (count($rel) == 1) $key = '(top level)';
    elseif ($first === null) $key = '(other folder)';
    elseif ($second === 'plugins' && count($rel) > 3) $key = "config/plugins/$rel[2]";
    elseif ($second !== null) $key = "config/$second";
    else $key = $first;
    $count[$key] = ($count[$key] ?? 0) + 1;
  }
  arsort($count);
  $out = [];
  foreach ($count as $key => $n) $out[] = "boot files changed in last 24h: $key: $n";
  return $out ?: ['boot files changed in last 24h: none'];
}

// Which installed packages provide shared runtimes. Two owners of one command mean
// that removing one plugin can remove the command for another.
function diagnostics_details_runtime_owners($root = '', $commands = ['python3', 'pip3', 'perl', 'snmpd', 'vnstat', 'node'])
{
  $owners = [];
  foreach (glob("$root/var/lib/pkgtools/packages/*") ?: [] as $record) {
    $files = @file($record, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($commands as $cmd) {
      if (in_array("usr/bin/$cmd", $files, true) || in_array("usr/sbin/$cmd", $files, true)) $owners[$cmd][] = basename($record);
    }
  }
  $out = [];
  foreach ($commands as $cmd) $out[] = "$cmd: " . (isset($owners[$cmd]) ? implode(', ', $owners[$cmd]) : 'no package record');
  return $out;
}

// Owner and mode of system folders. sshd refuses key logins if / or /usr is not root-owned.
function diagnostics_details_system_dirs($root = '')
{
  $out = [];
  foreach (['/', '/usr', '/usr/local', '/etc', '/root'] as $dir) {
    $st = @stat($root . $dir);
    $out[] = $st === false ? "$dir: unavailable" : sprintf('%s: %o uid=%d gid=%d', $dir, $st['mode'] & 07777, $st['uid'], $st['gid']);
  }
  return $out;
}

// Shell commands for the two docker queries. Each runs as one `sh -c` so the timeout run()
// puts in front covers every stage (in a plain pipeline it covers the first command only),
// stderr is dropped so a client warning is not read as a container, and the exit status of
// the docker commands is printed last as "rc=N" (run() only sees the status of the shell).
function diagnostics_details_docker_commands()
{
  $status = "docker ps -a --format '{{.Status}}' 2>/dev/null; echo \"rc=\$?\"";
  $restarts = "ids=\$(docker ps -aq 2>/dev/null) || { echo \"rc=\$?\"; exit 0; }; "
    . "[ -z \"\$ids\" ] || echo \"\$ids\" | xargs docker inspect --format '{{.RestartCount}}' 2>/dev/null; echo \"rc=\$?\"";
  return ['status' => 'sh -c ' . escapeshellarg($status), 'restarts' => 'sh -c ' . escapeshellarg($restarts)];
}

// Container states from `docker ps -a --format '{{.Status}}'` and restart counts from
// `docker inspect --format '{{.RestartCount}}'`. No container names.
function diagnostics_details_docker($statusLines, $restartLines, $statusExit = 0, $restartExit = 0)
{
  // a failed or killed `docker ps` must not read as "no containers"
  if ($statusExit !== 0) return ["containers: unknown, docker ps failed (exit $statusExit)"];
  $states = ['running' => 0, 'restarting' => 0, 'exited' => 0, 'other' => 0, 'unhealthy' => 0, 'healthy' => 0];
  $total = 0;
  foreach ($statusLines as $status) {
    $status = trim($status);
    if ($status === '') continue;
    $total++;
    if (stripos($status, 'Up ') === 0) $states['running']++;
    elseif (stripos($status, 'Restarting') === 0) $states['restarting']++;
    elseif (stripos($status, 'Exited') === 0) $states['exited']++;
    else $states['other']++;
    if (stripos($status, '(unhealthy)') !== false) $states['unhealthy']++;
    elseif (stripos($status, '(healthy)') !== false) $states['healthy']++;
  }
  $restarts = array_map('intval', array_filter(array_map('trim', $restartLines), 'is_numeric'));
  rsort($restarts);
  $out = ["containers: $total"];
  foreach ($states as $state => $n) $out[] = "containers $state: $n";
  // "none" only for a query that worked; a failed one must not read as "no restarts"
  if ($restartExit !== 0) $out[] = "highest restart counts: unknown, query failed (exit $restartExit)";
  else $out[] = 'highest restart counts: ' . ($restarts ? implode(' ', array_slice($restarts, 0, 5)) : 'none');
  return $out;
}

// Syslog lines per program in the current syslog, before the diagnostics truncate it.
function diagnostics_details_syslog_sources($file, $top = 10)
{
  $count = [];
  $fh = @fopen($file, 'r');
  if (!$fh) return ['syslog sources: unavailable'];
  while (($line = fgets($fh)) !== false) {
    if (preg_match('/^\S+\s+\d+\s+[\d:]{8}\s+\S+\s+([^:\[\s]+)/', $line, $m)) $count[$m[1]] = ($count[$m[1]] ?? 0) + 1;
  }
  fclose($fh);
  arsort($count);
  $out = [];
  foreach (array_slice($count, 0, $top, true) as $prog => $n) $out[] = "syslog lines from $prog: $n";
  return $out ?: ['syslog sources: none'];
}

// NUT mode and driver names only; never upsd.users or passwords.
function diagnostics_details_nut($root = '')
{
  $conf = diagnostics_details_read("$root/etc/nut/nut.conf");
  if ($conf === null) return [];
  $out = [];
  if (preg_match('/^\s*MODE\s*=\s*"?([a-z]+)/m', $conf, $m)) $out[] = "NUT mode: $m[1]";
  $ups = diagnostics_details_read("$root/etc/nut/ups.conf") ?? '';
  if (preg_match_all('/^\s*driver\s*=\s*"?([A-Za-z0-9_-]+)/m', $ups, $d)) $out[] = 'NUT drivers: ' . implode(', ', $d[1]);
  $upsd = diagnostics_details_read("$root/etc/nut/upsd.conf") ?? '';
  if (preg_match_all('/^\s*LISTEN\s+(\S+)/m', $upsd, $l)) {
    $kinds = array_map('diagnostics_details_listen_kind', $l[1]);
    $out[] = 'NUT listens on: ' . implode(', ', array_unique($kinds));
  }
  return $out;
}

// All health lines. Each helper runs on its own (diagnostics_details_safe), so one that fails
// gives an "unavailable" line and the others still report. $run is the diagnostics run():
// ($cmd, &$out, $timeout).
function diagnostics_details_health($run, $root = '', $docker = true)
{
  $health = [];
  foreach ([
    ['mounts', 'diagnostics_details_mounts', [$root]],
    ['php-fpm pool settings', 'diagnostics_details_phpfpm', [$root]],
    ['boot device writes', 'diagnostics_details_boot_writes', [$root]],
    ['boot files changed in last 24h', 'diagnostics_details_boot_changes', [$root]],
    ['runtime owners', 'diagnostics_details_runtime_owners', [$root]],
    ['system folders', 'diagnostics_details_system_dirs', [$root]],
    ['syslog sources', 'diagnostics_details_syslog_sources', ["$root/var/log/syslog"]],
    ['NUT', 'diagnostics_details_nut', [$root]],
  ] as [$label, $fn, $args]) {
    $health = array_merge($health, diagnostics_details_safe($label, $fn, ...$args));
  }
  if ($docker) {
    $health = array_merge($health, diagnostics_details_safe('containers', function () use ($run) {
      $cmd = diagnostics_details_docker_commands();
      $status = $restarts = [];
      $run($cmd['status'], $status, 10);
      $statusExit = diagnostics_details_pop_rc($status);
      $run($cmd['restarts'], $restarts, 10);
      $restartExit = diagnostics_details_pop_rc($restarts);
      return diagnostics_details_docker($status, $restarts, $statusExit, $restartExit);
    }));
  }
  return $health;
}

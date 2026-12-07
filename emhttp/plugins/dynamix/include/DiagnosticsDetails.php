<?php
// Small read-only health details for diagnostics (system/health.txt).
// Every function takes a root prefix so it can be tested against fixture files.
// Nothing here opens a disk device, so spun-down disks stay asleep, and nothing
// prints names, addresses or file names: only counts, modes and package names.

function diagnostics_details_read($file)
{
  $text = @file_get_contents($file);
  return $text === false ? null : $text;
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
function diagnostics_details_phpfpm($root = '')
{
  $out = [];
  foreach (glob("$root/etc/php-fpm.d/*.conf") ?: [] as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
      if (preg_match('/^\s*(pm(\.[a-z_]+)?|request_terminate_timeout)\s*=\s*(\S+)/', $line, $m)) $out[] = basename($file) . ": $m[1] = $m[3]";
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

// Files changed on the boot device in the last 24 hours, counted per folder
// (plugin folders by name, other folders by their first two path parts). No file names.
function diagnostics_details_boot_changes($root = '', $now = null, $days = 1)
{
  $now = $now ?? time();
  $base = "$root/boot";
  if (!is_dir($base)) return ['boot changes: unavailable'];
  $count = [];
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $file) {
    if (!$file->isFile() || $file->getMTime() < $now - $days * 86400) continue;
    $rel = explode('/', substr($file->getPathname(), strlen($base) + 1));
    if (($rel[0] ?? '') === 'config' && ($rel[1] ?? '') === 'plugins' && count($rel) > 3) $key = "config/plugins/$rel[2]";
    elseif (count($rel) > 2) $key = "$rel[0]/$rel[1]";
    elseif (count($rel) == 2) $key = $rel[0];
    else $key = '(top level)';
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

// Container states from `docker ps -a --format '{{.Status}}'` and restart counts from
// `docker inspect --format '{{.RestartCount}}'`. No container names.
function diagnostics_details_docker($statusLines, $restartLines, $statusExit = 0)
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
  $out[] = 'highest restart counts: ' . ($restarts ? implode(' ', array_slice($restarts, 0, 5)) : 'none');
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
    $kinds = array_map(function ($a) {
      if ($a === '0.0.0.0' || $a === '::' || $a === '*') return 'all interfaces';
      if ($a === '127.0.0.1' || $a === '::1' || $a === 'localhost') return 'loopback';
      return 'one address';
    }, $l[1]);
    $out[] = 'NUT listens on: ' . implode(', ', array_unique($kinds));
  }
  return $out;
}

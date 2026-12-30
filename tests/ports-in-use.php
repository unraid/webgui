#!/usr/bin/env php
<?php
declare(strict_types=1);

// The layout and every .page file share one variable scope, and exec() appends to an existing array.
$plugin = dirname(__DIR__).'/emhttp/plugins/dynamix';

function between(string $file, string $from, string $to): string {
  $source = file_get_contents($file);
  $start = strpos($source, $from);
  $end = $start === false ? false : strpos($source, $to, $start);
  if ($end === false) throw new RuntimeException("Missing '$from' in $file.");
  return substr($source, $start, $end - $start);
}
function _var($name, $key = null, $default = '') {return $name[$key] ?? $default;}
function my_explode($split, $text, $count = 2) {return array_pad(explode($split, $text, $count), $count, '');}
function ipaddr($name) {return '192.0.2.10';}
function plain($ip) {return str_replace(['[',']'], '', $ip);}

$directory = sys_get_temp_dir().'/ports-in-use-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$processes = "101 /usr/bin/php -q /usr/local/emhttp/webGui/nchan/update_1\n"
  ."102 /usr/bin/ttyd -d0 -t theme={'background':'black'} -t fontSize 15 -i /var/run/syslog.sock /usr/local/emhttp/webGui/scripts/run_cmd tail -f /var/log/syslog\n";
$sockets = "sshd 1 root 3u IPv4 1 0t0 TCP *:22 (LISTEN)\n"
  ."nginx 2 root 3u IPv4 1 0t0 TCP 192.0.2.10:80 (LISTEN)\n"
  ."smbd 3 root 3u IPv6 1 0t0 TCP *:445 (LISTEN)\n"
  ."nginx 2 root 4u IPv6 1 0t0 TCP [2001:646:8a2e::10]:9443 (LISTEN)\n"
  ."redis 4 root 3u IPv4 1 0t0 TCP 127.0.0.1:6379 (LISTEN)\n";
foreach (['pgrep' => $processes, 'lsof' => $sockets] as $name => $text) {
  file_put_contents("$directory/$name.txt", $text);
  file_put_contents("$directory/$name", "#!/bin/sh\ncat '$directory/$name.txt'\n");
  chmod("$directory/$name", 0700);
}
$path = getenv('PATH');
putenv("PATH=$directory:$path");

$failures = [];
try {
  $docroot = '/usr/local/emhttp';
  eval(between("$plugin/include/DefaultPageLayout.php", '// scan the process table once', 'foreach ($running as $row)'));
  if (!isset($alive["$docroot/webGui/nchan/update_1"])) $failures[] = 'The layout did not find a running script.';
  if (!empty($output)) $failures[] = 'The layout leaves its process list in $output.';

  foreach (['ManagementAccess.page', 'SyslogSettings.page'] as $page) {
    $setup = between("$plugin/$page", '// Get ports in use', '?>');
    $script = between("$plugin/$page", '  var portsInUse = ', "\n");
    $var = ['BIND_MGT' => 'no'];
    $addr = '192.0.2.10';
    $output = [...explode("\n", trim($processes)), 'other.page:9999']; // left behind by another page
    eval($setup);
    ob_start();
    eval('?>'.$script);
    $line = trim(ob_get_clean());
    $ports = json_decode(preg_replace('/^var portsInUse = |;$/', '', $line));
    if (is_array($ports)) sort($ports);
    if ($ports !== [22, 80, 445, 9443]) $failures[] = "$page rendered: $line";

    // Run the page's own comparison: form values are strings, the list holds integers.
    $check = between("$plugin/$page", 'portsInUse.includes(', ') ');
    foreach (['445' => 'true', '646' => 'false'] as $port => $expected) {
      $code = "$line const newport = '$port', userPort = '$port'; console.log($check);";
      $result = trim((string)shell_exec('node -e '.escapeshellarg($code).' 2>&1'));
      if ($result !== $expected) $failures[] = "$page port $port in use: $result";
    }
  }
} finally {
  putenv("PATH=$path");
  array_map('unlink', glob("$directory/*"));
  rmdir($directory);
}

if ($failures) {
  fwrite(STDERR, implode("\n", $failures)."\n");
  exit(1);
}
echo "Ports-in-use regression tests passed.\n";

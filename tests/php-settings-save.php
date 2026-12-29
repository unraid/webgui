#!/usr/bin/env php
<?php
declare(strict_types=1);

// Posts the PHP Settings form's own hidden fields to its own address, in a temporary root.

function check(bool $ok, string $message): void
{
  if (!$ok) throw new RuntimeException($message);
}

function post(string $root, string $script, array $post): array
{
  $code = '$_SERVER["DOCUMENT_ROOT"] = $argv[1]; $_POST = json_decode($argv[3], true);'
    .'register_shutdown_function(function () { fwrite(STDERR, "status=".(http_response_code() ?: 200)); });'
    .'chdir($argv[1]); require $argv[1].$argv[2];';
  $process = proc_open(
    [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'display_errors=stdout', '-r', $code, "$root/emhttp", $script, json_encode($post)],
    [1 => ['pipe', 'w'], 2 => ['file', "$root/stderr", 'w']], $pipes
  );
  $output = stream_get_contents($pipes[1]);
  proc_close($process);
  check(!preg_match('/(?:Fatal|Parse) error: .*/', $output, $error), 'The handler crashed: '.($error[0] ?? ''));
  preg_match('/status=(\d+)/', file_get_contents("$root/stderr"), $match);
  return [$match[1] ?? 'none', $output];
}

$repo = dirname(__DIR__).'/emhttp';
$root = realpath(sys_get_temp_dir()).'/php-settings-save-'.bin2hex(random_bytes(8));
check(mkdir($root, 0700), 'Could not create the temporary root.');
register_shutdown_function(fn() => exec('rm -rf '.escapeshellarg($root)));

$include = "$root/emhttp/plugins/dynamix/include";
foreach ([$include, "$root/etc/php.d", "$root/boot/config"] as $dir) mkdir($dir, 0777, true);
symlink('plugins/dynamix', "$root/emhttp/webGui");
file_put_contents("$root/emhttp/update.htm", 'PROGRESS');
copy("$repo/plugins/dynamix/include/Wrappers.php", "$include/Wrappers.php");
$paths = ['/etc/php.d/' => "$root/etc/php.d/", '/boot/config' => "$root/boot/config"];
file_put_contents("$root/emhttp/update.php", strtr(file_get_contents("$repo/update.php"), $paths));
file_put_contents("$include/PHPsettings.php", strtr(file_get_contents("$repo/plugins/dynamix/include/PHPsettings.php"), $paths));

// Read the form's address and hidden fields from the page itself.
$ini = "$root/etc/php.d/errors-php.ini";
$page = file_get_contents("$repo/plugins/dynamix/PHPsettings.page");
check(preg_match('/<form [^>]*name="php_settings"[^>]*action="([^"]+)".*?<\/form>/s', $page, $form) === 1, 'The form was not found.');
preg_match_all('/<input type="hidden" name="([^"]+)" value="(.*?)">/', $form[0], $fields, PREG_SET_ORDER);
function _var($array, $key, $default = '') { return $array[$key] ?? $default; }
$hidden = function () use ($fields, $ini): array {
  $log = '/var/log/phplog';
  $conf = is_file($ini) ? parse_ini_file($ini) : [];
  $values = [];
  foreach ($fields as [, $name, $value]) {
    // Work out the value the way the page does.
    $values[$name] = preg_match('/^<\?=(.*)\?>$/', $value, $php) ? (string)eval("return $php[1];") : $value;
  }
  return $values;
};
check(preg_match('/<input type="checkbox" id="screenlog"[^>]*?<\?=(.*?)\?>/', $form[0], $checkbox) === 1, 'The checkbox was not found.');
$checked = function () use ($checkbox, $ini): string {
  $conf = is_file($ini) ? parse_ini_file($ini) : [];
  return eval("return $checkbox[1];") === 'checked' ? '1' : '0';
};
$save = fn(array $post) => post($root, $form[1], $post + $hidden());

// Every level the page is meant to offer saves, and the default level turns off on-screen errors.
$default = E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED;
foreach ([E_ALL, E_ERROR, E_WARNING, E_NOTICE, E_DEPRECATED, $default] as $level) {
  foreach (['0', '1'] as $display) {
    [$status, $output] = $save(['error_reporting' => (string)$level, 'display_errors' => $display]);
    check($status === '200', 'PHP settings were rejected.');
    check(str_contains($output, 'PROGRESS'), 'The progress page was not shown.');
    check(parse_ini_file($ini) === [
      'error_log' => '/var/log/phplog', 'display_startup_errors' => '0',
      'display_errors' => $level === $default ? '0' : $display, 'log_errors' => '1', 'error_reporting' => (string)$level,
    ], "PHP settings were not saved for level $level.");
  }
}

// Changing only the level works for any existing file, and saves what the checkbox shows.
// Clicking the checkbox runs JavaScript, which this test does not cover.
foreach (['display_errors=Off' => '0', 'display_errors=no' => '0', 'display_errors=' => '0', 'display_errors="0"' => '0', 'display_errors=On' => '1', 'display_errors=stderr' => '1', 'display_errors=stdout' => '1', 'log_errors=On' => '0', '' => '0'] as $existing => $display) {
  file_put_contents($ini, "$existing\n");
  check($checked() === $display, "The checkbox is wrong with '$existing' in the file.");
  check($save(['error_reporting' => (string)E_WARNING])[0] === '200', "PHP settings were rejected with '$existing' in the file.");
  $saved = parse_ini_file($ini);
  check($saved['error_reporting'] === (string)E_WARNING && $saved['display_errors'] === $display, "PHP settings were not saved with '$existing' in the file.");
}
unlink($ini);
check($save(['error_reporting' => (string)E_WARNING])[0] === '200' && is_file($ini), 'PHP settings were not saved without an existing file.');

// Values the page does not offer are refused, and the saved settings stay.
$before = file_get_contents($ini);
foreach ([['error_reporting' => '999'], ['error_reporting' => ''], ['error_reporting' => ['1']], ['error_reporting' => (string)E_ALL, 'display_errors' => '2'], ['error_reporting' => (string)E_ALL, 'display_errors' => '']] as $post) {
  check($save($post)[0] === '400', 'Accepted '.json_encode($post).'.');
  check(file_get_contents($ini) === $before, 'A refused save changed the settings.');
}

echo "PHP settings save test passed.\n";

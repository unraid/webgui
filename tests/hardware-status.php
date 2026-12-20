<?php
/* Copyright 2026, Lime Technology. Licensed under GPL-2.0. */

if (($argv[1] ?? '') === '--fixture') {
  $fixture = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
  $docroot = getcwd();
  $_POST = $fixture['post'] ?? [];

  function exec(string $command, ?array &$output = null, ?int &$status = null): string|false {
    global $fixture;
    foreach ($fixture['commands'] as $prefix => $response) {
      if (str_starts_with($command, $prefix)) {
        $output = $response['rows'] ?? [];
        $status = $response['status'] ?? 0;
        return $response['result'] ?? ($output ? end($output) : '');
      }
    }
    throw new RuntimeException('Unexpected command in fixture: '.$command);
  }
  function shell_exec(string $command): string {
    if (!str_starts_with($command, '/sbin/btrfs fi usage -T ')) {
      throw new RuntimeException('Unexpected shell command in fixture: '.$command);
    }
    return '';
  }
  function file_exists(string $path): bool {
    return $path === '/var/run/apcupsd.pid';
  }
  function sleep(int $seconds): void {
    exit(0); // The dashboard has published its first update.
  }

  $disk = ['fsStatus' => 'Mounted', 'fsMountpoint' => '/mnt/test'];
  $tag = 'test';
  require_once "$docroot/webGui/include/Wrappers.php";
  require_once "$docroot/webGui/include/Translations.php";
  require $argv[2];
  exit;
}

function check(bool $passed, string $message): void {
  if (!$passed) throw new RuntimeException($message);
}

function render(string $source, string $root, array $commands, array $post = []): string {
  $process = proc_open([
    PHP_BINARY, '-n', '-d', 'short_open_tag=1', '-d', 'display_errors=stderr',
    '-d', 'error_reporting=-1', '-d', 'disable_functions=exec,shell_exec,file_exists,sleep,_',
    __FILE__, '--fixture', $source,
  ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root);
  check(is_resource($process), 'Could not start the PHP fixture');
  fwrite($pipes[0], json_encode(['commands' => $commands, 'post' => $post], JSON_THROW_ON_ERROR));
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  $errors = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  check(proc_close($process) === 0 && $errors === '', basename($source)." failed:\n".$errors);
  return $output;
}

$root = realpath(sys_get_temp_dir()).'/webgui-hardware-status-'.bin2hex(random_bytes(8));
$include = "$root/webGui/include";
mkdir($include, 0700, true);
$plugins = dirname(__DIR__).'/emhttp/plugins';

try {
  file_put_contents("$include/Wrappers.php", <<<'PHP'
<?php
function _var(&$data, $key, $default = '') { return $data[$key] ?? $default; }
function get_value(&$data, $key, $default) { return _var($data, $key, $default); }
function port_name($value) { return $value; }
function parse_plugin_cfg($name, $sections = false) {
  return $name === 'dynamix' ? ['display' => ['hot' => 45, 'max' => 55], 'locale' => '']
    : ['OVERRIDE_UPS_CAPACITY' => 0, 'BATTERYLEVEL' => 10, 'MINUTES' => 5];
}
PHP);
  file_put_contents("$include/Helpers.php", '<?php require_once __DIR__."/Wrappers.php";');
  file_put_contents("$include/Translations.php", '<?php function _($text) { return $text; }');
  file_put_contents("$include/Preselect.php", '<?php $numbers = "";');
  file_put_contents("$include/CustomMerge.php", '');
  file_put_contents("$include/publish.php", <<<'PHP'
<?php
function publish_noDupe($channel, $payload) {
  if ($channel !== 'apcups') throw new RuntimeException('Unexpected status channel');
  echo $payload;
}
function ping($channel) {}
PHP);

  $details = "$plugins/dynamix.apcupsd/include/UPSstatus.php";
  $dashboard = "$plugins/dynamix/nchan/ups_status";
  $valid = [
    'MODEL : Test UPS', 'STATUS : ONLINE', 'BCHARGE : 0.0', 'TIMELEFT : 12.6',
    'NOMPOWER : 450', 'LOADPCT : 10.0', 'OUTPUTV : 120', 'NOMINV : 120', 'LINEFREQ : 60',
  ];
  $units = ['', '', ' Percent', ' Minutes', ' Watts', ' Percent', ' Volts', ' Volts', ' Hz'];
  $withUnits = array_map(static fn($row, $unit) => $row.$unit, $valid, $units);
  $api = json_decode(render($details, $root, ['/sbin/apcaccess' => ['rows' => $withUnits]]), true, flags: JSON_THROW_ON_ERROR);
  $stream = json_decode(render($dashboard, $root, ['/sbin/apcaccess -u' => ['rows' => $valid]]), true, flags: JSON_THROW_ON_ERROR);
  $expected = ['Test UPS', 'Online', '0 %', '13 minutes', '450 W', '45 W (10 %)', '120 V ~ 60 Hz'];
  check(array_column($api['summary'], 'text') === $expected, 'UPS details must preserve numeric readings, including zero');
  check(array_map('strip_tags', $stream) === $expected, 'UPS dashboard must preserve numeric readings, including zero');

  $invalid = [
    'MODEL : Test UPS', 'BCHARGE : N/A', 'TIMELEFT :', 'NOMPOWER : unknown',
    'LOADPCT : N/A', 'OUTPUTV : N/A', 'NOMINV : N/A', 'LINEFREQ : N/A', 'STATUS : ONLINE',
  ];
  $api = json_decode(render($details, $root, ['/sbin/apcaccess' => ['rows' => $invalid]]), true, flags: JSON_THROW_ON_ERROR);
  $stream = json_decode(render($dashboard, $root, ['/sbin/apcaccess -u' => ['rows' => $invalid]]), true, flags: JSON_THROW_ON_ERROR);
  $expected = ['Test UPS', 'Online', '-', '-', '-', '-', '-'];
  check(array_column($api['summary'], 'text') === $expected, 'UPS details must leave unavailable readings blank');
  check(array_map('strip_tags', $stream) === $expected, 'UPS dashboard must keep publishing when readings are unavailable');
  check($api['details'][1] === ['key' => 'BCHARGE', 'value' => 'N/A'], 'UPS details must retain the raw reading');

  $smart = "$plugins/dynamix/include/SmartInfo.php";
  foreach ([
    ['7%', [], '93 %'],
    ['100%', [], '0 %'],
    ['N/A', ['Percentage used endurance indicator: 7%'], '93 %'],
    ['N/A', ['231 SSD_Life_Left 0x0000 7 Percentage Used Endurance Indicator'], '93 %'],
    ['N/A', ['Percentage Used Endurance Indicator', 'Percentage used endurance indicator: N/A'], null],
  ] as [$value, $fallback, $remaining]) {
    $html = render($smart, $root, [
      'smartctl -n standby -A ' => ['rows' => ["Percentage Used: $value"]],
      'smartctl -n standby -l ssd ' => ['rows' => $fallback],
    ], ['cmd' => 'attributes', 'port' => 'test']);
    check(str_contains($html, "Percentage used</td><td colspan='8'>$value"), 'SMART must still render the attributes');
    $label = "SSD endurance remaining</td><td colspan='8'>";
    check($remaining === null ? !str_contains($html, $label) : str_contains($html, "$label$remaining</td>"),
      "Unexpected SMART endurance result for $value");
  }

  $page = file_get_contents("$plugins/dynamix/DeviceInfo.page");
  $form = strpos($page, '<form markdown="1"', strpos($page, '_(Balance Status)_'));
  $close = strpos($page, '</form>', $form) + strlen('</form>');
  file_put_contents("$root/balance.php", substr($page, $form, $close - $form));
  foreach ([
    ['25.24', '25.2 % --- _(Full Balance recommended)_'],
    ['75.5', '75.5 % --- _(No Balance required)_'],
    ['0', '0 % --- _(No Balance required)_'],
    ['N/A', '_(Not available)_'],
    [false, '_(Not available)_'],
  ] as [$reading, $expected]) {
    $html = render("$root/balance.php", $root, [
      "$root/webGui/scripts/btrfs_balance status " => ['rows' => ['No balance found'], 'status' => 1],
      '/sbin/btrfs fi usage ' => ['result' => $reading],
    ]);
    check(str_contains($html, $expected), 'Btrfs usage message is incorrect');
    check(str_contains($html, 'value="_(Balance)_"'), 'The balance controls must still render');
    if (!is_numeric($reading)) {
      check(!str_contains($html, 'Balance recommended') && !str_contains($html, 'Balance required'),
        'An unknown usage reading must not generate a balance recommendation');
    }
  }
  echo "Hardware status fixtures passed\n";
} finally {
  foreach (glob("$include/*.php") as $file) unlink($file);
  if (is_file("$root/balance.php")) unlink("$root/balance.php");
  rmdir($include);
  rmdir("$root/webGui");
  rmdir($root);
}

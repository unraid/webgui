<?php
// Run with php -d short_open_tag=1 tests/docker-template-values.php.
require dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/Helpers.php';

$subnet = ['bridge' => true];
$docroot = '/usr/local/emhttp';
$var = ['timeZone' => 'UTC', 'NAME' => 'test-host'];
set_error_handler(function ($severity, $message, $file, $line) {
  if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line);
  return true;
});

require __DIR__.'/fixtures/docker-template-values.php';

function check($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}

function assertRejected($xml, $label, $field = null) {
  foreach (['xmlToVar', 'xmlToCommand'] as $parse) {
    try {
      $parse($xml);
    } catch (DockerTemplateValueException $e) {
      if ($field !== null) check(str_contains($e->getMessage(), $field), "$label: error must identify the affected field");
      continue;
    }
    throw new RuntimeException("$label: $parse accepted a modified value");
  }
}

$extra = '--health-cmd="true >/dev/null 2>&1"';
$xml = templateXml($extra, 'normal-argument', 'plain & "quoted"');
$parsed = xmlToVar($xml);
check($parsed['ExtraParams'] === $extra, 'Ordinary redirections must survive serialization');
check($parsed['PostArgs'] === 'normal-argument', 'Plain post arguments must survive');
check($parsed['Config'][0]['Value'] === 'plain & "quoted"', 'Quotes and ampersands must survive');
check($parsed['Config'][0]['Default'] === 'fallback', 'Plain default must survive');
[$command] = xmlToCommand($xml);
check(str_contains($command, $extra), 'Generated command must retain ordinary redirections');
check(str_contains($command, escapeshellarg('plain & "quoted"')), 'Generated command must retain the accepted variable value');
$parsed = xmlToVar(templateXml('', '', '', 'ordinary fallback'));
check($parsed['Config'][0]['Value'] === 'ordinary fallback', 'An empty value uses its ordinary default');

assertRejected(templateXml($extra.' --label="note=<example>"'), 'Mixed extra parameters', 'ExtraParams');
assertRejected(templateXml('', 'note=<example>'), 'Post arguments');
$label = templatePost('', '', 'Sender <example>');
$label['confType'] = ['Label'];
assertRejected(postToXML($label), 'Restricted Config value');
$label['confValue'] = [''];
$label['confDefault'] = ['Sender <example>'];
assertRejected(postToXML($label), 'Restricted Config default');
check(xmlToVar(templateXml('', '', 'Sender <example>'))['Config'][0]['Value'] === 'Sender <example>',
  'Upstream literal variable value support is retained');
$choices = templatePost('', '', '', 'first|second');
check(validatePostedTemplateValues(postToXML($choices), $choices)['Config'][0]['Value'] === 'first',
  'Empty variable value still uses the first configured choice');
assertRejected(templateXml('', '', 'plain', 'fallback', 'name<example>'), 'Config target');
assertRejected(templateXml('', '', 'one &amp; two'), 'Literal entity in Config value', 'Config #1 Value');
$spaced = '--label="note=one  two"  --health-cmd="true 2>&1"';
$spacedXml = templateXml($spaced, 'normal  argument', 'one  two');
$parsed = xmlToVar($spacedXml);
check($parsed['Config'][0]['Value'] === 'one  two', 'Repeated spaces in config must survive parsing');
[$command] = xmlToCommand($spacedXml);
check(str_contains($command, escapeshellarg('one  two')), 'Repeated spaces in a quoted argument must survive generation');
check(str_contains($command, $spaced), 'Repeated spaces in ExtraParams must survive generation');
check(str_ends_with($command, 'normal  argument'), 'Repeated spaces in PostArgs must survive generation');
[$command] = xmlToCommand(templateXml('', '', '', 'one  two'));
check(str_contains($command, escapeshellarg('one  two')), 'Repeated spaces in a default value must survive generation');
assertRejected(templateXml("ordinary \tparameter"), 'Ambiguous whitespace in raw arguments', 'ExtraParams');
$literal = '--label="note=one &amp; two"';
check(xmlToVar(templateXml($literal))['ExtraParams'] === $literal, 'Accepted literal entity round-trips in ExtraParams');

// Exercise ordinary option groups together, without executing the command.
$driver = ['bridge'=>'bridge'];
function _var($array, $key, $default = '') { return $array[$key] ?? $default; }
$ordinary = templatePost('--restart=no', 'plain-argument', 'example-value');
$ordinary['contCPUset'] = '0,1';
$ordinary['contMemory'] = '256m';
$ordinary['contMyIP'] = '192.0.2.10';
foreach ([
  ['Label','demo.label','label-value',''],
  ['Port','80','8080','tcp'],
  ['Path','/data','/example/data','rw'],
  ['Device','','/dev/example',''],
] as [$type,$target,$value,$mode]) {
  $ordinary['confName'][] = $type;
  $ordinary['confTarget'][] = $target;
  $ordinary['confDefault'][] = '';
  $ordinary['confValue'][] = $value;
  $ordinary['confMode'][] = $mode;
  $ordinary['confDescription'][] = '';
  $ordinary['confType'][] = $type;
  $ordinary['confDisplay'][] = 'always';
  $ordinary['confRequired'][] = 'false';
  $ordinary['confMask'][] = 'false';
}
$ordinaryXml = postToXML($ordinary);
validatePostedTemplateValues($ordinaryXml, $ordinary);
[$command] = xmlToCommand($ordinaryXml);
$fragments = [
  "--name='value-test'", "--net='bridge'", "--ip='192.0.2.10'", "--cpuset-cpus='0,1'",
  "--memory='256m'", "-e 'DEMO'='example-value'", "-l 'demo.label'='label-value'",
  "-p '8080:80/tcp'", "-v '/example/data':'/data':'rw'", "--device='/dev/example'",
  "--restart=no", "-- 'example' plain-argument",
];
$last = -1;
foreach ($fragments as $fragment) {
  $position = strpos($command, $fragment);
  check($position !== false && $position > $last, 'Generated ordinary option groups must remain in order: '.$fragment);
  $last = $position;
}

$ts = simplexml_load_string($ordinaryXml);
$ts->TailscaleEnabled = 'true';
$ts->TailscaleHostname = 'test-node';
$ts->TailscaleUserspaceNetworking = 'true';
[$command] = xmlToCommand($ts->asXML());
check(str_contains($command, "--entrypoint='/opt/unraid/tailscale'"), 'Tailscale entrypoint retained');
check(str_contains($command, "-e TAILSCALE_HOSTNAME='test-node'"), 'Tailscale environment retained');
check(str_contains($command, "-e ORG_POSTARGS='plain-argument'"), 'Tailscale post arguments retained');

$macPost = templatePost('--mac-address=02:00:00:00:00:01 --restart=no');
$mac = validatePostedTemplateValues(postToXML($macPost), $macPost);
check($mac['MyMAC'] === '02:00:00:00:00:01' && $mac['ExtraParams'] === '--restart=no', 'Existing MAC normalization retained');

$repairFields = [];
$preview = xmlToVar(templateXml($extra.' --label="note=<example>"', '', 'one &amp; two'), $repairFields);
check(in_array('ExtraParams', $repairFields, true), 'Editor preview identifies affected parameters');
check(in_array('Config #1 Value', $repairFields, true), 'Editor preview identifies affected config row');
check(!str_contains($preview['ExtraParams'], '<example>'), 'Editor preview retains existing filtering');
$corrected = xmlToVar(templateXml($extra, '', 'corrected'));
check($corrected['ExtraParams'] === $extra, 'Corrected template can be accepted');


$file = tempnam(sys_get_temp_dir(), 'docker-template-test-');
try {
  file_put_contents($file, $xml);
  check(xmlToVar($file)['ExtraParams'] === $extra, 'Saved template preserves accepted values');
  file_put_contents($file, templateXml($extra.' --label="note=<example>"'));
  assertRejected($file, 'Saved template with modified values');
} finally {
  unlink($file);
}

echo "Docker template value regressions passed.\n";

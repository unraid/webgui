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

function templateXml($extra = '', $postArgs = '', $value = 'plain', $default = 'fallback', $target = 'DEMO') {
  $post = array_fill_keys([
    'contName','contRepository','contRegistry','contNetwork','contMyIP',
    'contShell','contSupport','contProject','contReadMe','contOverview',
    'contCategory','contWebUI','contTemplateURL','contIcon','contCPUset',
    'contDonateText','contDonateLink','contRequires','TSstatedir',
  ], '');
  $post['contName'] = 'value-test';
  $post['contRepository'] = 'example';
  $post['contNetwork'] = 'bridge';
  $post['contExtraParams'] = $extra;
  $post['contPostArgs'] = $postArgs;
  $post['confName'] = ['Demo'];
  $post['confTarget'] = [$target];
  $post['confDefault'] = [$default];
  $post['confValue'] = [$value];
  $post['confMode'] = [''];
  $post['confDescription'] = ['Example'];
  $post['confType'] = ['Variable'];
  $post['confDisplay'] = ['always'];
  $post['confRequired'] = ['false'];
  $post['confMask'] = ['false'];
  return postToXML($post);
}

function check($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}

function assertRejected($xml, $label) {
  foreach (['xmlToVar', 'xmlToCommand'] as $parse) {
    try {
      $parse($xml);
    } catch (DockerTemplateValueException $e) {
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

assertRejected(templateXml($extra.' --label="note=<example>"'), 'Mixed extra parameters');
assertRejected(templateXml('', 'note=<example>'), 'Post arguments');
assertRejected(templateXml('', '', 'Sender <example>'), 'Config value');
assertRejected(templateXml('', '', '', 'Sender <example>'), 'Config default');
assertRejected(templateXml('', '', 'plain', 'fallback', 'name<example>'), 'Config target');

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

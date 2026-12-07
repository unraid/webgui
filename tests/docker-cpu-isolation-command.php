#!/usr/bin/env php
<?php
require dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/Helpers.php';
$docroot = '/usr/local/emhttp';
$var = ['timeZone'=>'UTC','NAME'=>'Test'];
$driver = ['none'=>'none'];
$subnet = ['none'=>''];
foreach (['', '--', '--label sample=value --', '"--"', '--label "sample= --"'] as $extra) {
  $xml = new SimpleXMLElement('<Container version="2"/>');
  foreach ([
    'Name'=>'test','Repository'=>'busybox:1.37.0','Registry'=>'','Network'=>'none',
    'Privileged'=>'false','CPUset'=>'','ExtraParams'=>$extra,'PostArgs'=>'sleep 1',
    'MyIP'=>'','MyMAC'=>'','Shell'=>'sh','Support'=>'','Project'=>'','ReadMe'=>'',
    'Overview'=>'','Category'=>'','WebUI'=>'','TemplateURL'=>'','Icon'=>'',
    'DonateText'=>'','DonateLink'=>'','Requires'=>''
  ] as $key=>$value) $xml->addChild($key, htmlspecialchars($value, ENT_XML1));
  [$command] = xmlToCommand($xml->asXML());
  // Parse only this test's fixed, trusted command after replacing the Docker wrapper with printf.
  $args = explode("\n", trim(shell_exec(str_replace('/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/docker ', "printf '%s\\n' ", $command))));
  $separators = array_keys($args, '--', true);
  if (count($separators) !== 1 || array_slice($args, $separators[0]+1) !== ['busybox:1.37.0','sleep','1']) {
    throw new RuntimeException("Invalid repository boundary for ExtraParams '$extra': ".json_encode($args));
  }
}
echo "DockerMan image argument tests passed\n";

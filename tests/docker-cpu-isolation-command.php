#!/usr/bin/env php
<?php
require dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/Helpers.php';
$docroot = '/usr/local/emhttp';
$dir = sys_get_temp_dir().'/docker-cpu-command-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
$wrapper = dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/scripts/docker';
file_put_contents("$dir/docker", str_replace('/usr/bin/docker', "$dir/fake-docker", file_get_contents($wrapper)));
file_put_contents("$dir/fake-docker", "#!/bin/bash\nprintf '%s\\n' \"\$@\"\n");
file_put_contents("$dir/docker-cpu-isolation", "#!/bin/bash\nprintf '0,1,2'\n");
foreach (glob("$dir/*") as $file) chmod($file, 0700);
try {
  $var = ['timeZone'=>'UTC','NAME'=>'Test'];
  $driver = ['none'=>'none'];
  $subnet = ['none'=>''];
  foreach (['', '--', '--label sample=value --', '"--"', '--label "sample= --"', '--label sample=\\ --', '--label "--"'] as $extra) {
    $xml = new SimpleXMLElement('<Container version="2"/>');
    foreach ([
      'Name'=>'test','Repository'=>'busybox:1.37.0','Registry'=>'','Network'=>'none',
      'Privileged'=>'false','CPUset'=>'','ExtraParams'=>$extra,'PostArgs'=>'sleep 1',
      'MyIP'=>'','MyMAC'=>'','Shell'=>'sh','Support'=>'','Project'=>'','ReadMe'=>'',
      'Overview'=>'','Category'=>'','WebUI'=>'','TemplateURL'=>'','Icon'=>'',
      'DonateText'=>'','DonateLink'=>'','Requires'=>''
    ] as $key=>$value) $xml->addChild($key, htmlspecialchars($value, ENT_XML1));
    [$command] = xmlToCommand($xml->asXML());
    // Run the actual wrapper; only the Docker transport and CPU policy are fixtures.
    $args = explode("\n", trim(shell_exec(str_replace('/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/docker ', escapeshellarg("$dir/docker").' ', $command))));
    if (array_slice($args, -4) !== ['--','busybox:1.37.0','sleep','1'] ||
        !in_array('--cpuset-cpus=0,1,2', $args, true) ||
        !in_array('--label=net.unraid.docker.cpuset.default=0,1,2', $args, true) ||
        ($extra !== '--label "--"' && count(array_keys($args, '--', true)) !== 1)) {
      throw new RuntimeException("Invalid repository boundary for ExtraParams '$extra': ".json_encode($args));
    }
  }
  echo "DockerMan image argument tests passed\n";
} finally {
  foreach (glob("$dir/*") as $file) unlink($file);
  rmdir($dir);
}

#!/usr/bin/env php
<?php
// Template UUID: stored once per user template, set as the net.unraid.docker.uuid label,
// kept on edit and rename, new for a new container or a template copied by hand.
require dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/Helpers.php';
$docroot = '/usr/local/emhttp';
$var = ['timeZone'=>'UTC','NAME'=>'Test'];
$driver = ['none'=>'none'];
$subnet = ['none'=>''];
$dir = sys_get_temp_dir().'/docker-template-uuid-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);

function check($ok, $what) {
  if (!$ok) throw new RuntimeException("FAIL: $what");
}
function post($name) {
  return ['contName'=>$name,'contRepository'=>'busybox:1.37.0','contRegistry'=>'','contNetwork'=>'none',
    'contMyIP'=>'','contShell'=>'sh','contPrivileged'=>'','contSupport'=>'','contProject'=>'','contReadMe'=>'',
    'contOverview'=>'','contCategory'=>'','contWebUI'=>'','contTemplateURL'=>'','contIcon'=>'',
    'contExtraParams'=>'','contPostArgs'=>'','contCPUset'=>'','contDonateText'=>'','contDonateLink'=>'',
    'contRequires'=>'','TSstatedir'=>''];
}
function label($cmd) {
  return preg_match("/-l net\\.unraid\\.docker\\.uuid='([^']*)'/", $cmd, $m) ? $m[1] : '';
}

try {
  // new container: new UUID, in the XML and as a label
  $a = "$dir/my-a.xml";
  $uuid = templateUUIDFor($a, $a, $dir);
  check(isTemplateUUID($uuid), 'new UUID has the UUID form');
  $xml = postToXML(post('a'), true, $uuid);
  file_put_contents($a, $xml);
  check(getTemplateUUID($a) === $uuid, 'UUID stored in the template');
  [$cmd] = xmlToCommand($a);
  check(label($cmd) === $uuid, 'label set from the template');

  // edit (Apply): same UUID
  check(templateUUIDFor($a, $a, $dir) === $uuid, 'edit keeps the UUID');

  // rename a -> b: UUID of the source template
  $b = "$dir/my-b.xml";
  check(templateUUIDFor($a, $b, $dir) === $uuid, 'rename keeps the UUID');

  // template copied by hand: the copy gets a new UUID
  copy($a, $b);
  $c = templateUUIDFor($b, $b, $dir);
  check(isTemplateUUID($c) && $c !== $uuid, 'copied template gets a new UUID');
  unlink($b);

  // old template without the field: no label until saved, then a UUID
  $old = "$dir/my-old.xml";
  file_put_contents($old, postToXML(post('old')));
  check(getTemplateUUID($old) === '', 'old template has no UUID');
  [$cmd] = xmlToCommand($old);
  check(label($cmd) === '' && strpos($cmd, 'net.unraid.docker.uuid') === false, 'no label without a UUID');
  check(isTemplateUUID(templateUUIDFor($old, $old, $dir)), 'old template gets a UUID on save');

  // invalid or hostile values are ignored, never passed to the command line
  foreach (['', 'abc', "x' -v /:/host '", strtoupper($uuid).'0'] as $bad) {
    $tmp = "$dir/my-bad.xml";
    file_put_contents($tmp, str_replace("<Name>bad</Name>", "<Name>bad</Name><UUID>".htmlspecialchars($bad, ENT_XML1)."</UUID>", postToXML(post('bad'))));
    check(getTemplateUUID($tmp) === '', "invalid UUID '$bad' ignored");
    [$cmd] = xmlToCommand($tmp);
    check(strpos($cmd, 'net.unraid.docker.uuid') === false, "no label for invalid UUID '$bad'");
  }
  // upper case is accepted and stored lower case
  file_put_contents($tmp, str_replace("<Name>bad</Name>", "<Name>bad</Name><UUID>".strtoupper($uuid)."</UUID>", postToXML(post('bad'))));
  check(getTemplateUUID($tmp) === $uuid, 'upper case UUID read as lower case');
  echo "DockerMan template UUID tests passed\n";
} finally {
  foreach (glob("$dir/*") as $file) unlink($file);
  rmdir($dir);
}

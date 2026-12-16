<?php
// Local endpoint tests. All Docker operations are forbidden by the test doubles;
// template files, configuration and response bodies stay in a temporary fixture.
require dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/Helpers.php';
require __DIR__.'/fixtures/docker-template-values.php';

function check($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}

$repo = dirname(__DIR__);
$root = sys_get_temp_dir().'/docker-template-endpoints-'.bin2hex(random_bytes(8));
mkdir($root, 0700);

function fixture($name, $contents) {
  global $root;
  $path = "$root/$name";
  if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
  file_put_contents($path, $contents);
}

function endpoint($script, $post, $get = [], $socketUnavailable = false) {
  global $root, $repo;
  $process = proc_open(
    [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'display_errors=stderr',
      '-d', 'disable_functions=exec,popen,shell_exec,system,passthru,proc_open,stream_socket_client',
      "$root/run.php", $root, "$repo/$script", json_encode($post), json_encode($get), (string)$socketUnavailable],
    [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, $root
  );
  check(is_resource($process), 'Endpoint process must start');
  fclose($pipes[0]);
  $body = stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  $errors = stream_get_contents($pipes[2]);
  fclose($pipes[2]);
  check(proc_close($process) === 0, "Endpoint failed: $errors");
  check(preg_match('/^HTTP=(400|409|200)?\n$/D', $errors, $status), "Unexpected endpoint diagnostics: $errors");
  $status = (int)($status[1] ?? 200);
  return [$body, $status >= 400, $status];
}

try {
  fixture('run.php', <<<'RUN'
<?php
$docroot = $argv[1];
$_POST = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
$_GET = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
$socketUnavailable = $argv[5] === '1';
$_SERVER['REQUEST_METHOD'] = $_GET ? 'GET' : 'POST';
$_SERVER['DOCUMENT_ROOT'] = $docroot;
class TestThemeHelper { function isLightTheme() { return true; } }
$themeHelper = new TestThemeHelper();
$driver = ['bridge'=>'bridge'];
$tabbed = false;
register_shutdown_function(function () { fwrite(STDERR, 'HTTP='.http_response_code()."\n"); });
require $argv[2];
RUN);
  fixture('webGui/include/Helpers.php', <<<'STUB'
<?php
function _var($array, $key, $default = '') { return $array[$key] ?? $default; }
function lan_port(...$args) { return false; }
function parse_plugin_cfg(...$args) { return ['dockercfg'=>['DOCKER_AUTHORING_MODE'=>'no']]; }
function exec($command, &$output = null, &$status = null) {
  global $socketUnavailable;
  $fixtureProbe = $socketUnavailable && preg_match('/^(docker network ls |cat \/sys\/devices\/system\/cpu\/|grep -Pom2 )/', $command);
  $cpuFormatting = str_starts_with($command, "sed -ri 's/^(<CPUset)");
  if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !$fixtureProbe && !$cpuFormatting) throw new RuntimeException('Unexpected command execution');
  $output = [];
  $status = 1;
  return '';
}
function stream_socket_client($url, &$errno, &$errstr) {
  global $socketUnavailable;
  if (!$socketUnavailable || $url !== 'unix:///var/run/docker.sock') throw new RuntimeException('Unexpected socket connection');
  $errno = 2;
  $errstr = 'No such file or directory';
  trigger_error("Connection failed: $errstr", E_USER_WARNING);
  return false;
}
function mk_option($selected, $value, $label) { return '<option>'.htmlspecialchars($label).'</option>'; }
function my_explode($separator, $text) { return array_pad(explode($separator, $text, 2), 2, ''); }
function my_preg_split($pattern, $text) { return array_pad(preg_split($pattern, $text), 2, ''); }
function autov($path, ...$args) { return $path; }
function file_put_contents_atomic($path, $contents) { file_put_contents($path, $contents); }
STUB);
  file_put_contents("$root/webGui/include/Helpers.php", "\nrequire_once ".var_export("$repo/emhttp/webGui/include/Secure.php", true).";\n", FILE_APPEND);
  fixture('webGui/include/Wrappers.php', "<?php require_once __DIR__.'/Helpers.php';");
  fixture('webGui/include/Translations.php', '<?php');
  fixture('state/var.ini', "NAME=test-host\ntimeZone=UTC\ncsrf_token=test\n");
  fixture('plugins/dynamix.docker.manager/log.htm', '<div>Test log</div>');
  $dockerInclude = "$repo/emhttp/plugins/dynamix.docker.manager/include";
  fixture('plugins/dynamix.docker.manager/include/Helpers.php', '<?php require_once '.var_export("$dockerInclude/Helpers.php", true).';');
  fixture('plugins/dynamix.docker.manager/include/CpuIsolation.php', '<?php');
  fixture('plugins/dynamix.docker.manager/include/DockerClient.php', '<?php $productionDockerClient = '.var_export("$dockerInclude/DockerClient.php", true).";\n".<<<'STUB'
if ($socketUnavailable) require_once $productionDockerClient;
$dockerManPaths = ['templates-user' => "$docroot/templates", 'images' => "$docroot/images"];
if (!$socketUnavailable) {
require_once __DIR__.'/Helpers.php';
class DockerClient {
  function __construct(...$args) {}
  function getDockerContainers() {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') return [];
    return [['Name'=>'first','CPUset'=>'0'], ['Name'=>'second','CPUset'=>'0'], ['Name'=>'cpu-percent','CPUset'=>'0']];
  }
  function doesContainerExist($name) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new RuntimeException('Unexpected Docker action');
    return true;
  }
  function __call($name, $args) { throw new RuntimeException("Unexpected Docker call: $name"); }
}
class DockerUpdate {}
class DockerTemplates {
  function getUserTemplatePath($name) { global $docroot; return "$docroot/templates/my-$name.xml"; }
  function getUserTemplate($name, $requireUnique=false) {
    global $docroot;
    if ($name === 'cpu-percent') return "$docroot/templates/cpu/A%2BB.xml";
    $path = $this->getUserTemplatePath($name);
    return is_file($path) ? $path : false;
  }
  function getTemplates($type) {
    return $type === 'user' ? [['name'=>'my-value-test','path'=>$this->getUserTemplatePath('value-test')]] : [];
  }
  function getIcon(...$args) { return 'unused-icon'; }
}
class DockerUtil {
  static function custom() { return []; }
  static function network($custom) { return ['bridge' => true]; }
  static function cpus() { return ['0', '1']; }
  static function host() { return '127.0.0.1'; }
}
}
STUB);

  $create = 'emhttp/plugins/dynamix.docker.manager/include/CreateDocker.php';
  $bad = '--label="note=<example>"';
  $original = templateXml($bad);
  fixture('templates/my-value-test.xml', $original);
  $path = "$root/templates/my-value-test.xml";

  // Render the actual GET editor with test doubles, including the existing
  // filtered Settings payload and explicit repair control.
  [$body, $badRequest] = endpoint($create, [], ['xmlTemplate'=>"edit:$path"]);
  check(!$badRequest && str_contains($body, 'name="confirmTemplateRepair"'), 'Affected template opens in the editor with repair confirmation');
  $html = new DOMDocument();
  @$html->loadHTML($body);
  $xpath = new DOMXPath($html);
  check($xpath->query('//input[@name="confirmTemplateRepair" and @required and not(@checked)]')->length === 1, 'Repair checkbox must be unchecked and required');
  check(str_contains($body, 'Nothing has been saved.'), 'Editor explains that the preview is not persisted');
  check(str_contains($body, 'Extra Parameters') && !str_contains($body, '<example>'), 'Editor identifies the field without showing unfiltered markup');
  check(file_get_contents($path) === $original, 'Opening affected editor must not write template');
  [$body, $badRequest] = endpoint($create, [], ['xmlTemplate'=>"user:$path"]);
  @$html->loadHTML($body);
  $xpath = new DOMXPath($html);
  $source = $xpath->query('//input[@name="sourceTemplate"]')->item(0);
  $sourceHash = $xpath->query('//input[@name="sourceTemplateHash"]')->item(0)?->getAttribute('value');
  check(!$badRequest && $source?->getAttribute('value') === 'my-value-test.xml', 'User template picker must carry the reviewed source');
  check($sourceHash === hash('sha256', $original), 'Repair form must fingerprint the reviewed bytes');
  check($xpath->query('//input[@name="existingContainer"]')->length === 0, 'Picker must retain Add Container semantics');

  // Applying or saving a newly submitted invalid value cannot replace the
  // template, create a host directory or touch a container.
  $post = templatePost($bad);
  $post['confName'][] = 'Path';
  $post['confTarget'][] = '/data';
  $post['confDefault'][] = '';
  $post['confValue'][] = "$root/not-created";
  $post['confMode'][] = 'rw';
  $post['confDescription'][] = 'Test';
  $post['confType'][] = 'Path';
  $post['confDisplay'][] = 'always';
  $post['confRequired'][] = 'false';
  $post['confMask'][] = 'false';
  foreach ([false, true] as $dryRun) {
    $request = $post;
    if ($dryRun) $request['dryRun'] = 'true';
    [$body, $badRequest] = endpoint($create, $request);
    check($badRequest && str_contains($body, 'Extra Parameters'), 'Rejected submission must identify the field');
    check(file_get_contents($path) === $original, 'Rejected submission must not write template');
    check(!file_exists("$root/not-created"), 'Rejected submission must not create paths');
  }

  // A corrected preview cannot be saved accidentally, but can be saved after
  // the explicit confirmation. Dry run exercises the real template write only.
  $corrected = templatePost('--health-cmd="true 2>&1"', '', 'one  two');
  $corrected['sourceTemplate'] = $source->getAttribute('value');
  $corrected['sourceTemplateHash'] = $sourceHash;
  $corrected['dryRun'] = 'true';
  [$body, $badRequest] = endpoint($create, $corrected);
  check($badRequest && str_contains($body, 'Extra Parameters'), 'Unconfirmed repair must be refused');
  check(file_get_contents($path) === $original, 'Unconfirmed repair must not write template');
  // A create/import without an edit source cannot overwrite an affected
  // destination, even with a confirmation intended for another template.
  $other = $corrected;
  unset($other['sourceTemplate'], $other['sourceTemplateHash'], $other['existingContainer']);
  $other['confirmTemplateRepair'] = 'yes';
  [$body, $badRequest] = endpoint($create, $other);
  check($badRequest && str_contains($body, 'Extra Parameters'), 'Unreviewed affected destination must be refused');
  check(file_get_contents($path) === $original, 'Destination rejection must not write template');
  $corrected['confirmTemplateRepair'] = 'yes';
  $interveningEdit = postToXML(templatePost('', '', 'second revision'));
  fixture('templates/my-value-test.xml', $interveningEdit);
  foreach (['true', 'false'] as $dryRun) {
    [$body, , $status] = endpoint($create, array_replace($corrected, ['dryRun'=>$dryRun]));
    check($status === 409 && str_contains($body, 'changed after you opened it'), 'A stale repair form must report a conflict');
    check(file_get_contents($path) === $interveningEdit, 'A stale repair must preserve the intervening edit');
  }
  fixture('templates/my-value-test.xml', $original);
  $unrelated = $corrected;
  $unrelated['contName'] = 'other';
  fixture('templates/my-other.xml', $original);
  [$body, $badRequest] = endpoint($create, $unrelated);
  check($badRequest && file_get_contents("$root/templates/my-other.xml") === $original, 'Picker confirmation cannot overwrite another affected template');
  [$body, $badRequest] = endpoint($create, $corrected);
  check(!$badRequest && str_contains($body, '<h2>COMMAND:</h2>'), 'Confirmed correction must save in dry run');
  $subnet = ['bridge' => true];
  check(xmlToVar($path)['ExtraParams'] === $corrected['contExtraParams'], 'Confirmed correction must retain exact redirection');
  check(xmlToVar($path)['Config'][0]['Value'] === 'one  two', 'Confirmed correction must preserve repeated spaces');
  [$body, $badRequest] = endpoint($create, [], ['xmlTemplate'=>"edit:$path"]);
  check(!$badRequest && !str_contains($body, 'name="confirmTemplateRepair"'), 'Corrected template opens without a repair warning');

  $nested = templatePost($bad);
  $nested['contName'] = 'nested-value';
  fixture('templates/group/custom.xml', postToXML($nested));
  $nestedPath = "$root/templates/group/custom.xml";
  [$body, $badRequest] = endpoint($create, [], ['xmlTemplate'=>"user:$nestedPath"]);
  @$html->loadHTML($body);
  $xpath = new DOMXPath($html);
  $nestedSource = $xpath->query('//input[@name="sourceTemplate"]')->item(0)?->getAttribute('value');
  check(!$badRequest && $nestedSource === 'group/custom.xml', 'Picker carries the relative path of a nested user template');
  $nested = $corrected;
  $nested['contName'] = 'nested-value';
  $nested['sourceTemplate'] = $nestedSource;
  $nested['sourceTemplateHash'] = $xpath->query('//input[@name="sourceTemplateHash"]')->item(0)?->getAttribute('value');
  [$body, $badRequest] = endpoint($create, $nested);
  check(!$badRequest && xmlToVar($nestedPath)['ExtraParams'] === $nested['contExtraParams'], 'Confirmed repair updates the reviewed template in place');
  check(!is_file("$root/templates/my-nested-value.xml"), 'Nested repair must not create a duplicate template');

  foreach (['A&B.xml', 'A+B.xml', 'spaces [é].xml', "Owner's.xml", 'A%2BB.xml'] as $name) {
    fixture("templates/group/$name", postToXML(templatePost($bad)));
    parse_str(http_build_query(['xmlTemplate'=>"user:$root/templates/group/$name"]), $query);
    [$body, $badRequest] = endpoint($create, [], $query);
    @$html->loadHTML('<meta charset="utf-8">'.$body);
    $xpath = new DOMXPath($html);
    $source = $xpath->query('//input[@name="sourceTemplate"]')->item(0)?->getAttribute('value');
    check(!$badRequest && $source === "group/$name" && str_contains($body, 'name="confirmTemplateRepair"'), "Picker must open the exact path and show repair for $name");
    $repair = $corrected;
    $repair['sourceTemplate'] = $source;
    $repair['sourceTemplateHash'] = $xpath->query('//input[@name="sourceTemplateHash"]')->item(0)?->getAttribute('value');
    [$body, $badRequest] = endpoint($create, $repair);
    check(!$badRequest && xmlToVar("$root/templates/$source")['ExtraParams'] === $repair['contExtraParams'], "Confirmed repair must save in place for $name");
  }

  // A batch CPU assignment is all-or-nothing with respect to validation.
  // First template is valid; second must prevent both writes.
  $first = templatePost();
  $first['contName'] = 'first';
  $first['contCPUset'] = '0';
  $second = templatePost($bad);
  $second['contName'] = 'second';
  $second['contCPUset'] = '0';
  $firstXml = postToXML($first);
  $secondXml = postToXML($second);
  fixture('templates/my-first.xml', $firstXml);
  fixture('templates/my-second.xml', $secondXml);
  [$body] = endpoint('emhttp/plugins/dynamix/include/UpdateOne.php', [
    'data' => json_encode(['id'=>'ct','names'=>'first;second','cpus'=>['first:1'=>'on','second:1'=>'on'],'cores'=>[]])
  ]);
  $reply = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
  check(str_contains($reply['error'] ?? '', 'second') && str_contains($reply['error'] ?? '', 'Extra Parameters'), 'CPU rejection identifies the container and field');
  check(file_get_contents("$root/templates/my-first.xml") === $firstXml, 'Batch rejection must leave first template unchanged');
  check(file_get_contents("$root/templates/my-second.xml") === $secondXml, 'Batch rejection must leave second template unchanged');
  [$body] = endpoint('emhttp/plugins/dynamix/include/UpdateTwo.php', ['id'=>'ct','name'=>'second']);
  $reply = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
  check(str_contains($reply['error'] ?? '', 'second') && str_contains($reply['error'] ?? '', 'Extra Parameters'), 'Runtime CPU update must refuse invalid template');

  $cpuTemplate = $first;
  $cpuTemplate['contName'] = 'cpu-percent';
  fixture('templates/cpu/A%2BB.xml', postToXML($cpuTemplate));
  $sibling = postToXML(array_replace($first, ['contName'=>'cpu-plus', 'confValue'=>['sibling value']]));
  fixture('templates/cpu/A+B.xml', $sibling);
  [$body] = endpoint('emhttp/plugins/dynamix/include/UpdateOne.php', [
    'data' => json_encode(['id'=>'ct','names'=>'cpu-percent','cpus'=>['cpu-percent:1'=>'on'],'cores'=>[]])
  ]);
  $reply = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
  $saved = simplexml_load_string(file_get_contents("$root/templates/cpu/A%2BB.xml"));
  check(($reply['success'] ?? '') === 'cpu-percent' && (string)$saved->CPUset === '1', 'CPU update must save the assignment to the selected template');
  check((string)$saved->Name === 'cpu-percent', 'CPU update must preserve the selected template identity');
  check((string)$saved->Config === $first['confValue'][0], 'CPU update must preserve the selected template values');
  check(file_get_contents("$root/templates/cpu/A+B.xml") === $sibling, 'CPU update must leave the sibling template alone');

  // In a muted batch update, every invalid container gets an actionable error.
  $first['confValue'] = ['one &amp; two'];
  fixture('templates/my-first.xml', postToXML($first));
  [$body, $badRequest] = endpoint($create, ['updateContainer'=>'yes','ct'=>['first','second'],'confirmed'=>'yes','mute'=>'yes']);
  check($badRequest && str_contains($body, 'first') && str_contains($body, 'Config #1 Value'), 'Batch update must identify first rejected container and field');
  check(str_contains($body, 'second') && str_contains($body, 'Extra Parameters'), 'Batch update must identify second rejected container and field');
  [$body, $badRequest] = endpoint($create, [
    'updateContainer'=>'yes','ct'=>['first','second','missing'],'confirmed'=>'yes','mute'=>'yes','format'=>'json'
  ]);
  $errors = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['errors'];
  check($badRequest && count($errors) === 3, 'JSON batch failure must return all three errors with HTTP 400');
  check(str_contains($errors[0], 'first') && str_contains($errors[0], 'Config #1 Value'), 'JSON identifies the first affected field');
  check(str_contains($errors[1], 'second') && str_contains($errors[1], 'Extra Parameters'), 'JSON identifies the second affected field');
  check(str_contains($errors[2], 'missing'), 'JSON identifies a missing template');

  fixture('templates/my-first.xml', $firstXml);
  [$body, $badRequest] = endpoint($create, [
    'updateContainer'=>'yes','ct'=>['first','second'],'confirmed'=>'yes','mute'=>'yes','format'=>'json'
  ], socketUnavailable:true);
  $errors = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['errors'];
  check($badRequest && count($errors) === 2, 'Unavailable Docker must return both errors as JSON with HTTP 400');
  check(str_contains($errors[0], 'first') && str_contains($errors[0], 'Could not connect to Docker'), 'JSON identifies the container and connection failure');
  check(str_contains($errors[1], 'second') && str_contains($errors[1], 'Extra Parameters'), 'Socket failure preserves other template diagnostics');
  $older = postToXML(array_replace($first, ['contName'=>'duplicate', 'confValue'=>['older copy']]));
  $selected = postToXML(array_replace($first, ['contName'=>'duplicate', 'confValue'=>['selected copy']]));
  fixture('templates/group/a-duplicate.xml', $older);
  fixture('templates/group/z-duplicate.xml', $selected);
  [$body, $badRequest] = endpoint($create, [
    'updateContainer'=>'yes','ct'=>['duplicate','second'],'confirmed'=>'yes','mute'=>'yes','format'=>'json'
  ], socketUnavailable:true);
  $errors = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['errors'];
  check($badRequest && count($errors) === 2 && str_contains($errors[0], 'duplicate: Multiple saved templates'), 'Rebuild must refuse an ambiguous saved template before contacting Docker');
  check(str_contains($errors[1], 'second') && str_contains($errors[1], 'Extra Parameters'), 'Ambiguous templates must retain unrelated batch errors');
  check(file_get_contents("$root/templates/group/a-duplicate.xml") === $older &&
    file_get_contents("$root/templates/group/z-duplicate.xml") === $selected, 'Ambiguous rebuild must preserve both templates');
  echo "Docker template endpoint regressions passed.\n";
} finally {
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) {
    if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
    else unlink($file->getPathname());
  }
  rmdir($root);
}

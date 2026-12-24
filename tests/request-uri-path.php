#!/usr/bin/env php
<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__).'/emhttp/auth-request.php');
if ($source === false) throw new RuntimeException('Could not read the authentication handler.');
$start = strpos($source, 'function getRequestUriPath(): string {');
$end = strpos($source, "\n\n\$consoleAuth", $start === false ? 0 : $start);
if ($start === false || $end === false) throw new RuntimeException('Could not load the request path parser.');
eval(substr($source, $start, $end - $start));
foreach (['isPathInDocroot', 'getCanonicalRequestUri', 'isWebComponentsRequest', 'getAllowedExternalPublicAssetTargets', 'isAllowedPublicAssetRequest'] as $name) {
  $start = strpos($source, 'function '.$name.'(');
  $end = strpos($source, "\n}", $start === false ? 0 : $start);
  if ($start === false || $end === false) throw new RuntimeException('Could not load '.$name.'.');
  eval(substr($source, $start, $end + 2 - $start));
}

$cases = [
  ['/', '/'],
  ['/assets/logo.png', '/assets/logo.png'],
  ['/assets/logo.png?version=2', '/assets/logo.png'],
  ['/assets/logo.png#preview', '/assets/logo.png'],
  ['/assets/logo.png?next=/other#preview', '/assets/logo.png'],
  ['/assets/logo.png?version=%', '/assets/logo.png'],
  ['/assets//logo.png', '/assets/logo.png'],
  ['//assets/logo.png', '/assets/logo.png'],
  ['///assets///logo.png', '/assets/logo.png'],
  ['//webGui%2finclude%2fFileSystemStatus.php/favicon.ico', '/webGui/include/FileSystemStatus.php/favicon.ico'],
  ['/assets%2Flogo.png', '/assets/logo.png'],
  ['/assets/my%20logo.png', '/assets/my logo.png'],
  ['/assets/a+b.png', '/assets/a+b.png'],
  ['/assets/logo%3Fpreview.png', '/assets/logo?preview.png'],
  ['/assets/logo%23preview.png', '/assets/logo#preview.png'],
  ['/assets/%252F.png', '/assets/%2F.png'],
  ['/assets/%E2%98%83.png', '/assets/☃.png'],
  ['/assets/☃.png', '/assets/☃.png'],
  ['/assets/.hidden.png', '/assets/.hidden.png'],
  ['/assets/file..png', '/assets/file..png'],
  ['', ''],
  ['assets/logo.png', ''],
  ['/assets/%', ''],
  ['/assets/%2', ''],
  ['/assets/%GG', ''],
  ['/assets/%00.png', ''],
  ["/assets/line\nbreak.png", ''],
  ['/assets/%0A.png', ''],
  ['/assets/%7F.png', ''],
  ['/assets/./logo.png', ''],
  ['/assets/../logo.png', ''],
  ['/assets/%2E/logo.png', ''],
  ['/assets/%2e%2e/logo.png', ''],
];

$failures = 0;
foreach ($cases as [$input, $expected]) {
  $_SERVER['REQUEST_URI'] = $input;
  $actual = getRequestUriPath();
  if ($actual !== $expected) {
    fwrite(STDERR, 'Unexpected request path for '.json_encode($input).': '.json_encode($actual)."\n");
    $failures++;
  }
}
if ($failures) exit(1);
echo count($cases)." request path compatibility checks passed.\n";

$fixture = sys_get_temp_dir().'/webgui-request-path-'.bin2hex(random_bytes(8));
mkdir($fixture);
$fixture = realpath($fixture);
try {
  $docroot = $fixture.'/public';
  mkdir($docroot);
  mkdir($docroot.'/assets');
  file_put_contents($docroot.'/favicon.ico', 'icon fixture');
  file_put_contents($docroot.'/assets/my logo.png', 'image fixture');
  file_put_contents($fixture.'/outside.txt', 'outside fixture');
  symlink($fixture.'/outside.txt', $docroot.'/assets/linked.png');
  $components = '/plugins/dynamix.my.servers/unraid-components';
  mkdir($docroot.$components, 0700, true);
  file_put_contents($docroot.$components.'/standalone.js', 'component fixture');

  $_SERVER['REQUEST_URI'] = '/assets/my%20logo.png?version=2';
  if (!isAllowedPublicAssetRequest(getRequestUriPath(), $docroot, ['/assets/my logo.png'])) {
    throw new RuntimeException('A listed asset with a space must remain public.');
  }
  if (isAllowedPublicAssetRequest('/assets/my logo.png', $docroot, [])) {
    throw new RuntimeException('An unlisted file must remain protected.');
  }
  if (isAllowedPublicAssetRequest('/assets/linked.png', $docroot, ['/assets/linked.png'])) {
    throw new RuntimeException('A listed asset must not follow an unapproved external link.');
  }
  $_SERVER['REQUEST_URI'] = '//webGui%2finclude%2fFileSystemStatus.php/favicon.ico';
  if (isAllowedPublicAssetRequest(getRequestUriPath(), $docroot, ['/favicon.ico'])) {
    throw new RuntimeException('A PHP path suffix must not collapse into a public asset request.');
  }
  $_SERVER['REQUEST_URI'] = $components.'/standalone.js?version=2';
  if (!isWebComponentsRequest(getCanonicalRequestUri($docroot))) {
    throw new RuntimeException('Shipped components must remain public.');
  }
  $_SERVER['REQUEST_URI'] = '/assets/linked.png';
  if (getCanonicalRequestUri($docroot) !== '') {
    throw new RuntimeException('Canonical paths must stay inside the document root.');
  }
  echo "5 public asset and filesystem checks passed.\n";

  mkdir($fixture.'/sessions');
  $handler = dirname(__DIR__).'/emhttp/auth-request.php';
  $code = 'session_save_path('.var_export($fixture.'/sessions', true).');'
    .'session_id("path-compatibility");session_start();'
    .'$_SESSION["unraid_login"]=time();session_write_close();'
    .'$_COOKIE[session_name()]="path-compatibility";'
    .'$_SERVER["REQUEST_URI"]="/private/example.txt";'
    .'register_shutdown_function(static function(){echo http_response_code();});'
    .'require '.var_export($handler, true).';';
  $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  if (!is_resource($process)) throw new RuntimeException('Could not start the session compatibility check.');
  $output = stream_get_contents($pipes[1]);
  $errors = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $status = proc_close($process);
  if ($status !== 0 || $output !== '200' || $errors !== '') {
    throw new RuntimeException('Authenticated requests must remain allowed: '.$output.$errors);
  }
  echo "Authenticated request compatibility check passed.\n";
} finally {
  $files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
  );
  foreach ($files as $file) {
    if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
    else unlink($file->getPathname());
  }
  rmdir($fixture);
}

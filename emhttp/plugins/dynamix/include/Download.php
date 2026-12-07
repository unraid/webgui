<?PHP
/* Copyright 2005-2023, Lime Technology
 * Copyright 2012-2023, Bergware International.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 */
?>
<?
$docroot ??= ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');

$file = $_POST['file']??'';

function validpath($file) {
  global $docroot;
  return is_string($file) && $file !== '' && strpos($file, "\0") === false && basename($file) === $file
    && realpath(dirname("$docroot/$file")) === realpath($docroot);
}

function path_in_root($path, $root) {
  $root = realpath($root);
  return $root !== false && ($path === $root || strncmp($path, $root.'/', strlen($root) + 1) === 0);
}

function validsource($source) {
  global $docroot;
  if (!is_string($source) || $source === '' || strpos($source, "\0") !== false) return '';
  $candidates = [$source];
  if ($source[0] !== '/' && basename($source) === $source) $candidates[] = "$docroot/$source";
  foreach (array_unique($candidates) as $candidate) {
    $path = realpath($candidate);
    if ($path === false || !is_file($path)) continue;
    // These are the only local sources exposed by the webGUI download flows.
    if ($source[0] !== '/' && path_in_root($path, $docroot)
      && basename($path) === $source && pathinfo($path, PATHINFO_EXTENSION) === 'txt') return $path;
    if ($path === '/var/log/syslog' || $path === '/boot/logs/syslog-previous') return $path;
    if ((path_in_root($path, '/etc/wireguard') || path_in_root($path, '/boot/config/wireguard'))
      && in_array(pathinfo($path, PATHINFO_EXTENSION), ['conf','png'])) return $path;
    $rsyslog = @parse_ini_file('/boot/config/rsyslog.cfg');
    $folder = $rsyslog['server_folder'] ?? '';
    if (!empty($rsyslog['local_server']) && $folder && path_in_root($path, $folder)
      && preg_match('/^syslog-.*\.log$/', basename($path))) return $path;
  }
  return '';
}

switch ($_POST['cmd']) {
case 'save':
  if (!validpath($file)) break;
  $source = validsource($_POST['source']??'');
  $opts = $_POST['opts'] ?? 'qlj';
  if (!$source || !is_string($opts) || !preg_match('/^[qlj]+$/', $opts)) break;
  $destination = "$docroot/$file";
  if (is_link($destination) || (file_exists($destination) && !is_file($destination))) break;
  // Build a fresh archive beside the output so publishing it is one rename.
  $directory = "$docroot/.download-".bin2hex(random_bytes(16));
  if (!mkdir($directory, 0700)) break;
  $archive = "$directory/archive.zip";
  $tmp = '';
  try {
    if (!in_array(pathinfo($source,PATHINFO_EXTENSION),['txt','conf','png'])) {
      $tmp = $directory.'/'.basename($source).'.txt';
      if (!copy($source, $tmp)) break;
      $source = $tmp;
    }
    exec('zip -'.(string)$opts.' '.escapeshellarg($archive).' '.escapeshellarg($source), $output, $status);
    if ($status !== 0 || !is_file($archive) || !rename($archive, $destination)) break;
    echo "/$file";
  } finally {
    if ($tmp !== '' && is_file($tmp)) unlink($tmp);
    if (is_file($archive)) unlink($archive);
    rmdir($directory);
  }
  break;
case 'delete':
  if (validpath($file) && is_file("$docroot/$file")) unlink("$docroot/$file");
  break;
case 'diag':
  if (!validpath($file)) break;
  $anon = empty($_POST['anonymize']) ? '' : escapeshellarg($_POST['anonymize']);
  exec("nohup diagnostics $anon ".escapeshellarg("$docroot/$file")." 1>/dev/null 2>&1 &");
  echo "/$file";
  break;
case 'unlink':
  if (!validpath($file)) break;
  if ($backup = readlink("$docroot/$file")) unlink($backup);
  @unlink("$docroot/$file");
  break;
}
?>

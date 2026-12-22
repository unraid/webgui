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

$cmd = $_POST['cmd'] ?? null;
$target = $_POST['path'] ?? null;
if (!is_string($cmd) || !is_string($target) || $target === '' || $target[0] === '-' || str_contains($target, "\0")) {
  http_response_code(400);
  exit;
}
$path = escapeshellarg($target);

function btrfs($data) {return "btrfs-$data";}
function zfs($data) {return "zfs-".strtok($data,' ');}

switch ($cmd) {
case 'status':
  $awk = 'BEGIN { target = ENVIRON["UNRAID_STATUS_TARGET"] } substr($0, length($0)-length(target)+1) == target {print $2}';
  exec('ps -C btrfs -o cmd=|env '.escapeshellarg('UNRAID_STATUS_TARGET='.$target).' awk '.escapeshellarg($awk),$btrfs);
  exec("/usr/sbin/zpool status $path|grep -Po '(scrub|resilver|expansion of \S+) in progress'",$zfs);
  echo implode(',',array_merge(array_map('btrfs',$btrfs),array_map('zfs',$zfs)));
  break;
case 'btrfs-balance':
case 'btrfs-scrub':
  $cmd = explode('-',$cmd)[1];
  echo shell_exec("/sbin/btrfs $cmd status $path");
  break;
case 'zfs-scrub':
case 'zfs-resilver':
case 'zfs-expansion':
  echo shell_exec("/usr/sbin/zpool status -Pv $path");
  break;
default:
  switch ($cmd) {
    case 'btrfs-check':
    case 'xfs-check':
    case 'ext-check':
    case 'ntfs-check':
    case 'exfat-check':
    case 'reiserfs-check':
      $fs = explode('-',$cmd)[0];
      [$dev,$id] = array_pad(explode(' ', $target, 3), 2, '');
      passthru(escapeshellarg("$docroot/webGui/scripts/{$fs}_check").' status '.escapeshellarg($dev).' '.escapeshellarg($id), $retval);
      if ($retval != 9) echo "\0";
  }
}
?>

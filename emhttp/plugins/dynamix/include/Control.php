<?PHP
/* Copyright 2005-2025, Lime Technology
 * Copyright 2012-2025, Bergware International.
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
require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/plugins/dynamix/include/PopularDestinations.php";

// add translations
$_SERVER['REQUEST_URI'] = '';
require_once "$docroot/webGui/include/Translations.php";

function age($number,$time) {
  return sprintf(_('%s '.($number==1 ? $time : $time.'s').' ago'),$number);
}

function my_age($time) {
  if (!is_numeric($time)) $time = time();
  $age = new DateTime('@'.$time);
  $age = date_create('now')->diff($age);
  if ($age->y > 0) return age($age->y,'year');
  if ($age->m > 0) return age($age->m,'month');
  if ($age->d > 0) return age($age->d,'day');
  if ($age->h > 0) return age($age->h,'hour');
  if ($age->i > 0) return age($age->i,'minute');
  return age($age->s,'second');
}

function validname($name) {
  $path = realpath(dirname($name));
  if ($path && active_upload_work_path($path.'/'.basename($name))) return '';
  return in_array(explode('/',$path)[1]??'',['mnt','boot']) ? $path.'/'.basename($name) : '';
}

function escape($name) {return escapeshellarg(validname($name));}
function quoted($name) {return is_array($name) ? implode(' ',array_map('escape',$name)) : escape($name);}

function valid_upload_target($name) {
  $name = (string)$name;
  $file = validname($name);
  $base = basename($name);
  if (!$file || $base !== basename($file) || strlen($base) > 255
      || preg_match('/\\A[^\x00-\x1F\x7F\\/\\\\]+\\z/uD',$base) !== 1) return '';
  clearstatcache(true,$file);
  $existing = @lstat($file);
  return $existing === false || ($existing['mode'] & 0170000) === 0100000 ? $file : '';
}

function same_upload_inode($left,$right) {
  return is_array($left) && is_array($right) && isset($left['dev'],$left['ino'],$right['dev'],$right['ino'])
    && (int)$left['dev'] === (int)$right['dev'] && (int)$left['ino'] === (int)$right['ino'];
}

function active_upload_work_path($path) {
  if (!preg_match_all('/(?:^|\/)\.file-upload-([a-f0-9]{48})(?=(?:-allocation)?(?:\/|$))/',$path,$matches,PREG_OFFSET_CAPTURE)) return false;
  foreach ($matches[1] as [$id,$offset]) {
    $handle = @fopen(upload_state_path($id),'r');
    if (!$handle) continue;
    if (!flock($handle,LOCK_SH | LOCK_NB)) {fclose($handle); return true;}
    $state = read_upload_state($handle);
    flock($handle,LOCK_UN); fclose($handle);
    $end = $offset+strlen($id);
    if (substr($path,$end,11) === '-allocation') $end += 11;
    $entry = substr($path,0,$end);
    if (is_array($state) && ($state['part'] ?? '') === '.file-upload-'.$id
        && same_upload_inode(@lstat($entry),$state['directory'] ?? [])) return true;
    if (is_array($state) && ($state['publication']['part'] ?? '') === basename($entry)
        && same_upload_inode(@lstat($entry),$state['publication'])) return true;
  }
  return false;
}

function upload_descriptor_path($handle) {
  // Descriptor numbers are reused; cached child paths can still name a previous directory.
  clearstatcache(true);
  $stat = is_resource($handle) ? fstat($handle) : false;
  if (!$stat) return false;
  foreach (glob('/proc/'.getmypid().'/fd/*') ?: [] as $path) {
    clearstatcache(true,$path);
    if (same_upload_inode($stat,@stat($path))) return $path;
  }
  return false;
}

function open_upload_directory($directory,$expected=null) {
  clearstatcache(true,$directory);
  $checked = @lstat($directory);
  if (!$checked || ($checked['mode'] & 0170000) !== 0040000
      || ($expected !== null && !same_upload_inode($checked,$expected))) return false;
  $handle = @fopen($directory,'r');
  if (!$handle || !same_upload_inode($checked,fstat($handle)) || !($path = upload_descriptor_path($handle))) {
    if (is_resource($handle)) fclose($handle);
    return false;
  }
  $GLOBALS['uploadDirectoryHandles'][] = $handle;
  return ['path'=>$path,'stat'=>fstat($handle)];
}

function close_upload_directories() {
  foreach ($GLOBALS['uploadDirectoryHandles'] ?? [] as $handle) if (is_resource($handle)) fclose($handle);
  $GLOBALS['uploadDirectoryHandles'] = [];
}

function upload_mount_root($directory) {
  $fallback = explode('/',$directory)[1] ?? '';
  if (!in_array($fallback,['mnt','boot'],true)) return false;
  $root = '/'.$fallback;
  foreach (@file('/proc/self/mountinfo',FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $fields = explode(' ',$line);
    $mount = preg_replace_callback('/\\\\([0-7]{3})/',fn($match)=>chr(octdec($match[1])),$fields[4] ?? '');
    if (($mount === $directory || str_starts_with($directory,$mount.'/'))
        && str_starts_with($mount,$root) && strlen($mount) > strlen($root)) $root = $mount;
  }
  // Keep shfs staging inside its share, preserving the share's directory and placement identity.
  if (in_array($root,['/mnt/user','/mnt/user0'],true) && str_starts_with($directory,$root.'/')) {
    $root .= '/'.explode('/',substr($directory,strlen($root)+1))[0];
  }
  $stat = @stat($directory);
  if (!$stat) return false;
  $volumeRoot = $directory;
  while ($volumeRoot !== $root && str_starts_with($volumeRoot,$root.'/')) {
    $parent = dirname($volumeRoot);
    $parentStat = @stat($parent);
    if (!$parentStat || $parentStat['dev'] !== $stat['dev']) break;
    $volumeRoot = $parent;
  }
  return $volumeRoot;
}

function upload_work_directory($state) {
  $file = (string)($state['file'] ?? '');
  $part = (string)($state['part'] ?? '');
  if (!preg_match('/\A\.file-upload-[a-f0-9]{48}\z/D',$part)) return false;
  $parent = open_upload_directory($state['workRoot'] ?? dirname($file),$state['workParent'] ?? $state['parent'] ?? []);
  if (!$parent) return false;
  $work = open_upload_directory($parent['path'].'/'.$part,$state['directory'] ?? []);
  return $work ? ['parent'=>$parent['path'],'entry'=>$parent['path'].'/'.$part,'path'=>$work['path']] : false;
}

function upload_state_file($state) {
  $work = upload_work_directory($state);
  if (!$work) return '';
  $file = $work['path'].'/data';
  $stat = @lstat($file);
  return $stat && ($stat['mode'] & 0170000) === 0100000
    && same_upload_inode($stat,$state) ? $file : '';
}

function upload_work_absent($state) {
  $part = (string)($state['part'] ?? '');
  if (!preg_match('/\A\.file-upload-[a-f0-9]{48}\z/D',$part)) return false;
  $parent = open_upload_directory($state['workRoot'] ?? dirname((string)($state['file'] ?? '')),$state['workParent'] ?? $state['parent'] ?? []);
  if (!$parent) return false;
  $entries = @scandir($parent['path']);
  return $entries !== false && !in_array($part,$entries,true);
}

function upload_utf8_prefix($value,$length) {
  $value = substr($value,0,max(0,$length));
  while ($value !== '' && preg_match('//u',$value) !== 1) $value = substr($value,0,-1);
  return $value;
}

function upload_numbered_name($name,$number) {
  if ($number === 0) return $name;
  $info = pathinfo($name);
  $suffix = ' ('.$number.')';
  $extension = isset($info['extension']) ? '.'.$info['extension'] : '';
  $extension = upload_utf8_prefix($extension,255-strlen($suffix));
  return upload_utf8_prefix($info['filename'],255-strlen($suffix)-strlen($extension)).$suffix.$extension;
}

function upload_publication_record($state) {
  $work = upload_work_directory($state);
  if (!$work || !isset($state['publication'])) return false;
  $path = $work['path'].'/publication.json';
  $stat = @lstat($path);
  if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > 16384) return false;
  $handle = @fopen($path,'rb');
  if (!$handle) return false;
  $record = same_upload_inode(fstat($handle),$stat) ? read_upload_state($handle) : false;
  fclose($handle);
  $copy = $record['copy'] ?? null;
  $expected = $state['publication'];
  if (!is_array($copy) || ($copy['root'] ?? null) !== ($expected['root'] ?? null)
      || ($copy['part'] ?? null) !== ($expected['part'] ?? null) || ($copy['parent'] ?? null) !== ($expected['parent'] ?? null)
      || !isset($copy['dev'],$copy['ino'])) return false;
  return ['path'=>$path,'stat'=>$stat,'copy'=>$copy];
}

function write_upload_publication_record(&$state,$update=false) {
  $work = upload_work_directory($state);
  if (!$work) return false;
  $path = $work['path'].'/publication.json';
  $known = $update ? upload_publication_record($state) : false;
  if ($update && !$known) return false;
  $handle = @fopen($path,$update ? 'r+b' : 'x+b');
  if (!$handle) return false;
  $stat = fstat($handle);
  if ($update && !same_upload_inode($stat,$known['stat'])) {fclose($handle); return false;}
  $state['publicationRecord'] = ['dev'=>(int)$stat['dev'],'ino'=>(int)$stat['ino']];
  $ok = write_upload_state($handle,['copy'=>$state['publication']]);
  if (!$ok && !$update) {
    clearstatcache(true,$path);
    if (same_upload_inode(@lstat($path),$stat) && @unlink($path)) unset($state['publicationRecord']);
  }
  fclose($handle);
  return $ok;
}

function cleanup_upload_publication($state) {
  $copy = $state['publication'] ?? null;
  if (!$copy || ($copy['consumed'] ?? false) === true) return true;
  if (!preg_match('/\A\.file-upload-[a-f0-9]{48}(?:-allocation)?\z/D',(string)($copy['part'] ?? ''))) return false;
  $parent = open_upload_directory($copy['root'] ?? '',$copy['parent'] ?? []);
  if (!$parent) return false;
  $path = $parent['path'].'/'.$copy['part'];
  clearstatcache(true,$path);
  $stat = @lstat($path);
  if (!$stat) {
    $entries = @scandir($parent['path']);
    return $entries !== false && !in_array($copy['part'],$entries,true);
  }
  return ($stat['mode'] & 0170000) === 0100000 && same_upload_inode($stat,$copy) && @unlink($path);
}

function publish_upload_file(&$state,$handle,$stateHandle) {
  $work = upload_work_directory($state);
  $source = upload_state_file($state);
  if (!$work || !$source || !same_upload_inode(fstat($handle),$state) || !valid_upload_target($state['file'])) return false;
  $destination = open_upload_directory(dirname($state['file']),$state['parent'] ?? []);
  if (!$destination) return false;
  $publishedStat = fstat($handle);
  // Initialization placed this inode through the destination's allocation policy.
  // Finalization must remain a same-filesystem rename, independent of file size.
  if (empty($state['allocatedAtTarget']) || $destination['stat']['dev'] !== $publishedStat['dev']) return false;
  $published = false;
  for ($n=0;$n<10000;$n++) {
    $name = upload_numbered_name(basename($state['file']),$n);
    $target = $destination['path'].'/'.$name;
    clearstatcache(true,$target);
    if (@lstat($target) !== false) continue;
    $output = [];
    exec('/bin/mv --no-copy -Tn -- '.escapeshellarg($source).' '.escapeshellarg($target).' 2>&1',$output,$status);
    clearstatcache(true,$source); clearstatcache(true,$target);
    if ($status === 0 && @lstat($source) === false) {
      $published = same_upload_inode(@lstat($target),$publishedStat);
      break;
    }
    if (@lstat($source) === false || @lstat($target) === false) break;
  }
  if ($published && isset($state['publication'])) {
    $state['publication']['consumed'] = true;
    write_upload_publication_record($state,true);
    write_upload_state($stateHandle,$state);
  }
  return $published;
}

function upload_uses_mount_permissions($descriptor) {
  if (!$descriptor) return false;
  $output = [];
  exec('/usr/bin/stat -fL -c %T -- '.escapeshellarg($descriptor).' 2>/dev/null',$output,$status);
  return $status === 0 && in_array(trim(implode('',$output)),['msdos','exfat'],true)
    && is_readable($descriptor) && is_writable($descriptor);
}

function upload_metadata_matches($handle) {
  $stat = fstat($handle);
  $owner = posix_getpwnam('nobody');
  $group = posix_getgrnam('users');
  return $stat && $owner && $group && (int)$stat['uid'] === (int)$owner['uid']
    && (int)$stat['gid'] === (int)$group['gid'] && ($stat['mode'] & 0777) === 0666;
}

function finalize_upload_metadata($handle) {
  $descriptor = upload_descriptor_path($handle);
  if (!$descriptor) return false;
  @chown($descriptor,'nobody');
  @chgrp($descriptor,'users');
  @chmod($descriptor,0666);
  return upload_metadata_matches($handle) || upload_uses_mount_permissions($descriptor);
}

function upload_state_path($uploadId) {
  return preg_match('/\\A[a-f0-9]{48}\\z/D',(string)$uploadId) ? "/var/tmp/file-upload-$uploadId.json" : '';
}

function upload_session_key() {
  if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
  $id = session_id();
  if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
  return $id !== '' ? hash('sha256',$id) : '';
}

function create_upload_state($uploadId) {
  $path = upload_state_path($uploadId);
  $handle = $path ? @fopen($path,'x+b') : false;
  if (!$handle) return [false,$path];
  if (!flock($handle,LOCK_EX)) {fclose($handle); return [false,$path];}
  if (fstat($handle)['size'] !== 0) {flock($handle,LOCK_UN); fclose($handle); return [false,$path];}
  $descriptor = upload_descriptor_path($handle);
  if (!$descriptor || !@chmod($descriptor,0600)) {
    if (same_upload_inode(@lstat($path),fstat($handle))) @unlink($path);
    flock($handle,LOCK_UN); fclose($handle);
    return [false,$path];
  }
  return [$handle,$path];
}

function open_upload_state($uploadId,$nonBlocking=false) {
  $path = upload_state_path($uploadId);
  $lock = LOCK_EX | ($nonBlocking ? LOCK_NB : 0);
  if (!$path || !($handle = @fopen($path,'r+')) || !@flock($handle,$lock)) {
    if (is_resource($handle ?? null)) fclose($handle);
    return [false,false,$path];
  }
  $stat = @lstat($path);
  if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || !same_upload_inode($stat,fstat($handle))) {
    flock($handle,LOCK_UN); fclose($handle);
    return [false,false,$path];
  }
  rewind($handle);
  $state = read_upload_state($handle);
  return [is_array($state) ? $state : false,$handle,$path];
}

function read_upload_state($handle) {
  rewind($handle);
  $state = false;
  foreach (explode("\n",stream_get_contents($handle)) as $line) {
    $record = json_decode($line,true);
    if (is_array($record)) $state = $record;
  }
  return $state;
}

function write_upload_state($handle,$state) {
  $encoded = json_encode($state);
  if ($encoded === false || !is_resource($handle) || fseek($handle,0,SEEK_END) !== 0) return false;
  $previousEnd = ftell($handle);
  if ($previousEnd === false) return false;
  $encoded = ($previousEnd > 0 ? "\n" : '').$encoded."\n";
  $length = strlen($encoded);
  $written = 0;
  while ($written < $length) {
    $count = @fwrite($handle,substr($encoded,$written));
    if ($count === false || $count === 0) break;
    $written += $count;
  }
  if ($written === $length && @fflush($handle)) return true;
  // Leave the preceding complete record intact when an update cannot finish.
  @ftruncate($handle,$previousEnd);
  @fflush($handle);
  return false;
}

function remove_upload_state($handle,$path,$file='',$status='cleanup',$latestState=null) {
  if (is_resource($handle)) {
    rewind($handle);
    $state = $latestState ?? read_upload_state($handle);
    $publicationRecord = is_array($state) ? upload_publication_record($state) : false;
    if ($publicationRecord && !isset($state['publication']['dev'],$state['publication']['ino'])) $state['publication'] = $publicationRecord['copy'];
    if ($publicationRecord && ($publicationRecord['copy']['consumed'] ?? false) === true
        && same_upload_inode($state['publication'],$publicationRecord['copy'])) $state['publication']['consumed'] = true;
    if (is_array($state)) {
      $state['status'] = $status === 'deleted' ? 'cleanup' : $status;
      if (!write_upload_state($handle,$state)) {
        flock($handle,LOCK_UN); fclose($handle);
        return false;
      }
    }
  }
  $work = is_array($state ?? null) && isset($state['part']) ? upload_work_directory($state) : false;
  if (is_array($state ?? null) && isset($state['part']) && !$work && !upload_work_absent($state)) {
    if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
    return false;
  }
  if ($status === 'success' && !$file && is_array($state ?? null)) $file = upload_state_file($state);
  if ($file && !@unlink($file)) {
    $entries = @scandir(dirname($file));
    if ($entries === false || in_array(basename($file),$entries,true)) {
      if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
      return false;
    }
  }
  if (is_array($state ?? null) && !cleanup_upload_publication($state)) {
    if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
    return false;
  }
  if ($work) {
    $recordPath = $work['path'].'/publication.json';
    $recordStat = @lstat($recordPath);
    if ($recordStat && (!same_upload_inode($recordStat,$state['publicationRecord'] ?? ($publicationRecord['stat'] ?? [])) || !@unlink($recordPath))) {
      if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
      return false;
    }
    if (!@rmdir($work['entry'])) {
      if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
      return false;
    }
  }
  if ($status === 'deleted' && is_resource($handle)) {
    $ok = write_upload_state($handle,['status'=>'deleted','session'=>$state['session'] ?? '']);
    flock($handle,LOCK_UN); fclose($handle);
    return $ok;
  }
  if ($path && !@unlink($path) && file_exists($path)) {
    if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
    return false;
  }
  if (is_resource($handle)) {flock($handle,LOCK_UN); fclose($handle);}
  return true;
}

function cancel_upload($uploadId,$sessionKey) {
  [$state,$stateHandle,$statePath] = open_upload_state($uploadId);
  if (!is_resource($stateHandle)) {
    [$stateHandle,$statePath] = create_upload_state($uploadId);
    if (!$stateHandle) [$state,$stateHandle,$statePath] = open_upload_state($uploadId);
  }
  if (!is_resource($stateHandle)) return 'error:state';
  if (!$state && is_resource($stateHandle) && fstat($stateHandle)['size'] === 0) {
    $ok = write_upload_state($stateHandle,['status'=>'deleted','session'=>$sessionKey]);
    flock($stateHandle,LOCK_UN); fclose($stateHandle);
    return $ok ? 'stop' : 'error:state';
  }
  if ($state && ($state['status'] ?? '') === 'deleted' && hash_equals((string)($state['session'] ?? ''),$sessionKey)) {
    flock($stateHandle,LOCK_UN); fclose($stateHandle);
    return 'stop';
  }
  if ($state && hash_equals((string)($state['session'] ?? ''),$sessionKey)) {
    if (!remove_upload_state($stateHandle,$statePath,upload_state_file($state),'deleted')) return 'error:cleanup';
  } else {
    flock($stateHandle,LOCK_UN); fclose($stateHandle);
    return 'error:state';
  }
  return 'stop';
}

function cleanup_upload_states() {
  $expiry = time() - 3600;
  foreach (glob('/var/tmp/file-upload-*.json') ?: [] as $path) {
    close_upload_directories();
    $mtime = @filemtime($path);
    if ($mtime === false || $mtime > $expiry || !preg_match('/\A\/var\/tmp\/file-upload-([a-f0-9]{48})\.json\z/D',$path,$match)) continue;
    [$state,$stateHandle,$statePath] = open_upload_state($match[1],true);
    if (!is_resource($stateHandle)) continue;
    $stateMtime = @filemtime($statePath);
    if (!$state || $statePath !== $path || $stateMtime === false || $stateMtime > $expiry) {
      if (!$state && $statePath === $path && same_upload_inode(@lstat($statePath),fstat($stateHandle))) @unlink($statePath);
      flock($stateHandle,LOCK_UN); fclose($stateHandle);
      continue;
    }
    $complete = ($state['status'] ?? 'pending') === 'success';
    remove_upload_state($stateHandle,$statePath,$complete ? '' : upload_state_file($state),$complete ? 'success' : 'cleanup');
  }
  close_upload_directories();
}

$mode = $_POST['mode'] ?? $_GET['mode'] ?? '';
if (in_array($mode,['upload-init','upload','stop'],true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
  http_response_code(405);
  header('Allow: POST');
  die('error:post-required');
}
if (in_array($mode,['upload-init','upload'],true)) cleanup_upload_states();

switch ($mode) {
case 'upload-init':
case 'upload':
  $initializing = $mode === 'upload-init';
  $uploadId = (string)($_POST['uploadId'] ?? $_GET['uploadId'] ?? '');
  $start = (int)($_POST['start'] ?? $_GET['start'] ?? 0);
  $cancel = (int)($_POST['cancel'] ?? $_GET['cancel'] ?? 0);
  $total = (int)($_POST['total'] ?? $_GET['total'] ?? 0);
  $sessionKey = upload_session_key();
  if (!$sessionKey || $start < 0) die('error:session');
  if ($initializing && (($uploadId !== '' && !upload_state_path($uploadId)) || $start !== 0 || $cancel !== 0)) die('error:state');

  if ($cancel === 1) {
    if (!upload_state_path($uploadId)) die('error:state');
    die(cancel_upload($uploadId,$sessionKey));
  }

  $newUpload = $start === 0 && ($uploadId === '' || $initializing);
  if ($newUpload) {
    $file = valid_upload_target(rawurldecode($_POST['file'] ?? $_GET['file'] ?? ''));
    if (!$file || $total < 0) die('error:target');
    if ($uploadId === '') $uploadId = bin2hex(random_bytes(24));
    [$stateHandle,$statePath] = create_upload_state($uploadId);
    if (!$stateHandle) {
      [$existing,$existingHandle] = open_upload_state($uploadId);
      $sameSession = $existing && hash_equals((string)($existing['session'] ?? ''),$sessionKey);
      $cancelled = $sameSession && ($existing['status'] ?? '') === 'deleted';
      $retry = $sameSession && ($existing['status'] ?? '') === 'pending'
        && ($existing['file'] ?? '') === $file && ($existing['total'] ?? -1) === $total;
      if (is_resource($existingHandle)) {flock($existingHandle,LOCK_UN); fclose($existingHandle);}
      if ($cancelled) die('stop');
      if ($initializing && $retry) die(json_encode(['uploadId'=>$uploadId,'complete'=>false]));
      die('error:state');
    }
    $entry = $partial = '';
    $ownedDirectory = $ownedFile = null;
    $handle = false;
    $state = null;
    $failInitialization = function($error) use (&$handle,&$state,&$ownedDirectory,&$ownedFile,$stateHandle,$statePath) {
      if (is_array($state) && isset($state['publication']) && empty($state['publication']['consumed'])) cleanup_upload_publication($state);
      if (is_resource($handle)) fclose($handle);
      if (is_array($state)) {
        if ($ownedDirectory) $state['directory'] = ['dev'=>(int)$ownedDirectory['dev'],'ino'=>(int)$ownedDirectory['ino']];
        if ($ownedFile) { $state['dev'] = (int)$ownedFile['dev']; $state['ino'] = (int)$ownedFile['ino']; }
        $state['status'] = 'cleanup';
        if (write_upload_state($stateHandle,$state)) {
          remove_upload_state($stateHandle,$statePath,upload_state_file($state));
        } else {flock($stateHandle,LOCK_UN); fclose($stateHandle);}
      } else {
        if (same_upload_inode(@lstat($statePath),fstat($stateHandle))) @unlink($statePath);
        flock($stateHandle,LOCK_UN); fclose($stateHandle);
      }
      die($error);
    };
    $parent = open_upload_directory(dirname($file));
    if (!$parent) $failInitialization('error:target');
    $part = '.file-upload-'.$uploadId;
    $workRoot = upload_mount_root(dirname($file));
    $workParent = $workRoot ? open_upload_directory($workRoot) : false;
    if (!$workParent) $failInitialization('error:create');
    $state = ['status'=>'preparing','file'=>$file,'part'=>$part,
      'parent'=>['dev'=>(int)$parent['stat']['dev'],'ino'=>(int)$parent['stat']['ino']],
      'workRoot'=>$workRoot,'workParent'=>['dev'=>(int)$workParent['stat']['dev'],'ino'=>(int)$workParent['stat']['ino']],
      'session'=>$sessionKey,'total'=>$total];
    if (!write_upload_state($stateHandle,$state)) $failInitialization('error:state');
    $entry = $workParent['path'].'/'.$part;
    if (!@mkdir($entry,0700)) $failInitialization('error:create');
    $ownedDirectory = @lstat($entry);
    $state['directory'] = ['dev'=>(int)$ownedDirectory['dev'],'ino'=>(int)$ownedDirectory['ino']];
    // A previously empty shfs share gains its backing inode when staging is created.
    // Refresh from the pinned directories, and still reject any replaced pathname.
    clearstatcache(true);
    $currentParent = @stat($parent['path']);
    $currentWorkParent = @stat($workParent['path']);
    if (!same_upload_inode(@lstat(dirname($file)),$currentParent)
        || !same_upload_inode(@lstat($workRoot),$currentWorkParent)
        || $currentParent['dev'] !== $parent['stat']['dev']
        || $currentWorkParent['dev'] !== $workParent['stat']['dev']) $failInitialization('error:target');
    $state['parent'] = ['dev'=>(int)$currentParent['dev'],'ino'=>(int)$currentParent['ino']];
    $state['workParent'] = ['dev'=>(int)$currentWorkParent['dev'],'ino'=>(int)$currentWorkParent['ino']];
    if (!write_upload_state($stateHandle,$state)) $failInitialization('error:state');
    $work = open_upload_directory($entry);
    if (!$work) $failInitialization('error:create');
    if ($work['stat']['dev'] !== $parent['stat']['dev']) $failInitialization('error:create');
    $state['publication'] = ['root'=>dirname($file),'parent'=>$state['parent'],'part'=>$part.'-allocation'];
    if (!write_upload_state($stateHandle,$state)) $failInitialization('error:state');
    $partial = $parent['path'].'/'.$state['publication']['part'];
    $handle = @fopen($partial,'x+b');
    if (!$handle) $failInitialization('error:create');
    $ownedFile = fstat($handle);
    $state['dev'] = (int)$ownedFile['dev']; $state['ino'] = (int)$ownedFile['ino'];
    $state['publication']['dev'] = $state['dev']; $state['publication']['ino'] = $state['ino'];
    $recordedAllocation = write_upload_publication_record($state);
    $recordedState = write_upload_state($stateHandle,$state);
    if (!$recordedAllocation || !$recordedState) $failInitialization('error:state');
    $descriptor = upload_descriptor_path($handle);
    if (!$descriptor || (!@chmod($descriptor,0600) && !upload_uses_mount_permissions($descriptor))) $failInitialization('error:create');
    $data = $work['path'].'/data';
    if (!@rename($partial,$data) || !same_upload_inode(@lstat($data),$ownedFile)) $failInitialization('error:create');
    $state['publication']['consumed'] = true;
    $recordedAllocation = write_upload_publication_record($state,true);
    $recordedState = write_upload_state($stateHandle,$state);
    if (!$recordedAllocation || !$recordedState) $failInitialization('error:state');
    $state['allocatedAtTarget'] = true;
    $state['status'] = 'pending';
    if (!write_upload_state($stateHandle,$state)) $failInitialization('error:state');
  } else {
    [$state,$stateHandle,$statePath] = open_upload_state($uploadId);
    if (!$state || ($state['status'] ?? 'pending') !== 'pending' || !hash_equals((string)($state['session'] ?? ''),$sessionKey)) {
      if (is_resource($stateHandle)) {flock($stateHandle,LOCK_UN); fclose($stateHandle);}
      die('error:state');
    }
    if (empty($state['allocatedAtTarget'])) {
      remove_upload_state($stateHandle,$statePath,upload_state_file($state),'deleted');
      die('error:restart');
    }
    $file = upload_state_file($state);
    if ($total > 0 && (int)($state['total'] ?? 0) !== $total) {
      remove_upload_state($stateHandle,$statePath,upload_state_file($state));
      die('error:total');
    }
    $total = (int)($state['total'] ?? $total);
    if (!$file) {
      flock($stateHandle,LOCK_UN); fclose($stateHandle);
      die('error:target');
    }
    $handle = @fopen($file,'r+b');
    if (!$handle || !flock($handle,LOCK_EX)) {
      if (is_resource($handle)) fclose($handle);
      remove_upload_state($stateHandle,$statePath);
      die('error:open');
    }
  }

  if ($initializing) {
    if (is_resource($stateHandle ?? null)) {flock($stateHandle,LOCK_UN); fclose($stateHandle);}
    fclose($handle);
    die(json_encode(['uploadId'=>$uploadId,'complete'=>false]));
  }

  if (!isset($stateHandle)) [$state,$stateHandle,$statePath] = open_upload_state($uploadId);
  $targetStat = fstat($handle);
  if (!$state || !same_upload_inode($targetStat,$state) || (int)$targetStat['size'] !== $start) {
    flock($handle,LOCK_UN); fclose($handle);
    if (is_resource($stateHandle)) {flock($stateHandle,LOCK_UN); fclose($stateHandle);}
    die('error:offset');
  }
  if (fseek($handle,$start,SEEK_SET) !== 0) {
    flock($handle,LOCK_UN); fclose($handle);
    if (is_resource($stateHandle)) {flock($stateHandle,LOCK_UN); fclose($stateHandle);}
    die('error:offset');
  }
  if (isset($_POST['data'])) {
    $chunk = base64_decode($_POST['data'],true);
  } else {
    $chunk = file_get_contents('php://input');
    if (strlen($chunk) > 21000000) $chunk = false;
  }
  if ($chunk === false || ($total === 0 && ($start !== 0 || strlen($chunk) !== 0)) || ($total > 0 && $start + strlen($chunk) > $total)) {
    $failedTarget = upload_state_file($state);
    flock($handle,LOCK_UN); fclose($handle);
    remove_upload_state($stateHandle,$statePath,$failedTarget);
    die('error:chunk');
  }
  $chunkLength = strlen($chunk);
  $written = 0;
  $writeError = false;
  while ($written < $chunkLength) {
    $count = fwrite($handle,substr($chunk,$written));
    if ($count === false || $count === 0) {$writeError = true; break;}
    $written += $count;
  }
  if ($writeError) {
    $sameFile = upload_state_file($state);
    flock($handle,LOCK_UN); fclose($handle);
    remove_upload_state($stateHandle,$statePath,$sameFile);
    die('error:write');
  }
  if (!@fflush($handle)) {
    flock($handle,LOCK_UN); fclose($handle);
    remove_upload_state($stateHandle,$statePath,upload_state_file($state));
    die('error:write');
  }
  $complete = $total === 0 ? ($start === 0 && $written === 0) : $start + $written === $total;
  if ($written !== $chunkLength) $complete = false;
  if ($complete) {
    if (!finalize_upload_metadata($handle)) {
      flock($handle,LOCK_UN); fclose($handle);
      remove_upload_state($stateHandle,$statePath,upload_state_file($state));
      die('error:permissions');
    }
    $state['status'] = 'publish';
    if (!write_upload_state($stateHandle,$state)) {
      flock($handle,LOCK_UN); fclose($handle);
      flock($stateHandle,LOCK_UN); fclose($stateHandle);
      die('error:state');
    }
    if (!publish_upload_file($state,$handle,$stateHandle)) {
      flock($handle,LOCK_UN); fclose($handle);
      remove_upload_state($stateHandle,$statePath,upload_state_file($state),'cleanup',$state);
      die('error:publish');
    }
  }
  if (!$complete) @touch($statePath);
  flock($handle,LOCK_UN); fclose($handle);
  $cleanupPending = false;
  if ($complete) {
    $cleanupPending = !remove_upload_state($stateHandle,$statePath,'','success',$state);
  } elseif (is_resource($stateHandle)) {flock($stateHandle,LOCK_UN); fclose($stateHandle);}
  $reply = ['uploadId'=>$uploadId,'complete'=>$complete];
  if ($cleanupPending) $reply['cleanupPending'] = true;
  die(json_encode($reply));
case 'stop':
  $uploadId = (string)($_POST['uploadId'] ?? $_GET['uploadId'] ?? '');
  $sessionKey = upload_session_key();
  if (!$sessionKey || !upload_state_path($uploadId)) die('error:state');
  die(cancel_upload($uploadId,$sessionKey));
case 'calc':
  extract(parse_plugin_cfg('dynamix',true));
  $source = explode("\n",rawurldecode($_POST['source'] ?? ''));
  [$null,$root,$main,$rest] = my_explode('/',$source[0],4);
  if ($root=='mnt' && in_array($main,['user','user0'])) {
    $disks = parse_ini_file('state/disks.ini',true);
    $tag = implode('|',array_merge(['disk'],pools_filter($disks)));
    $loc = array_filter(explode(',',preg_replace("/($tag)/",',$1',exec("shopt -s dotglob; getfattr --no-dereference --absolute-names --only-values -n system.LOCATIONS ".quoted($source)."/* 2>/dev/null"))));
  } else {
    $loc = [];
    foreach ($source as $path) {
      [$null,$root,$main,$rest] = my_explode('/',$path,4);
      $loc[] = $root=='mnt' ? ($main ?: '---') : ($root=='boot' ? _('flash') : '---');
    }
  }
  natcasesort($loc);
  $awk = "awk 'BEGIN{ORS=\" \"}/Number of files|Total file size/{if(\$5==\"(reg:\")print \$4,\$8;if(\$5==\"(dir:\")print \$4,\$6;if(\$3==\"size:\")print \$4}'";
  [$files,$dirs,$size] = explode(' ',str_replace([',',')'],'',exec("rsync --stats -naI ".quoted($source)." /var/tmp 2>/dev/null|$awk")));
  $dirs = $dirs ?: 0;
  $files -= $dirs;
  $calc   = [];
  $calc[] = _('Name').": ".implode(', ',array_map('basename',$source));
  $calc[] = _('Location').": ".implode(', ',array_unique($loc));
  $calc[] = _('Last modified').': '.my_age(max(array_map('filemtime',$source)));
  $calc[] = _('Total occupied space').": ".my_scale($size,$unit)." $unit";
  $calc[] = sprintf(_("in %s folder".($dirs==1?'':'s')." and %s file".($files==1?'':'s')),my_number($dirs),my_number($files));
  $calc   = '<div style="text-align:left;margin-left:56px">'.implode('<br>',$calc).'</div>';
  die($calc);
case 'home':
  $source = explode("\n",rawurldecode($_POST['source'] ?? ''));
  $target = rawurldecode($_POST['target'] ?? '');
  $disks = parse_ini_file('state/disks.ini',true);
  $tag  = implode('|',array_merge(['disk'],pools_filter($disks)));
  $loc1 = implode(',',array_unique(array_filter(explode(',',preg_replace("/($tag)/",',$1',exec("getfattr --no-dereference --absolute-names --only-values -n system.LOCATIONS ".quoted($source)." 2>/dev/null"))))));
  $loc2 = exec("getfattr --no-dereference --absolute-names --only-values -n system.LOCATIONS ".quoted($target)." 2>/dev/null");
  $home = $loc1==$loc2 ? '1' : '0';
  die($home);
case 'jobs':
  $jobs = [];
  $file = '/var/tmp/file.manager.jobs';
  $rows = file_exists($file) ? file($file,FILE_IGNORE_NEW_LINES) : [];
  $job  = 1;
  foreach ($rows as $row) {
    if (empty($row)) continue;
    $data = json_decode($row, true);
    if (!$data) continue;
    $task = $data['task'] ?? '';
    $source = explode("\r",$data['source'] ?? '');
    $target = $data['target'] ?? '';
    $jobs[] = [
      'id' => $job++,
      'label' => html_entity_decode(strip_tags(_('Job')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
      'task' => $task,
      'source' => $source[0],
      'more' => count($source) > 1 ? sprintf(html_entity_decode(strip_tags(_('and %s more')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),count($source)-1) : '',
      'target' => $target
    ];
  }
  die(json_encode($jobs));
case 'edit':
  $file = validname(rawurldecode($_POST['file']));
  die($file ? file_get_contents($file) : '');
case 'save':
  header('Content-Type: application/json');
  $file = validname(rawurldecode($_POST['file'] ?? ''));
  if (!$file) die(json_encode(['success'=>false,'error'=>_('The file cannot be saved at this location')]));
  $data = rawurldecode($_POST['data'] ?? '');
  $written = @file_put_contents($file,$data,LOCK_EX);
  die(json_encode($written === strlen($data) ? ['success'=>true] : ['success'=>false,'error'=>_('Unable to save the file')]));
case 'start':
  $active = '/var/tmp/file.manager.active';
  $jobs   = '/var/tmp/file.manager.jobs';
  $start  = '0';
  if (file_exists($jobs)) {
    // read first JSON line from jobs file and write to active
    $lines = file($jobs, FILE_IGNORE_NEW_LINES);
    if (!empty($lines)) {
      // Skip invalid JSON entries (scan once, slice once)
      $skipped = 0;
      $data = null;
      for ($i = 0, $n = count($lines); $i < $n; $i++) {
        $data = json_decode($lines[$i], true);
        if ($data) break;
        $skipped++;
      }
      if ($skipped > 0) {
        exec('logger -t webGUI "Warning: Skipped '.$skipped.' invalid JSON entr'.($skipped===1?'y':'ies').' in file manager job queue"');
        $lines = array_slice($lines, $skipped);
      }
      
      if (empty($lines)) {
        // No valid JSON entries found
        delete_file($jobs);
        die('0');
      }
      
      // Update popular destinations when dequeuing a job
      if (in_array((int)($data['action'] ?? 0), [3, 4, 8, 9]) && !empty($data['target'] ?? '')) {
        updatePopularDestinations($data['target']);
      }
      
      file_put_contents($active, $lines[0]);
      // remove first line from jobs file
      array_shift($lines);
      if (count($lines) > 0) {
        file_put_contents($jobs, implode("\n", $lines)."\n");
        $start = '2';
      } else {
        delete_file($jobs);
        $start = '1';
      }
    }
  }
  die($start);
case 'undo':
  $jobs = '/var/tmp/file.manager.jobs';
  $undo = '0';
  if (file_exists($jobs)) {
    $rows = explode(',', $_POST['row'] ?? '');
    $lines = file($jobs, FILE_IGNORE_NEW_LINES);
    foreach ($rows as $row) {
      $row = trim($row);
      if ($row === '' || !ctype_digit($row)) continue;
      $row = (int)$row;
      if ($row < 1) continue;
      $line_number = $row - 1; // Convert 1-based job number to 0-based array index
      if (isset($lines[$line_number])) {
        unset($lines[$line_number]);
      }
    }
    if (count($lines) > 0) {
      file_put_contents($jobs, implode("\n", $lines)."\n");
      $undo = '2';
    } else {
      delete_file($jobs);
      $undo = '1';
    }
  }
  die($undo);
case 'read':
  $active = '/var/tmp/file.manager.active';
  $read = file_exists($active) ? file_get_contents($active) : '';
  die($read);
case 'file':
  $active = '/var/tmp/file.manager.active';
  $jobs   = '/var/tmp/file.manager.jobs';
  $data = [
    'action' => (int)($_POST['action'] ?? 0),
    'title' => rawurldecode($_POST['title'] ?? ''),
    'source' => rawurldecode($_POST['source'] ?? ''),
    'target' => rawurldecode($_POST['target'] ?? ''),
    'H' => empty($_POST['hdlink']) ? '' : 'H',
    'sparse' => empty($_POST['sparse']) ? '' : '--sparse',
    'exist' => empty($_POST['exist']) ? '--ignore-existing' : '',
    'zfs' => rawurldecode($_POST['zfs'] ?? '')
  ];
  if (isset($_POST['task'])) {
    // add task to queue
    $data['task'] = rawurldecode($_POST['task']);
    file_put_contents($jobs, json_encode($data)."\n", FILE_APPEND);
  } else {
    // start operation
    file_put_contents($active, json_encode($data));
    // Update popular destinations only when an operation actually starts
    // Action types: 3=copy folder, 4=move folder, 8=copy file, 9=move file
    if (in_array((int)$data['action'], [3, 4, 8, 9]) && !empty($data['target'])) {
      updatePopularDestinations($data['target']);
    }
  }
  
  die();
}
?>

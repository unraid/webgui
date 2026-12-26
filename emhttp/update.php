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
/* UPDATE.PHP is used to update selected name=value variables in a configuration file.
 * Note that calling this function will write the configuration file on the boot device.
 * The $_POST variable contains a list of key/value parameters to be updated in the file.
 * There are a number of special parameters prefixed with a hash '#' character:
 *
 * #file          : The pathname of the file to be updated. It does not need to previously exist.
 *                  If pathname is relative (no leading '/'), the configuration file will placed
 *                  placed under '/boot/config/plugins/'.
 *                  This parameter may be omitted to perform a command execution only (see #command).
 *                  Disk Settings sends an empty value for its encryption-key handler, which saves its own state.
 * 
 * #section       : If present, then the ini file consists of a set of named sections, and all of the
 *                  configuration parameters apply to this one particular section.
 *                  If omitted, then it's just a flat ini file without sections.
 * 
 * #default       : If present, then the default values will be restored instead (from 'default.cfg').
 * 
 * #defaultfile   : If present in combination with #default, a custom defaults file will be restored
 *                  instead of the regular 'default.cfg' file. If pathname is relative (no leading '/'),
 *                  the given configuration file will be searched for under '/usr/local/emhttp/plugins/'.
 * 
 * #defaults      : If present in combination with #default, no defaults file but an associative array
 *                  passed through POST in format of '#defaults[key]=value' will be restored instead.
 *                  e.g. <input type="hidden" name="#defaults[SERVICE]" value="enable">
 *                  e.g. <input type="hidden" name="#defaults[INTERVAL]" value="25">
 *                  Beware: Browsers generally do not send empty values, if your default values include
 *                  any empty strings, you should preferably use a default configuration file instead.
 * 
 * #include       : Specifies name of an include file to read and execute in before saving the file contents.
 * #cleanup       : If present then parameters with empty strings are omitted from being written to the file.
 * #command       : A shell command to execute after updating the configuration file.
 * #arg           : An array of arguments for the shell command.
 */
function write_log($string) {
  if (empty($string)) return;
  $string = str_replace("\n", "<br>", $string);
  $string = str_replace('"', "\\\"", trim($string));
  echo "<script>addLog(\"{$string}\");</script>";
  @flush();
}

function resolve_update_file_path($file, $include = null) {
  if (!is_string($file) || $file === '' || str_contains($file, "\0") || str_contains($file, '\\')) {
    return false;
  }

  // Runtime input for netconfig, which generates /boot/config/network.cfg from it.
  if ($file === '/var/local/emhttp/network.ini' && $include === '/webGui/include/update.ethernet.php') {
    return is_link($file) ? false : $file;
  }
  // rc.wireguard links /etc/wireguard to the boot device; without that link the save would not persist.
  if (preg_match('#^/etc/wireguard/wg[0-9]+\.conf$#D', $file)) {
    return realpath('/etc/wireguard') !== '/boot/config/wireguard' || is_link($file) ? false : $file;
  }

  if ($file[0] !== '/') $file = "/boot/config/plugins/$file";
  if (!str_starts_with($file, '/boot/config/')) return false;
  if (preg_match('#(^|/)\.\.?(/|$)#', $file)) return false;

  $existingParent = dirname($file);
  while (!is_dir($existingParent) && $existingParent !== '/boot/config' && $existingParent !== '/') {
    $existingParent = dirname($existingParent);
  }
  $realParent = realpath($existingParent);
  if ($realParent === false || ($realParent !== '/boot/config' && !str_starts_with($realParent, '/boot/config/'))) return false;

  if (is_link($file)) return false;
  $realFile = realpath($file);
  if ($realFile !== false && !str_starts_with($realFile, '/boot/config/')) return false;

  return $file;
}
$requestedFile = $_POST['#file'] ?? null;
$encryptionKeyAction = $requestedFile === '' && ($_POST['#include'] ?? null) === '/webGui/include/update.encryption.php';
$file = null;
if ($requestedFile !== null && !$encryptionKeyAction) {
  $file = resolve_update_file_path($requestedFile, $_POST['#include'] ?? null);
  if ($file === false) {
    http_response_code(400);
    syslog(LOG_INFO, 'Invalid #file path');
    exit;
  }
}

// unRAID update control
readfile('update.htm');
flush();

$docroot = $_SERVER['DOCUMENT_ROOT'] ?: "/usr/local/emhttp";
require_once "$docroot/plugins/dynamix/include/Wrappers.php";

if ($encryptionKeyAction) {
  require "$docroot/webGui/include/update.encryption.php";
  exit;
}

if ($file !== null) {
  $raw_file = isset($_POST['#raw_file']) ? ($_POST['#raw_file'] === 'true') : false;
  $section = $_POST['#section'] ?? false;
  $cleanup = isset($_POST['#cleanup']);

  $default = [];
  if($file && isset($_POST['#default'])) {
    if(isset($_POST['#defaultfile'])) {
      $defaultfile = $_POST['#defaultfile'];
      if ($defaultfile && $defaultfile[0]!='/') $defaultfile = "$docroot/plugins/$defaultfile";
      $default = parse_ini_file($defaultfile, $section) ?: [];
    } elseif(isset($_POST['#defaults'])) {
      $default = is_array($_POST['#defaults']) ? ($_POST['#defaults'] ?: []) : [];
    } else {
      $default = parse_ini_file("$docroot/plugins/".basename(dirname($file))."/default.cfg", $section) ?: [];
    }
  }

  // if the file is not a raw file, it can be parsed 
  $keys = (is_file($file) && !$raw_file) ? (parse_ini_file($file, $section) ?: []) : [];

  // the 'save' switch can be reset by the include file to disallow settings saving
  $save = true;
  if (isset($_POST['#include'])) {
    $include = realpath($docroot.'/'.$_POST['#include']);
    if (strpos($include, $docroot) === 0) include $include; else {
      syslog(LOG_INFO, "Include file not allowed: $include. Settings not saved!");
      $save = false;
    }
  }
  if ($save) {
    $text = "";
    if ($section) {
      foreach ($_POST as $key => $value) if ($key[0]!='#') $keys[$section][$key] = $default[$section][$key] ?? $value;
      foreach ($keys as $section => $block) {
        $text .= "[$section]\n";
        foreach ($block as $key => $value) if (strlen($value) || !$cleanup) $text .= "$key=\"$value\"\n";
      }
    } else {
      foreach ($_POST as $key => $value) if ($key[0]!='#') $keys[$key] = $default[$key] ?? $value;
      foreach ($keys as $key => $value) if (strlen($value) || !$cleanup) $text .= "$key=\"$value\"\n";
    }
    @mkdir(dirname($file));
    file_put_contents_atomic($file,$text);
  }
}
if (isset($_POST['#command'])) {
  if (isset($_POST['#env'])) {
    foreach ($_POST['#env'] as $env) putenv($env);
  }
  $command = $_POST['#command'];
  if (strpos($command, $docroot) !== 0)
    $command = "$docroot/$command";
  $command = realpath($command);
  if ($command === false || strpos($command, rtrim(realpath($docroot), '/') . '/') !== 0)
    syslog(LOG_INFO, "Invalid #command: {$_POST['#command']}");
  else {
    $command = escapeshellcmd($command);
    if (isset($_POST['#arg'])) {
      $args = $_POST['#arg'];
      ksort($args);
      $command .= " ".implode(" ", array_map("escapeshellarg", $args));
    }
    syslog(LOG_INFO, $command);
    $proc = popen($command, 'r');
    while (!feof($proc)) {
      write_log(fgets($proc));
    }
    @pclose($proc);
  }
}
?>

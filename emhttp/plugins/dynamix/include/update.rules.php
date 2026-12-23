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
// Prepare all assignments before writing so an invalid row cannot leave a partial swap.
function network_rules_update($rules, $assignments) {
  $rows = explode("\n", $rules);
  $inventory = [];
  foreach ($rows as $index => $row) {
    if (preg_match('/^SUBSYSTEM==.*ATTR\{address\}=="([0-9a-f:]+)".*NAME="(eth[A-Za-z0-9_.-]{0,12})"/i', $row, $match)) {
      $inventory[strtolower($match[1])] = $index;
    }
  }
  $updates = [];
  foreach ($assignments as $name => $mac) {
    if (!str_starts_with((string)$name, 'eth')) continue;
    if (!preg_match('/^eth[A-Za-z0-9_.-]{0,12}$/D', $name) || !is_string($mac) ||
        !preg_match('/^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$/D', $mac)) return null;
    $mac = strtolower($mac);
    if (!isset($inventory[$mac]) || isset($updates[$mac])) return null;
    $updates[$mac] = $name;
  }
  foreach ($updates as $mac => $name) {
    $index = $inventory[$mac];
    $rows[$index] = preg_replace('/NAME="[^"]*"/', 'NAME="'.$name.'"', $rows[$index]);
  }
  // Every configured editable interface must still have a distinct name after the update.
  $names = [];
  foreach ($inventory as $index) {
    preg_match('/NAME="([^"]*)"/', $rows[$index], $match);
    if (isset($names[$match[1]])) return null;
    $names[$match[1]] = true;
  }
  return implode("\n", $rows);
}

$cfg = '/boot/config/network-rules.cfg';
$rules = @file_get_contents($cfg);
$updated = $rules === false ? null : network_rules_update($rules, $_POST);
if ($updated !== null) {
  file_put_contents_atomic($cfg, $updated);
  touch('/tmp/network-rules.tmp');
}
$save = false;
?>

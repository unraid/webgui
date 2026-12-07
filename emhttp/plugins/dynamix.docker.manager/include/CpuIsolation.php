<?php
// Keep automatic CPU isolation separate from the container's user-selected pin.
const DOCKER_CPU_ISOLATION_LABEL = 'net.unraid.docker.cpuset.default';
const DOCKER_CPU_ISOLATION_STATE = '/var/lib/docker/unraid/cpuset-defaults';

function docker_cpu_list($list) {
  $list = trim($list);
  if ($list === '') return [];
  $cpus = [];
  foreach (explode(',', $list) as $range) {
    if (!preg_match('/^(\d+)(?:-(\d+))?$/D', $range, $match)) return null;
    $first = (int)$match[1];
    $last = isset($match[2]) ? (int)$match[2] : $first;
    if ($last < $first || $last > 1048575 || $last - $first > 1048575) return null;
    for ($cpu = $first; $cpu <= $last; $cpu++) $cpus[$cpu] = $cpu;
  }
  sort($cpus, SORT_NUMERIC);
  return $cpus;
}

function docker_cpu_isolation_policy($online, $isolated) {
  $online = docker_cpu_list($online);
  $isolated = docker_cpu_list($isolated);
  if (!$online || $isolated === null) return null;
  $available = array_diff($online, $isolated);
  if (!$available) return null;
  return [
    'online' => implode(',', $online),
    'default' => implode(',', $available),
    'isolated' => count($available) !== count($online),
  ];
}

function docker_cpu_isolation_read_policy() {
  $online = @file_get_contents('/sys/devices/system/cpu/online');
  $isolated = @file_get_contents('/sys/devices/system/cpu/isolated');
  return $online === false || $isolated === false ? null : docker_cpu_isolation_policy($online, $isolated);
}

function docker_cpu_isolation_managed($info) {
  return ($info['Config']['Labels']['net.unraid.docker.managed'] ?? '') === 'dockerman';
}

function docker_cpu_isolation_record_path($info, $dir = DOCKER_CPU_ISOLATION_STATE) {
  $id = $info['Id'] ?? '';
  return preg_match('/^[a-f0-9]{64}$/D', $id) ? "$dir/$id.json" : null;
}

function docker_cpu_isolation_read_record($info, $dir = DOCKER_CPU_ISOLATION_STATE) {
  $path = docker_cpu_isolation_record_path($info, $dir);
  if (!$path || !is_file($path)) return null;
  $record = json_decode((string)@file_get_contents($path), true);
  return is_array($record) ? array_filter($record, 'is_string') : [];
}

function docker_cpu_isolation_user_pin($info, $record) {
  $pin = (string)($info['HostConfig']['CpusetCpus'] ?? '');
  if ($pin === '' || !docker_cpu_isolation_managed($info)) return $pin;
  // A record supersedes the original creation label once we reconcile the
  // container. If an external update changes the CPU set, it is an explicit pin.
  $automatic = $record ?? [$info['Config']['Labels'][DOCKER_CPU_ISOLATION_LABEL] ?? ''];
  $current = docker_cpu_list($pin);
  foreach ($automatic as $mask) {
    if ($current && $current === docker_cpu_list($mask)) return '';
  }
  return $pin;
}

function docker_cpu_isolation_target($info, $record, $policy) {
  if (!docker_cpu_isolation_managed($info) || $policy === null ||
      docker_cpu_isolation_user_pin($info, $record) !== '') return null;
  $current = (string)($info['HostConfig']['CpusetCpus'] ?? '');
  // No isolation: leave ordinary containers alone. A previously automatic
  // pin must widen to all online CPUs (Docker update cannot unset a cpuset).
  if (!$policy['isolated'] && $current === '') return null;
  return docker_cpu_list($current) === docker_cpu_list($policy['default']) ? null : $policy['default'];
}

function docker_cpu_isolation_write_record($path, $record) {
  $tmp = tempnam(dirname($path), '.cpuset-');
  if ($tmp === false) return false;
  $ok = file_put_contents($tmp, json_encode($record)) !== false && rename($tmp, $path);
  if (!$ok) @unlink($tmp);
  return $ok;
}

// The lock is held by the caller across inspect, record and Docker update.
// Save both masks before updating so interruption cannot turn an automatic
// mask into an apparent user pin. Never apply an update without saving intent.
function docker_cpu_isolation_reconcile($info, $policy, $update, $dir = DOCKER_CPU_ISOLATION_STATE) {
  if (!docker_cpu_isolation_managed($info)) return true;
  $path = docker_cpu_isolation_record_path($info, $dir);
  if (!$path || !isset($info['HostConfig']['CpusetCpus'])) return false;
  $record = docker_cpu_isolation_read_record($info, $dir);
  $current = (string)$info['HostConfig']['CpusetCpus'];
  if ($policy === null && docker_cpu_isolation_user_pin($info, $record) === '') return false;
  $target = docker_cpu_isolation_target($info, $record, $policy);
  if ($target === null) {
    // An unapplied first update must not claim a future explicit pin after
    // isolation has been removed and the container is still unpinned.
    if ($current === '' && $record !== null && $record !== []) {
      return docker_cpu_isolation_write_record($path, []);
    }
    // Suppress an obsolete creation label or migration record if somebody
    // has since assigned a different explicit CPU set outside DockerMan.
    if ($current !== '' && docker_cpu_isolation_user_pin($info, $record) !== '' &&
        ($record !== null || isset($info['Config']['Labels'][DOCKER_CPU_ISOLATION_LABEL]))) {
      return $record === [] || docker_cpu_isolation_write_record($path, []);
    }
    // An interrupted update may have succeeded before its final record write.
    // Once the desired mask is observed, forget the obsolete pending mask.
    if ($record !== null && $record !== [$current] && $current !== '' &&
        docker_cpu_isolation_user_pin($info, $record) === '') {
      return docker_cpu_isolation_write_record($path, [$current]);
    }
    return true;
  }
  if (!docker_cpu_isolation_write_record($path, [$current, $target])) return false;
  if (!$update($info['Id'], $target)) return false;
  return docker_cpu_isolation_write_record($path, [$target]);
}

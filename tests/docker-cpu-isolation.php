#!/usr/bin/env php
<?php
require dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/CpuIsolation.php';

function same($expected, $actual, $message) {
  if ($expected !== $actual) throw new RuntimeException($message.': '.var_export($actual, true));
}

same(['online'=>'0,1,2,3,4,5,6,7', 'default'=>'0,1,4,5', 'isolated'=>true],
  docker_cpu_isolation_policy('0-7', '2-3,6-7'), 'range subtraction');
same(['online'=>'0,2,4,8', 'default'=>'0,2,8', 'isolated'=>true],
  docker_cpu_isolation_policy('0,2,4,8', '4-7'), 'offline CPUs do not enter the default');
same(['online'=>'0,1,2,3', 'default'=>'0,1,2,3', 'isolated'=>false],
  docker_cpu_isolation_policy('0-3', ''), 'no isolation');
same(null, docker_cpu_isolation_policy('0-3', '0-3'), 'never produce an unrestricted empty set');
same(null, docker_cpu_isolation_policy('0-3', 'bad'), 'invalid topology');

$policy = docker_cpu_isolation_policy('0-7', '6-7');
$noIsolation = docker_cpu_isolation_policy('0-7', '');
$id = str_repeat('a', 64);
$info = [
  'Id'=>$id,
  'Config'=>['Labels'=>['net.unraid.docker.managed'=>'dockerman']],
  'HostConfig'=>['CpusetCpus'=>''],
];
same('0,1,2,3,4,5', docker_cpu_isolation_target($info, null, $policy), 'existing unpinned gets default');
same(null, docker_cpu_isolation_target($info, null, $noIsolation), 'never change ordinary unpinned containers');
$info['HostConfig']['CpusetCpus'] = '6,7';
same(null, docker_cpu_isolation_target($info, null, $policy), 'explicit isolated pin stays unchanged');
same('6,7', docker_cpu_isolation_user_pin($info, null), 'explicit pin stays visible');

$info['HostConfig']['CpusetCpus'] = '0-5';
$info['Config']['Labels']['net.unraid.docker.cpuset.default'] = '0,1,2,3,4,5';
same('', docker_cpu_isolation_user_pin($info, null), 'automatic creation pin is not user pin');
same(null, docker_cpu_isolation_target($info, null, $policy), 'unchanged auto mask');
$changed = docker_cpu_isolation_policy('0-7', '2-3');
same('0,1,4,5,6,7', docker_cpu_isolation_target($info, null, $changed), 'automatic mask follows the active boot isolation');
same('0,1,2,3,4,5,6,7', docker_cpu_isolation_target($info, null, $noIsolation), 'removing isolation widens existing automatic mask');

$info['HostConfig']['CpusetCpus'] = '0,1,4,5,6,7';
same('', docker_cpu_isolation_user_pin($info, ['0,1,4,5,6,7']), 'automatic update remains unpinned in WebGUI');
$info['HostConfig']['CpusetCpus'] = '7';
same('7', docker_cpu_isolation_user_pin($info, ['0,1,4,5,6,7']), 'external explicit change is preserved');
same(null, docker_cpu_isolation_target($info, ['0,1,4,5,6,7'], $changed), 'do not overwrite changed explicit pin');
$info['Config']['Labels']['net.unraid.docker.managed'] = 'composeman';
$info['HostConfig']['CpusetCpus'] = '';
same(null, docker_cpu_isolation_target($info, null, $policy), 'externally managed container unchanged');

$dir = sys_get_temp_dir().'/docker-cpu-isolation-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
  $info['Config']['Labels'] = ['net.unraid.docker.managed'=>'dockerman'];
  $info['HostConfig']['CpusetCpus'] = '';
  $calls = [];
  $update = function($id, $mask) use (&$calls, &$info) {
    $calls[] = [$id, $mask];
    $info['HostConfig']['CpusetCpus'] = $mask;
    return true;
  };
  same(true, docker_cpu_isolation_reconcile($info, $policy, $update, $dir), 'migrate existing container');
  same([[$id, '0,1,2,3,4,5']], $calls, 'update uses exact ID and non-isolated set');
  same(['0,1,2,3,4,5'], docker_cpu_isolation_read_record($info, $dir), 'persist automatic pin');
  same(true, docker_cpu_isolation_reconcile($info, $policy, $update, $dir), 'same policy restart');
  same(1, count($calls), 'restart does not rewrite unchanged mask');
  same(true, docker_cpu_isolation_reconcile($info, $changed, $update, $dir), 'isolation changes at reboot');
  same('0,1,4,5,6,7', $info['HostConfig']['CpusetCpus'], 'updated mask');
  same(false, docker_cpu_isolation_reconcile($info, $noIsolation, fn() => false, $dir), 'failed update leaves recoverable intent');
  same('', docker_cpu_isolation_user_pin($info, docker_cpu_isolation_read_record($info, $dir)), 'old mask remains automatic after error');
  // Simulate an acknowledged-by-Docker update interrupted before the final record.
  $info['HostConfig']['CpusetCpus'] = '0,1,2,3,4,5,6,7';
  same(true, docker_cpu_isolation_reconcile($info, $noIsolation, $update, $dir), 'recover completed update');
  same(['0,1,2,3,4,5,6,7'], docker_cpu_isolation_read_record($info, $dir), 'forget old pending mask');
  $info['HostConfig']['CpusetCpus'] = '0,1,2,3,4,5,6,7';
  same('0,1,2,3,4,5,6,7', $info['HostConfig']['CpusetCpus'], 'all online CPUs');
  $info['HostConfig']['CpusetCpus'] = '7';
  same(true, docker_cpu_isolation_reconcile($info, $policy, $update, $dir), 'manual pin stays unchanged');
  same([], docker_cpu_isolation_read_record($info, $dir), 'retire automatic marker on explicit update');
  same(2, count($calls), 'no write to explicit isolated pin');
  same(true, docker_cpu_isolation_reconcile($info, null, $update, $dir), 'explicit pin independent of isolation read failure');
  $info['HostConfig']['CpusetCpus'] = '';
  same(false, docker_cpu_isolation_reconcile($info, null, $update, $dir), 'invalid topology never opens an unpinned container');
  same(false, docker_cpu_isolation_reconcile($info, $policy, fn() => false, $dir), 'initial update fails');
  same(['', '0,1,2,3,4,5'], docker_cpu_isolation_read_record($info, $dir), 'pending first mask');
  same(true, docker_cpu_isolation_reconcile($info, $noIsolation, $update, $dir), 'isolation removed before initial update succeeds');
  same([], docker_cpu_isolation_read_record($info, $dir), 'retire unapplied pending mask');
  $info['HostConfig']['CpusetCpus'] = '0-5';
  same('0-5', docker_cpu_isolation_user_pin($info, docker_cpu_isolation_read_record($info, $dir)), 'explicit pin matching abandoned target stays explicit');
  same(true, docker_cpu_isolation_reconcile($info, $noIsolation, $update, $dir), 'do not widen abandoned-target explicit pin');
  same(2, count($calls), 'explicit pin is not rewritten');

} finally {
  foreach (glob("$dir/*") ?: [] as $path) unlink($path);
  rmdir($dir);
}

echo "Docker CPU isolation tests passed\n";

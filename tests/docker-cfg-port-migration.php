#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!filter_var(ini_get('short_open_tag'), FILTER_VALIDATE_BOOLEAN)) {
  if (in_array('--short-open-tag', $argv ?? [], true)) {
    throw new RuntimeException('Failed to enable short_open_tag for Helpers.php.');
  }
  $code = 0;
  passthru(escapeshellarg(PHP_BINARY) . ' -d short_open_tag=1 ' . escapeshellarg(__FILE__) . ' --short-open-tag', $code);
  exit($code);
}

$writeCount = 0;

if (!function_exists('file_put_contents_atomic')) {
  function file_put_contents_atomic(string $filename, string $data): int|false {
    global $writeCount;
    $writeCount++;
    $tmp = $filename . '.tmp.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $data) !== strlen($data)) {
      @unlink($tmp);
      return false;
    }
    if (!@rename($tmp, $filename)) {
      @unlink($tmp);
      return false;
    }
    return strlen($data);
  }
}

require dirname(__DIR__) . '/emhttp/plugins/dynamix.docker.manager/include/Helpers.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void {
  if ($expected !== $actual) {
    throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
  }
}

$tmpDir = sys_get_temp_dir() . '/unraid-docker-cfg-migration-' . bin2hex(random_bytes(6));
if (!mkdir($tmpDir, 0700)) {
  throw new RuntimeException('Failed to create temporary directory.');
}

try {
  $cfgfile = $tmpDir . '/docker.cfg';

  // 1. Secondary NIC only (ETH1) with ETH0 active -> no rewrite, inode unchanged.
  $writeCount = 0;
  $eth1Only = "DOCKER_ENABLED=\"yes\"\nDOCKER_SUBNET_ETH1=\"192.168.0.0/24\"\nDOCKER_GATEWAY_ETH1=\"192.168.0.1\"\n";
  file_put_contents($cfgfile, $eth1Only);
  clearstatcache(true, $cfgfile);
  $inodeBefore = fileinode($cfgfile);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'ETH1-only config must not migrate for ETH0');
  clearstatcache(true, $cfgfile);
  assertSameValue(0, $writeCount, 'ETH1-only config must not write docker.cfg');
  assertSameValue($inodeBefore, fileinode($cfgfile), 'ETH1-only config must keep inode unchanged');
  assertSameValue($eth1Only, file_get_contents($cfgfile), 'ETH1-only config contents must remain unchanged');

  // 2. WLAN0 only with ETH0 active -> no rewrite, inode unchanged.
  $writeCount = 0;
  $wlanOnly = "DOCKER_ENABLED=\"yes\"\nDOCKER_SUBNET_WLAN0=\"192.168.0.0/24\"\n";
  file_put_contents($cfgfile, $wlanOnly);
  clearstatcache(true, $cfgfile);
  $inodeBefore = fileinode($cfgfile);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'WLAN0-only config must not migrate for ETH0');
  clearstatcache(true, $cfgfile);
  assertSameValue(0, $writeCount, 'WLAN0-only config must not write docker.cfg');
  assertSameValue($inodeBefore, fileinode($cfgfile), 'WLAN0-only config must keep inode unchanged');
  assertSameValue($wlanOnly, file_get_contents($cfgfile), 'WLAN0-only config contents must remain unchanged');

  // 3. No _SUBNET_ keys -> no rewrite.
  $writeCount = 0;
  $noSubnets = "DOCKER_ENABLED=\"yes\"\nDOCKER_IMAGE_SIZE=\"35\"\n";
  file_put_contents($cfgfile, $noSubnets);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'Config without _SUBNET_ must not migrate');
  assertSameValue(0, $writeCount, 'Config without _SUBNET_ must not write docker.cfg');

  // 4. Empty or invalid port -> no rewrite.
  $writeCount = 0;
  $br0Cfg = "DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\n";
  file_put_contents($cfgfile, $br0Cfg);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, ''), 'Empty port must not migrate');
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'eth0'), 'Lowercase port must not migrate');
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0;id'), 'Invalid port must not migrate');
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, "ETH0\n"), 'Port with trailing newline must not migrate');
  assertSameValue(0, $writeCount, 'Invalid ports must not write docker.cfg');

  // 5. Legitimate migration with multiple subnets/VLANs + unrelated ETH1 entry -> single write, then idempotent.
  $writeCount = 0;
  $multiCfg = implode("\n", [
    'DOCKER_ENABLED="yes"',
    'DOCKER_CUSTOM_NETWORKS="eth1 wlan0 "',
    '#DOCKER_SUBNET_BR0="192.168.0.0/24"',
    'DOCKER_SUBNET_BR0="192.168.0.0/24"',
    'DOCKER_SUBNET6_BR0="fd00::/64"',
    'DOCKER_GATEWAY_BR0="192.168.0.1"',
    'DOCKER_RANGE_BR0="192.168.0.128/25"',
    'DOCKER_DHCP_BR0="192.168.0.128/25"',
    'DOCKER_AUTO_BR0="no"',
    'DOCKER_SUBNET_BR0_10="10.0.10.0/24"',
    'DOCKER_SUBNET_ETH1="10.0.1.0/24"',
    '',
  ]);
  $expectedMultiCfg = implode("\n", [
    'DOCKER_ENABLED="yes"',
    'DOCKER_CUSTOM_NETWORKS="eth1 wlan0 "',
    '#DOCKER_SUBNET_BR0="192.168.0.0/24"',
    'DOCKER_SUBNET_ETH0="192.168.0.0/24"',
    'DOCKER_SUBNET6_ETH0="fd00::/64"',
    'DOCKER_GATEWAY_ETH0="192.168.0.1"',
    'DOCKER_RANGE_ETH0="192.168.0.128/25"',
    'DOCKER_DHCP_ETH0="192.168.0.128/25"',
    'DOCKER_AUTO_ETH0="no"',
    'DOCKER_SUBNET_ETH0_10="10.0.10.0/24"',
    'DOCKER_SUBNET_ETH1="10.0.1.0/24"',
    '',
  ]);
  file_put_contents($cfgfile, $multiCfg);
  assertSameValue(true, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'BR0 multi-subnet config must migrate to ETH0');
  assertSameValue(1, $writeCount, 'BR0 multi-subnet migration must perform exactly one write');
  assertSameValue($expectedMultiCfg, file_get_contents($cfgfile), 'BR0 and VLAN keys must migrate while comments, DOCKER_CUSTOM_NETWORKS, and ETH1 stay untouched');
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'Repeated migration must be a no-op');
  assertSameValue(1, $writeCount, 'Repeated migration must not write docker.cfg again');

  // 6. CRLF line endings (e.g. FAT32 /boot/config) preserved verbatim on migration.
  $writeCount = 0;
  $crlfCfg = "DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\r\nDOCKER_GATEWAY_BR0=\"192.168.0.1\"\r\n";
  $expectedCrlfCfg = "DOCKER_SUBNET_ETH0=\"192.168.0.0/24\"\r\nDOCKER_GATEWAY_ETH0=\"192.168.0.1\"\r\n";
  file_put_contents($cfgfile, $crlfCfg);
  assertSameValue(true, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'CRLF config must migrate cleanly');
  assertSameValue(1, $writeCount, 'CRLF migration must perform exactly one write');
  assertSameValue($expectedCrlfCfg, file_get_contents($cfgfile), 'CRLF line endings must be preserved');

  // 7. Config already containing ETH0 alongside BR0 -> no rewrite.
  $writeCount = 0;
  $bothCfg = "DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\nDOCKER_SUBNET_ETH0=\"10.0.0.0/24\"\n";
  file_put_contents($cfgfile, $bothCfg);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'Config with existing ETH0 keys must not migrate');
  assertSameValue(0, $writeCount, 'Config with existing ETH0 keys must not write docker.cfg');

  // 8. Commented _SUBNET_ line only -> no rewrite.
  $writeCount = 0;
  $commentedCfg = "#DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\nDOCKER_GATEWAY_BR0=\"192.168.0.1\"\n";
  file_put_contents($cfgfile, $commentedCfg);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'ETH0'), 'Commented _SUBNET_ line must not trigger migration');
  assertSameValue(0, $writeCount, 'Commented _SUBNET_ config must not write docker.cfg');
  assertSameValue($commentedCfg, file_get_contents($cfgfile), 'Commented _SUBNET_ config must remain unchanged');

  // 9. Multi-subnet BR0 + VLAN targeting WLAN0 -> no rewrite (rc.docker cannot restore multi-subnet WLAN0 keys).
  $writeCount = 0;
  $multiWlanCfg = "DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\nDOCKER_SUBNET_BR0_10=\"10.0.10.0/24\"\n";
  file_put_contents($cfgfile, $multiWlanCfg);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'WLAN0'), 'Multi-subnet config must not migrate to WLAN0');
  assertSameValue(0, $writeCount, 'Multi-subnet WLAN0 guard must not write docker.cfg');
  assertSameValue($multiWlanCfg, file_get_contents($cfgfile), 'Multi-subnet config must remain unchanged');

  // 10. Single-subnet BR0 targeting WLAN0 -> migrates cleanly (preserving existing behavior).
  $writeCount = 0;
  $singleWlanCfg = "DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\nDOCKER_GATEWAY_BR0=\"192.168.0.1\"\n";
  $expectedSingleWlanCfg = "DOCKER_SUBNET_WLAN0=\"192.168.0.0/24\"\nDOCKER_GATEWAY_WLAN0=\"192.168.0.1\"\n";
  file_put_contents($cfgfile, $singleWlanCfg);
  assertSameValue(true, migrate_docker_cfg_port($cfgfile, 'WLAN0'), 'Single-subnet BR0 config must migrate to WLAN0');
  assertSameValue(1, $writeCount, 'Single-subnet WLAN0 migration must perform exactly one write');
  assertSameValue($expectedSingleWlanCfg, file_get_contents($cfgfile), 'Single-subnet keys must migrate to WLAN0');

  // 11. Duplicate-key collision (BR0 + ETH0 -> BOND0) -> no rewrite.
  $writeCount = 0;
  $collisionCfg = "DOCKER_SUBNET_BR0=\"192.168.0.0/24\"\nDOCKER_SUBNET_ETH0=\"10.0.0.0/24\"\n";
  file_put_contents($cfgfile, $collisionCfg);
  assertSameValue(false, migrate_docker_cfg_port($cfgfile, 'BOND0'), 'Collision migrating BR0 and ETH0 to BOND0 must be rejected');
  assertSameValue(0, $writeCount, 'Collision migration must not write docker.cfg');
  assertSameValue($collisionCfg, file_get_contents($cfgfile), 'Collision config must remain unchanged');

  // 12. Source assertion on DockerClient.php.
  $clientSource = file_get_contents(dirname(__DIR__) . '/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php');
  if ($clientSource === false) {
    throw new RuntimeException('Could not read DockerClient.php.');
  }
  if (strpos($clientSource, 'migrate_docker_cfg_port($docker_cfgfile, $port);') === false) {
    throw new RuntimeException('DockerClient.php must call migrate_docker_cfg_port($docker_cfgfile, $port).');
  }
  if (strpos($clientSource, "sed -ri 's/_(BR0|BOND0|ETH0)") !== false) {
    throw new RuntimeException('DockerClient.php must not run the unconditional sed -ri rewrite.');
  }

  echo "Docker config port migration regression test passed.\n";
} finally {
  if (isset($cfgfile) && is_file($cfgfile)) {
    @unlink($cfgfile);
  }
  @rmdir($tmpDir);
}

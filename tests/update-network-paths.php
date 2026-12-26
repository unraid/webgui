#!/usr/bin/env php
<?php
declare(strict_types=1);

// Runs the real update.php in a child process, with its system paths moved into a temporary root.

function check(bool $ok, string $message): void
{
  if (!$ok) throw new RuntimeException($message);
}

function post(string $root, array $post): string
{
  $code = '$_SERVER["DOCUMENT_ROOT"] = $argv[1]; $_POST = json_decode($argv[2], true);'
    .'register_shutdown_function(function () { fwrite(STDERR, "status=".(http_response_code() ?: 200)); });'
    .'chdir($argv[1]); require "update.php";';
  $process = proc_open(
    [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'display_errors=stdout', '-r', $code, "$root/emhttp", json_encode($post)],
    [1 => ['pipe', 'w'], 2 => ['file', "$root/stderr", 'w']], $pipes
  );
  $output = stream_get_contents($pipes[1]);
  proc_close($process);
  preg_match('/status=(\d+)/', file_get_contents("$root/stderr"), $match);
  check(!preg_match('/(Fatal|Parse) error/', $output), "update.php crashed: $output");
  return $match[1] ?? 'none';
}

$repo = dirname(__DIR__).'/emhttp';
$root = realpath(sys_get_temp_dir()).'/update-network-paths-'.bin2hex(random_bytes(8));
check(mkdir($root, 0700), 'Could not create the temporary root.');
register_shutdown_function(fn() => exec('rm -rf '.escapeshellarg($root)));

$include = "$root/emhttp/plugins/dynamix/include";
foreach ([$include, "$root/emhttp/plugins/dynamix/scripts", "$root/boot/config/wireguard", "$root/var/local/emhttp", "$root/etc"] as $dir) {
  mkdir($dir, 0777, true);
}
symlink('plugins/dynamix', "$root/emhttp/webGui");
symlink("$root/boot/config/wireguard", "$root/etc/wireguard");

$source = file_get_contents("$repo/update.php");
foreach (['/boot/config', '/var/local/emhttp', '/etc/wireguard'] as $path) {
  $source = str_replace($path, $root.$path, $source);
}
file_put_contents("$root/emhttp/update.php", $source);
copy("$repo/update.htm", "$root/emhttp/update.htm");
copy("$repo/plugins/dynamix/include/Wrappers.php", "$include/Wrappers.php");
copy("$repo/plugins/dynamix/include/update.ethernet.php", "$include/update.ethernet.php");
// The WireGuard include drives iptables and wg-quick; keep only its use of $file and $save.
file_put_contents("$include/update.wireguard.php", '<?php file_put_contents($file, "[Interface]\n"); $save = false;');
file_put_contents("$root/emhttp/plugins/dynamix/scripts/netconfig", "#!/bin/sh\nprintf '%s' \"\$1\" > '$root/netconfig.arg'\n");
chmod("$root/emhttp/plugins/dynamix/scripts/netconfig", 0755);

$ini = "$root/var/local/emhttp/network.ini";
$original = "[eth0]\nMTU=\"\"\nUSE_DHCP:0=\"yes\"\n[eth1]\nMTU=\"9000\"\n";
$ethernet = [
  '#file' => $ini, '#include' => '/webGui/include/update.ethernet.php', '#section' => 'eth0',
  '#command' => '/webGui/scripts/netconfig', '#arg' => [1 => 'eth0'],
  'BONDING' => 'no', 'BRIDGING' => 'no', 'USE_DHCP:0' => 'no', 'IPADDR:0' => '192.0.2.10',
];

// An interface save updates network.ini, keeps the other ports and runs netconfig.
file_put_contents($ini, $original);
check(post($root, $ethernet) === '200', 'Interface settings were rejected.');
$saved = parse_ini_file($ini, true);
check($saved['eth0']['IPADDR:0'] === '192.0.2.10' && $saved['eth0']['USE_DHCP:0'] === 'no', 'Interface settings were not saved.');
check($saved['eth1']['MTU'] === '9000', 'Settings of another interface were lost.');
check(@file_get_contents("$root/netconfig.arg") === 'eth0', 'netconfig did not run for eth0.');

// A tunnel save reaches the boot device through the /etc/wireguard link.
$wireguard = ['#include' => '/webGui/include/update.wireguard.php'];
check(post($root, ['#file' => "$root/etc/wireguard/wg0.conf"] + $wireguard) === '200', 'WireGuard settings were rejected.');
check(@file_get_contents("$root/boot/config/wireguard/wg0.conf") === "[Interface]\n", 'WireGuard settings were not saved.');
check(post($root, ['#file' => "$root/etc/wireguard/wg10.conf"] + $wireguard) === '200', 'A two-digit tunnel was rejected.');
check(is_file("$root/boot/config/wireguard/wg10.conf"), 'A two-digit tunnel was not saved.');

// Everything else outside /boot/config stays rejected, and nothing runs or changes.
unlink("$root/netconfig.arg");
file_put_contents($ini, $original);
symlink("$root/etc", "$root/boot/config/linked");
$rejected = [
  'network.ini without its include' => array_diff_key($ethernet, ['#include' => 1]),
  'network.ini with another include' => $wireguard + $ethernet,
  'network.ini with a lookalike include' => ['#include' => '/plugins/other/update.ethernet.php'] + $ethernet,
  'another runtime file' => ['#file' => "$root/var/local/emhttp/var.ini"] + $ethernet,
  'traversal from the runtime directory' => ['#file' => "$root/var/local/emhttp/../emhttp/network.ini"] + $ethernet,
  'a WireGuard file that is not a tunnel' => ['#file' => "$root/etc/wireguard/evil.sh"] + $wireguard,
  'a WireGuard cfg file' => ['#file' => "$root/etc/wireguard/wg0.cfg"] + $wireguard,
  'a boot directory that links elsewhere' => ['#file' => "$root/boot/config/linked/file.cfg"],
  'traversal from the WireGuard directory' => ['#file' => "$root/etc/wireguard/../passwd"] + $wireguard,
  'a tunnel name with a trailing newline' => ['#file' => "$root/etc/wireguard/wg0.conf\n"] + $wireguard,
  'an array' => ['#file' => [$ini]] + $ethernet,
];
foreach ($rejected as $name => $post) {
  check(post($root, $post) === '400', "Accepted $name.");
  check(!file_exists("$root/netconfig.arg"), "Ran netconfig for $name.");
  check(file_get_contents($ini) === $original, "Changed network.ini for $name.");
}

// A link must not redirect either write.
rename($ini, "$ini.real");
symlink("$ini.real", $ini);
check(post($root, $ethernet) === '400', 'Accepted a linked network.ini.');
symlink("$root/etc/target", "$root/boot/config/wireguard/wg1.conf");
check(post($root, ['#file' => "$root/etc/wireguard/wg1.conf"] + $wireguard) === '400', 'Accepted a linked tunnel file.');

// Without the link to the boot device a tunnel save would be lost on reboot.
unlink("$root/etc/wireguard");
mkdir("$root/etc/other");
symlink("$root/etc/other", "$root/etc/wireguard");
check(post($root, ['#file' => "$root/etc/wireguard/wg0.conf"] + $wireguard) === '400', 'Accepted a tunnel directory linked off the boot device.');
unlink("$root/etc/wireguard");
mkdir("$root/etc/wireguard");
check(post($root, ['#file' => "$root/etc/wireguard/wg0.conf"] + $wireguard) === '400', 'Accepted a tunnel file off the boot device.');

// The pages must keep posting the values that update.php expects.
foreach (['Eth0', 'EthX'] as $page) {
  $form = file_get_contents("$repo/plugins/dynamix/$page.page");
  check(str_contains($form, 'name="#file" value="<?=$ini?>"') && str_contains($form, 'name="#include" value="/webGui/include/update.ethernet.php"'), "$page.page posts different values.");
}
foreach (['WG0' => '$conf_wg0', 'WGX' => '$conf_wgX'] as $page => $conf) {
  $form = file_get_contents("$repo/plugins/dynamix/$page.page");
  check(str_contains($form, 'name="#file" value="<?='.$conf.'?>"') && str_contains($form, 'name="#include" value="/webGui/include/update.wireguard.php"'), "$page.page posts different values.");
}
check(str_contains(file_get_contents("$repo/plugins/dynamix/Eth0.page"), "\$ini      = '/var/local/emhttp/network.ini';"), 'Eth0.page uses another runtime file.');
check(str_contains(file_get_contents("$repo/plugins/dynamix/WG0.page"), "\$etc = '/etc/wireguard';"), 'WG0.page uses another tunnel directory.');

echo "Network and WireGuard settings path test passed.\n";

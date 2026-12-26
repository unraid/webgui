#!/usr/bin/env php
<?php
declare(strict_types=1);

// Runs the real update.wireguard.php in a temporary root. Every system command is a stub.

function check(bool $ok, string $message): void
{
  if (!$ok) throw new RuntimeException($message);
}

/** Post to update.php (as the forms do) or straight to the include (as the page scripts do). */
function post(string $root, string $script, array $post): string
{
  $code = '$_SERVER["DOCUMENT_ROOT"] = $argv[1]; $_POST = json_decode($argv[3], true); $login_locale = "";'
    .'register_shutdown_function(function () { fwrite(STDERR, "status=".(http_response_code() ?: 200)); });'
    .'chdir($argv[1]); require $argv[2];';
  $process = proc_open(
    [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'display_errors=stdout', '-r', $code, "$root/emhttp", "$root/emhttp/$script", json_encode($post)],
    [1 => ['pipe', 'w'], 2 => ['file', "$root/stderr", 'w']], $pipes, null, ['PATH' => "$root/bin"]
  );
  $output = stream_get_contents($pipes[1]);
  proc_close($process);
  check(!preg_match('/(?:Fatal|Parse) error: .*/', $output, $error), 'The handler crashed: '.($error[0] ?? ''));
  preg_match('/status=(\d+)/', file_get_contents("$root/stderr"), $match);
  return $match[1] ?? 'none';
}

/** Contents of every file below the root, except the harness output. */
function snapshot(string $root): array
{
  $files = [];
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile() && basename((string)$file) !== 'stderr') $files[(string)$file] = file_get_contents((string)$file);
  }
  ksort($files);
  return $files;
}

$repo = dirname(__DIR__).'/emhttp';
$root = realpath(sys_get_temp_dir()).'/wireguard-config-path-'.bin2hex(random_bytes(8));
check(mkdir($root, 0700), 'Could not create the temporary root.');
register_shutdown_function(fn() => exec('rm -rf '.escapeshellarg($root)));

$include = "$root/emhttp/plugins/dynamix/include";
foreach ([$include, "$root/bin", "$root/boot/config/wireguard/peers", "$root/etc/rc.d", "$root/var/local/emhttp", "$root/var/log", "$root/var/run", "$root/tmp"] as $dir) {
  mkdir($dir, 0777, true);
}
symlink('plugins/dynamix', "$root/emhttp/webGui");
symlink("$root/boot/config/wireguard", "$root/etc/wireguard");
file_put_contents("$root/var/local/emhttp/nginx.ini", "NGINX_CERTNAME=\"\"\n");
file_put_contents("$root/emhttp/update.htm", '');

$paths = [];
foreach (['/boot/config', '/etc/', '/var/local/emhttp', '/var/log/', '/var/run/', '/tmp/'] as $path) $paths[$path] = $root.$path;
file_put_contents("$root/emhttp/update.php", strtr(file_get_contents("$repo/update.php"), $paths));
file_put_contents("$include/update.wireguard.php", strtr(file_get_contents("$repo/plugins/dynamix/include/update.wireguard.php"), $paths + ["'/etc/wireguard'" => "'$root/etc/wireguard'"]));
foreach (['Wrappers.php', 'Helpers.php', 'Secure.php'] as $file) copy("$repo/plugins/dynamix/include/$file", "$include/$file");
file_put_contents("$include/Translations.php", '<?php if (!function_exists("_")) { function _($text) { return $text; } }');
foreach (['docker', 'grep', 'awk', 'ip', 'ip6tables', 'iptables', 'logger', 'qrencode', 'upnpc', 'wg', 'wg-quick'] as $command) {
  file_put_contents("$root/bin/$command", "#!/bin/sh\nexit 0\n");
  chmod("$root/bin/$command", 0755);
}
// wg-quick runs through timeout, so record what it was asked to do here.
file_put_contents("$root/bin/timeout", "#!/bin/sh\necho \"\$*\" >> '$root/commands'\n");
chmod("$root/bin/timeout", 0755);

$handler = 'webGui/include/update.wireguard.php';
$etc = "$root/etc/wireguard";
$victim = "$root/etc/victim";
file_put_contents("$victim.cfg", "KEEP\n");
file_put_contents("$victim.conf", "KEEP\n");

// update.php accepts this form of #file. Whether it accepts the form's own value is a separate check.
$save = fn(string $vtun, array $extra = []) => $extra + [
  '#include' => "/$handler", '#file' => "$root/boot/config/wireguard/$vtun.conf", '#cmd' => 'update', '#cfg' => "$etc/$vtun.cfg",
  '#name' => 'tower', '#vtun' => $vtun, '#wg' => '', '#deleted' => '', '#type' => '0', '#subnets1' => '', '#subnets2' => '',
  '#shared1' => '', '#shared2' => '', '#internet' => '', 'Name:0' => 'test', 'PrivateKey:0' => 'PRIVATE', 'PublicKey:0' => 'PUBLIC',
];

// Saving works for one-digit and two-digit tunnels. Pages from before the fix still post #cfg.
foreach (['wg0', 'wg10'] as $vtun) {
  check(post($root, 'update.php', $save($vtun)) === '200', "$vtun was rejected.");
  check(str_contains((string)@file_get_contents("$etc/$vtun.conf"), 'PrivateKey=PRIVATE'), "$vtun.conf was not saved.");
  check(str_contains((string)@file_get_contents("$etc/$vtun.cfg"), 'PUBLIC'), "$vtun.cfg was not saved.");
}
// A posted settings path is ignored.
unlink("$etc/wg0.cfg");
post($root, 'update.php', $save('wg0', ['#cfg' => "$victim.cfg"]));
check(file_get_contents("$victim.cfg") === "KEEP\n", 'A posted #cfg path was written.');
check(is_file("$etc/wg0.cfg"), 'wg0.cfg was not saved when #cfg was posted.');
unlink("$etc/wg0.cfg");
post($root, 'update.php', array_diff_key($save('wg0'), ['#cfg' => 1]));
check(is_file("$etc/wg0.cfg"), 'wg0.cfg was not saved without a posted #cfg.');

// The .conf file follows the tunnel name too, not the posted #file.
file_put_contents("$root/boot/config/go", "KEEP\n");
unlink("$etc/wg0.conf");
post($root, 'update.php', $save('wg0', ['#file' => "$root/boot/config/go"]));
check(file_get_contents("$root/boot/config/go") === "KEEP\n" && is_file("$etc/wg0.conf"), 'A save wrote the .conf file of another path.');

// Adding and importing use the next free name.
$import = ['#cmd' => 'import', '#name' => 'tower', '#data' => "[Interface]\nPrivateKey=IMPORTED\nPublicKey=IMPORTED\nAddress=192.0.2.2/24\n[Peer]\nPublicKey=PEER\nAllowedIPs=192.0.2.0/24\n"];
check(post($root, $handler, ['#cmd' => 'addtunnel', '#name' => 'tower']) === '200' && is_file("$etc/wg1.conf"), 'A tunnel was not added.');
check(post($root, $handler, $import) === '200', 'An import was rejected.');
check(str_contains((string)@file_get_contents("$etc/wg2.conf"), 'IMPORTED') && str_contains((string)@file_get_contents("$etc/wg2.cfg"), 'IMPORTED'), 'An import was not saved.');

// The other actions still work on a valid tunnel.
post($root, $handler, ['#cmd' => 'autostart', '#vtun' => 'wg10', '#start' => 'on']);
check(@file_get_contents("$etc/autostart") === 'wg10', 'Autostart was not set.');
@unlink("$root/commands");
post($root, $handler, ['#cmd' => 'toggle', '#vtun' => 'wg10', '#wg' => 'stop']);
check(str_contains((string)@file_get_contents("$root/commands"), 'wg-quick down wg10'), 'Toggle did not reach wg-quick.');
post($root, $handler, ['#cmd' => 'deltunnel', '#vtun' => 'wg10', '#name' => 'tower']);
check(!file_exists("$etc/wg10.conf") && !file_exists("$etc/wg10.cfg") && !file_exists("$etc/autostart"), 'The tunnel was not deleted.');

// The page also lists hand-made names such as wg01, so they must stay manageable.
post($root, 'update.php', $save('wg01'));
@unlink("$root/commands");
post($root, $handler, ['#cmd' => 'toggle', '#vtun' => 'wg01', '#wg' => 'stop']);
check(is_file("$etc/wg01.conf") && str_contains((string)@file_get_contents("$root/commands"), 'wg-quick down wg01'), 'wg01 could not be saved and stopped.');
post($root, $handler, ['#cmd' => 'deltunnel', '#vtun' => 'wg01', '#name' => 'tower']);
check(!file_exists("$etc/wg01.conf"), 'wg01 was not deleted.');

// A bad tunnel name is refused by every action that uses it, and nothing runs or changes.
@unlink("$root/commands");
$before = snapshot($root);
foreach (['../victim', "$victim.conf", "wg0\n", 'wg', 'wgX', 'wg0/../../victim', '', ['wg0'], null] as $vtun) {
  $name = json_encode($vtun);
  foreach (['update', 'toggle', 'deltunnel', 'autostart'] as $command) {
    $post = ['#cmd' => $command, '#vtun' => $vtun, '#wg' => 'stop', '#start' => 'on'] + $save('wg0');
    check(post($root, $handler, $post) === '400', "$command accepted tunnel $name.");
    check(snapshot($root) === $before, "$command changed files for tunnel $name.");
  }
  // update.php has started its response by now, so only the effect can be checked.
  post($root, 'update.php', ['#vtun' => $vtun] + $save('wg0'));
  check(snapshot($root) === $before, "A form save changed files for tunnel $name.");
}

// Neither a save, an import nor an added tunnel follows a link, dangling or not.
array_map('unlink', glob("$etc/wg*"));
$missing = "$root/etc/missing";
foreach (['cfg', 'conf'] as $type) {
  foreach (["$victim.$type", $missing] as $target) {
    $message = "the linked $type file to ".basename($target).'.';
    symlink($target, "$etc/wg0.$type");
    $before = snapshot($root);
    post($root, 'update.php', $save('wg0'));
    check(snapshot($root) === $before, "A save followed or half-saved $message");
    foreach ([$import, ['#cmd' => 'addtunnel', '#name' => 'tower']] as $post) {
      post($root, $handler, $post);
      check(is_file("$etc/wg1.conf"), "{$post['#cmd']} did not skip $message");
      check(file_get_contents("$victim.$type") === "KEEP\n" && !file_exists($missing), "{$post['#cmd']} followed $message");
      array_map('unlink', glob("$etc/wg1.*"));
    }
    unlink("$etc/wg0.$type");
  }
}

// A tunnel with a linked settings file can still be stopped and deleted.
post($root, 'update.php', $save('wg0'));
unlink("$etc/wg0.cfg");
symlink("$victim.cfg", "$etc/wg0.cfg");
@unlink("$root/commands");
post($root, $handler, ['#cmd' => 'toggle', '#vtun' => 'wg0', '#wg' => 'stop']);
check(str_contains((string)@file_get_contents("$root/commands"), 'wg-quick down wg0'), 'A tunnel with a linked file could not be stopped.');
post($root, $handler, ['#cmd' => 'deltunnel', '#vtun' => 'wg0', '#name' => 'tower']);
check(!file_exists("$etc/wg0.conf") && !is_link("$etc/wg0.cfg") && file_get_contents("$victim.cfg") === "KEEP\n", 'A tunnel with a linked file was not deleted cleanly.');

echo "WireGuard configuration path test passed.\n";

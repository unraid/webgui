<?php
declare(strict_types=1);

namespace InstallKeyTest;

$original = file_get_contents(dirname(__DIR__).'/emhttp/plugins/dynamix/include/InstallKey.php');
$start = strpos($original, 'class KeyInstaller');
$end = strpos($original, "\n\$isGetRequest =", $start);
if ($start === false || $end === false) throw new \RuntimeException('Cannot locate the installer.');

$directory = rtrim(sys_get_temp_dir(), '/').'/install-key-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
$source = str_replace(['/boot/config', '/var/lock/unraid-key-install.lock'],
    [$directory, $directory.'/install.lock'], substr($original, $start, $end - $start));
eval('namespace '.__NAMESPACE__.'; '.$source);

function unscript(string $value): string {
    return $value;
}

// Only the fixture writes files or simulates a registration reload.
function exec(string $command, &$output = null, &$status = null): void {
    global $download, $registration, $target, $originalAtDownload, $activationContents, $emcmdDocroot;
    if (str_starts_with($command, '/usr/bin/wget ')) {
        if (!preg_match("/ -O '([^']+)' /", $command, $parts)) {
            throw new \RuntimeException('No download destination.');
        }
        $originalAtDownload = file_exists($target) ? file_get_contents($target) : null;
        $status = $download === 'network-error' ? 1 : 0;
        file_put_contents($parts[1], $download === 'network-error' || $download === 'empty' ? '' : $download);
        return;
    }
    if ($command === "emcmd 'checkRegistration=Apply'") {
        $activationContents[] = file_exists($target) ? file_get_contents($target) : null;
        $reply = array_shift($registration) ?? '';
        $script = dirname(__DIR__).'/emhttp/plugins/dynamix/scripts/emcmd';
        $runner = '$docroot = $argv[1]; $fixtureReply = json_decode($argv[2], true);'
            .' $argv[1] = "checkRegistration=Apply"; require $argv[3];';
        \exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($runner)
            .' '.escapeshellarg($emcmdDocroot).' '.escapeshellarg(json_encode($reply)).' '.escapeshellarg($script)
            .' 2>&1', $output, $status);
        return;
    }
    throw new \RuntimeException('Unexpected command.');
}

function expect(bool $condition, string $message): void {
    if (!$condition) throw new \RuntimeException($message);
}

$target = $directory.'/Lifetime.key';
$emcmdDocroot = $directory.'/emcmd';
$emcmdIncludes = $emcmdDocroot.'/webGui/include';
$url = 'https://keys.lime-technology.com/unraid/fixture/Lifetime.key';
$_SERVER['REQUEST_METHOD'] = 'CLI';
$_GET = [];
$installer = new KeyInstaller();
$run = static fn () => json_decode($installer->installKey($url), true, flags: JSON_THROW_ON_ERROR);
try {
    mkdir($emcmdIncludes, 0700, true);
    file_put_contents($emcmdIncludes.'/publish.php',
        '<?php function curl_socket($socket, $url, $message) { return $GLOBALS["fixtureReply"]; }');
    foreach (['network-error', 'empty'] as $download) {
        file_put_contents($target, 'existing key');
        $activationContents = [];
        $registration = [];
        $result = $run();
        expect(isset($result['error']), 'An incomplete download must fail.');
        expect(file_get_contents($target) === 'existing key', 'Download failure must preserve the installed key.');
        expect($activationContents === [], 'A failed download must not reload registration.');
    }

    file_put_contents($target, 'existing key');
    $download = 'replacement key';
    $activationContents = [];
    $registration = [false, ''];
    $result = $run();
    expect(isset($result['error']), 'A registration failure must not report success.');
    expect(file_get_contents($target) === 'existing key', 'Registration failure must restore the prior key.');
    expect($activationContents === ['replacement key', 'existing key'], 'Reapply the restored key after rollback: '.json_encode([$result, $activationContents]));

    unlink($target);
    $activationContents = [];
    $registration = ['Registration rejected', ''];
    $result = $run();
    expect(isset($result['error']) && !file_exists($target), 'Roll back a failed first install.');
    expect($activationContents === ['replacement key', null], 'Reapply the prior keyless state after rollback.');

    file_put_contents($target, 'existing key');
    $activationContents = [];
    $registration = [''];
    $result = $run();
    expect(($result['status'] ?? '') === 'success', 'A confirmed installation must succeed.');
    expect($originalAtDownload === 'existing key', 'The prior key must remain available while downloading.');
    expect(file_get_contents($target) === 'replacement key', 'The new key must be installed before success.');
    expect($activationContents === ['replacement key'], 'Reload registration after the new key is in place.');

    $lock = fopen($directory.'/install.lock', 'c');
    expect($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Lock the fixture for a concurrent install.');
    $download = 'concurrent key';
    try {
        expect(isset($run()['error']), 'An overlapping install must fail before overwriting the key.');
        expect(file_get_contents($target) === 'replacement key', 'An overlapping install must preserve the key.');
    } finally {
        fclose($lock);
    }
    expect(count(scandir($directory)) === 5, 'Temporary license files must be cleaned up.');
    echo "Install key failure and success tests passed.\n";
} finally {
    unlink($emcmdIncludes.'/publish.php');
    rmdir($emcmdIncludes);
    rmdir(dirname($emcmdIncludes));
    rmdir($emcmdDocroot);
    foreach (glob($directory.'/*', GLOB_NOSORT) as $file) unlink($file);
    rmdir($directory);
}

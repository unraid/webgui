#!/usr/bin/env php
<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__).'/emhttp/plugins/dynamix/include/ProcessStatus.php');
if ($source === false) throw new RuntimeException('Could not read ProcessStatus.php.');
$start = strpos($source, "case 'preclear_disk':");
if ($start === false) throw new RuntimeException('Missing preclear status handler.');
$start += strlen("case 'preclear_disk':");
$end = strpos($source, 'break;', $start);
if ($end === false) throw new RuntimeException('Missing preclear status boundary.');
$handler = substr($source, $start, $end - $start);

// Feed a controlled process list to the actual status handler; no disk operation runs.
$directory = sys_get_temp_dir().'/process-status-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$ps = $directory.'/ps';
file_put_contents($ps, "#!/bin/sh\nprintf '%s\\n' '123 preclear_disk /dev/sdb'\n");
chmod($ps, 0700);
$originalPath = getenv('PATH');
putenv('PATH='.$directory.':'.$originalPath);
try {
  $cases = [
    ['/dev/sdb', '123'],
    ['/dev/sdc', ''],
    ['', ''],
    ['\\x2Fdev/sdb', ''],
    ['\\057dev/sdb', ''],
    ['/dev/sd\\x62', ''],
    ["quote' literal \$HOME", ''],
    ['日本語', ''],
    ["/dev/sdb\0", ''],
  ];
  foreach ($cases as [$input, $expected]) {
    $_POST = ['device' => $input];
    $pid = null;
    eval($handler);
    if ((bool)$pid !== ($expected !== '')) {
      throw new RuntimeException('Incorrect literal device match: '.json_encode($input));
    }
  }
} finally {
  putenv($originalPath === false ? 'PATH' : 'PATH='.$originalPath);
  unlink($ps);
  rmdir($directory);
}

echo "Process status literal-input regression tests passed.\n";

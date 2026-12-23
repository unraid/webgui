#!/usr/bin/env php
<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/emhttp/plugins/dynamix/include/OpenTerminal.php');
if ($source === false) throw new RuntimeException('Could not read OpenTerminal.php.');

function assertContainsText(string $needle, string $haystack, string $message): void
{
  if (!str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertNotContainsText(string $needle, string $haystack, string $message): void
{
  if (str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertContainsInOrder(array $needles, string $haystack, string $message): void
{
  $offset = 0;
  foreach ($needles as $needle) {
    $position = strpos($haystack, $needle, $offset);
    if ($position === false) throw new RuntimeException($message);
    $offset = $position + strlen($needle);
  }
}

$fallbackBlock = <<<'BASH'
cd -- $directory || {
  printf '%s\n' 'Selected directory is unavailable; starting in the home directory.' >&2
  cd -- "\$HOME" || cd -- / || { rm -f '$exec'; exit 1; }
}
BASH;

assertContainsText(
  $fallbackBlock,
  $source,
  'Terminal startup must keep the complete missing-directory fallback block.'
);
$interactiveShell = <<<'BASH'
{ rm -f '$exec'; exec $user_shell --norc -i; }
BASH;
assertContainsInOrder(
  [$fallbackBlock, $interactiveShell],
  $source,
  'Terminal startup must reach the interactive shell after the fallback block.'
);

assertContainsText(
  'cd -- $directory || {',
  $source,
  'Terminal startup must handle a selected directory disappearing.'
);
assertContainsText(
  "printf '%s\\n' 'Selected directory is unavailable; starting in the home directory.' >&2",
  $source,
  'Terminal startup must explain the fallback directory.'
);
assertContainsText(
  'cd -- "\\$HOME" || cd -- / || { rm -f \'$exec\'; exit 1; }',
  $source,
  'Terminal startup must fall back to a usable directory instead of exiting.'
);
assertNotContainsText(
  'cd -- $directory || { rm -f \'$exec\'; exit 1; }',
  $source,
  'Terminal startup must not exit immediately when the selected directory disappears.'
);

echo "OpenTerminal missing-directory fallback regression test passed.\n";

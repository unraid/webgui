# WebGUI PHP static analysis

PHPStan checks argument types, function calls, return types, and other PHP
behavior at level 5. It reads WebGUI sources to discover symbols without
running WebGUI or starting an Unraid appliance.

Install the locked dependency with Composer and run the PR checks from the
repository root.

```sh
composer install --working-dir=tools/phpstan --no-plugins --no-scripts
python3 .github/scripts/check-pr.py --base origin/master --phpstan
```

Use your PR's target branch for `--base`. PHPStan analyzes changed runtime PHP
files, PHP shebang scripts, and PHP in `.page` and `.page-` templates. It reports
findings on added or edited lines as warnings. A PHPStan tool failure fails the
job. The existing syntax checks still run.

The summary shows how many diagnostics PHPStan found in all analyzed files,
how many it annotated on edited lines, and how many fell outside those lines.
When a PR has no changed runtime PHP files, the summary shows that PHPStan was
skipped.

For a full PHPStan report on a file, run it directly.

```sh
php -d short_open_tag=1 tools/phpstan/vendor/bin/phpstan analyse \
  --configuration=tools/phpstan/phpstan.neon -- emhttp/login.php
```

Unraid supplies some variables and extensions at runtime, so review findings
against their runtime context. The page validator handles INI directives and
`Cond` expressions. The page language server handles inline JavaScript.

# Page language server

The page language server shows diagnostics as you edit `.page` and `.page-`
files. It also provides directive completions and a document outline. CI uses
the same parser. It follows `PageBuilder`'s `---` separator and accepts
header-only pages. PHP in a page body is compiled for linting without running
the template.

Use PHP 8.4, Node.js 22 (22.13+) or 24+, and VS Code 1.101 or later. Run these
commands from the repository root to open a VS Code development window.

```sh
npm ci --prefix tools/page-language --ignore-scripts
code --extensionDevelopmentPath="$PWD/tools/page-language" "$PWD"
```

If VS Code cannot find PHP, set the user setting `unraidPage.phpPath` to the PHP
CLI executable and reload the window. The language server also supports other
editors over standard input and output. Associate both page extensions with
`node tools/page-language/server.js --stdio` using the repository's absolute
path to `server.js`.

## Format and fix in VS Code

**Format Document** formats static inline JavaScript using Prettier. Set
`unraidPage.phpFormatterPath` to the absolute path to PHP CS Fixer to also
format PHP. The PHP formatting rules adjust whitespace, and the server
checks that PHP tokens and the surrounding page are preserved.

The editor also shows ESLint diagnostics and offers **Fix embedded
JavaScript**. Set `unraidPage.rectorPath` to the absolute path to Rector to
enable **Fix embedded PHP with Rector**. The bundled PHP 8.4 rules convert
long arrays and prefix comparisons. Rector works on a temporary copy of the
full page body, and the server only accepts edits inside PHP regions.

Use these VS Code settings to select the page formatter and run formatting and
lint fixes on explicit saves. To use PHP fixes and formatting, configure the
PHP tool paths in your user settings and reload the window.

```json
{
  "files.associations": {
    "*.page": "unraid-page",
    "*.page-": "unraid-page"
  },
  "[unraid-page]": {
    "editor.defaultFormatter": "unraid.unraid-page-language",
    "editor.formatOnSave": true,
    "editor.codeActionsOnSave": {
      "source.fixAll.unraidPage.javascript": "explicit",
      "source.fixAll.unraidPage.php": "explicit"
    }
  }
}
```

JavaScript linting and formatting cover static inline scripts. The tool skips
external scripts, data scripts, Markdown examples, and scripts with PHP
interpolation because those sections have no complete static JavaScript source.

## Run across the repository

The batch command previews a unified diff for all tracked `.page` and
`.page-` files by default. Pass paths relative to the repository root to
limit the run. Add `--write` to apply the displayed edits.

```sh
npm run pages --prefix tools/page-language
npm run pages --prefix tools/page-language -- --format
npm run pages --prefix tools/page-language -- --language javascript --format
npm run pages --prefix tools/page-language -- --rule StrStartsWithRector --write -- emhttp/plugins/dynamix/Eth0.page emhttp/plugins/dynamix/EthX.page
```

The default command previews ESLint fixes and Rector refactors. `--format`
uses Prettier and PHP CS Fixer. `--rule` selects a registered Rector rule and
defaults to PHP only. All modes use the same source-range checks as the editor.

Install the PHP tools locally with Composer, or pass `--rector` and
`--php-formatter` to point to existing installations.

```sh
mkdir -p tools/page-language/.local-rector tools/page-language/.local-formatter
composer --working-dir=tools/page-language/.local-rector require --no-interaction --no-plugins --no-scripts rector/rector:2.9.6
composer --working-dir=tools/page-language/.local-formatter require --no-interaction --no-plugins --no-scripts friendsofphp/php-cs-fixer:3.95.33
```

## Test locally

Run the unit, editor protocol, and repository-wide round-trip tests from the
repository root. Set the tool paths to exercise real PHP fixes and formatting.

```sh
export UNRAID_PAGE_TEST_RECTOR="$PWD/tools/page-language/.local-rector/vendor/bin/rector"
export UNRAID_PAGE_TEST_FORMATTER="$PWD/tools/page-language/.local-formatter/vendor/bin/php-cs-fixer"
npm test --prefix tools/page-language
npm run test:corpus --prefix tools/page-language
```

## Preview the PHP 8.4 to 8.5 upgrade

Run the checked-in [PHP 8.5 Rector profile](rector-php85.php) from the
repository root. It runs Rector’s upgrade rules up to PHP 8.5, including
fixes for earlier deprecations. It scans tracked `.php` files, PHP shebang
scripts, and `.page` templates.

```sh
npm run php:upgrade --prefix tools/page-language
```

The default run prints a unified diff. It prepares and validates edits
in temporary files so you can review the proposed changes before writing
them. After review, pass `--write` to apply the accepted changes.

For automation, pass `--json --check`. The command uses exit code 0 when
there are no changes, 1 when Rector proposes edits, and 2 for tool or
validation errors. Use npm's silent flag to get JSON on standard output.

```sh
npm --silent run php:upgrade --prefix tools/page-language -- --json --check
```

Use the Rector 2.9.6 installation above, or pass `--rector` to point to
another installation of that version. The cumulative profile also suggests
optional modernization, so review the diff before using `--write`. PHP 8.5
language features in the diff require a PHP 8.5 runtime.

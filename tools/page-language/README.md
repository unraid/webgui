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

The editor shows ESLint diagnostics in static inline scripts. It applies fixes
to versioned source ranges inside the page. Scripts with PHP interpolation,
external scripts, data scripts, and Markdown code examples are left alone.
Use **Source Action → Fix embedded JavaScript**, or enable it on explicit saves.

```json
{
  "editor.codeActionsOnSave": {
    "source.fixAll.unraidPage.javascript": "explicit"
  }
}
```

To enable **Fix embedded PHP with Rector**, install Rector and set the user
setting `unraidPage.rectorPath` to its absolute `vendor/bin/rector` path.
Rector processes a temporary copy of the whole PHP/HTML body using the bundled
PHP 8.4 rule configuration. The server accepts edits only inside PHP delimiters
and checks that the rebuilt page still parses. The starting rule converts long
array syntax to short array syntax. Use `source.fixAll.unraidPage.php` for
PHP fixes on save.

Run the local fixtures and repository-wide round-trip tests from the repository
root.

```sh
npm test --prefix tools/page-language
npm run test:corpus --prefix tools/page-language
```

To include real Rector runs in both suites, set up this local installation.

```sh
mkdir -p tools/page-language/.local-rector
composer --working-dir=tools/page-language/.local-rector require --no-interaction --no-plugins --no-scripts rector/rector:2.9.6
export UNRAID_PAGE_TEST_RECTOR="$PWD/tools/page-language/.local-rector/vendor/bin/rector"
npm test --prefix tools/page-language
npm run test:corpus --prefix tools/page-language
```

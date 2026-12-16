# Unraid webgui repo

## Structure

The emhttp, etc, sbin, and src dirs in this repo are extracted to the /usr/local/ directory when an Unraid release is built.

## Contributions

Please be aware that there is a fairly high barrier to entry when working on the Unraid webgui. It has grown organically over the years and you will need to do quite a bit of reverse engineering to understand it.

If you choose to proceed, clone this repo locally, test edits by copying the changes to your server, then submit a PR to <https://github.com/unraid/webgui> when fully tested.

Be sure to describe (in the Unraid forum, a GitHub issue, or the GitHub PR) the problem/feature you are working on and explain how the proposed change solves it.

We recommend using VS Code with the following plugins:

* Install [natizyskunk.sftp](https://marketplace.visualstudio.com/items?itemName=Natizyskunk.sftp) and use .vscode/sftp-template.json as a template for creating your personalized sftp.json file to have VS Code upload files to your server when they are saved. Your personalized sftp.json file is blocked by .gitignore so it should never be included in your PR.
* Install [bmewburn.vscode-intelephense-client](https://marketplace.visualstudio.com/items?itemName=bmewburn.vscode-intelephense-client) and when reasonable, implement its recommendations for PHP code.
* Install [DavidAnson.vscode-markdownlint](https://marketplace.visualstudio.com/items?itemName=DavidAnson.vscode-markdownlint) and when reasonable, implement its recommendations for markdown code.
* Install [foxundermoon.shell-format](https://marketplace.visualstudio.com/items?itemName=foxundermoon.shell-format) and [timonwong.shellcheck](https://marketplace.visualstudio.com/items?itemName=timonwong.shellcheck) and when reasonable, implement their recommendations when making changes to bash scripts.
* Install [esbenp.prettier-vscode](https://marketplace.visualstudio.com/items?itemName=esbenp.prettier-vscode) and when reasonable, use it for formatting files.

### PR static analysis

The **WebGUI static analysis** check runs on the PR's GitHub merge commit. It
checks changed files and puts diagnostics on the relevant files and lines.
The job summary shows how many files each check covered.

| Check | Coverage | Fails the job on |
| --- | --- | --- |
| PHP syntax | `.php` files and PHP shebang scripts. Short tags are enabled. | PHP parse or compile errors. |
| Page validation | `.page` and `.page-` files. Checks INI headers, `Cond` expressions, and embedded PHP. | Invalid headers, condition expressions, or embedded PHP. Duplicate directives appear as warnings. |
| JavaScript syntax | Standalone `.js`, `.mjs`, and `.cjs` files. | JavaScript parse errors. |
| ShellCheck | `.sh` and shell shebang scripts. Existing findings are matched against the target baseline, including across renames. | New ShellCheck errors. New warnings appear as annotations. |

From the repository root, run the same checks with Python 3.9+, PHP 8.4 with
Tokenizer, Node.js 24, and ShellCheck on `PATH`.

```sh
python3 .github/scripts/check-pr.py --base origin/master
```

Use your PR's target branch for `--base`. The command checks tracked changes
against the merge base and includes staged and unstaged edits. Stage a new file
to include it. Run the preview plugin on an Unraid server for runtime coverage,
including JavaScript generated inside PHP templates.

### Page language server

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

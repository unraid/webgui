# Browser regression tests

`searchable-select.cjs` loads the repository's bundled jQuery, jQuery UI, styles,
and shared widget in a real browser. It needs Node.js, `@playwright/test`, and
the matching Playwright Chromium browser. Install those in your test environment,
then run from the repository root:

```sh
node tests/searchable-select.cjs
```

If Playwright is installed outside this checkout, set `NODE_PATH` to that
environment's `node_modules` directory. Set `BROWSER=webkit` to run the same
checks with Playwright WebKit after installing its browser.

The tests cover reopening after selection or Escape, preserving an active
search, native and jQuery change listeners, bubbling and inline handlers,
same-value selection, keyboard selection, clean search dismissal, native form
values, wrapping and external labels, independent instances, disable/reset,
destroy, and repeated initialization. Each fixture and browser is closed on exit;
no HTTP server or appliance is needed.

`docker-install-progress.cjs` uses PHP 8 with SimpleXML enabled and Playwright
Chromium. It runs the real install response handler with stubbed Docker calls
on a loopback server. It checks that progress stays in the frame, the header
stays mounted, and Done, View Container Log, and template preview still work.

```sh
node tests/docker-install-progress.cjs
```

`docker-rebuild-dialog.cjs` uses Playwright Chromium with the real dialog library.
It checks that a failed Rebuild All shows its error, and that closing the error
restores scrolling and keyboard control. `docker-rebuild-all.cjs` covers the
request and page state with a stand-in dialog.

```sh
node tests/docker-rebuild-dialog.cjs
```

## Docker host access

Run `python3 tests/docker-host-access.py` with Bash 4 or later on `PATH`.
The test loads the real `rc.docker` network functions and replaces external
commands with fixtures. It checks bridge shim ownership, driver cycles,
cleanup failures, and the existing wireless and vhost cleanup paths.
It does not need root or Docker.

## Docker template values

Run with PHP, DOM and SimpleXML:

```sh
php -d short_open_tag=1 tests/docker-template-values.php
php -d short_open_tag=1 tests/docker-template-validation-endpoints.php
```

The first test covers accepted values, rejected transformations, and filtered
editor previews. The second executes the real editor, create, dry-run, update and CPU
assignment handlers with temporary templates and Docker test doubles. It checks
that invalid input and unconfirmed repairs do not write templates, create paths
or call Docker. No live Docker daemon or appliance is needed. Full browser and
appliance validation is still required before release.

## Network settings paths

`php tests/update-network-paths.php` runs the real `update.php` in a temporary
root. It checks that interface and WireGuard saves are accepted and written, that
an interface save calls `netconfig`, and that other paths outside `/boot/config`
are still rejected. `netconfig` and the WireGuard include are stubbed, so it does
not check that settings are applied. It does not need root.

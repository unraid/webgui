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

## WireGuard configuration path

`php tests/wireguard-config-path.php` runs the real WireGuard handler in a
temporary root with system commands stubbed. It checks that saving, adding,
importing, stopping and deleting a tunnel use only that tunnel's own files, that
links are not followed, and that an invalid tunnel name changes nothing. It does
not need root or WireGuard.

## Docker host access

Run `python3 tests/docker-host-access.py` with Bash 4 or later on `PATH`.
The test loads the real `rc.docker` network functions and replaces external
commands with fixtures. It checks bridge shim ownership, driver cycles,
cleanup failures, and the existing wireless and vhost cleanup paths.
It does not need root or Docker.

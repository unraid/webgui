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

## Docker host access

Run `python3 tests/docker-host-access.py` with Bash 4 or later on `PATH`.
The test loads the real `rc.docker` network functions and replaces external
commands with fixtures. It checks bridge shim ownership, driver cycles,
cleanup failures, and the existing wireless and vhost cleanup paths.
It does not need root or Docker.

## Network settings paths

`php tests/update-network-paths.php` runs the real `update.php` in a temporary
root. It checks that interface and WireGuard saves are accepted and written, that
an interface save calls `netconfig`, and that other paths outside `/boot/config`
are still rejected. `netconfig` and the WireGuard include are stubbed, so it does
not check that settings are applied. It does not need root.

## Ports in use

`php tests/ports-in-use.php` runs the port listing from `ManagementAccess.page`
and `SyslogSettings.page` with `pgrep` and `lsof` stubbed. It checks that both
pages print only port numbers when `$output` already holds a process list, that a
used port is still recognized, and that the layout clears its own list. It
needs Node.js. It does not need root.

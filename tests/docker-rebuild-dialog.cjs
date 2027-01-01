/* Copyright 2026, Lime Technology. Licensed under GPL-2.0. */
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium, expect } = require('@playwright/test');

const emhttp = path.resolve(__dirname, '../emhttp/plugins');
const origin = 'http://rebuild.test';

async function rebuild(browser, status, body) {
  const page = await browser.newPage();
  const pageErrors = [];
  page.on('pageerror', error => pageErrors.push(error.message));
  await page.route(`${origin}/**`, route => route.request().method() === 'POST'
    ? route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
    : route.fulfill({ contentType: 'text/html', body: '<!doctype html><body><input type="button" value="Update All"><div class="spinner fixed"></div></body>' }));
  await page.goto(origin);
  await page.addStyleTag({ path: path.join(emhttp, 'dynamix/styles/jquery.sweetalert.css') });
  await page.addScriptTag({ path: path.join(emhttp, 'dynamix/javascript/dynamix.js') });
  await page.addScriptTag({ path: path.join(emhttp, 'dynamix.docker.manager/javascript/docker.js') });
  await page.evaluate(() => {
    window._ = value => value;
    window.docker = [{ name: 'demo', update: 2 }];
    window.refreshes = [];
    window.loadlist = (...args) => window.refreshes.push(args);
    window.pageKeyHandler = () => {};
    window.onkeydown = window.pageKeyHandler;
    rebuildAll();
  });
  // The library ignores clicks until it marks the dialog as visible.
  await page.locator('.sweet-alert.visible').waitFor();
  await page.getByRole('button', { name: 'Proceed' }).click();
  await page.waitForFunction(() => window.refreshes.length === 1);
  return { page, pageErrors };
}

async function checkReleased(page, pageErrors) {
  await expect(page.locator('.sweet-alert')).toBeHidden();
  assert.deepEqual(await page.evaluate(() => ({
    scrollLocked: document.body.classList.contains('stop-scrolling'),
    keysRestored: window.onkeydown === window.pageKeyHandler,
    buttonDisabled: document.querySelector('input[type=button]').disabled
  })), { scrollLocked: false, keysRestored: true, buttonDisabled: false });
  assert.deepEqual(pageErrors, []);
  await page.close();
}

async function run() {
  const browser = await chromium.launch();
  try {
    const failed = await rebuild(browser, 400, { errors: ['demo: Extra Parameters'] });
    const dialog = failed.page.locator('.sweet-alert');
    await expect(dialog).toContainText('Rebuild failed');
    await expect(dialog).toContainText('demo: Extra Parameters');
    // Wait past both dialog animations so a late fade-out cannot go unnoticed.
    await failed.page.waitForTimeout(1000);
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveCSS('opacity', '1');
    assert.deepEqual(await failed.page.evaluate(() => window.refreshes), [[false, true]]);
    await dialog.getByRole('button', { name: 'OK' }).click();
    await checkReleased(failed.page, failed.pageErrors);

    const succeeded = await rebuild(browser, 200, { errors: [] });
    assert.deepEqual(await succeeded.page.evaluate(() => window.refreshes), [[false, false]]);
    await checkReleased(succeeded.page, succeeded.pageErrors);
  } finally {
    await browser.close();
  }
  console.log('Docker rebuild dialog regressions passed.');
}

run().catch(error => { console.error(error); process.exitCode = 1; });

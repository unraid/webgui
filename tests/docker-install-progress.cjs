/* Copyright 2026, Lime Technology. Licensed under GPL-2.0. */
const assert = require('node:assert/strict');
const { execFileSync, spawn } = require('node:child_process');
const { createHash } = require('node:crypto');
const { cpSync, mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } = require('node:fs');
const { createServer } = require('node:http');
const { tmpdir } = require('node:os');
const path = require('node:path');
const { chromium, expect } = require('@playwright/test');

const emhttp = path.resolve(__dirname, '../emhttp');
const plugin = 'plugins/dynamix.docker.manager';
const handlerPath = `/${plugin}/include/CreateDocker.php`;
const handler = path.join(emhttp, handlerPath.slice(1));
const source = readFileSync(handler, 'utf8');
const prepareConfig = source.match(/function prepareConfig\([\s\S]*?\n}\n/)[0];
const formTag = source.match(/<form markdown="1" method="POST"[^>]+>/)[0];
const frame = source.match(/<iframe id="dockerInstallProgress"[^>]+><\/iframe>/)[0];
const navigation = readFileSync(path.join(emhttp, 'webGui/include/DefaultPageLayout/HeadInlineJS.php'), 'utf8');
const done = navigation.match(/function done\([\s\S]*?\n}\n/)[0];
const fixtureToken = 'fixture-csrf-token';
const pullStarted = '<script>addLog("Pull started");</script>';
const phpArgs = ['-d', 'short_open_tag=1', '-d', 'disable_functions=_', '-r',
  '$_POST = json_decode(stream_get_contents(STDIN), true); $_SERVER["DOCUMENT_ROOT"] = getcwd(); $_SERVER["REQUEST_METHOD"] = "POST"; require $argv[1];', handler];

function submitTemplate(root, data) {
  return new Promise((resolve, reject) => {
    const child = spawn(process.env.PHP || 'php', phpArgs, {cwd:root});
    let output = '';
    let errors = '';
    child.stdout.on('data', chunk => { output += chunk; });
    child.stderr.on('data', chunk => { errors += chunk; });
    child.on('error', reject);
    child.on('close', status => status === 0 ? resolve(output) : reject(new Error(errors)));
    child.stdin.end(JSON.stringify(data));
  });
}

async function run() {
  const root = mkdtempSync(path.join(tmpdir(), 'docker-install-progress-'));
  let browser;
  let server;
  let install;
  let preview;
  const templateName = 'my-test-container.xml';
  const templatePath = path.join(root, 'templates', templateName);
  const oldTemplate = '<Container><Name>test-container</Name><Icon>first</Icon></Container>';
  const newTemplate = '<Container><Name>test-container</Name><Icon>second</Icon></Container>';

  try {
    for (const directory of [`${plugin}/include`, 'webGui/include', 'state', 'templates']) {
      mkdirSync(path.join(root, directory), { recursive: true });
    }
    writeFileSync(path.join(root, 'state/var.ini'), `csrf_token="${fixtureToken}"\n`);
    cpSync(path.join(emhttp, plugin, 'log.htm'), path.join(root, plugin, 'log.htm'));
    writeFileSync(path.join(root, 'webGui/include/Helpers.php'), '<?php');
    // Exercise the real POST handler with a temporary template directory and inert Docker calls.
    writeFileSync(path.join(root, `${plugin}/include/DockerClient.php`), `<?php
      function _($value) { return $value; }
      function _var($vars, $key, $default = '') { return $vars[$key] ?? $default; }
      function parse_plugin_cfg(...$args) { return []; }
      function autov($url, $return) { return $url; }
      function postToXML($post, $save) { return '<Container><Icon>fixture</Icon></Container>'; }
      function xmlToCommand($xml, $paths) {
        if (isset($_POST['fixturePause'])) usleep(250000);
        return ['/docker create', 'test-container', 'example/image'];
      }
      function pullImage($name, $repository) {
        echo '${pullStarted}';
        return !isset($_POST['fixtureFailure']);
      }
      function execCommand($cmd) { echo '<script>addLog("Container created");</script>'; }
      function connectExtraNetworks(...$args) {}
      function addRoute($name) {}
      class DockerClient {
        function doesImageExist($name) { return false; }
        function doesContainerExist($name) { return false; }
      }
      class DockerUpdate {}
      class DockerTemplates {
        function getUserTemplatePath($name) { return getcwd().'/templates/my-'.$name.'.xml'; }
      }
      class DockerUtil {
        static function custom() { return []; }
        static function network($custom) { return []; }
        static function cpus() { return []; }
      }
      $dockerManPaths = ['templates-user' => getcwd().'/templates'];
    `);

    server = createServer(async (request, response) => {
      try {
        const { pathname, searchParams } = new URL(request.url, 'http://localhost');
        if (request.method === 'POST') {
          const chunks = [];
          for await (const chunk of request) chunks.push(chunk);
          const data = Object.fromEntries(new URLSearchParams(Buffer.concat(chunks).toString()));
          if (pathname === handlerPath || data.templateRevisionPath) {
            assert.equal(install, undefined, 'only one install request should be sent');
            // Keep PHP's extension configuration so the edit handler can read its template with SimpleXML.
            const html = execFileSync(process.env.PHP || 'php', phpArgs,
            { cwd: root, input: JSON.stringify(data), encoding: 'utf8' });
            const index = html.indexOf(pullStarted);
            if (index === -1 && data.templateRevisionPath) {
              response.writeHead(409, { 'Content-Type': 'text/html; charset=utf-8' }).end(html);
              return;
            }
            assert.ok(index >= 0, 'the real handler should render the start of the pull');
            const end = index + pullStarted.length;
            install = { data, finish: () => response.end(html.slice(end)) };
            response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            response.write(html.slice(0, end));
          } else {
            preview = { pathname, data };
            response.writeHead(200, { 'Content-Type': 'text/html' }).end('<p>Template preview</p>');
          }
          return;
        }

        if (pathname === '/dynamix.js') {
          response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(readFileSync(path.join(emhttp, 'webGui/javascript/dynamix.js')));
        } else if (pathname === '/header.js') {
          response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(`
            customElements.define('unraid-header', class extends HTMLElement {});
          `);
        } else if (pathname === `/${plugin}/sheets/AddContainer.css`) {
          response.writeHead(200, { 'Content-Type': 'text/css' }).end(readFileSync(path.join(emhttp, pathname.slice(1))));
        } else if (pathname.endsWith('/AddContainer') || pathname.endsWith('/UpdateContainer')) {
          const fingerprint = searchParams.has('revision')
            ? createHash('sha256').update(readFileSync(templatePath)).digest('hex') : '';
          response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(`<!doctype html><html><head>
            <link rel="stylesheet" href="/${plugin}/sheets/AddContainer.css">
            <style>html{font-size:62.5%}h2{font-size:16px}</style>
            <script src="/dynamix.js"></script><script type="module" src="/header.js"></script>
            <script>${prepareConfig}\n${done}\nfunction openTerminal(...args) { window.logArgs = args; }</script>
            </head><body><unraid-header><h2>Docker setup</h2></unraid-header>
            <div id="canvas">${formTag}
              <input name="csrf_token" value="${fixtureToken}">
              <input name="contName" value="test-container" required>
              <input name="contIcon" value="fixture">
              <input name="contMyMAC" value="AA-BB-CC-DD-EE-FF">
              <input name="contCPUset" type="hidden">
              ${fingerprint ? `<input name="sourceTemplate" type="hidden" value="${templateName}">
                <input name="templateRevisionPath" type="hidden" value="${templateName}">
                <input name="templateRevisionHash" type="hidden" value="${fingerprint}">` : ''}
              <select name="contNetwork"><option value="bridge">Bridge</option></select>
              ${pathname.endsWith('/UpdateContainer') ? '<input name="existingContainer" type="hidden" value="test-container">' : ''}
              <input type="submit" value="Apply"><button type="submit" name="dryRun" value="true">Save</button>
            </form></div>${frame}</body></html>`);
        } else {
          response.writeHead(200, { 'Content-Type': 'text/html' }).end('<p>Container list</p>');
        }
      } catch (error) {
        console.error(error.message, error.stdout?.match(/(?:Fatal|Parse) error:[^\n]*/)?.[0] || '');
        response.writeHead(500).end();
      }
    });

    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ channel: process.env.CHROMIUM_CHANNEL });
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);

    for (const scenario of [
      { route: '/Apps/AddContainer', finishAt: '/Apps' },
      { route: '/Docker/UpdateContainer', finishAt: '/Docker', edits: true, largeText: true },
      { route: '/Docker/AddContainer', finishAt: '/Docker', fails: true },
    ]) {
      install = undefined;
      await page.goto(origin + scenario.route);
      if (scenario.largeText) await page.addStyleTag({ content: 'html{font-size:68.75%}' });
      if (scenario.fails) {
        await page.locator('form').evaluate(form => {
          const error = document.createElement('input');
          error.type = 'hidden';
          error.name = 'fixtureFailure';
          error.value = '1';
          form.append(error);
        });
      }
      await page.getByRole('button', { name: 'Apply' }).click();
      const progress = page.frameLocator('#dockerInstallProgress');
      await expect(progress.getByText('Pull started')).toBeVisible();
      await expect(progress.locator('#logBody')).toHaveCSS('font-size', scenario.largeText ? '13.2px' : '12px');
      await expect(page).toHaveURL(origin + scenario.route);
      await expect(page.locator('#canvas')).toBeHidden();
      assert.equal(await page.evaluate(() => !!customElements.get('unraid-header')), true);
      await expect(page.getByRole('heading', { name: 'Docker setup' })).toHaveCSS('font-size', '16px');
      assert.equal(install.data.csrf_token, fixtureToken);
      assert.equal(install.data.contMyMAC, 'aa:bb:cc:dd:ee:ff');
      assert.equal(install.data.existingContainer, scenario.edits ? 'test-container' : undefined);
      install.finish();
      const viewLog = progress.getByRole('button', { name: 'View Container Log' });
      if (scenario.fails) {
        await expect(viewLog).toHaveCount(0);
      } else {
        await expect(progress.getByText('Container created')).toBeVisible();
        await viewLog.click();
        assert.deepEqual(await page.evaluate(() => window.logArgs), ['docker', 'test-container', '.log']);
      }
      await progress.getByRole('button', { name: 'Done' }).click();
      await expect(page).toHaveURL(origin + scenario.finishAt);
    }

    await page.goto(origin + '/Docker/AddContainer');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Template preview')).toBeVisible();
    assert.equal(preview.pathname, '/Docker/AddContainer');
    assert.equal(preview.data.dryRun, 'true');

    for (const button of ['Apply', 'Save']) {
      install = undefined;
      writeFileSync(templatePath, oldTemplate);
      await page.goto(origin + '/Docker/UpdateContainer?revision');
      writeFileSync(templatePath, newTemplate);
      await page.getByRole('button', { name: button }).click();
      const result = button === 'Apply' ? page.frameLocator('#dockerInstallProgress') : page;
      await expect(result.getByText('The saved template changed after you opened it.', { exact: false })).toBeVisible();
      assert.equal(readFileSync(templatePath, 'utf8'), newTemplate);
      assert.equal(install, undefined);
      await result.getByRole('button', { name: 'Reopen editor' }).click();
      await expect(page.getByRole('button', { name: 'Apply' })).toBeVisible();
      await expect(page.locator('[name=templateRevisionHash]')).toHaveValue(createHash('sha256').update(newTemplate).digest('hex'));
    }
    writeFileSync(templatePath, oldTemplate);
    const sameRevision = {
      contName:'test-container', contIcon:'first', dryRun:'true', fixturePause:true,
      templateRevisionPath:templateName,
      templateRevisionHash:createHash('sha256').update(oldTemplate).digest('hex')
    };
    const concurrent = await Promise.all([submitTemplate(root, sameRevision), submitTemplate(root, sameRevision)]);
    assert.equal(concurrent.filter(body => body.includes('The saved template changed after you opened it.')).length, 1);
    assert.equal(concurrent.filter(body => body.includes('<h2>COMMAND:</h2>')).length, 1);
    console.log('Docker progress browser regression passed for installs, edits, pull failure, authoring preview, stale forms, and concurrent saves.');
  } finally {
    await browser?.close();
    server?.closeAllConnections();
    server?.close();
    rmSync(root, { recursive: true, force: true });
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });

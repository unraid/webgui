/* Copyright 2026, Lime Technology. Licensed under GPL-2.0. */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { createServer } = require('node:http');
const path = require('node:path');
const { chromium } = require('@playwright/test');

const emhttp = path.resolve(__dirname, '../emhttp');
const inlineJs = ['HeadInlineJS.php', 'BodyInlineJS.php']
  .map((file) => readFileSync(path.join(emhttp, 'plugins/dynamix/include/DefaultPageLayout', file), 'utf8')).join('\n');
const extract = (name) => inlineJs.match(new RegExp(`function ${name}\\([\\s\\S]*?\\n}\\n`))[0];

// Renders the real Docker page with the real tabbed and non-tabbed layouts.
const renderer = `
  function _($value) { return $value; }
  function _var(&$vars, $key, $default = null) { return $vars[$key] ?? $default; }
  function autov($url) { echo $url; }
  function annotate($text) {}
  function cpu_list() { return ['0']; }
  function parse_text($text) { return preg_replace('/_\\((.+?)\\)_/', '$1', $text); }
  function tab_title($title) { return $title; }
  function find_pages($name) { return []; }
  $options = json_decode($argv[1], true);
  $root = getcwd();
  $docroot = sys_get_temp_dir().'/docker-tab-focus-'.getmypid();
  mkdir("$docroot/plugins/dynamix.docker.manager/include", 0700, true);
  mkdir("$docroot/webGui/include/DefaultPageLayout", 0700, true);
  touch("$docroot/plugins/dynamix.docker.manager/include/DockerClient.php");
  copy("$root/plugins/dynamix/include/DefaultPageLayout/evalContent.php", "$docroot/webGui/include/DefaultPageLayout/evalContent.php");
  $themeHelper = new class { function isTopNavTheme() { return true; } };
  $dockercfg = [];
  $display = ['tabs' => $options['tabbed'] ? 0 : 1, 'resize' => $options['fixed'] ? 1 : 0];
  $path = 'Docker';
  $myPage = ['name' => 'Docker', 'file' => 'Docker.page', 'root' => '', 'text' => '', 'Markdown' => 'false'];
  $file = "$root/plugins/dynamix.docker.manager/DockerContainers.page";
  [$header, $text] = explode("\\n---\\n", file_get_contents($file), 2);
  $pages = [$myPage, parse_ini_string($header) + ['name' => 'DockerContainers', 'file' => $file, 'root' => '', 'text' => $text]];
  if ($options['plugin']) {
    $plugin = ['name' => 'Plugin', 'file' => 'Plugin.page', 'root' => '', 'text' => '<p>Plugin section</p>', 'Markdown' => 'false'];
    if ($options['plugin'] === 'titled') $plugin['Title'] = 'Plugin';
    $pages[] = $plugin;
  }
  require "$root/plugins/dynamix/include/DefaultPageLayout/MainContent.php";
  exec('rm -rf '.escapeshellarg($docroot));
`;

const stylesheets = ['dynamix/styles/default-base.css', 'dynamix/styles/default-dynamix.css', 'dynamix/styles/themes/white.css',
  'dynamix.docker.manager/sheets/DockerContainers.css'];

function render(options) {
  const content = execFileSync(process.env.PHP || 'php', ['-d', 'short_open_tag=1', '-d', 'disable_functions=_', '-r', renderer, JSON.stringify(options)],
    { cwd: emhttp, encoding: 'utf8' });
  return `<!doctype html><html><head><meta charset="utf-8">
    ${stylesheets.map((file) => `<link rel="stylesheet" href="/plugins/${file}">`).join('')}
    <style>#header{height:86px}#menu{height:40px}#footer{position:fixed;bottom:0;height:28px;box-sizing:border-box}</style>
    <script src="/webGui/javascript/dynamix.js"></script>
    <script>var timers={};function NchanSubscriber(){this.on=this.start=function(){};}
    window.rebuilds=0;${extract('debounce')}${extract('fillAvailableHeight')}</script></head>
    <body><div id="header"></div><div id="menu"></div>${content}<div id="footer"></div>
    <script>window.rebuildAll=function(){window.rebuilds++;};</script></body></html>`;
}

const cells = (index) => ['container-' + index, 'up-to-date', 'bridge', '172.17.0.' + index, '80:TCP', '192.168.1.10:80',
  `<span class="docker_readmore">${Array(index ? 1 : 9).fill('/config /mnt/user/appdata/container-' + index).join('<br>')}</span>`, '0%', 'On', '3 days'];
const rows = Array.from({ length: 40 }, (_, index) => `<tr class="sortable">${cells(index).map((cell, column) => `<td${column === 7 ? ' class="advanced"' : ''}>${cell}</td>`).join('')}</tr>`).join('');
// update:2 asks for a rebuild, like a container whose network container was recreated.
const list = `${rows}\0docker.push({name:'container-0',id:'c0',state:1,pause:0,update:2});\0` + '0';

async function run() {
  let html = '';
  let listRequests = 0;
  const server = createServer((request, response) => {
    const { pathname } = new URL(request.url, 'http://localhost');
    if (pathname === '/Docker') return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(html);
    if (pathname.endsWith('/DockerContainers.php')) {
      listRequests++;
      return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(list);
    }
    if (pathname === '/plugins/dynamix.docker.manager/javascript/docker.js') return response.writeHead(200).end('');
    try {
      const file = readFileSync(path.join(emhttp, pathname.replace('/webGui/', '/plugins/dynamix/')));
      return response.writeHead(200, { 'Content-Type': pathname.endsWith('.css') ? 'text/css' : 'text/javascript' }).end(file);
    } catch {
      return response.writeHead(404).end();
    }
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const url = `http://127.0.0.1:${server.address().port}`;
  let browser;

  async function open(options, tab = 'tab1') {
    html = render(options);
    listRequests = 0;
    const context = await browser.newContext({ viewport: { width: 1600, height: 1000 } });
    await context.addCookies([{ name: 'one', value: tab, url }]);
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${url}/Docker`);
    await page.waitForFunction(() => window.rebuilds === 1);
    assert.deepEqual(errors, []);
    return page;
  }
  const isFixed = (page) => page.locator('#docker_list').evaluate((element) => element.classList.contains('fixed'));
  const buttonsAboveFooter = async (page) => {
    const [buttons, footer] = await page.evaluate(() => [document.querySelector('.js-actions').getBoundingClientRect().bottom,
      document.querySelector('#footer').getBoundingClientRect().top]);
    assert.ok(buttons <= footer, `the buttons should end above the footer, not at ${buttons}px with the footer at ${footer}px`);
  };
  // Largest distance between a header and its column.
  const misalignment = (page) => page.evaluate(() => {
    const left = (selector) => [...document.querySelectorAll(selector)].filter((element) => element.offsetParent).map((element) => element.getBoundingClientRect().left);
    const body = left('#docker_list tr:first-child td');
    return Math.max(...left('#docker_containers thead th').map((position, index) => Math.abs(position - body[index])));
  });

  try {
    browser = await chromium.launch();
    let page = await open({ tabbed: true, fixed: true, plugin: false });
    assert.equal(await isFixed(page), true, 'tabbed, no plugin: the height should be fixed');
    const direct = await misalignment(page);
    assert.ok(direct < 10, `columns should line up on a direct load, not ${direct}px apart`);
    await buttonsAboveFooter(page);
    for (const view of ['advanced', 'basic']) {
      await page.locator('.advancedview').evaluate((element) => window.jQuery(element).trigger('change'));
      await page.waitForTimeout(900);
      assert.ok(await misalignment(page) <= direct + 1, `columns should line up after switching to the ${view} view`);
    }
    await page.setViewportSize({ width: 1300, height: 900 });
    await page.waitForTimeout(600);
    assert.ok(await misalignment(page) <= direct + 1, 'columns should line up after shrinking the window');

    page = await open({ tabbed: true, fixed: true, plugin: 'titled' }, 'tab2');
    assert.equal(await page.locator('#docker_containers').isVisible(), false);
    await page.locator('#tab1').click();
    // No waiting: the columns must be right as soon as the tab is shown.
    assert.ok(await misalignment(page) <= direct + 1, 'columns should line up as on a direct load after selecting the tab');
    assert.equal(await isFixed(page), true, 'tabbed, plugin: the height should be fixed after selecting the tab');
    await page.waitForTimeout(500);
    assert.equal(listRequests, 1, 'selecting the tab should not reload the list');
    assert.equal(await page.evaluate(() => window.rebuilds), 1, 'selecting the tab should not repeat the rebuild');

    // The first row has a long cell, which is collapsed until the user expands it.
    const rowHeight = () => page.locator('#docker_list tr').first().evaluate((element) => element.offsetHeight);
    const collapsed = await rowHeight();
    assert.ok(collapsed < 100, 'long cells should be collapsed after selecting the tab');
    await page.locator('#docker_list tr').first().locator('a:has(.fa-chevron-down)').evaluate((link) => link.click()); // the icon font is not loaded
    await page.waitForTimeout(500);
    const expanded = await rowHeight();
    assert.ok(expanded > collapsed, 'the long cell should expand');
    await page.locator('#tab2').click();
    await page.locator('#tab1').click();
    await page.waitForTimeout(300);
    assert.equal(await rowHeight(), expanded, 'selecting the tab should keep expanded rows');

    // A resize while the other tab is shown must not store wrong widths.
    await page.locator('#tab2').click();
    await page.setViewportSize({ width: 1500, height: 900 });
    await page.waitForTimeout(300);
    await page.locator('#tab1').click();
    assert.ok(await misalignment(page) <= direct + 1, 'columns should line up after a resize on another tab');
    assert.ok(await page.locator('.docker_readmore').first().evaluate((element) => element.offsetHeight) > 0, 'expanded cells should not be blank after a resize on another tab');

    assert.equal(await isFixed(await open({ tabbed: false, fixed: true, plugin: false })), true, 'non-tabbed, no plugin: fixed');
    assert.equal(await isFixed(await open({ tabbed: false, fixed: true, plugin: 'untitled' })), true, 'non-tabbed, plugin page without a section: fixed');
    assert.equal(await isFixed(await open({ tabbed: false, fixed: true, plugin: 'titled' })), false, 'non-tabbed, plugin section: automatic');
    assert.equal(await isFixed(await open({ tabbed: true, fixed: false, plugin: 'titled' })), false, 'automatic listing height stays automatic');
    console.log('Docker tab focus tests passed');
  } finally {
    await browser?.close();
    server.close();
  }
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});

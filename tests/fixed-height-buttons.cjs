/* Copyright 2026, Lime Technology. Licensed under GPL-2.0. */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync, cpSync } = require('node:fs');
const { createServer } = require('node:http');
const { tmpdir } = require('node:os');
const path = require('node:path');
const { chromium } = require('@playwright/test');

const emhttp = path.resolve(__dirname, '../emhttp');
const layout = 'plugins/dynamix/include/DefaultPageLayout';
const inlineJs = ['HeadInlineJS.php', 'BodyInlineJS.php'].map(file => readFileSync(path.join(emhttp, layout, file), 'utf8')).join('\n');
const extract = name => inlineJs.match(new RegExp(`function ${name}\\([\\s\\S]*?\\n}\\n`))[0];

// Renders the real page inside the real tabbed or non-tabbed layout.
const renderer = `
  function _($value) { return $value; }
  function _var(&$vars, $key, $default = null) { return $vars[$key] ?? $default; }
  function autov($url) { echo $url; }
  function annotate($text) {}
  function cpu_list() { return ['0']; }
  function is_intel_cpu() { return false; }
  function unscript($text) { return $text; }
  function parse_text($text) { return preg_replace('/_\\((.+?)\\)_/', '$1', $text); }
  function Markdown($text) { return $text; }
  function tab_title($title, $root, $tag) { return "<span class='left inline-flex flex-row items-center gap-1'><i class='fa fa-$tag title'></i>$title</span>"; }
  function find_pages($name) { return []; }
  $options = json_decode($argv[1], true);
  $root = $argv[2];
  $docroot = getcwd();
  $themeHelper = new class($options['theme']) {
    function __construct(private $theme) {}
    function getThemeName() { return $this->theme; }
    function isTopNavTheme() { return in_array($this->theme, ['black', 'white']); }
    function isLightTheme() { return in_array($this->theme, ['white', 'azure']); }
  };
  $lv = new class { function __call($name, $arguments) { return []; } };
  $dockercfg = $domain_cfg = $vms = [];
  $var = ['NAME' => 'Tower'];
  $libvirt_running = 'yes';
  $display = ['tabs' => $options['tabbed'] ? 0 : 1, 'resize' => 1];
  $path = $options['path'];
  $myPage = ['name' => $path, 'file' => "$path.page", 'root' => '', 'text' => '', 'Markdown' => 'false'];
  $file = "$root/$options[file]";
  [$header, $text] = explode("\\n---\\n", file_get_contents($file), 2);
  $pages = [$myPage, parse_ini_string($header) + ['name' => 'List', 'file' => $file, 'root' => '', 'text' => $text]];
  require "$root/${layout}/MainContent.php";
`;

const lists = {
  Docker: {
    file: 'plugins/dynamix.docker.manager/DockerContainers.page',
    css: 'plugins/dynamix.docker.manager/sheets/DockerContainers.css',
    response: '/plugins/dynamix.docker.manager/include/DockerContainers.php',
    columns: 10,
  },
  VMs: {
    file: 'plugins/dynamix.vm.manager/VMMachines.page',
    css: 'plugins/dynamix.vm.manager/sheets/VMMachines.css',
    response: '/plugins/dynamix.vm.manager/include/VMMachines.php',
    columns: 8,
  },
  // These use the shared height with their own or the default spacing. They are single pages, so never tabbed.
  Syslog: { file: 'plugins/dynamix/Syslog.page' },
  Processes: { file: 'plugins/dynamix/Processes.page' },
};

async function run() {
  const root = mkdtempSync(path.join(tmpdir(), 'fixed-height-buttons-'));
  const documents = new Map();
  let browser;
  const server = createServer((request, response) => {
    const { pathname } = new URL(request.url, 'http://localhost');
    if (documents.has(pathname)) return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(documents.get(pathname));
    const list = Object.values(lists).find(item => item.response === pathname);
    if (list) {
      const rows = `<tr>${'<td>cell</td>'.repeat(list.columns)}</tr>`.repeat(80);
      return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(`${rows}\0\0` + '0');
    }
    if (pathname.endsWith('.php')) return response.writeHead(200).end('');
    try {
      const file = readFileSync(path.join(emhttp, pathname.replace('/webGui/', '/plugins/dynamix/')));
      return response.writeHead(200, { 'Content-Type': pathname.endsWith('.css') ? 'text/css' : 'text/javascript' }).end(file);
    } catch {
      return response.writeHead(404).end();
    }
  });

  try {
    mkdirSync(path.join(root, 'webGui/include/DefaultPageLayout'), { recursive: true });
    cpSync(path.join(emhttp, layout, 'evalContent.php'), path.join(root, 'webGui/include/DefaultPageLayout/evalContent.php'));
    for (const [plugin, helper] of [['dynamix.docker.manager', 'DockerClient.php'], ['dynamix.vm.manager', 'libvirt_helpers.php']]) {
      mkdirSync(path.join(root, 'plugins', plugin, 'include'), { recursive: true });
      writeFileSync(path.join(root, 'plugins', plugin, 'include', helper), '');
    }
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    browser = await chromium.launch({ channel: process.env.CHROMIUM_CHANNEL, ignoreDefaultArgs: ['--hide-scrollbars'] });
    const failures = [];

    const verify = async ({ name, theme, tabbed }) => {
      const list = lists[name];
      const url = `/${name}-${theme}-${tabbed}`;
      const content = execFileSync(process.env.PHP || 'php', ['-d', 'short_open_tag=1', '-d', 'disable_functions=_', '-r', renderer,
        JSON.stringify({ path: name, file: list.file, theme, tabbed }), emhttp], { cwd: root, encoding: 'utf8' });
      documents.set(url, `<!doctype html><html class="Theme--${theme} Theme--${theme === 'azure' ? 'sidebar' : 'nav-top'}"><head><meta charset="utf-8">
        ${['plugins/dynamix/styles/default-base.css', 'plugins/dynamix/styles/default-dynamix.css', `plugins/dynamix/styles/themes/${theme}.css`, list.css].filter(Boolean)
          .map(file => `<link rel="stylesheet" href="/${file}">`).join('')}
        <style>#header{height:86px}.TableContainer::-webkit-scrollbar{height:17px}</style>
        <script src="/webGui/javascript/dynamix.js"></script>
        <script>var timers={};function NchanSubscriber(){this.on=this.start=function(){};}
        ${extract('debounce')}${extract('fillAvailableHeight')}</script></head>
        <body><div id="header"></div><div id="menu"><div style="height:36px"></div></div>${content}<div id="footer"><span>Array Started</span></div></body></html>`);

      const page = await browser.newPage({ viewport: { width: 1600, height: 1000 } });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.goto(`http://127.0.0.1:${server.address().port}${url}`);
      await page.waitForFunction(() => document.querySelector('.js-fill-available-height').style.height);
      const check = async (width, height, textSize) => {
        await page.evaluate(size => document.documentElement.style.setProperty('--custom-font-size', size), textSize);
        await page.setViewportSize({ width, height });
        await page.waitForTimeout(1000); // the buttons fade in after loading, and the resize handler waits
        const { buttons, footer, scroll, list } = await page.evaluate(() => ({
          buttons: Math.max(...[...document.querySelectorAll('.js-actions input, .js-syslog-actions input')].map(button => button.getBoundingClientRect().bottom)),
          footer: document.querySelector('#footer').getBoundingClientRect().top,
          scroll: document.documentElement.scrollHeight - window.innerHeight,
          list: Math.round(parseFloat(document.querySelector('.js-fill-available-height').style.height)),
        }));
        const label = `${name}, ${theme}, ${tabbed ? 'tabbed' : 'non-tabbed'}, ${width}x${height}, text ${textSize}`;
        if (height < 500) {
          if (list !== 330) failures.push(`${label}: the list is ${list}px high instead of the 330px minimum`);
          return;
        }
        const gap = Math.round(footer - buttons);
        if (gap < 0) failures.push(`${label}: the buttons end ${-gap}px below the top of the footer`);
        if (gap > (width < 768 ? 100 : 60)) failures.push(`${label}: the buttons end ${gap}px above the footer`);
        if (scroll > 0) failures.push(`${label}: the page scrolls by ${scroll}px`);
      };
      if (list.columns) await check(1600, 900, '62.5%'); // resized while the buttons fade in
      await check(1600, 1000, '62.5%'); // default text size
      await check(1600, 800, '56.25%'); // small text
      await check(1600, 900, '68.75%'); // large text
      await check(1000, 850, '68.75%'); // the lists get a horizontal scrollbar
      await check(700, 1100, '62.5%'); // portrait, where the footer is not fixed
      if (list.columns) await check(1600, 400, '62.5%'); // too short for the list
      assert.deepEqual(errors, [], `${name}, ${theme}: page errors`);
      await page.close();
    };
    const cases = Object.keys(lists).flatMap(name => ['black', 'azure'].flatMap(theme => (lists[name].columns ? [true, false] : [false]).map(tabbed => ({ name, theme, tabbed }))));
    while (cases.length) await Promise.all(cases.splice(0, 4).map(verify));
    assert.deepEqual(failures, []);
    console.log('Fixed listing height button tests passed');
  } finally {
    await browser?.close();
    server.close();
    rmSync(root, { recursive: true, force: true });
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });

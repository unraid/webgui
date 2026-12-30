/* Copyright 2026, Lime Technology. Licensed under GPL-2.0. */
// Checks how the share and pool pages read and show Minimum free space.
// Run from the repository root with PHP 8 on PATH: node tests/minimum-free-space-size.cjs
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const dynamix = path.resolve(__dirname, '../emhttp/plugins/dynamix');
const sharePage = readFileSync(path.join(dynamix, 'ShareEdit.page'), 'utf8');
const poolPage = readFileSync(path.join(dynamix, 'DeviceInfo.page'), 'utf8');

function extract(source, name) {
  const match = source.match(new RegExp(`function ${name}\\([\\s\\S]*?\\n}\\n`));
  assert.ok(match, `could not find ${name}()`);
  return match[0];
}

// Share page: parseDiskSize() returns a count of 1024-byte blocks, which the page shows as KB.
const share = {};
vm.runInNewContext(`${extract(sharePage, 'parseDiskSize')}\nout.parseDiskSize = parseDiskSize;`, { out: share });
const fullSize = 2000000000;
const shareCases = [
  ['', null],
  ['   ', null],
  ['10', 10],
  ['0', 0],
  ['50GB', 50000000],
  ['50 gb', 50000000],
  ['1.5TB', 1500000000],
  ['1,5 GB', 1500000],
  ['500B', 1],
  ['50G', 52428800],
  ['50 GiB', 52428800],
  ['50gib', 52428800],
  ['50K', 50],
  ['50KiB', 50],
  ['2M', 2048],
  ['1T', 1073741824],
  ['1,5G', 1572864],
  ['10%', 200000000],
  [' 12,5 % ', 250000000],
  ['0%', null],
  ['150%', null],
];
for (const [input, expected] of shareCases) {
  assert.equal(share.parseDiskSize(input, fullSize), expected, `share page reads ${JSON.stringify(input)}`);
}
for (const input of ['abc', '50 XB', '10%abc', 'GB', '50 GBs', '1,000,000 KB', '-5GB']) {
  assert.ok(Number.isNaN(share.parseDiskSize(input, fullSize)), `share page rejects ${JSON.stringify(input)}`);
}

// Pool page: setFloor() rewrites the field in place before the form is sent.
function poolFloor(input) {
  let value = input;
  const $ = () => ({ length: 1, val: (next) => (next === undefined ? value : (value = String(next))) });
  $.cookie = () => {};
  $.removeCookie = () => {};
  const code = extract(poolPage, 'setFloor')
    .replace('<?=fsSize()?>', `"cache":${fullSize}`)
    .replaceAll('<?=$tag?>', 'cache');
  vm.runInNewContext(`${code}\nsetFloor();`, { $ });
  return value;
}
const poolCases = [
  ['', '200000000'],
  ['50GB', '50000000'],
  ['50G', '52428800'],
  ['50GiB', '52428800'],
  ['50 gib', '52428800'],
  ['0.4K', '200000000'],
  ['0.5K', '1'],
  ['10%', '200000000'],
];
for (const [input, expected] of poolCases) {
  assert.equal(poolFloor(input), expected, `pool page reads ${JSON.stringify(input)}`);
}
for (const input of ['10', '50K', '2M', '50G', '50GiB', '0.1G', '0.1GiB', '1T', '50GB', '1.5TB', '1,5 GB', '10%']) {
  assert.equal(Number(poolFloor(input)), share.parseDiskSize(input, fullSize), `both pages read ${JSON.stringify(input)} the same way`);
}

// Both pages: presetSpace() shows the saved value, and the next Apply reads it again.
function shown(source, values, number) {
  const php = `
    function _var(&$name, $key = null, $default = '') { return is_null($key) ? ($name ?? $default) : ($name[$key] ?? $default); }
    function data_filter($disks) { return []; }
    $disks = []; $shares = ['share' => ['cachePool' => '']]; $name = 'share'; $pools = []; $disk = ['fsSize' => 0];
    $display = ['number' => ${JSON.stringify(number)}];
    ${extract(source, 'sanitize')}
    ${extract(source, 'presetSpace')}
    echo json_encode(array_map('presetSpace', json_decode(${JSON.stringify(JSON.stringify(values))})));
  `;
  return JSON.parse(execFileSync('php', ['-r', php], { encoding: 'utf8' }));
}
const saved = [999, 1000, 999960, 1500000, 52428800, 999999999];
const expectedShown = {
  '.,': ['999 KB', '1 MB', '1 GB', '1.5 GB', '52.4 GB', '1 TB'],
  ',.': ['999 KB', '1 MB', '1 GB', '1,5 GB', '52,4 GB', '1 TB'],
  ', ': ['999 KB', '1 MB', '1 GB', '1,5 GB', '52,4 GB', '1 TB'],
};
for (const [number, expected] of Object.entries(expectedShown)) {
  const readBack = { share: (value) => share.parseDiskSize(value, fullSize), pool: (value) => Number(poolFloor(value)) };
  for (const [name, source] of [['share', sharePage], ['pool', poolPage]]) {
    const text = shown(source, saved, number);
    assert.deepEqual(text, expected, `${name} page shows saved values with number format ${JSON.stringify(number)}`);
    text.forEach((value, index) => {
      const again = readBack[name](value);
      assert.ok(Math.abs(again - saved[index]) / saved[index] < 0.05, `${name} page reads ${value} back close to ${saved[index]}`);
    });
  }
}

console.log('Minimum free space size checks passed.');

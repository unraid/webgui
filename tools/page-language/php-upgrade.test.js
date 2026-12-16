const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { mkdtemp, readFile, rm, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const test = require('node:test');
const { main } = require('./php-upgrade');

const rector = process.env.UNRAID_PAGE_TEST_RECTOR;
const php = process.env.UNRAID_PAGE_TEST_PHP || 'php';

test('cumulative PHP 8.5 profile fixes earlier deprecations across all three source types', { skip: !rector, timeout: 30000 }, async t => {
    const repo = await mkdtemp(join(tmpdir(), 'unraid-php85-test-'));
    t.after(() => rm(repo, { recursive: true, force: true }));
    execFileSync('git', ['init', '-q'], { cwd: repo });
    const files = new Map([
        ['plain.php', "<?php $i = (integer) 3; $csv = str_getcsv('one,two');\n"],
        ['script', '#!/usr/bin/php\n<?php $i = (integer) 3;\n'],
        ['example.page-', 'Title="Example"\n---\n<? $i = (integer) 3; ?>\n<div>Keep me</div>\n'],
    ]);
    for (const [name, source] of files) await writeFile(join(repo, name), source);
    execFileSync('git', ['add', '.'], { cwd: repo });

    const run = async (...flags) => {
        const chunks = [];
        const code = await main(['--php', php, '--rector', rector, '--json', ...flags], repo, {
            write: chunk => chunks.push(chunk),
        });
        return { code, result: JSON.parse(chunks.join('')) };
    };

    const check = await run('--check');
    assert.equal(check.code, 1);
    assert.deepEqual(check.result.scanned, { pages: 1, php: 1, scripts: 1 });
    assert.deepEqual(check.result.changes, [
        { path: 'example.page-', kind: 'page' }, { path: 'plain.php', kind: 'php' }, { path: 'script', kind: 'script' },
    ]);
    for (const [name, source] of files) assert.equal(await readFile(join(repo, name), 'utf8'), source);

    assert.equal((await run('--write')).code, 0);
    for (const [name, source] of files) {
        const expected = source.replace('(integer)', '(int)')
            .replace("str_getcsv('one,two')", String.raw`str_getcsv('one,two', escape: '\\')`);
        assert.equal(await readFile(join(repo, name), 'utf8'), expected, name);
    }
    assert.equal((await run('--check')).code, 0);
});

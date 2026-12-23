const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFile } = require('node:fs/promises');
const { resolve, join } = require('node:path');
const test = require('node:test');
const { javascriptEdits, parsePage, rectorEdits } = require('./embedded');
const { rebuild } = require('./sections');

const repo = resolve(__dirname, '../..');
const php = process.env.UNRAID_PAGE_TEST_PHP || 'php';
const rector = process.env.UNRAID_PAGE_TEST_RECTOR;

test('round-trips every tracked .page and .page- file and validates proposed fixes', { timeout: 180000 }, async t => {
    const filenames = execFileSync('git', ['ls-files', '-z', '--', '*.page', '*.page-'], { cwd: repo, encoding: 'utf8' })
        .split('\0').filter(Boolean);
    assert.ok(filenames.length > 100);
    const totals = {
        pages: filenames.length, phpIslands: 0, staticScripts: 0, dynamicScripts: 0, markdownScripts: 0,
        jsEdits: 0, rectorPages: 0, phpEdits: 0,
    };
    let next = 0;
    await Promise.all(Array.from({ length: 4 }, async () => {
        while (next < filenames.length) {
            const name = filenames[next++];
            const source = await readFile(join(repo, name), 'utf8');
            const parsed = await parsePage(source, php);
            const scripts = parsed.scripts.filter(script => !script.dynamic && !script.markdown);
            const regions = [...parsed.php, ...scripts].sort((a, b) => a.start - b.start);
            const unchanged = regions.map(({ start, end }) => ({ start, end, newText: source.slice(start, end) }));
            assert.deepEqual(Buffer.from(rebuild(source, unchanged)), Buffer.from(source), name);
            assert.deepEqual(parsed.diagnostics.filter(issue => issue.severity === 'error'), [], name);
            totals.phpIslands += parsed.php.length;
            totals.staticScripts += scripts.length;
            totals.dynamicScripts += parsed.scripts.filter(script => script.dynamic).length;
            totals.markdownScripts += parsed.scripts.filter(script => !script.dynamic && script.markdown).length;

            const js = await javascriptEdits(source, parsed, php);
            let fixes = [];
            if (rector && parsed.php.length) {
                totals.rectorPages++;
                fixes = await rectorEdits(source, parsed, php, rector);
            }
            totals.jsEdits += js.length;
            totals.phpEdits += fixes.length;
            for (const edit of js) {
                assert.ok(scripts.some(script => script.start === edit.start && script.end === edit.end), name);
            }
            for (const edit of fixes) {
                assert.ok(parsed.php.some(section => section.codeStart === edit.start && section.codeEnd === edit.end), name);
            }
            const edits = [...js, ...fixes].sort((a, b) => a.start - b.start);
            if (edits.length) {
                const fixedSource = rebuild(source, edits);
                const fixed = await parsePage(fixedSource, php);
                assert.deepEqual(fixed.diagnostics.filter(issue => issue.severity === 'error'), [], name);
                assert.deepEqual(await javascriptEdits(fixedSource, fixed, php), [], name);
            }
        }
    }));
    assert.ok(totals.phpIslands > 100 && totals.staticScripts > 10);
    if (rector) assert.ok(totals.rectorPages > 0);
    t.diagnostic(JSON.stringify(totals));
});

test('Rector applies a real fix on a copy of a Docker template without moving its other sections', {
    skip: !rector, timeout: 30000,
}, async () => {
    const name = 'emhttp/plugins/dynamix.docker.manager/DockerContainers.page';
    const source = await readFile(join(repo, name), 'utf8');
    const { php: sections } = await parsePage(source, php);
    const offset = sections[0].codeStart;
    const injected = '$__pageLspFixture = array(1, 2); ';
    const fixture = rebuild(source, [{ start: offset, end: offset, newText: injected }]);
    const parsed = await parsePage(fixture, php);
    assert.deepEqual(parsed.diagnostics.filter(issue => issue.severity === 'error'), []);
    const fixes = await rectorEdits(fixture, parsed, php, rector);
    assert.equal(rebuild(fixture, fixes), fixture.replace(injected, '$__pageLspFixture = [1, 2]; '));
    assert.equal(await readFile(join(repo, name), 'utf8'), source);
});

test('ESLint autofixes a copy of a real settings page without changing the source file', async () => {
    const name = 'emhttp/plugins/dynamix.apcupsd/UPSsettings.page';
    const original = await readFile(join(repo, name), 'utf8');
    const base = rebuild(original, await javascriptEdits(original, await parsePage(original, php), php));
    const { scripts } = await parsePage(base, php);
    const script = scripts.find(candidate => !candidate.dynamic && !candidate.markdown);
    assert.ok(script);
    const originalCode = '\nif (!!globalThis.__unraidPageFixture) globalThis.__unraidPageFixture();\n';
    const fixedCode = originalCode.replace('!!globalThis', 'globalThis');
    const fixture = rebuild(base, [{ start: script.end, end: script.end, newText: originalCode }]);
    const expected = rebuild(base, [{ start: script.end, end: script.end, newText: fixedCode }]);
    const parsed = await parsePage(fixture, php);
    assert.equal(rebuild(fixture, await javascriptEdits(fixture, parsed, php)), expected);
    assert.equal(await readFile(join(repo, name), 'utf8'), original);
});

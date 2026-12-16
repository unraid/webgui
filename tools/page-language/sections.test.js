const assert = require('node:assert/strict');
const test = require('node:test');
const { TextDocument } = require('vscode-languageserver-textdocument');
const { javascriptDiagnostics, javascriptEdits, parsePage, rectorEdits } = require('./embedded');
const { phpEdits, rebuild } = require('./sections');

const php = process.env.UNRAID_PAGE_TEST_PHP || 'php';
const rector = process.env.UNRAID_PAGE_TEST_RECTOR;
const header = 'Title="🧩 Disk"\nCond="true"\n---\n';
const page = (body, metadata = header) => metadata + body;

test('reconstructs PHP islands and preserves delimiters, CRLF, Unicode and HTML byte for byte', async () => {
    const source = page([
        '<? $value = array("?> 🧩"); ?>\r\n',
        '<p data-index="<?= 1 ?>">你好</p>\r\n',
        '<?php if ($value): ?>\n',
        '<p>Keep me</p>\n',
        '<?php endif; ?>\n',
        '<?php $tail = array(1);',
    ].join(''));
    const { php: sections, diagnostics } = await parsePage(source, php);
    assert.deepEqual(diagnostics, []);
    assert.equal(sections.length, 5);
    const edits = sections.map(({ codeStart, codeEnd }) => ({
        start: codeStart, end: codeEnd, newText: source.slice(codeStart, codeEnd),
    }));
    assert.deepEqual(Buffer.from(rebuild(source, edits)), Buffer.from(source));
    assert.equal(sections[0].close, '?>\r\n');
    assert.equal(sections[4].close, '');
    assert.throws(() => rebuild(source, [
        { start: 3, end: 5, newText: '' }, { start: 4, end: 6, newText: '' },
    ]), RangeError);
    assert.deepEqual((await parsePage('Title="Menu only"\n', php)).php, []);
});

test('JS extracts browser scripts and avoids data scripts, Markdown examples and PHP-generated code', async () => {
    const source = page([
        '<!-- <script>bad (</script> -->\n',
        '<textarea><script>bad (</script></textarea>\n\n',
        '~~~js\n<script>if (!!example) consume();</script>\n~~~\n\n',
        '<script src="/file.js">bad (</script>\n',
        '<script type="application/json">{"text":"not JavaScript"}</script>\n',
        '<script data-note="<?= $note ?>">if (!!tag) consume();</script>\n',
        '<script>if (<?= $show ?>) consume();</script>\n',
        '<script type="module">import value from "./demo.js"; if (!!value) consume();</script>\n',
        '<SCRIPT type="">if (!!classic) consume();</SCRIPT>\n',
    ].join(''));
    const parsed = await parsePage(source, php);
    assert.deepEqual(parsed.diagnostics, []);
    assert.equal(parsed.scripts.filter(script => script.dynamic).length, 2);
    assert.equal(parsed.scripts.filter(script => !script.dynamic && script.markdown).length, 1);
    const edits = await javascriptEdits(source, parsed, php);
    assert.equal(edits.length, 2);
    const result = rebuild(source, edits);
    assert.equal(result, source.replace('if (!!value)', 'if (value)').replace('if (!!classic)', 'if (classic)'));
    assert.deepEqual(await javascriptEdits(result, await parsePage(result, php), php), []);
});

test('identical Markdown examples and executable scripts are left alone when their locations are ambiguous', async () => {
    const example = '<script>if (!!x) use();</script>';
    const source = page(`~~~\n${example}\n~~~\n\n${example}\n`);
    const parsed = await parsePage(source, php);
    assert.equal(parsed.scripts.length, 2);
    assert.ok(parsed.scripts.every(script => script.markdown));
    assert.deepEqual(await javascriptEdits(source, parsed, php), []);
});

test('maps ESLint errors and warnings to UTF-16 page positions with CRLF', async () => {
    const source = page('<script>const name = "🧩"; if (!!name) run();</script>\r\n<script>const = 1;</script>\r\n',
        header.replace('---', 'Markdown="false"\n---'));
    const parsed = await parsePage(source, php);
    const document = TextDocument.create('file:///fixture.page', 'unraid-page', 1, source);
    const [warning, error] = javascriptDiagnostics(document, parsed.scripts);
    assert.equal(warning.code, 'no-extra-boolean-cast');
    assert.equal(warning.severity, 2);
    assert.equal(document.getText(warning.range), '!!name');
    assert.deepEqual(warning.range.start, document.positionAt(source.indexOf('!!name')));
    assert.equal(error.code, 'javascript-syntax');
    assert.equal(error.severity, 1);
    assert.equal(error.range.start.line, 5);
    assert.equal(document.getText(error.range), '=');
});

test('no JS fixes for malformed or unclosed page sections', async () => {
    for (const source of [
        page('<?php echo ; + ?>\n<script>if (!!ok) run();</script>'),
        page('<script>if (!!ok) run();'),
        page('<script>let = 42; if (!! ) run();</script>'),
        page('<p>\ud800</p>\n<script>if (!!ok) run();</script>'),
    ]) {
        const parsed = await parsePage(source, php);
        assert.deepEqual(await javascriptEdits(source, parsed, php), []);
    }
});

test('rejects PHP tool output that rewrites non-PHP text or changes PHP boundaries', async () => {
    const source = page('<? $a = array(1); ?>\n<div>🧩</div>\n<?= array(2) ?>');
    const parsed = await parsePage(source, php);
    const acceptable = source.replace('array(1)', '[1]').replace('array(2)', '[2]');
    const accepted = await parsePage(acceptable, php);
    assert.equal(rebuild(source, phpEdits(source, parsed.php, acceptable, accepted.php)), acceptable);
    for (const unsafe of [
        acceptable.replace('🧩', 'Different HTML'),
        acceptable.replace('Title', 'Name'),
        acceptable.replace('<? ', '<?php '),
        acceptable.replace('<div>🧩</div>', '<?php echo "still HTML"; ?>'),
        acceptable + '<p>Extra HTML</p>',
    ]) {
        const next = await parsePage(unsafe, php);
        assert.deepEqual(phpEdits(source, parsed.php, unsafe, next.php), []);
    }
});

test('real Rector fixes long arrays across short echo tags and mixed PHP control flow', { skip: !rector, timeout: 30000 }, async () => {
    const source = page('<? $first = array(1); ?>\n<?php if ($first): ?>\n<p data-v="<?= array(2) ?>">🧩</p>\n<?php endif; ?>\n');
    const parsed = await parsePage(source, php);
    const edits = await rectorEdits(source, parsed, php, rector);
    const result = rebuild(source, edits);
    assert.equal(edits.length, 2);
    assert.equal(result, source.replace('array(1)', '[1]').replace('array(2)', '[2]'));
    const fixed = await parsePage(result, php);
    assert.deepEqual(fixed.diagnostics, []);
    assert.deepEqual(await rectorEdits(result, fixed, php, rector), []);
});

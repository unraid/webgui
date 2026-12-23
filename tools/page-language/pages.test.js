const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chmod, mkdtemp, readFile, rm, stat, symlink, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const test = require('node:test');
const { main } = require('./pages');
const { javascriptFormatEdits, parsePage, phpFormatEdits } = require('./embedded');
const { rebuild } = require('./sections');

const php = process.env.UNRAID_PAGE_TEST_PHP || 'php';
const formatter = process.env.UNRAID_PAGE_TEST_FORMATTER;
const source = 'Title="🧩"\nMarkdown="false"\n---\n<? $data=[1,2]; ?>\n<script>if(!!ok){run( );}</script>\n<p>Keep this</p>\n';
const run = (argv, root, output) => main(['--php', php, ...argv], root, { write: chunk => output.push(chunk) });

async function repo(t) {
    const root = await mkdtemp(join(tmpdir(), 'unraid-page-cli-test-'));
    t.after(() => rm(root, { recursive: true, force: true }));
    execFileSync('git', ['init', '-q'], { cwd: root });
    return root;
}

test('batch lint preview scans tracked pages only and writing requires --write', async t => {
    const root = await repo(t);
    await writeFile(join(root, 'one.page'), source);
    await writeFile(join(root, 'two.page-'), source);
    await writeFile(join(root, 'untracked.page'), source);
    await chmod(join(root, 'one.page'), 0o664);
    execFileSync('git', ['add', 'one.page', 'two.page-'], { cwd: root });
    const output = [];
    await run(['--language', 'javascript'], root, output);
    assert.match(output.join(''), /Would update 2 of 2 page files/);
    assert.match(output.join(''), /diff --git a\/one\.page b\/one\.page/);
    assert.equal(await readFile(join(root, 'one.page'), 'utf8'), source);
    await run(['--language', 'javascript', '--write', '--', 'one.page'], root, []);
    assert.equal(await readFile(join(root, 'one.page'), 'utf8'), source.replace('!!ok', 'ok'));
    assert.equal(await readFile(join(root, 'two.page-'), 'utf8'), source);
    assert.equal(await readFile(join(root, 'untracked.page'), 'utf8'), source);
    assert.equal((await stat(join(root, 'one.page'))).mode & 0o777, 0o664);
    await run(['--format', '--language', 'javascript', '--write', '--', 'one.page'], root, []);
    assert.equal(await readFile(join(root, 'one.page'), 'utf8'), source.replace('if(!!ok){run( );}', 'if (ok) {\n  run();\n}'));
});

test('batch refuses tracked symlinks and leaves other files untouched', async t => {
    const root = await repo(t);
    await writeFile(join(root, 'one.page'), source);
    await symlink('one.page', join(root, 'link.page'));
    execFileSync('git', ['add', 'one.page', 'link.page'], { cwd: root });
    await assert.rejects(() => run(['--language', 'javascript', '--write'], root, []), /Refusing to edit a symlink/);
    assert.equal(await readFile(join(root, 'one.page'), 'utf8'), source);
});

test('formatting preserves PHP-generated scripts, inline markup and CRLF', async () => {
    const page = source.replace('<p>Keep this</p>', '<script>if(<?= $ok ?>){run( );}</script>\r\n<p>Keep this</p>')
        .replace('run( );}</script>', 'run( );\r\n}</script>');
    const parsed = await parsePage(page, php);
    const edits = await javascriptFormatEdits(page, parsed, php);
    assert.equal(edits.length, 1);
    assert.equal(rebuild(page, edits), page.replace('if(!!ok){run( );\r\n}', 'if (!!ok) {\r\n  run();\r\n}'));
    const fixed = rebuild(page, edits);
    assert.deepEqual(await javascriptFormatEdits(fixed, await parsePage(fixed, php), php), []);
});

test('PHP CS Fixer accepts only changes inside the PHP sections', { skip: !formatter }, async () => {
    const edits = await phpFormatEdits(source, await parsePage(source, php), php, formatter);
    const fixed = rebuild(source, edits);
    assert.equal(fixed, source.replace('$data=[1,2]', '$data = [1, 2]'));
    assert.deepEqual(await phpFormatEdits(fixed, await parsePage(fixed, php), php, formatter), []);
});

test('the batch command runs the selected Rector rule across the tracked page set', {
    skip: !process.env.UNRAID_PAGE_TEST_RECTOR,
}, async t => {
    const root = await repo(t);
    const input = source.replace('$data=[1,2];', "$data=array(1,2); $match=strpos($key, 'VLAN:')===0;");
    const expected = input.replace("strpos($key, 'VLAN:')===0", "str_starts_with($key, 'VLAN:')");
    for (const name of ['one.page', 'two.page-']) await writeFile(join(root, name), input);
    execFileSync('git', ['add', 'one.page', 'two.page-'], { cwd: root });
    const output = [];
    await run(['--rector', process.env.UNRAID_PAGE_TEST_RECTOR, '--rule', 'StrStartsWithRector', '--write'], root, output);
    assert.match(output.join(''), /Updated 2 of 2 page files/);
    for (const name of ['one.page', 'two.page-']) assert.equal(await readFile(join(root, name), 'utf8'), expected);
});

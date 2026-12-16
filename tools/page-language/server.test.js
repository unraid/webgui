const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const { join } = require('node:path');
const test = require('node:test');
const {
    createProtocolConnection, StreamMessageReader, StreamMessageWriter, PublishDiagnosticsNotification,
} = require('vscode-languageserver/node');

test('checks unsaved templates and serves page language features over LSP', { timeout: 10000 }, async t => {
    const child = spawn(process.execPath, [join(__dirname, 'server.js'), '--stdio']);
    const exit = once(child, 'exit');
    const client = createProtocolConnection(new StreamMessageReader(child.stdout), new StreamMessageWriter(child.stdin));
    t.after(() => {
        client.dispose();
        if (child.exitCode === null) child.kill();
    });
    client.listen();
    const init = await client.sendRequest('initialize', {
        processId: process.pid, capabilities: {}, rootUri: null,
        initializationOptions: { phpPath: process.env.UNRAID_PAGE_TEST_PHP },
    });
    assert.equal(init.capabilities.textDocumentSync, 2);
    assert.ok(init.capabilities.completionProvider);
    assert.ok(init.capabilities.documentSymbolProvider);
    await client.sendNotification('initialized', {});

    const uri = 'file:///sample.page-'; // No file on disk. The server must analyze the document text.
    const textDocument = { uri };
    const nextDiagnostics = () => new Promise(resolve => {
        const subscription = client.onNotification(PublishDiagnosticsNotification.type, message => {
            subscription.dispose();
            resolve(message);
        });
    });
    const title = 'Title="Disk 🧩"';
    const condition = 'Cond="true &&"';
    const body = '<? echo "你好🧩" + ; ?>';
    const first = nextDiagnostics();
    await client.sendNotification('textDocument/didOpen', {
        textDocument: { uri, languageId: 'unraid-page', version: 1, text: `${title}\n${condition}\n---\n${body}\n` },
    });
    const initial = await first;
    assert.equal(initial.version, 1);
    assert.deepEqual(initial.diagnostics.map(issue => [issue.code, issue.range.start.line]), [
        ['invalid-condition', 1], ['php-syntax', 3],
    ]);
    assert.equal(initial.diagnostics[1].range.end.character, body.length);

    const symbols = await client.sendRequest('textDocument/documentSymbol', { textDocument });
    assert.deepEqual(symbols.map(symbol => symbol.name), ['Title', 'Cond']);
    assert.equal(symbols[0].selectionRange.end.character, 5);
    assert.equal(symbols[0].range.end.character, title.length);

    const completion = position => client.sendRequest('textDocument/completion', { textDocument, position });
    const items = await completion({ line: 0, character: 3 });
    assert.equal(items.find(item => item.label === 'Title').textEdit.newText, 'Title');
    assert.deepEqual(await completion({ line: 4, character: 0 }), []);

    const fixed = nextDiagnostics();
    await client.sendNotification('textDocument/didChange', {
        textDocument: { uri, version: 2 },
        contentChanges: [
            { range: { start: { line: 1, character: 0 }, end: { line: 1, character: condition.length } }, text: 'Cond="true"' },
            { range: { start: { line: 3, character: 0 }, end: { line: 3, character: body.length } }, text: '<? exit(99); ?>' },
        ],
    });
    assert.deepEqual(await fixed, { uri, version: 2, diagnostics: [] });

    const closed = nextDiagnostics();
    await client.sendNotification('textDocument/didClose', { textDocument });
    assert.deepEqual(await closed, { uri, diagnostics: [] });

    const multiline = nextDiagnostics();
    await client.sendNotification('textDocument/didOpen', {
        textDocument: { uri, languageId: 'unraid-page', version: 1, text: 'Title=\'🧩\nTit\nlast\'\nMenu="first\nMen\nlast"\n' },
    });
    assert.deepEqual(await multiline, { uri, version: 1, diagnostics: [] });
    const titleItems = await completion({ line: 0, character: 5 });
    assert.equal(titleItems.find(item => item.label === 'Title').textEdit.newText, 'Title');
    assert.deepEqual(await completion({ line: 1, character: 3 }), []);
    assert.deepEqual(await completion({ line: 4, character: 3 }), []);

    await client.sendRequest('shutdown');
    await client.sendNotification('exit');
    assert.deepEqual(await exit, [0, null]);
});

test('offers scoped fix-all edits for unsaved pages and drops stale actions', { timeout: 30000 }, async t => {
    const { TextDocument } = require('vscode-languageserver-textdocument');
    const child = spawn(process.execPath, [join(__dirname, 'server.js'), '--stdio']);
    const exit = once(child, 'exit');
    const client = createProtocolConnection(new StreamMessageReader(child.stdout), new StreamMessageWriter(child.stdin));
    t.after(() => {
        client.dispose();
        if (child.exitCode === null) child.kill();
    });
    client.listen();
    const rectorPath = process.env.UNRAID_PAGE_TEST_RECTOR;
    const phpFormatterPath = process.env.UNRAID_PAGE_TEST_FORMATTER;
    const result = await client.sendRequest('initialize', {
        processId: process.pid,
        capabilities: { textDocument: { codeAction: { resolveSupport: { properties: ['edit'] } } } },
        rootUri: null,
        initializationOptions: { phpPath: process.env.UNRAID_PAGE_TEST_PHP, rectorPath, phpFormatterPath },
    });
    assert.equal(result.capabilities.codeActionProvider.resolveProvider, true);
    assert.equal(result.capabilities.documentFormattingProvider, true);
    await client.sendNotification('initialized', {});

    const textDocument = { uri: 'file:///unsaved.page' };
    const source = 'Title="🧩 Disk"\n---\n<? $value=array(1); ?>\n<script>if(!!live){run( );}</script>\n';
    const receiveDiagnostics = () => new Promise(resolve => {
        const subscription = client.onNotification(PublishDiagnosticsNotification.type, message => {
            subscription.dispose();
            resolve(message);
        });
    });
    const open = async version => {
        const diagnostics = receiveDiagnostics();
        await client.sendNotification('textDocument/didOpen', {
            textDocument: { ...textDocument, languageId: 'unraid-page', version, text: source },
        });
        return diagnostics;
    };
    const first = await open(1);
    assert.deepEqual(first.diagnostics.map(issue => [issue.code, issue.severity]), [['no-extra-boolean-cast', 2]]);
    const getAction = async kind => {
        const actions = await client.sendRequest('textDocument/codeAction', {
            textDocument, range: first.diagnostics[0].range, context: { diagnostics: first.diagnostics, only: [kind] },
        });
        assert.equal(actions.length, 1);
        assert.equal(actions[0].kind, kind);
        return actions[0];
    };
    const js = await getAction('source.fixAll.unraidPage.javascript');
    const apply = async (action, version) => {
        const resolved = await client.sendRequest('codeAction/resolve', action);
        assert.deepEqual(resolved.edit.documentChanges[0].textDocument, { ...textDocument, version });
        const document = TextDocument.create(textDocument.uri, 'unraid-page', version, source);
        return TextDocument.applyEdits(document, resolved.edit.documentChanges[0].edits);
    };
    assert.equal(await apply(js, 1), source.replace('!!live', 'live'));
    if (rectorPath) {
        const php = await getAction('source.fixAll.unraidPage.php');
        assert.equal(await apply(php, 1), source.replace('array(1)', '[1]'));
        const both = await getAction('source.fixAll.unraidPage');
        assert.equal(await apply(both, 1), source.replace('array(1)', '[1]').replace('!!live', 'live'));
    }

    const formatted = await client.sendRequest('textDocument/formatting', {
        textDocument, options: { tabSize: 2, insertSpaces: true },
    });
    const expectedFormatting = source.replace('if(!!live){run( );}', 'if (!!live) {\n  run();\n}');
    assert.equal(
        TextDocument.applyEdits(TextDocument.create(textDocument.uri, 'unraid-page', 1, source), formatted),
        phpFormatterPath ? expectedFormatting.replace('$value=array', '$value = array') : expectedFormatting,
    );

    const updated = receiveDiagnostics();
    await client.sendNotification('textDocument/didChange', {
        textDocument: { ...textDocument, version: 2 },
        contentChanges: [{ text: source.replace('!!live', 'live') }],
    });
    assert.deepEqual((await updated).diagnostics, []);
    assert.equal((await client.sendRequest('codeAction/resolve', js)).edit, undefined);

    const closing = receiveDiagnostics();
    await client.sendNotification('textDocument/didClose', { textDocument });
    await closing;
    await open(1);
    assert.equal((await client.sendRequest('codeAction/resolve', js)).edit, undefined);

    await client.sendRequest('shutdown');
    await client.sendNotification('exit');
    assert.deepEqual(await exit, [0, null]);
});

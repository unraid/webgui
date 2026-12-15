const { spawn } = require('node:child_process');
const { join } = require('node:path');
const {
    CompletionItemKind, createConnection, DiagnosticSeverity, SymbolKind, TextDocuments, TextDocumentSyncKind,
} = require('vscode-languageserver/node');
const { TextDocument } = require('vscode-languageserver-textdocument');

const directives = {
    Menu: 'Menu entries and optional sort ranks, such as Tasks:30.',
    Title: 'Display title used for the page or tab.',
    Type: 'Menu layout. WebGUI uses menu and xmenu for menu pages.',
    Cond: 'PHP expression that determines whether the menu entry is visible.',
    Tag: 'Icon tag for the menu entry or tab.',
    Icon: 'Icon class used in settings and menu layouts.',
    Code: 'Sidebar icon code.',
    Tabs: 'Whether the layout displays tabs.',
    Lock: 'Add the lock control to the page navigation.',
    Load: 'Refresh interval in minutes.',
    Eval: 'Process the body as an inline action or template in supported layouts.',
    Focus: 'Element identifier to focus when the tab opens.',
    Link: 'Container class for this toolbar button.',
    Markdown: 'Whether WebGUI renders the body as Markdown.',
    Nchan: 'Comma-separated names of event channels used by the page.',
    ResponsiveLayout: 'Set to false to opt out of the responsive layout.',
};

const connection = createConnection();
const documents = new TextDocuments(TextDocument);
const analyses = new Map();
let phpPath = 'php';

connection.onInitialize(({ initializationOptions }) => {
    phpPath = initializationOptions?.phpPath || 'php';
    return {
        capabilities: {
            textDocumentSync: TextDocumentSyncKind.Incremental,
            completionProvider: {},
            documentSymbolProvider: true,
        },
    };
});

function parse(text, signal) {
    return new Promise((resolve, reject) => {
        const child = spawn(phpPath, [join(__dirname, 'parse.php')], { signal, timeout: 5000 });
        let output = '';
        let errors = '';
        child.stdout.setEncoding('utf8').on('data', chunk => { output += chunk; });
        child.stderr.setEncoding('utf8').on('data', chunk => { errors += chunk; });
        child.on('error', reject);
        child.stdin.on('error', error => {
            if (error.code !== 'EPIPE') reject(error);
        });
        child.on('close', (status, terminationSignal) => {
            if (status !== 0) {
                reject(new Error(errors.trim() || `PHP exited with ${terminationSignal || status}.`));
                return;
            }
            try {
                resolve(JSON.parse(output));
            } catch (error) {
                reject(error);
            }
        });
        child.stdin.end(text, 'utf8');
    });
}

function analyze(analysis) {
    analysis.result ??= parse(analysis.document.getText(), analysis.controller.signal).catch(error => ({
        error: `Unraid Page Language could not run PHP: ${error.message}`,
    }));
    return analysis.result;
}

function sourcePosition(document, bytes, offset) {
    // PHP reports UTF-8 byte offsets. The LSP default uses UTF-16 code units.
    return document.positionAt(bytes.subarray(0, offset).toString('utf8').length);
}

function closeAnalysis(uri) {
    const analysis = analyses.get(uri);
    if (analysis) {
        clearTimeout(analysis.timer);
        analysis.controller.abort();
        analyses.delete(uri);
    }
}

documents.onDidChangeContent(({ document }) => {
    closeAnalysis(document.uri);
    // Keep a snapshot because the document manager applies edits in place.
    const snapshot = TextDocument.create(document.uri, document.languageId, document.version, document.getText());
    const analysis = { document: snapshot, controller: new AbortController() };
    analyses.set(document.uri, analysis);
    analysis.timer = setTimeout(async () => {
        const result = await analyze(analysis);
        if (analyses.get(snapshot.uri) !== analysis) return;
        const bytes = Buffer.from(snapshot.getText());
        const diagnostics = result.error ? [{
            source: 'Unraid Page',
            severity: DiagnosticSeverity.Error,
            message: result.error,
            range: { start: snapshot.positionAt(0), end: snapshot.positionAt(1) },
        }] : result.diagnostics.map(issue => ({
            source: 'Unraid Page',
            severity: issue.severity === 'warning' ? DiagnosticSeverity.Warning : DiagnosticSeverity.Error,
            code: issue.code,
            message: issue.message,
            range: {
                start: sourcePosition(snapshot, bytes, issue.start),
                end: sourcePosition(snapshot, bytes, issue.end),
            },
        }));
        connection.sendDiagnostics({ uri: snapshot.uri, version: snapshot.version, diagnostics });
    }, 150);
});

documents.onDidClose(({ document }) => {
    closeAnalysis(document.uri);
    connection.sendDiagnostics({ uri: document.uri, diagnostics: [] });
});

connection.onCompletion(async ({ textDocument, position }) => {
    const analysis = analyses.get(textDocument.uri);
    if (!analysis) return [];
    const { document } = analysis;
    const text = document.getText();
    const offset = document.offsetAt(position);
    const lineOffset = document.offsetAt({ line: position.line, character: 0 });
    const prefix = /^([ \t]*)[\w.-]*$/.exec(text.slice(lineOffset, offset));
    if (!prefix) return [];
    const result = await analyze(analysis);
    if (analyses.get(document.uri) !== analysis || result.error) return [];
    const byteOffset = Buffer.byteLength(text.slice(0, offset));
    if (result.bodyStart !== null && byteOffset >= result.bodyStart) return [];
    if (result.directives.some(({ valueStart, end }) => byteOffset >= valueStart && byteOffset <= end)) return [];
    const suffix = /^[\w.-]*/.exec(text.slice(offset))[0];
    const end = offset + suffix.length;
    const hasAssignment = /^[ \t]*=/.test(text.slice(end));
    return Object.entries(directives).map(([label, documentation]) => ({
        label,
        documentation,
        kind: CompletionItemKind.Property,
        textEdit: {
            range: { start: document.positionAt(lineOffset + prefix[1].length), end: document.positionAt(end) },
            newText: hasAssignment ? label : `${label} = `,
        },
    }));
});

connection.onDocumentSymbol(async ({ textDocument }) => {
    const analysis = analyses.get(textDocument.uri);
    if (!analysis) return [];
    const result = await analyze(analysis);
    if (analyses.get(textDocument.uri) !== analysis || result.error) return [];
    const { document } = analysis;
    const bytes = Buffer.from(document.getText());
    return result.directives.map(directive => {
        const start = sourcePosition(document, bytes, directive.start);
        return {
            name: directive.name,
            kind: SymbolKind.Property,
            range: { start, end: sourcePosition(document, bytes, directive.end) },
            selectionRange: { start, end: sourcePosition(document, bytes, directive.keyEnd) },
        };
    });
});

connection.onShutdown(() => {
    for (const uri of analyses.keys()) closeAnalysis(uri);
});

documents.listen(connection);
connection.listen();

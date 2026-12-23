const { isAbsolute } = require('node:path');
const {
    CodeActionKind, CompletionItemKind, createConnection, DiagnosticSeverity, SymbolKind, TextDocuments, TextDocumentSyncKind,
} = require('vscode-languageserver/node');
const { TextDocument } = require('vscode-languageserver-textdocument');
const {
    javascriptDiagnostics, javascriptEdits, javascriptFormatEdits, parsePage, phpFormatEdits, rectorEdits,
} = require('./embedded');
const { rebuild } = require('./sections');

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
let rectorPath = '';
let phpFormatterPath = '';
let resolveEdits = false;
let nextAnalysisId = 0;
const pageFix = `${CodeActionKind.SourceFixAll}.unraidPage`;
const javascriptFix = `${pageFix}.javascript`;
const phpFix = `${pageFix}.php`;

connection.onInitialize(({ capabilities, initializationOptions }) => {
    phpPath = initializationOptions?.phpPath || 'php';
    const configuredRector = initializationOptions?.rectorPath;
    rectorPath = typeof configuredRector === 'string' && isAbsolute(configuredRector) ? configuredRector : '';
    const configuredFormatter = initializationOptions?.phpFormatterPath;
    phpFormatterPath = typeof configuredFormatter === 'string' && isAbsolute(configuredFormatter) ? configuredFormatter : '';
    resolveEdits = capabilities.textDocument?.codeAction?.resolveSupport?.properties?.includes('edit') ?? false;
    return {
        capabilities: {
            textDocumentSync: TextDocumentSyncKind.Incremental,
            completionProvider: {},
            documentSymbolProvider: true,
            documentFormattingProvider: true,
            codeActionProvider: { codeActionKinds: [pageFix, javascriptFix, phpFix], resolveProvider: true },
        },
    };
});

function analyze(analysis) {
    const { document, controller } = analysis;
    analysis.result ??= parsePage(document.getText(), phpPath, controller.signal)
        .then(result => ({ ...result, scriptDiagnostics: javascriptDiagnostics(document, result.scripts) }))
        .catch(error => ({ error: `Unraid Page Language could not analyze this file: ${error.message}` }));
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
    const analysis = { id: ++nextAnalysisId, document: snapshot, controller: new AbortController() };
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
        if (!result.error) diagnostics.push(...result.scriptDiagnostics);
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

function toTextEdit(document, { start, end, newText }) {
    return { range: { start: document.positionAt(start), end: document.positionAt(end) }, newText };
}

connection.onDocumentFormatting(async ({ textDocument, options }) => {
    const analysis = analyses.get(textDocument.uri);
    if (!analysis) return [];
    const { document, controller } = analysis;
    const parsed = await analyze(analysis);
    if (parsed.error || analyses.get(document.uri) !== analysis) return [];
    const source = document.getText();
    try {
        const changes = await Promise.all([
            javascriptFormatEdits(source, parsed, phpPath, {
                signal: controller.signal, tabSize: options.tabSize, insertSpaces: options.insertSpaces,
            }),
            phpFormatterPath ? phpFormatEdits(source, parsed, phpPath, phpFormatterPath, controller.signal) : [],
        ]);
        const edits = changes.flat().sort((a, b) => a.start - b.start);
        if (!edits.length || analyses.get(document.uri) !== analysis) return [];
        const candidate = await parsePage(rebuild(source, edits), phpPath, controller.signal);
        if (candidate.diagnostics.some(issue => issue.severity === 'error') || analyses.get(document.uri) !== analysis) return [];
        return edits.map(edit => toTextEdit(document, edit));
    } catch (error) {
        if (!controller.signal.aborted) connection.console.error(`Unraid Page Language could not format this file: ${error.message}`);
        return [];
    }
});

async function resolveFix(action) {
    const data = action.data;
    const analysis = data && analyses.get(data.uri);
    if (!analysis || analysis.id !== data.analysisId || analysis.document.version !== data.version) return action;
    const { document, controller } = analysis;
    const parsed = await analyze(analysis);
    if (parsed.error || analyses.get(data.uri) !== analysis) return action;

    const source = document.getText();
    try {
        const pending = [];
        if (action.kind === pageFix || action.kind === javascriptFix) {
            pending.push(javascriptEdits(source, parsed, phpPath, controller.signal));
        }
        if ((action.kind === pageFix || action.kind === phpFix) && rectorPath) {
            pending.push(rectorEdits(source, parsed, phpPath, rectorPath, controller.signal));
        }
        const edits = (await Promise.all(pending)).flat().sort((a, b) => a.start - b.start);
        if (analyses.get(data.uri) !== analysis) return action;
        if (edits.some((edit, index) => index && edit.start < edits[index - 1].end)) return action;
        return {
            ...action,
            edit: { documentChanges: edits.length ? [{
                textDocument: { uri: data.uri, version: data.version },
                edits: edits.map(edit => toTextEdit(document, edit)),
            }] : [] },
        };
    } catch (error) {
        if (!controller.signal.aborted) connection.console.error(`Unraid Page Language could not prepare fixes: ${error.message}`);
        return action;
    }
}

connection.onCodeAction(async ({ textDocument, context }) => {
    const analysis = analyses.get(textDocument.uri);
    if (!analysis) return [];
    const parsed = await analyze(analysis);
    if (parsed.error || parsed.diagnostics.some(issue => issue.severity === 'error') ||
        analyses.get(textDocument.uri) !== analysis) return [];

    const hasJs = parsed.scripts.some(script => !script.dynamic && !script.markdown);
    const hasPhp = parsed.php.length && rectorPath;
    const only = context.only;
    const matches = kind => !only || only.some(request => kind === request || kind.startsWith(request + '.'));
    const actions = [];
    if (only && matches(pageFix) && hasJs && hasPhp) {
        actions.push({ title: 'Fix embedded JavaScript and PHP', kind: pageFix });
    } else {
        if (hasJs && matches(javascriptFix)) actions.push({ title: 'Fix embedded JavaScript', kind: javascriptFix });
        if (hasPhp && matches(phpFix)) actions.push({ title: 'Fix embedded PHP with Rector', kind: phpFix });
    }
    for (const action of actions) {
        action.data = { uri: textDocument.uri, version: analysis.document.version, analysisId: analysis.id };
    }
    if (resolveEdits) return actions;
    const resolved = await Promise.all(actions.map(resolveFix));
    return resolved.filter(action => action.edit?.documentChanges.length);
});

connection.onCodeActionResolve(resolveFix);

connection.onShutdown(() => {
    for (const uri of analyses.keys()) closeAnalysis(uri);
});

documents.listen(connection);
connection.listen();

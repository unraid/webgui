const { workspace } = require('vscode');
const { LanguageClient, TransportKind } = require('vscode-languageclient/node');

let client;

async function activate(context) {
    client = new LanguageClient('unraid-page', 'Unraid Page Language', {
        module: context.asAbsolutePath('server.js'),
        transport: TransportKind.ipc,
    }, {
        documentSelector: [
            { language: 'unraid-page' },
            // The repository already associates .page files with PHP in VS Code.
            { language: 'php', pattern: '**/*.page' },
            { language: 'php', pattern: '**/*.page-' },
        ],
        initializationOptions: {
            phpPath: workspace.getConfiguration('unraidPage').get('phpPath'),
            rectorPath: workspace.getConfiguration('unraidPage').get('rectorPath'),
            phpFormatterPath: workspace.getConfiguration('unraidPage').get('phpFormatterPath'),
        },
    });
    await client.start();
}

async function deactivate() {
    await client?.dispose();
}

module.exports = { activate, deactivate };

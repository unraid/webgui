const { spawn } = require('node:child_process');
const { mkdir, mkdtemp, readFile, rm, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { isAbsolute, join } = require('node:path');
const { Linter } = require('eslint');
const { format } = require('prettier');
const { TextDocument } = require('vscode-languageserver-textdocument');
const { findScripts, phpEdits, phpOffsets, rebuild } = require('./sections');

const linter = new Linter();
const rules = {
    'no-dupe-keys': 'error',
    'no-duplicate-case': 'error',
    'no-unreachable': 'error',
    'no-extra-boolean-cast': 'warn',
    'no-useless-escape': 'warn',
};

function run(executable, args, input, { signal, cwd, timeout = 5000 } = {}) {
    return new Promise((resolve, reject) => {
        const child = spawn(executable, args, { signal, cwd, timeout });
        let stdout = '';
        let stderr = '';
        child.stdout.setEncoding('utf8').on('data', chunk => { stdout += chunk; });
        child.stderr.setEncoding('utf8').on('data', chunk => { stderr += chunk; });
        child.on('error', reject);
        child.stdin.on('error', error => {
            if (error.code !== 'EPIPE') reject(error);
        });
        child.on('close', status => {
            if (status === 0) resolve(stdout);
            else reject(new Error(stderr.trim() || stdout.trim() || `Process exited with status ${status}.`));
        });
        child.stdin.end(input);
    });
}

async function parsePage(source, phpPath, signal) {
    const result = JSON.parse(await run(phpPath, [
        '-d', 'short_open_tag=1', join(__dirname, 'parse.php'), '--sections',
    ], source, { signal }));
    const bytes = Buffer.from(source);
    const php = phpOffsets(source, result.phpSections);
    const bodyStart = result.bodyStart === null ? null : bytes.subarray(0, result.bodyStart).toString().length;
    const scripts = findScripts(source, bodyStart, php);
    const signature = (text, script) => JSON.stringify([script.sourceType, text.slice(script.start, script.end).replace(/\r\n/g, '\n')]);
    if (result.markdownHtml !== undefined) {
        const counts = (text, items) => {
            const found = new Map();
            for (const item of items) {
                const key = signature(text, item);
                found.set(key, (found.get(key) || 0) + 1);
            }
            return found;
        };
        const raw = counts(source, scripts.filter(script => !script.dynamic));
        const rendered = counts(result.markdownHtml, findScripts(result.markdownHtml, 0, []));
        // Matching counts reject ambiguous duplicates, such as a real script
        // sharing its source text with a fenced Markdown example.
        for (const script of scripts) {
            const key = signature(source, script);
            script.markdown = raw.get(key) !== rendered.get(key);
        }
    }
    return { ...result, bodyStartUtf16: bodyStart, php, scripts };
}

function scriptConfig(script) {
    return { languageOptions: { ecmaVersion: 'latest', sourceType: script.sourceType }, rules, linterOptions: { noInlineConfig: true } };
}

function fixedScripts(source, scripts) {
    const edits = [];
    for (const script of scripts) {
        if (script.dynamic || script.markdown) continue;
        const text = source.slice(script.start, script.end);
        const result = linter.verifyAndFix(text, scriptConfig(script));
        if (result.fixed && !result.messages.some(message => message.fatal) && !result.output.includes('<?')) {
            edits.push({ start: script.start, end: script.end, newText: result.output });
        }
    }
    return edits;
}

function javascriptDiagnostics(document, scripts) {
    const source = document.getText();
    const diagnostics = [];
    for (const script of scripts) {
        if (script.dynamic || script.markdown) continue;
        const js = source.slice(script.start, script.end);
        const embedded = TextDocument.create('', 'javascript', 0, js);
        const offset = (line, column) => script.start + embedded.offsetAt({
            line: (line || 1) - 1, character: (column || 1) - 1,
        });
        for (const issue of linter.verify(js, scriptConfig(script))) {
            const start = offset(issue.line, issue.column);
            const width = source.codePointAt(start) > 0xffff ? 2 : 1;
            const end = issue.endLine === undefined ? Math.min(start + width, script.end) : offset(issue.endLine, issue.endColumn);
            diagnostics.push({
                source: 'ESLint (Unraid Page)', code: issue.ruleId || 'javascript-syntax',
                severity: issue.severity === 2 ? 1 : 2, message: issue.message,
                range: { start: document.positionAt(start), end: document.positionAt(end) },
            });
        }
    }
    return diagnostics;
}

const hasErrors = result => result.diagnostics.some(issue => issue.severity === 'error');

async function javascriptEdits(source, parsed, phpPath, signal) {
    if (hasErrors(parsed) || !source.isWellFormed()) return [];
    const edits = fixedScripts(source, parsed.scripts);
    return validateScriptEdits(source, parsed, edits, phpPath, signal);
}

async function validateScriptEdits(source, parsed, edits, phpPath, signal) {
    if (!edits.length) return [];
    const candidate = rebuild(source, edits);
    const next = await parsePage(candidate, phpPath, signal);
    const translate = index => index + edits.reduce((delta, edit) =>
        delta + (edit.end <= index ? edit.newText.length - (edit.end - edit.start) : 0), 0);
    if (hasErrors(next) || parsed.scripts.length !== next.scripts.length || parsed.php.length !== next.php.length) return [];
    const sameScripts = parsed.scripts.every((script, index) => {
        const updated = next.scripts[index];
        return translate(script.start) === updated.start && translate(script.end) === updated.end &&
            script.sourceType === updated.sourceType && script.dynamic === updated.dynamic && script.markdown === updated.markdown;
    });
    const samePhp = parsed.php.every((section, index) => {
        const updated = next.php[index];
        return translate(section.start) === updated.start && translate(section.end) === updated.end &&
            source.slice(section.start, section.end) === candidate.slice(updated.start, updated.end);
    });
    return sameScripts && samePhp ? edits : [];
}

async function javascriptFormatEdits(source, parsed, phpPath, { signal, tabSize = 2, insertSpaces = true } = {}) {
    if (hasErrors(parsed) || !source.isWellFormed()) return [];
    const edits = [];
    for (const script of parsed.scripts) {
        if (script.dynamic || script.markdown) continue;
        const text = source.slice(script.start, script.end);
        if (!text.trim() || linter.verify(text, scriptConfig(script)).some(issue => issue.fatal)) continue;
        const leading = text.match(/^\s*/)[0];
        const trailing = text.match(/\s*$/)[0];
        const indent = leading.slice(leading.lastIndexOf('\n') + 1);
        const endOfLine = text.includes('\r\n') ? 'crlf' : 'lf';
        const code = await format(text, {
            parser: 'babel', tabWidth: tabSize, useTabs: !insertSpaces, endOfLine,
            embeddedLanguageFormatting: 'off',
        });
        const newText = leading + code.trim().replace(/\r?\n/g, newline => newline + indent) + trailing;
        if (text !== newText && !newText.includes('<?') &&
            !linter.verify(newText, scriptConfig(script)).some(issue => issue.fatal)) {
            edits.push({ start: script.start, end: script.end, newText });
        }
    }
    return validateScriptEdits(source, parsed, edits, phpPath, signal);
}

async function rectorEdits(source, parsed, phpPath, rectorPath, signal, only, config = join(__dirname, 'rector.php')) {
    const args = ['process', '--no-progress-bar', '--no-diffs', '--config', config];
    if (only) args.push('--only', only);
    return phpToolEdits(source, parsed, phpPath, rectorPath, args, { signal });
}

async function phpFormatEdits(source, parsed, phpPath, formatterPath, signal) {
    return phpToolEdits(source, parsed, phpPath, formatterPath, [
        'fix', '--using-cache=no', '--show-progress=none', '--config', join(__dirname, 'php-cs-fixer.php'),
    ], { signal, formatOnly: true });
}

async function phpToolEdits(source, parsed, phpPath, toolPath, args, { signal, formatOnly }) {
    if (!isAbsolute(toolPath) || !parsed.php.length || hasErrors(parsed) || !source.isWellFormed()) return [];
    const root = await mkdtemp(join(tmpdir(), 'unraid-page-php-'));
    try {
        const file = join(root, 'page.php');
        const header = source.slice(0, parsed.bodyStartUtf16);
        if (!formatOnly) {
            await mkdir(join(root, 'cache'));
            await mkdir(join(root, 'container-cache'));
        }
        await writeFile(file, source.slice(parsed.bodyStartUtf16), 'utf8');
        await run(phpPath, [
            '-d', 'short_open_tag=1', toolPath, ...args, file,
        ], '', { signal, cwd: root, timeout: 20000 });
        const candidate = header + await readFile(file, 'utf8');
        if (candidate === source) return [];
        const next = await parsePage(candidate, phpPath, signal);
        if (hasErrors(next) || (formatOnly && parsed.phpTokenFingerprint !== next.phpTokenFingerprint)) return [];
        return phpEdits(source, parsed.php, candidate, next.php);
    } finally {
        await rm(root, { recursive: true, force: true });
    }
}

module.exports = { javascriptDiagnostics, javascriptEdits, javascriptFormatEdits, parsePage, phpFormatEdits, rectorEdits };

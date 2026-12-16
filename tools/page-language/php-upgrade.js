#!/usr/bin/env node

const { execFile, execFileSync } = require('node:child_process');
const { constants } = require('node:fs');
const { access, lstat, mkdir, mkdtemp, open, readFile, realpath, rm, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { dirname, join, resolve } = require('node:path');
const { parseArgs, promisify } = require('node:util');
const { parsePage } = require('./embedded');
const { applyChanges, main: planPages, preview, readPage } = require('./pages');
const { phpEdits, rebuild } = require('./sections');

const exec = promisify(execFile);
const config = join(__dirname, 'rector-php85.php');
const shebang = /^#!\s*(?:\S*\/)?(?:env\s+(?:-S\s+)?)?php\b/;
const pageHeader = 'Title="PHP upgrade preview"\n---\n';
const help = `Usage: npm run php:upgrade -- [--json] [--check | --write] [--php PATH] [--rector PATH]

Scan tracked PHP files, PHP shebang scripts, and .page/.page- templates with Rector's upgrade rules up to PHP 8.5.
A dry run prints a diff. --json prints counts and affected paths instead. --write applies accepted edits.
--check exits 1 if edits are proposed. Tool or validation errors exit 2.`;

async function standaloneFiles(repo) {
    const names = execFileSync('git', ['ls-files', '--deduplicate', '-z'], { cwd: repo, encoding: 'utf8' })
        .split('\0').filter(Boolean);
    const files = [];
    for (const name of names) {
        if (/\.page-?$/.test(name)) continue;
        const path = join(repo, name);
        const entry = await lstat(path);
        if (!entry.isFile() || await realpath(path) !== path) continue;
        if (name.endsWith('.php')) {
            files.push({ name, kind: 'php' });
            continue;
        }
        const handle = await open(path, 'r');
        try {
            const first = Buffer.alloc(256);
            const { bytesRead } = await handle.read(first, 0, first.length, 0);
            if (shebang.test(first.subarray(0, bytesRead).toString().split('\n')[0])) files.push({ name, kind: 'script' });
        } finally {
            await handle.close();
        }
    }
    return files;
}

async function planStandalone(repo, php, rector) {
    const inputs = await standaloneFiles(repo);
    const scratch = await mkdtemp(join(tmpdir(), 'unraid-php85-'));
    try {
        await mkdir(join(scratch, 'cache'));
        await mkdir(join(scratch, 'container-cache'));
        const staged = [];
        for (const { name, kind } of inputs) {
            const original = await readPage(repo, name);
            const target = join(scratch, 'source', kind === 'script' ? name + '.unraid-php85.php' : name);
            await mkdir(dirname(target), { recursive: true });
            await writeFile(target, original.source, { flag: 'wx' });
            staged.push({ original, target, kind });
        }

        if (staged.length) {
            try {
                await exec(php, [
                    '-d', 'short_open_tag=1', rector, 'process', '--no-progress-bar', '--no-diffs',
                    '--config', config, ...staged.map(file => file.target),
                ], { cwd: scratch, timeout: 360000, maxBuffer: 4 * 1024 * 1024 });
            } catch (error) {
                const details = error.stderr?.trim() || error.stdout?.trim();
                const reason = error.killed ? 'Rector exceeded the six-minute scan limit' : `Rector failed (${error.code})`;
                throw new Error(details ? `${reason}: ${details}` : reason, { cause: error });
            }
        }
        const changes = [];
        for (const { original, target, kind } of staged) {
            const updated = await readFile(target, 'utf8');
            if (updated === original.source) continue;
            // Use the same PHP range checks as the page editor, including for shebang scripts.
            const source = pageHeader + original.source;
            const transformed = pageHeader + updated;
            const [before, after] = await Promise.all([parsePage(source, php), parsePage(transformed, php)]);
            const error = [...before.diagnostics, ...after.diagnostics].find(issue => issue.severity === 'error');
            if (error) throw new Error(`${original.name}: ${error.message}`);
            const edits = phpEdits(source, before.php, transformed, after.php);
            if (!edits.length) throw new Error(`${original.name}: Rector changed text outside a PHP range`);
            changes.push({ ...original, kind, candidate: rebuild(source, edits).slice(pageHeader.length) });
        }

        return { php: inputs.filter(file => file.kind === 'php').length, scripts: inputs.filter(file => file.kind === 'script').length, changes };
    } finally {
        await rm(scratch, { recursive: true, force: true });
    }
}

async function main(argv, repo = resolve(__dirname, '../..'), output = process.stdout) {
    const { values } = parseArgs({
        args: argv,
        options: {
            help: { type: 'boolean', short: 'h' }, check: { type: 'boolean' }, json: { type: 'boolean' },
            write: { type: 'boolean' }, php: { type: 'string', default: 'php' }, rector: { type: 'string' },
        },
    });
    if (values.help) {
        output.write(help + '\n');
        return 0;
    }
    if (values.check && values.write) throw new Error('Choose either --check or --write');
    repo = await realpath(repo);
    const rector = resolve(repo, values.rector || 'tools/page-language/.local-rector/vendor/bin/rector');
    await access(rector, constants.R_OK).catch(() => {
        throw new Error(`Rector unavailable at ${rector}. See tools/page-language/README.md for setup.`);
    });
    const tasks = await Promise.allSettled([
        planPages(['--language', 'php', '--php', values.php, '--rector', rector, '--rector-config', config], repo, null),
        planStandalone(repo, values.php, rector),
    ]);
    const errors = tasks.filter(task => task.status === 'rejected').map(task => task.reason.message);
    if (errors.length) throw new Error(errors.join('\n'));
    const [pages, standalone] = tasks.map(task => task.value);
    const changes = [...pages.changes.map(change => ({ ...change, kind: 'page' })), ...standalone.changes]
        .sort((a, b) => a.name.localeCompare(b.name));
    if (!values.json && changes.length) await preview(changes, output);
    if (values.write) await applyChanges(changes);

    const scanned = { pages: pages.scanned, php: standalone.php, scripts: standalone.scripts };
    if (values.json) {
        output.write(JSON.stringify({
            from: '8.4', to: '8.5', scanned, written: Boolean(values.write),
            changes: changes.map(({ name, kind }) => ({ path: name, kind })),
        }, null, 2) + '\n');
    } else {
        output.write(`${values.write ? 'Updated' : 'Would update'} ${changes.length} files after scanning ${scanned.pages} pages, ${scanned.php} PHP files, and ${scanned.scripts} PHP scripts.\n`);
    }
    return values.check && changes.length ? 1 : 0;
}

if (require.main === module) {
    main(process.argv.slice(2)).then(status => { process.exitCode = status; }).catch(error => {
        console.error(error.message);
        process.exitCode = 2;
    });
}

module.exports = { main };

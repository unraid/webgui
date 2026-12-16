#!/usr/bin/env node

const { execFileSync, spawnSync } = require('node:child_process');
const { constants } = require('node:fs');
const { access, chmod, mkdir, mkdtemp, readFile, realpath, rename, rm, stat, writeFile } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { dirname, isAbsolute, join, relative, resolve, sep } = require('node:path');
const { parseArgs } = require('node:util');
const { javascriptEdits, javascriptFormatEdits, parsePage, phpFormatEdits, rectorEdits } = require('./embedded');
const { rebuild } = require('./sections');

const help = `Usage: npm run pages -- [--format] [--language php|javascript|all] [--rule RectorRule] [--write] [page ...]

With no paths, scan all tracked .page and .page- files. Paths are relative to the repo root.
By default, preview lint fixes and Rector refactors as a unified diff. Use --format to preview
formatting instead. --rule selects a rule registered in rector.php and defaults to PHP only.
Use --write to apply the displayed changes. Use --php, --rector, --rector-config or --php-formatter to select tools and configuration.`;

async function readPage(repo, name) {
    const path = join(repo, name);
    if (await realpath(path) !== path) throw new Error(`Refusing to edit a symlink: ${name}`);
    const original = await readFile(path);
    const source = original.toString('utf8');
    if (!Buffer.from(source).equals(original)) throw new Error(`Invalid UTF-8: ${name}`);
    return { name, path, source, original };
}

async function preview(changes, output) {
    const root = await mkdtemp(join(tmpdir(), 'unraid-page-diff-'));
    try {
        for (const { name, source, candidate } of changes) {
            const oldFile = join(root, 'a', name);
            const newFile = join(root, 'b', name);
            await mkdir(dirname(oldFile), { recursive: true });
            await mkdir(dirname(newFile), { recursive: true });
            await writeFile(oldFile, source);
            await writeFile(newFile, candidate);
        }
        const diff = spawnSync('git', ['diff', '--no-index', '--no-ext-diff', '--no-textconv', '--no-color', '--no-prefix', '--', 'a', 'b'], {
            cwd: root, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024,
        });
        if (diff.status !== 1) throw diff.error || new Error(diff.stderr || 'Unable to show the page diff');
        output.write(diff.stdout);
    } finally {
        await rm(root, { recursive: true, force: true });
    }
}

async function assertUnchanged({ path, name, original }) {
    if (await realpath(path) !== path || !(await readFile(path)).equals(original)) {
        throw new Error(`Page changed since it was analyzed: ${name}`);
    }
}

async function apply(change) {
    const root = await mkdtemp(join(dirname(change.path), '.unraid-page-'));
    try {
        const replacement = join(root, 'page');
        await writeFile(replacement, change.candidate);
        await chmod(replacement, (await stat(change.path)).mode & 0o777);
        await assertUnchanged(change);
        await rename(replacement, change.path);
    } finally {
        await rm(root, { recursive: true, force: true });
    }
}

async function main(argv, repo = resolve(__dirname, '../..'), output = process.stdout) {
    const { values, positionals } = parseArgs({
        args: argv, allowPositionals: true,
        options: {
            help: { type: 'boolean', short: 'h' }, format: { type: 'boolean' }, write: { type: 'boolean' },
            language: { type: 'string' }, rule: { type: 'string' }, php: { type: 'string', default: 'php' },
            rector: { type: 'string' }, 'rector-config': { type: 'string' }, 'php-formatter': { type: 'string' },
        },
    });
    if (values.help) {
        output.write(help + '\n');
        return;
    }

    const language = values.language ?? (values.rule ? 'php' : 'all');
    if (!['php', 'javascript', 'all'].includes(language)) throw new Error('Expected --language php, javascript or all');
    if ((values.rule || values['rector-config']) && (values.format || language === 'javascript')) {
        throw new Error('--rule and --rector-config are for Rector fixes');
    }
    const config = values['rector-config'] && resolve(repo, values['rector-config']);
    const usePhp = language !== 'javascript';
    const useJs = language !== 'php';
    const phpTool = resolve(repo, values.format
        ? (values['php-formatter'] || 'tools/page-language/.local-formatter/vendor/bin/php-cs-fixer')
        : (values.rector || 'tools/page-language/.local-rector/vendor/bin/rector'));
    if (usePhp) {
        await access(phpTool, constants.R_OK).catch(() => {
            throw new Error(`PHP tool unavailable at ${phpTool}. See tools/page-language/README.md for setup.`);
        });
    }
    repo = await realpath(repo);
    const files = execFileSync('git', ['ls-files', '--deduplicate', '-z', '--', '*.page', '*.page-'], { cwd: repo })
        .toString('utf8').split('\0').filter(Boolean);
    const names = positionals.length ? [...new Set(positionals.map(name => relative(repo, resolve(repo, name)).split(sep).join('/')))] : files;
    const tracked = new Set(files);
    for (const name of names) {
        if (isAbsolute(name) || !tracked.has(name)) throw new Error(`Expected a tracked .page or .page- path: ${name}`);
    }

    const changes = [];
    let next = 0;
    const workers = await Promise.allSettled(Array.from({ length: Math.min(4, names.length) }, async () => {
        while (next < names.length) {
            const name = names[next++];
            try {
                const page = await readPage(repo, name);
                const parsed = await parsePage(page.source, values.php);
                const error = parsed.diagnostics.find(issue => issue.severity === 'error');
                if (error) throw new Error(error.message);
                const edits = [];
                if (usePhp) edits.push(...await (values.format
                    ? phpFormatEdits(page.source, parsed, values.php, phpTool)
                    : rectorEdits(page.source, parsed, values.php, phpTool, undefined, values.rule, config)));
                if (useJs) edits.push(...await (values.format
                    ? javascriptFormatEdits(page.source, parsed, values.php)
                    : javascriptEdits(page.source, parsed, values.php)));
                if (!edits.length) continue;
                const candidate = rebuild(page.source, edits.sort((a, b) => a.start - b.start));
                const updated = await parsePage(candidate, values.php);
                if (updated.diagnostics.some(issue => issue.severity === 'error')) throw new Error('Rebuilt page did not parse');
                changes.push({ ...page, candidate });
            } catch (error) {
                throw new Error(`${name}: ${error.message}`, { cause: error });
            }
        }
    }));
    const errors = workers.filter(result => result.status === 'rejected').map(result => result.reason.message);
    if (errors.length) throw new Error(errors.join('\n'));

    changes.sort((a, b) => a.name.localeCompare(b.name));
    if (changes.length && output) await preview(changes, output);
    if (values.write) await applyChanges(changes);
    output?.write(`${values.write ? 'Updated' : 'Would update'} ${changes.length} of ${names.length} page files.\n`);
    return { scanned: names.length, changes };
}

async function applyChanges(changes) {
    for (const change of changes) await assertUnchanged(change);
    for (const change of changes) await apply(change);
}

if (require.main === module) {
    main(process.argv.slice(2)).catch(error => {
        console.error(error.message);
        process.exitCode = 1;
    });
}

module.exports = { applyChanges, main, preview, readPage };

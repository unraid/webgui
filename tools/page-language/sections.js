const { parseFragment } = require('parse5');

const htmlNamespace = 'http://www.w3.org/1999/xhtml';
const javascriptTypes = /^(?:text\/(?:javascript(?:1\.[0-5])?|ecmascript|jscript|livescript|x-(?:javascript|ecmascript))|application\/(?:javascript|ecmascript|x-(?:javascript|ecmascript)))$/;

function phpOffsets(source, sections) {
    const bytes = Buffer.from(source);
    let byteOffset = 0;
    let utf16Offset = 0;
    const convert = next => {
        utf16Offset += bytes.subarray(byteOffset, next).toString().length;
        byteOffset = next;
        return utf16Offset;
    };
    return sections.map(({ start, codeStart, codeEnd, end, open, close }) => ({
        start: convert(start),
        codeStart: convert(codeStart),
        codeEnd: convert(codeEnd),
        end: convert(end),
        open,
        close,
    }));
}

function rebuild(source, edits) {
    let result = '';
    let previous = 0;
    for (const { start, end, newText } of edits) {
        if (!Number.isInteger(start) || !Number.isInteger(end) || start < previous || end < start || end > source.length) {
            throw new RangeError('Page edits must be ordered, non-overlapping, and inside the document');
        }
        result += source.slice(previous, start) + newText;
        previous = end;
    }
    return result + source.slice(previous);
}

function findScripts(source, bodyStart, php) {
    if (bodyStart === null) return [];
    // Keep UTF-16 offsets and line endings so HTML positions still map to the page.
    const projection = rebuild(source, php.map(({ start, end }) => ({
        start, end, newText: source.slice(start, end).replace(/[^\r\n]/g, ' '),
    }))).slice(bodyStart);
    const scripts = [];
    const queue = [parseFragment(projection, { sourceCodeLocationInfo: true })];
    while (queue.length) {
        const node = queue.pop();
        for (const child of node.childNodes || []) queue.push(child);
        if (node.content) queue.push(node.content);
        if (node.tagName !== 'script' || node.namespaceURI !== htmlNamespace) continue;
        const location = node.sourceCodeLocation;
        if (!location?.startTag || !location.endTag) continue;
        const tagStart = bodyStart + location.startTag.startOffset;
        const start = bodyStart + location.startTag.endOffset;
        const end = bodyStart + location.endTag.startOffset;
        const tagEnd = bodyStart + location.endTag.endOffset;
        const intersectsPhp = php.some(section => section.start < tagEnd && section.end > tagStart);
        const attributes = new Map(node.attrs.map(({ name, value }) => [name, value]));
        const type = (attributes.get('type') || '').trim().toLowerCase();
        const language = (attributes.get('language') || '').trim().toLowerCase();
        if (attributes.has('src') || (!attributes.has('type') && language &&
            !javascriptTypes.test('text/' + language))) continue;
        if (type && type !== 'module' && !javascriptTypes.test(type)) continue;
        scripts.push({ start, end, sourceType: type === 'module' ? 'module' : 'script', dynamic: intersectsPhp });
    }
    return scripts.sort((a, b) => a.start - b.start);
}

function phpEdits(original, before, transformed, after) {
    if (before.length !== after.length) return [];
    const edits = [];
    let previousBefore = 0;
    let previousAfter = 0;
    for (let index = 0; index < before.length; index++) {
        const old = before[index];
        const current = after[index];
        if (old.open !== current.open || old.close !== current.close ||
            original.slice(previousBefore, old.start) !== transformed.slice(previousAfter, current.start)) return [];
        const newText = transformed.slice(current.codeStart, current.codeEnd);
        if (original.slice(old.codeStart, old.codeEnd) !== newText) {
            edits.push({ start: old.codeStart, end: old.codeEnd, newText });
        }
        previousBefore = old.end;
        previousAfter = current.end;
    }
    return rebuild(original, edits) === transformed ? edits : [];
}

module.exports = { findScripts, phpEdits, phpOffsets, rebuild };

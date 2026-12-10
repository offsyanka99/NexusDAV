// View of a Word document or a spreadsheet in Files (PR 93). The bytes come
// from the preview route and are rendered here, off the page: docx-preview
// builds a document in a document without a browsing context, so nothing in
// it loads, and SheetJS's cell values become table text. Each result is a
// page for <iframe sandbox="" srcdoc> under its own CSP, so nothing in a file
// can run, reach the portal or load from elsewhere. Macros are never read.

const POLICY = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:";
const SHEET_STYLE = 'body{font:13px system-ui,sans-serif;margin:12px;color:#111;background:#fff}table{border-collapse:collapse}td{border:1px solid #ccc;padding:2px 6px;white-space:pre-wrap;vertical-align:top}';

// Vite drops an entry's exports, so the Files page finds render() here.
window.nexusdavOffice = { render };

// One page for a document, one per visible sheet: [{ name, html, truncated }].
async function render(url, kind, limits) {
    const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });

    if (! response.ok) {
        throw new Error(`The preview answered ${response.status}.`);
    }

    const bytes = await response.arrayBuffer();

    return kind === 'document' ? [await documentPage(bytes)] : sheetPages(await import('xlsx'), bytes, limits);
}

function page(head, body) {
    return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${POLICY}">${head}</head><body>${body}</body></html>`;
}

async function documentPage(bytes) {
    const { renderAsync } = await import('docx-preview');
    const owner = document.implementation.createHTMLDocument('');
    const body = owner.createElement('div');
    const styles = owner.createElement('div');

    await renderAsync(bytes, body, styles, {
        h: (elem) => build(owner, elem),
        inWrapper: true,
        breakPages: true,
        // A blob: URL does not load in the frame's opaque origin.
        useBase64URL: true,
        // An altChunk is HTML that docx-preview would put in an iframe here.
        renderAltChunks: false,
        renderComments: false,
        renderChanges: false,
        experimental: false,
    });

    inert(styles);
    inert(body);

    return { name: '', html: page(styles.innerHTML, body.innerHTML), truncated: false };
}

function sheetPages({ read, utils }, bytes, limits) {
    const book = read(bytes, {
        type: 'array',
        dense: true,
        cellHTML: false,
        cellFormula: false,
        cellStyles: false,
        bookVBA: false,
        sheetRows: limits.rows,
    });
    const visible = book.SheetNames.filter((name, index) => ! book.Workbook?.Sheets?.[index]?.Hidden);

    return (visible.length > 0 ? visible : book.SheetNames).map((name) => {
        const sheet = book.Sheets[name];
        const full = utils.decode_range(sheet['!fullref'] ?? sheet['!ref'] ?? 'A1');

        return {
            name,
            html: page(`<style>${SHEET_STYLE}</style>`, table(sheet, limits).outerHTML),
            truncated: full.e.r >= limits.rows || full.e.c >= limits.columns,
        };
    });
}

function table(sheet, limits) {
    const owner = document.implementation.createHTMLDocument('');
    const element = owner.createElement('table');
    const rows = sheet['!data'] ?? [];
    const covered = new Set();
    const spans = new Map();

    for (const merge of sheet['!merges'] ?? []) {
        spans.set(`${merge.s.r}:${merge.s.c}`, merge);

        for (let r = merge.s.r; r <= merge.e.r; r++) {
            for (let c = merge.s.c; c <= merge.e.c; c++) {
                if (r !== merge.s.r || c !== merge.s.c) {
                    covered.add(`${r}:${c}`);
                }
            }
        }
    }

    const height = Math.min(rows.length, limits.rows);
    const width = Math.min(limits.columns, rows.slice(0, height).reduce((max, row) => Math.max(max, row?.length ?? 0), 0));

    for (let r = 0; r < height; r++) {
        const tr = element.insertRow();

        for (let c = 0; c < width; c++) {
            if (covered.has(`${r}:${c}`)) {
                continue;
            }

            const td = tr.insertCell();
            const cell = rows[r]?.[c];
            const merge = spans.get(`${r}:${c}`);
            td.textContent = cell?.w ?? (cell?.v == null ? '' : String(cell.v));

            if (merge) {
                td.rowSpan = Math.min(merge.e.r, height - 1) - merge.s.r + 1;
                td.colSpan = Math.min(merge.e.c, width - 1) - merge.s.c + 1;
            }
        }
    }

    return element;
}

// docx-preview's own h(), with the given document in place of window.document.
function build(owner, elem) {
    if (typeof elem === 'string') {
        return owner.createTextNode(elem);
    }

    if (elem instanceof Node) {
        return elem;
    }

    const { ns, tagName, className, style, children, ...props } = elem;

    if (tagName === '#fragment') {
        const fragment = owner.createDocumentFragment();
        children?.forEach((child) => fragment.appendChild(build(owner, child)));

        return fragment;
    }

    if (tagName === '#comment') {
        return owner.createComment(children ? children[0] : '');
    }

    const result = ns ? owner.createElementNS(ns, tagName) : owner.createElement(tagName);

    if (className) {
        result.setAttribute('class', className);
    }

    if (typeof style === 'string') {
        result.setAttribute('style', style);
    } else if (style) {
        Object.assign(result.style, style);
    }

    for (const [key, value] of Object.entries(props)) {
        if (value !== undefined) {
            result[key] = value;
        }
    }

    children?.forEach((child) => result.appendChild(build(owner, child)));

    return result;
}

// No element that runs, embeds or navigates, and images only from the file
// itself. The CSP covers the rest, but Firefox still loads srcset under it.
function inert(root) {
    root.querySelectorAll('script, iframe, frame, object, embed, link, meta, base, form, input, button, textarea, select').forEach((node) => node.remove());

    for (const node of root.querySelectorAll('*')) {
        for (const attribute of [...node.attributes]) {
            const name = attribute.name.toLowerCase();
            const value = attribute.value.trim().toLowerCase();

            if (name.startsWith('on') || name === 'href' || name === 'xlink:href' || name === 'srcset' || name === 'action' || name === 'formaction'
                || (name === 'src' && ! value.startsWith('data:image/'))) {
                node.removeAttribute(attribute.name);
            }
        }
    }
}

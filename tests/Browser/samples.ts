import {crc32} from 'node:zlib';

import {utils, write} from 'xlsx';

// Sample office files for the View smoke (PR 93). Everything outside the
// file points at REMOTE, a host that never resolves, so any request the
// viewer makes for it shows up in the page's request log.
export const REMOTE = 'http://remote.invalid';

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', 'base64');

// A Word document with an image of its own, a remote image, a link and an
// altChunk of HTML with a script; only the text and the own image may show.
export const documentFile = (): Buffer => {
    const namespaces = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';
    const picture = (blip: string, id: number): string => `<w:p><w:r><w:drawing><wp:inline><wp:extent cx="952500" cy="952500"/><wp:docPr id="${id}" name="Picture ${id}"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="${id}" name="Picture ${id}"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip ${blip}/></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="952500" cy="952500"/></a:xfrm><a:prstGeom prst="rect"/></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>`;
    const relationship = (id: string, type: string, target: string, external = false): string => `<Relationship Id="${id}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/${type}" Target="${target}"${external ? ' TargetMode="External"' : ''}/>`;

    return zip({
        '[Content_Types].xml': '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Default Extension="html" ContentType="text/html"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
        '_rels/.rels': `<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${relationship('rId1', 'officeDocument', 'word/document.xml')}</Relationships>`,
        'word/_rels/document.xml.rels': '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            + relationship('rIdImage', 'image', 'media/picture.png')
            + relationship('rIdRemote', 'image', `${REMOTE}/image.png`, true)
            + relationship('rIdLink', 'hyperlink', `${REMOTE}/link`, true)
            + relationship('rIdChunk', 'aFChunk', 'chunk.html')
            + '</Relationships>',
        'word/document.xml': `<?xml version="1.0" encoding="UTF-8"?><w:document ${namespaces}><w:body>`
            + '<w:p><w:r><w:t>Quarterly report for the smoke</w:t></w:r></w:p>'
            + '<w:p><w:r><w:t>&lt;script&gt;window.top.smokeRan = 1&lt;/script&gt;</w:t></w:r></w:p>'
            + picture('r:embed="rIdImage"', 1)
            + picture('r:link="rIdRemote"', 2)
            + '<w:p><w:hyperlink r:id="rIdLink"><w:r><w:t>A remote link</w:t></w:r></w:hyperlink></w:p>'
            + '<w:altChunk r:id="rIdChunk"/>'
            + '</w:body></w:document>',
        'word/media/picture.png': PNG,
        'word/chunk.html': `<html><body><p>Chunk text</p><img src="${REMOTE}/chunk.png"><script>window.top.smokeRan = 1</script></body></html>`,
    });
};

// A workbook with two sheets, the second longer than View shows.
export const workbookFile = (): Buffer => {
    const book = utils.book_new();
    utils.book_append_sheet(book, utils.aoa_to_sheet([['Region', 'Sales'], ['North', 1200], ['South', 800], ['<img src=x onerror=alert(1)>', 0]]), 'Summary');
    utils.book_append_sheet(book, utils.aoa_to_sheet([['n'], ...Array.from({length: 1500}, (_, index) => [index + 1])]), 'Long');

    return write(book, {type: 'buffer', bookType: 'xlsx'});
};

// A stored (uncompressed) zip.
const zip = (entries: Record<string, string | Buffer>): Buffer => {
    const local: Buffer[] = [];
    const central: Buffer[] = [];
    let offset = 0;

    for (const [name, content] of Object.entries(entries)) {
        const data = Buffer.isBuffer(content) ? content : Buffer.from(content);
        const path = Buffer.from(name);
        const header = Buffer.alloc(30);
        header.writeUInt32LE(0x04034b50, 0);
        header.writeUInt16LE(20, 4);
        header.writeUInt32LE(crc32(data), 14);
        header.writeUInt32LE(data.length, 18);
        header.writeUInt32LE(data.length, 22);
        header.writeUInt16LE(path.length, 26);

        const record = Buffer.alloc(46);
        record.writeUInt32LE(0x02014b50, 0);
        record.writeUInt16LE(20, 4);
        record.writeUInt16LE(20, 6);
        header.copy(record, 10, 8, 30);
        record.writeUInt32LE(offset, 42);

        local.push(header, path, data);
        central.push(record, path);
        offset += header.length + path.length + data.length;
    }

    const directory = Buffer.concat(central);
    const end = Buffer.alloc(22);
    end.writeUInt32LE(0x06054b50, 0);
    end.writeUInt16LE(Object.keys(entries).length, 8);
    end.writeUInt16LE(Object.keys(entries).length, 10);
    end.writeUInt32LE(directory.length, 12);
    end.writeUInt32LE(offset, 16);

    return Buffer.concat([...local, directory, end]);
};

// View of a PDF in Files (PR 104). The bytes come from the preview route and
// PDF.js draws each page on a canvas when it scrolls into view. There is no
// text or annotation layer, so no link or script in the PDF can run or open.
import { getDocument, GlobalWorkerOptions } from 'pdfjs-dist';
import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';

GlobalWorkerOptions.workerSrc = workerUrl;

// Vite drops an entry's exports, so the Files page finds show() here.
window.nexusdavPdf = { show };

async function show(url, container) {
    const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });

    if (! response.ok) {
        throw new Error(`The preview answered ${response.status}.`);
    }

    const pdf = await getDocument({ data: new Uint8Array(await response.arrayBuffer()), enableXfa: false }).promise;
    const first = (await pdf.getPage(1)).getViewport({ scale: 1 });
    const observer = new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (entry.isIntersecting) {
                observer.unobserve(entry.target);
                draw(pdf, entry.target).catch(() => entry.target.classList.add('nexusdav-pdf-failed'));
            }
        }
    }, { root: container, rootMargin: '600px 0px' });

    for (let number = 1; number <= pdf.numPages; number++) {
        const canvas = document.createElement('canvas');
        canvas.dataset.page = String(number);
        canvas.style.aspectRatio = `${first.width} / ${first.height}`;
        container.append(canvas);
        observer.observe(canvas);
    }

    return {
        destroy() {
            observer.disconnect();
            pdf.destroy();
        },
    };
}

async function draw(pdf, canvas) {
    const page = await pdf.getPage(Number(canvas.dataset.page));
    const size = page.getViewport({ scale: 1 });
    const viewport = page.getViewport({ scale: (canvas.clientWidth * (window.devicePixelRatio || 1)) / size.width });

    canvas.style.aspectRatio = `${size.width} / ${size.height}`;
    canvas.width = Math.floor(viewport.width);
    canvas.height = Math.floor(viewport.height);

    await page.render({ canvas, viewport }).promise;
}

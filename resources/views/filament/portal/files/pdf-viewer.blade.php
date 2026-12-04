{{-- View of a PDF (PR 104): PDF.js, loaded only when a PDF is opened, draws the pages on canvases. Included once by the Files page. --}}
<script>
    window.nexusdavPdfViewer = (url, module) => ({
        state: 'loading',
        viewer: null,
        closed: false,

        async init() {
            try {
                await import(module);
                const viewer = await window.nexusdavPdf.show(url, this.$refs.pages);

                if (this.closed) {
                    viewer.destroy();

                    return;
                }

                this.viewer = viewer;
                this.state = 'ready';
            } catch {
                this.state = 'failed';
            }
        },

        destroy() {
            this.closed = true;
            this.viewer?.destroy();
        },
    });
</script>

{{-- View of a Word document or a spreadsheet (PR 93): resources/js/portal/office.js, loaded only when one is opened, renders it as pages for the sandboxed frame, one per sheet. Included once by the Files page. --}}
<script>
    window.nexusdavOfficeViewer = (url, kind, module, limits) => ({
        state: 'loading',
        pages: [],
        current: 0,

        async init() {
            try {
                await import(module);
                const pages = await window.nexusdavOffice.render(url, kind, limits);

                if (pages.length === 0) {
                    throw new Error('Nothing to show.');
                }

                this.pages = pages;
                this.show(0);
                this.state = 'ready';
            } catch {
                this.state = 'failed';
            }
        },

        show(index) {
            this.current = index;
            this.$refs.frame.srcdoc = this.pages[index].html;
        },
    });
</script>

{{-- Drag a file or folder onto the folder tree to move it (PR 81). Included once by the Files page. --}}
<script>
    window.nexusdavFileDrag = () => ({
        drag: null,
        over: null,
        swallow: false,

        pointerDown(event) {
            const cell = event.target.closest('[data-file-path]');

            if (event.button !== 0 || ! cell || ! this.$el.contains(cell)) {
                return;
            }

            this.drag = { path: cell.dataset.filePath, x: event.clientX, y: event.clientY, started: false };

            const move = (moved) => this.pointerMove(moved);
            const up = (ended) => {
                window.removeEventListener('pointermove', move);
                window.removeEventListener('pointerup', up);
                window.removeEventListener('pointercancel', up);
                this.pointerUp(ended);
            };

            window.addEventListener('pointermove', move);
            window.addEventListener('pointerup', up);
            window.addEventListener('pointercancel', up);
        },

        pointerMove(event) {
            const drag = this.drag;

            if (! drag || (! drag.started && Math.hypot(event.clientX - drag.x, event.clientY - drag.y) < 4)) {
                return;
            }

            drag.started = true;
            const target = document.elementFromPoint(event.clientX, event.clientY);
            const folder = target ? target.closest('[data-drop-folder]') : null;
            this.over = folder ? folder.dataset.dropFolder : null;
        },

        pointerUp(event) {
            const drag = this.drag;
            const folder = this.over;
            this.drag = null;
            this.over = null;

            if (! drag || ! drag.started) {
                return;
            }

            // The click that ends a drag must not open the row.
            this.swallow = true;
            setTimeout(() => this.swallow = false, 0);

            if (event.type === 'pointercancel' || folder === null || folder === undefined) {
                return;
            }

            const parent = drag.path.includes('/') ? drag.path.slice(0, drag.path.lastIndexOf('/')) : '';

            if (folder !== parent) {
                this.$wire.dropEntry(drag.path, folder);
            }
        },

        click(event) {
            if (this.swallow) {
                event.preventDefault();
                event.stopPropagation();
                this.swallow = false;
            }
        },
    });
</script>

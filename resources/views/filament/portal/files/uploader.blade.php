{{--
    The Files page's uploader (PR 61): each file is started, sent in chunks in
    order to FileUploadController, and placed by the server when the last chunk
    arrives. A failed chunk is retried from what the server holds; Cancel
    removes the upload on the server. An open upload is remembered in this
    browser (PR 82), without its bytes, so choosing the same file again after
    a reload goes on from the bytes the server kept. A folder upload (PR 103)
    sends each file with its folder in the chosen folder; the server makes
    the folders. Files and folders dropped on the page are uploaded the same way.
    The Shared with me page uses it for a folder shared read and write
    (config.scope keeps its remembered uploads apart).
    Defined before Alpine starts.
--}}
<script>
    window.nexusdavFileUploads = (config) => ({
        items: [],
        busy: false,
        counter: 0,
        notice: null,
        dropping: false,
        depth: 0,
        internal: false,

        init() {
            const records = this.remembered();
            const kept = records.filter((record) => record && record.user === config.user && record.id);

            if (kept.length !== records.length) {
                this.remember(kept);
            }

            window.addEventListener('beforeunload', (event) => {
                if (this.busy) {
                    event.preventDefault();
                }
            });
        },

        remembered() {
            try {
                const parsed = JSON.parse(localStorage.getItem('nexusdav.portal.uploads') || '[]');

                return Array.isArray(parsed) ? parsed : [];
            } catch (error) {
                return [];
            }
        },

        remember(records) {
            const newest = records
                .filter((record) => record && record.id)
                .sort((left, right) => (right.at ?? 0) - (left.at ?? 0))
                .slice(0, 20);

            try {
                localStorage.setItem('nexusdav.portal.uploads', JSON.stringify(newest));
            } catch (error) {
                // The upload still runs when the browser refuses storage.
            }
        },

        store(item, folder) {
            const records = this.remembered().filter((record) => record.id !== item.id);

            records.push({
                user: config.user,
                scope: config.scope || '',
                id: item.id,
                folder: folder ?? '',
                path: item.path || '',
                name: item.file.name,
                size: item.size,
                modified: item.file.lastModified,
                at: Date.now(),
            });
            this.remember(records);
        },

        forget(id) {
            if (! id) {
                return;
            }

            this.remember(this.remembered().filter((record) => record.id !== id));
        },

        add(files) {
            this.notice = null;

            for (const file of Array.from(files)) {
                this.queue(file, '');
            }

            this.$refs.input.value = '';
            this.run();
        },

        addFolder(files) {
            const chosen = Array.from(files);
            this.$refs.folderInput.value = '';
            this.notice = null;

            if (chosen.length > config.folderLimit) {
                this.notice = config.text.tooMany;

                return;
            }

            for (const file of chosen) {
                const relative = file.webkitRelativePath || file.name;
                const slash = relative.lastIndexOf('/');
                this.queue(file, slash === -1 ? '' : relative.slice(0, slash));
            }

            this.run();
        },

        carriesFiles(event) {
            return ! this.internal && Array.from(event.dataTransfer?.types ?? []).includes('Files');
        },

        dragEnter(event) {
            if (this.carriesFiles(event)) {
                this.depth++;
                this.dropping = true;
            }
        },

        dragOver(event) {
            if (this.carriesFiles(event)) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'copy';
            }
        },

        dragLeave(event) {
            if (this.carriesFiles(event) && --this.depth <= 0) {
                this.depth = 0;
                this.dropping = false;
            }
        },

        async drop(event) {
            this.depth = 0;
            this.dropping = false;

            if (! this.carriesFiles(event)) {
                return;
            }

            event.preventDefault();
            this.notice = null;

            // The entries can only be taken while the drop event runs.
            const files = Array.from(event.dataTransfer.files);
            const entries = Array.from(event.dataTransfer.items ?? []).filter((item) => item.kind === 'file').map((item) => item.webkitGetAsEntry?.() ?? null);

            if (entries.length === 0 || entries.includes(null)) {
                this.add(files);

                return;
            }

            const found = [];

            try {
                for (const entry of entries) {
                    if (! await this.collect(entry, '', found)) {
                        break;
                    }
                }
            } catch (error) {
                this.notice = config.text.unreadable;

                return;
            }

            if (entries.some((entry) => entry.isDirectory) && found.length > config.folderLimit) {
                this.notice = config.text.tooMany;

                return;
            }

            for (const { file, path } of found) {
                this.queue(file, path);
            }

            this.run();
        },

        async collect(entry, path, found) {
            if (entry.isFile) {
                found.push({ file: await new Promise((resolve, reject) => entry.file(resolve, reject)), path });

                return true;
            }

            const inside = path === '' ? entry.name : path + '/' + entry.name;
            const reader = entry.createReader();
            let batch;

            // readEntries answers in batches until an empty one.
            do {
                batch = await new Promise((resolve, reject) => reader.readEntries(resolve, reject));

                for (const child of batch) {
                    if (found.length > config.folderLimit || ! await this.collect(child, inside, found)) {
                        return false;
                    }
                }
            } while (batch.length > 0);

            return true;
        },

        queue(file, path) {
            const name = path === '' ? file.name : path + '/' + file.name;

            if (file.size > config.limit) {
                this.items.push({ key: ++this.counter, file, name, size: file.size, sent: 0, state: 'failed', message: config.text.tooLarge, retry: false });

                return;
            }

            const item = { key: ++this.counter, file, name, path, size: file.size, sent: 0, state: 'queued', message: null, id: null, chunk: config.chunk, replace: false, retry: false, controller: null };
            const folder = this.$wire.folder ?? '';
            const match = this.remembered()
                .filter((record) => record.user === config.user && (record.scope || '') === (config.scope || '') && record.folder === folder && (record.path || '') === (path || '') && record.name === file.name && record.size === file.size && record.modified === file.lastModified)
                .sort((left, right) => (right.at ?? 0) - (left.at ?? 0))[0];

            if (match) {
                item.id = match.id;
            }

            this.items.push(item);
        },

        async run() {
            if (this.busy) {
                return;
            }

            this.busy = true;
            let uploaded = 0;
            let failed = 0;
            let item;

            while ((item = this.items.find((candidate) => candidate.state === 'queued'))) {
                await this.upload(item);

                if (item.state === 'done') {
                    uploaded++;
                } else if (item.state === 'failed') {
                    failed++;
                }
            }

            this.busy = false;
            this.$wire.uploadsFinished(uploaded, failed);
        },

        async upload(item) {
            item.state = 'uploading';
            item.message = null;
            item.controller = new AbortController();

            try {
                if (item.id !== null) {
                    const status = await this.send('GET', this.url(config.upload, item), null, null, item);

                    if (status.status === 404) {
                        this.forget(item.id);
                        item.id = null;
                    } else if (! status.ok) {
                        return this.fail(item, status, false);
                    } else {
                        item.sent = status.data.received;
                        item.chunk = item.chunk || config.chunk;
                    }
                }

                if (item.id === null) {
                    const folder = this.$wire.folder ?? '';
                    const started = await this.send('POST', config.start, JSON.stringify({ folder, path: item.path, name: item.file.name, size: item.size, replace: item.replace }), 'application/json', item);

                    if (started.status === 409 && started.data.code === 'exists') {
                        item.state = 'exists';
                        item.message = started.data.message;

                        return;
                    }

                    if (! started.ok) {
                        return this.fail(item, started, false);
                    }

                    item.id = started.data.id;
                    item.chunk = started.data.chunk;
                    item.sent = 0;
                    this.store(item, folder);
                }

                do {
                    if (item.state === 'cancelled' || item.state === 'skipped') {
                        return;
                    }

                    const end = Math.min(item.sent + item.chunk, item.size);
                    const replace = item.replace ? '&replace=1' : '';
                    const answer = await this.send('PUT', this.url(config.upload, item) + '?offset=' + item.sent + replace, item.file.slice(item.sent, end), 'application/octet-stream', item);

                    if (answer.status === 409 && answer.data.code === 'offset') {
                        item.sent = answer.data.received;

                        continue;
                    }

                    // The upload stays, so Replace can finish it over the name that was taken.
                    if (answer.status === 409 && answer.data.code === 'exists') {
                        item.state = 'exists';
                        item.message = answer.data.message;

                        return;
                    }

                    if (! answer.ok) {
                        // The server keeps the upload only after a network error or a server error.
                        const keep = answer.status === 0 || answer.status >= 500 && answer.status !== 507;

                        if (! keep) {
                            this.forget(item.id);
                            item.id = null;
                        }

                        return this.fail(item, answer, true);
                    }

                    item.sent = answer.data.received;

                    if (answer.data.done) {
                        this.forget(item.id);
                        item.state = 'done';

                        return;
                    }
                } while (item.sent < item.size);
            } catch (error) {
                if (item.state !== 'cancelled' && item.state !== 'skipped') {
                    this.fail(item, { status: 0, data: {} }, true);
                }
            } finally {
                item.controller = null;
            }
        },

        async send(method, url, body, type, item) {
            const headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': config.token, 'X-Requested-With': 'XMLHttpRequest' };

            if (type) {
                headers['Content-Type'] = type;
            }

            const response = await fetch(url, { method, headers, body, credentials: 'same-origin', signal: item.controller?.signal });
            let data = {};

            try {
                data = await response.json();
            } catch (error) {
                data = {};
            }

            return { ok: response.ok, status: response.status, data };
        },

        fail(item, answer, retry) {
            item.state = 'failed';
            item.retry = retry || item.id !== null;
            item.message = answer.data?.message || (answer.status === 0 ? config.text.network : config.text.failed);
        },

        url(template, item) {
            return template.replace('__UPLOAD__', item.id);
        },

        async cancel(item) {
            const id = item.id;
            item.state = 'cancelled';
            item.controller?.abort();
            item.id = null;
            this.forget(id);

            if (id !== null) {
                await fetch(config.upload.replace('__UPLOAD__', id), { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': config.token }, credentials: 'same-origin' }).catch(() => null);
            }
        },

        retry(item) {
            item.state = 'queued';
            this.run();
        },

        replace(item) {
            item.replace = true;
            item.state = 'queued';
            this.run();
        },

        async skip(item) {
            const id = item.id;
            item.state = 'skipped';
            item.controller?.abort();
            item.id = null;

            if (id === null) {
                return;
            }

            this.forget(id);
            await fetch(config.upload.replace('__UPLOAD__', id), { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': config.token }, credentials: 'same-origin' }).catch(() => null);
        },

        clear() {
            this.items = this.items.filter((item) => ['queued', 'uploading'].includes(item.state));
        },

        active() {
            return this.items.filter((item) => ! ['cancelled', 'skipped'].includes(item.state));
        },

        overall() {
            const active = this.active();
            const total = active.reduce((sum, item) => sum + item.size, 0);

            if (total === 0) {
                return active.length > 0 && active.every((item) => item.state === 'done') ? 100 : 0;
            }

            return Math.floor(active.reduce((sum, item) => sum + (item.state === 'done' ? item.size : item.sent), 0) * 100 / total);
        },

        summary() {
            const active = this.active();
            const done = active.filter((item) => item.state === 'done').length;
            const failed = active.filter((item) => item.state === 'failed').length;
            const text = config.text.summary.replace(':done', done).replace(':total', active.length);

            return failed > 0 ? text + ' · ' + config.text.failedCount.replace(':count', failed) : text;
        },

        percent(item) {
            return item.size === 0 ? (item.state === 'done' ? 100 : 0) : Math.floor(item.sent * 100 / item.size);
        },

        status(item) {
            return {
                queued: config.text.queued,
                uploading: this.percent(item) + ' %',
                done: config.text.done,
                failed: config.text.failedShort,
                exists: config.text.exists,
                cancelled: config.text.cancelled,
                skipped: config.text.skipped,
            }[item.state] ?? '';
        },
    });
</script>

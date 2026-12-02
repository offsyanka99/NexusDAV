{{--
    The Files page's uploader (PR 61): each file is started, sent in chunks in
    order to FileUploadController, and placed by the server when the last chunk
    arrives. A failed chunk is retried from what the server holds; Cancel
    removes the upload on the server. Defined before Alpine starts.
--}}
<script>
    window.nexusdavFileUploads = (config) => ({
        items: [],
        busy: false,
        counter: 0,

        init() {
            window.addEventListener('beforeunload', (event) => {
                if (this.busy) {
                    event.preventDefault();
                }
            });
        },

        add(files) {
            for (const file of files) {
                if (file.size > config.limit) {
                    this.items.push({ key: ++this.counter, file, name: file.name, size: file.size, sent: 0, state: 'failed', message: config.text.tooLarge, retry: false });
                    continue;
                }

                this.items.push({ key: ++this.counter, file, name: file.name, size: file.size, sent: 0, state: 'queued', message: null, id: null, replace: false, retry: false, controller: null });
            }

            this.$refs.input.value = '';
            this.run();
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
                if (item.id === null) {
                    const started = await this.send('POST', config.start, JSON.stringify({ folder: this.$wire.folder, name: item.name, size: item.size, replace: item.replace }), 'application/json', item);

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
                } else {
                    const status = await this.send('GET', this.url(config.upload, item), null, null, item);

                    if (! status.ok) {
                        item.id = null;

                        return this.fail(item, status, false);
                    }

                    item.sent = status.data.received;
                }

                do {
                    if (item.state === 'cancelled') {
                        return;
                    }

                    const end = Math.min(item.sent + item.chunk, item.size);
                    const answer = await this.send('PUT', this.url(config.upload, item) + '?offset=' + item.sent, item.file.slice(item.sent, end), 'application/octet-stream', item);

                    if (answer.status === 409 && answer.data.code === 'offset') {
                        item.sent = answer.data.received;

                        continue;
                    }

                    if (! answer.ok) {
                        // The server keeps the upload only after a network error or a server error.
                        const keep = answer.status === 0 || answer.status >= 500 && answer.status !== 507;

                        if (! keep) {
                            item.id = null;
                        }

                        return this.fail(item, answer, true);
                    }

                    item.sent = answer.data.received;

                    if (answer.data.done) {
                        item.state = 'done';

                        return;
                    }
                } while (item.sent < item.size);
            } catch (error) {
                if (item.state !== 'cancelled') {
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

        skip(item) {
            item.state = 'skipped';
        },

        clear() {
            this.items = this.items.filter((item) => ['queued', 'uploading'].includes(item.state));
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

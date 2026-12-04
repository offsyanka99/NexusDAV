{{-- The note toolbar (PR 106): edits the markdown source in the Text field. Included once by the Notes page. --}}
<script>
    window.nexusdavNoteMarkdown = () => ({
        linkOpen: false,
        linkUrl: '',
        linkError: false,
        linkRange: null,

        init() {
            this.$el.addEventListener('keydown', (event) => {
                if (event.target.tagName !== 'TEXTAREA' || ! (event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) {
                    return;
                }

                const actions = { b: () => this.wrap('**'), i: () => this.wrap('*'), u: () => this.wrap('++'), k: () => this.openLink() };
                const action = actions[event.key.toLowerCase()];

                if (action) {
                    event.preventDefault();
                    action();
                }
            });
        },

        area() {
            const area = this.$el.closest('[data-field-wrapper]')?.querySelector('textarea');

            return area && ! area.disabled && ! area.readOnly ? area : null;
        },

        // Replaces start..end with text as typing does, so undo still works.
        replace(area, start, end, text, selectStart, selectEnd) {
            area.focus();
            area.setSelectionRange(start, end);

            if (! document.execCommand('insertText', false, text)) {
                area.setRangeText(text, start, end, 'end');
                area.dispatchEvent(new Event('input', { bubbles: true }));
            }

            area.setSelectionRange(selectStart, selectEnd);
        },

        // How many times the character repeats from index in the direction (1 or -1).
        run(value, index, step, character) {
            let count = 0;

            while (value[index + count * step] === character) {
                count++;
            }

            return count;
        },

        // Whether runs of `*` on both sides hold this mark: italic is 1 or 3, bold 2 or 3.
        holds(mark, before, after) {
            const shared = Math.min(before, after);

            return mark === '*' ? shared === 1 || shared >= 3 : shared >= 2;
        },

        wrap(mark) {
            const area = this.area();

            if (! area) {
                return;
            }

            const value = area.value;
            const start = area.selectionStart;
            const end = area.selectionEnd;
            const size = mark.length;
            const star = mark[0] === '*';

            // The selection includes the marks.
            const inside = star
                ? end - start >= 2 * size && this.holds(mark, this.run(value, start, 1, '*'), this.run(value, end - 1, -1, '*'))
                : end - start >= 2 * size && value.startsWith(mark, start) && value.slice(end - size, end) === mark;

            if (inside) {
                const inner = value.slice(start + size, end - size);
                this.replace(area, start, end, inner, start, start + inner.length);

                return;
            }

            // The marks are just outside the selection or around the caret.
            const outside = star
                ? this.holds(mark, this.run(value, start - 1, -1, '*'), this.run(value, end, 1, '*'))
                : start >= size && value.slice(start - size, start) === mark && value.startsWith(mark, end);

            if (outside) {
                this.replace(area, start - size, end + size, value.slice(start, end), start - size, end - size);

                return;
            }

            this.replace(area, start, end, mark + value.slice(start, end) + mark, start + size, end + size);
        },

        has(kind, line) {
            switch (kind) {
                case 'bullet': return /^[-*+] /.test(line) && ! /^[-*+] \[[ xX]\] /.test(line);
                case 'number': return /^\d+[.)] /.test(line);
                case 'quote': return /^> ?/.test(line);
                case 'check': return /^[-*+] \[[ xX]\] /.test(line);
                default: return line.startsWith('#'.repeat(Number(kind[1])) + ' ');
            }
        },

        add(kind, line, number) {
            const list = /^(?:[-*+] \[[ xX]\] |[-*+] |\d+[.)] )/;

            switch (kind) {
                case 'bullet': return '- ' + line.replace(list, '');
                case 'number': return number + '. ' + line.replace(list, '');
                case 'quote': return '> ' + line;
                case 'check': return '- [ ] ' + line.replace(list, '');
                default: return '#'.repeat(Number(kind[1])) + ' ' + line.replace(/^#{1,6} /, '');
            }
        },

        drop(kind, line) {
            switch (kind) {
                case 'bullet':
                case 'number': return line.replace(/^(?:[-*+] |\d+[.)] )/, '');
                case 'quote': return line.replace(/^> ?/, '');
                case 'check': return line.replace(/^([-*+]) \[([ xX])\] /, (match, bullet, box) => bullet + (box === ' ' ? ' [x] ' : ' [ ] '));
                default: return line.replace(/^#{1,6} /, '');
            }
        },

        line(kind) {
            const area = this.area();

            if (! area) {
                return;
            }

            const value = area.value;
            const start = area.selectionStart;
            const end = area.selectionEnd;
            const from = value.lastIndexOf('\n', start - 1) + 1;
            const last = end > start && value[end - 1] === '\n' ? end - 1 : end;
            const next = value.indexOf('\n', last);
            const to = next === -1 ? value.length : next;
            const lines = value.slice(from, to).split('\n');
            const several = lines.length > 1;
            const marked = lines.filter((line) => ! several || line.trim() !== '');
            // A checkbox switches its box; the other marks come off when every line has them.
            const removing = kind === 'check' || (marked.length > 0 && marked.every((line) => this.has(kind, line)));
            let number = 0;
            const changed = lines.map((line) => {
                if (several && line.trim() === '') {
                    return line;
                }

                if (kind === 'check') {
                    return this.has('check', line) ? this.drop('check', line) : this.add('check', line);
                }

                if (removing) {
                    return this.drop(kind, line);
                }

                return this.has(kind, line) ? line : this.add(kind, line, ++number);
            });
            const text = changed.join('\n');

            if (! several && start === end) {
                const caret = Math.max(from, start + text.length - (to - from));
                this.replace(area, from, to, text, caret, caret);

                return;
            }

            this.replace(area, from, to, text, from, from + text.length);
        },

        // Inline code within a line; a selection of several lines becomes a fenced block.
        code() {
            const area = this.area();

            if (! area) {
                return;
            }

            const value = area.value;
            const start = area.selectionStart;
            const end = area.selectionEnd;

            if (! value.slice(start, end).includes('\n')) {
                this.wrap('`');

                return;
            }

            const from = value.lastIndexOf('\n', start - 1) + 1;
            const last = value[end - 1] === '\n' ? end - 1 : end;
            const next = value.indexOf('\n', last);
            const to = next === -1 ? value.length : next;
            const lines = value.slice(from, to).split('\n');
            const fenced = lines.length > 2 && /^```/.test(lines[0]) && /^```\s*$/.test(lines[lines.length - 1]);
            const text = fenced ? lines.slice(1, -1).join('\n') : '```\n' + lines.join('\n') + '\n```';
            this.replace(area, from, to, text, from, from + text.length);
        },

        rule() {
            const area = this.area();

            if (! area) {
                return;
            }

            const value = area.value;
            const start = area.selectionStart;
            const end = area.selectionEnd;
            const from = value.lastIndexOf('\n', start - 1) + 1;
            const next = value.indexOf('\n', start);
            const to = next === -1 ? value.length : next;

            if (start === end && value.slice(from, to).trim() === '---') {
                const cut = next === -1 ? Math.max(0, from - 1) : from;
                const stop = next === -1 ? to : to + 1;
                this.replace(area, cut, stop, '', cut, cut);

                return;
            }

            const before = value.slice(0, start);
            const after = value.slice(end);
            // A blank line above, or the line above would become a heading.
            const lead = before === '' || before.endsWith('\n\n') ? '' : (before.endsWith('\n') ? '\n' : '\n\n');
            const text = lead + '---' + (after.startsWith('\n') ? '' : '\n');
            const caret = start + text.length;
            this.replace(area, start, end, text, caret, caret);
        },

        openLink() {
            const area = this.area();

            if (! area) {
                return;
            }

            this.linkRange = [area.selectionStart, area.selectionEnd];
            this.linkUrl = '';
            this.linkError = false;
            this.linkOpen = true;
            this.$nextTick(() => this.$refs.linkInput?.focus());
        },

        closeLink() {
            this.linkOpen = false;
            this.linkError = false;
            this.area()?.focus();
        },

        insertLink() {
            const area = this.area();
            const url = this.linkUrl.trim();

            if (! /^(https?:\/\/|mailto:)\S/i.test(url)) {
                this.linkError = true;

                return;
            }

            if (! area || this.linkRange === null) {
                return;
            }

            const [start, end] = this.linkRange;
            const destination = url.replace(/[\s()<>]/g, (character) => ({ '(': '%28', ')': '%29', '<': '%3C', '>': '%3E' })[character] ?? '%20');
            const label = (area.value.slice(start, end) || url).replace(/([[\]\\])/g, '\\$1');
            const text = '[' + label + '](' + destination + ')';
            this.linkOpen = false;
            this.replace(area, start, end, text, start + text.length, start + text.length);
        },
    });
</script>

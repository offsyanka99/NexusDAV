{{-- Moving and resizing events with the pointer or the keys (PR 79): in the time grid by time and day, in the all-day row and the Month view by day. Included once by the Calendar page. --}}
<script>
    window.nexusdavCalendarDrag = (config) => ({
        drag: null,
        pending: null,
        swallow: false,
        announcement: '',

        init() {
            this.$el.scrollTop = config.scrollTop;
        },

        // "timed" columns of the time grid, or "day" cells (the all-day row, the Month view).
        areas(kind) {
            return [...this.$el.querySelectorAll(`[data-drop="${kind}"]`)].map((el) => ({ date: el.dataset.dropDate, rect: el.getBoundingClientRect() }));
        },

        kindOf(item) {
            return item.closest('[data-drop]').dataset.drop;
        },

        // The area under the pointer: by column, then the nearest row, so a drag in the all-day row may drift above or below it.
        areaAt(kind, x, y) {
            const across = this.areas(kind).filter((area) => x >= area.rect.left && x < area.rect.right);
            const distance = (area) => y < area.rect.top ? area.rect.top - y : Math.max(0, y - area.rect.bottom);

            return across.sort((a, b) => distance(a) - distance(b))[0] ?? null;
        },

        addDays(date, days) {
            return new Date(Date.parse(date + 'T00:00:00Z') + days * 86400000).toISOString().slice(0, 10);
        },

        daysBetween(from, to) {
            return Math.round((Date.parse(to + 'T00:00:00Z') - Date.parse(from + 'T00:00:00Z')) / 86400000);
        },

        snap(pixels) {
            return Math.round(pixels / config.pxPerMinute / config.step) * config.step;
        },

        pointerDown(event) {
            const item = event.target.closest('[data-move]');

            if (event.button !== 0 || ! item || ! this.$el.contains(item)) {
                return;
            }

            this.cancelPending();
            event.preventDefault();
            const kind = this.kindOf(item);
            this.drag = {
                item,
                kind,
                area: item.closest('[data-drop-date]').dataset.dropDate,
                x: event.clientX,
                y: event.clientY,
                resize: kind === 'timed' && event.target.closest('[data-resize]') !== null,
                started: false,
                change: { days: 0, minutes: 0, end: 0 },
                height: item.offsetHeight,
            };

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

            if (drag.resize) {
                drag.change.end = this.snap(event.clientY - drag.y);
            } else {
                const target = drag.kind === 'timed'
                    ? this.areas('timed').find((area) => event.clientX >= area.rect.left && event.clientX < area.rect.right)
                    : this.areaAt('day', event.clientX, event.clientY);

                if (target) {
                    drag.change.days = this.daysBetween(drag.area, target.date);
                }

                if (drag.kind === 'timed') {
                    drag.change.minutes = this.snap(event.clientY - drag.y);
                }
            }

            this.preview(drag.item, drag.kind, drag.area, drag.height, drag.change);
        },

        pointerUp(event) {
            const drag = this.drag;
            this.drag = null;

            if (! drag || ! drag.started) {
                return;
            }

            // The click that ends a drag must not open the event.
            this.swallow = true;
            setTimeout(() => this.swallow = false, 0);

            if (event.type === 'pointercancel') {
                this.reset(drag.item);

                return;
            }

            this.save(drag.item, drag.change);
        },

        click(event) {
            if (this.swallow) {
                event.preventDefault();
                event.stopPropagation();
                this.swallow = false;
            }
        },

        // A double-click on a cell makes a new event: at the clicked time in the
        // time grid, all day on the date in the Month view and the all-day row.
        // Buttons and events open or move as usual, so those clicks are ignored.
        dblClick(event) {
            if (this.swallow || event.target.closest('button, a, input, [data-move]')) {
                return;
            }

            const area = event.target.closest('[data-drop]');

            if (! area) {
                return;
            }

            const payload = { date: area.dataset.dropDate };

            if (area.dataset.drop === 'timed') {
                const rect = area.getBoundingClientRect();
                // The slot the pointer is in, not the nearest slot boundary.
                const minutes = Math.floor((event.clientY - rect.top) / config.pxPerMinute / config.step) * config.step;

                payload.all_day = false;
                payload.minutes = Math.max(0, Math.min(23 * 60, minutes));
            } else {
                payload.all_day = true;
            }

            this.$wire.mountAction('createEvent', payload);
        },

        keyDown(event) {
            const item = event.target.closest ? event.target.closest('[data-move]') : null;

            if (! item || ! ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter', 'Escape'].includes(event.key)) {
                return;
            }

            const pending = this.pending && this.pending.item === item ? this.pending : null;

            if (event.key === 'Escape') {
                if (pending) {
                    event.preventDefault();
                    this.cancelPending();
                    this.announcement = config.messages.cancelled;
                }

                return;
            }

            // Enter without a pending move opens the event, as a click does.
            if (event.key === 'Enter') {
                if (pending) {
                    event.preventDefault();
                    this.pending = null;
                    this.save(item, pending.change);
                }

                return;
            }

            const kind = this.kindOf(item);
            const vertical = event.key === 'ArrowUp' || event.key === 'ArrowDown';
            const resize = kind === 'timed' && event.shiftKey && vertical;

            if (resize && ! item.querySelector('[data-resize]')) {
                return;
            }

            event.preventDefault();
            this.cancelPending(item);

            const next = pending ?? { item, kind, area: item.closest('[data-drop-date]').dataset.dropDate, height: item.offsetHeight, change: { days: 0, minutes: 0, end: 0 } };
            const step = event.key === 'ArrowUp' || event.key === 'ArrowLeft' ? -1 : 1;

            if (resize) {
                next.change.end += step * config.step;
            } else if (vertical) {
                // Up and down: a quarter hour in the time grid, a week in the other places.
                if (kind === 'timed') {
                    next.change.minutes += step * config.step;
                } else {
                    next.change.days += step * 7;
                }
            } else {
                next.change.days += document.dir === 'rtl' ? -step : step;
            }

            this.pending = next;
            this.preview(item, kind, next.area, next.height, next.change);
            this.announcement = this.describe(kind, next.change);
        },

        describe(kind, change) {
            const time = (minutes) => (minutes < 0 ? '-' : '+') + Math.floor(Math.abs(minutes) / 60) + ':' + String(Math.abs(minutes) % 60).padStart(2, '0');
            const days = (change.days < 0 ? '' : '+') + change.days;

            if (kind !== 'timed') {
                return config.messages.days.replace(':days', days);
            }

            if (change.end !== 0 && change.days === 0 && change.minutes === 0) {
                return config.messages.end.replace(':time', time(change.end));
            }

            return config.messages.move.replace(':days', days).replace(':time', time(change.minutes));
        },

        preview(item, kind, from, height, change) {
            const areas = this.areas(kind);
            const source = areas.find((area) => area.date === from);
            const target = areas.find((area) => area.date === this.addDays(from, change.days));
            const dx = source && target ? target.rect.left - source.rect.left : 0;
            const dy = kind === 'timed' ? change.minutes * config.pxPerMinute : (source && target ? target.rect.top - source.rect.top : 0);

            item.style.transform = `translate(${dx}px, ${dy}px)`;
            item.style.height = change.end !== 0 ? Math.max(config.step * config.pxPerMinute, height + change.end * config.pxPerMinute) + 'px' : '';
            item.style.zIndex = '20';
            item.style.opacity = '0.85';
        },

        reset(item) {
            item.style.transform = '';
            item.style.height = '';
            item.style.zIndex = '';
            item.style.opacity = '';
        },

        cancelPending(except = null) {
            if (this.pending && this.pending.item !== except) {
                this.reset(this.pending.item);
                this.pending = null;
            }
        },

        save(item, change) {
            if (change.days === 0 && change.minutes === 0 && change.end === 0) {
                this.reset(item);

                return;
            }

            // The preview stays until the page is drawn again with the answer.
            this.$wire.mountAction('moveEvent', { ...JSON.parse(item.dataset.move), ...change });
        },
    });
</script>

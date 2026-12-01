(() => {
    'use strict';
    const editor = document.querySelector('[data-dashboard-editor]');
    if (!editor) return;
    const grid = editor.querySelector('[data-dashboard-layout]');
    const form = editor.querySelector('[data-dashboard-layout-form]');
    const edit = editor.querySelector('[data-layout-edit]');
    const stash = editor.querySelector('[data-hidden-widgets]');
    const tray = editor.querySelector('[data-hidden-tray]');
    const empty = editor.querySelector('[data-layout-empty]');
    const line = editor.querySelector('[data-drop-line]');
    const ghost = editor.querySelector('[data-drag-ghost]');
    const live = editor.querySelector('[data-layout-live]');
    const max = Number(editor.dataset.maxColumns) || 3;
    const initial = JSON.parse(editor.dataset.state);
    let state = structuredClone(initial);
    const widgets = new Map([...editor.querySelectorAll('[data-widget-id]')].map(node => [node.dataset.widgetId, node]));
    let editing = false;
    let drag = null;

    const announce = () => { live.textContent = editor.dataset.changedLabel; };
    const sync = () => {
        form.querySelector('[data-layout-value]').value = JSON.stringify(state);
        tray.hidden = !editing || state.hidden.length === 0;
        for (const button of tray.querySelectorAll('[data-restore-widget]')) {
            button.hidden = !state.hidden.includes(button.dataset.restoreWidget);
        }
        empty.hidden = state.rows.length !== 0;
        for (const node of widgets.values()) node.querySelector('[data-widget-hide]').hidden = !editing;
    };
    const render = () => {
        // Keep real widget DOM nodes, links and current content; never rebuild their HTML.
        for (const node of widgets.values()) stash.append(node);
        grid.querySelectorAll('[data-widget-row]').forEach(row => row.remove());
        for (const ids of state.rows) {
            const row = document.createElement('div');
            row.className = 'dashboard-widget-row';
            row.dataset.widgetRow = '';
            row.style.setProperty('--widget-count', String(ids.length));
            for (const id of ids) row.append(widgets.get(id));
            grid.insertBefore(row, empty);
        }
        sync();
    };
    const setEditing = value => {
        editing = value;
        editor.classList.toggle('is-editing', value);
        edit.hidden = value;
        edit.setAttribute('aria-expanded', String(value));
        form.hidden = !value;
        editor.querySelector('[data-layout-hint]').hidden = !value;
        sync();
    };
    const applyMove = (id, target) => {
        if (!target) return false;
        const rows = state.rows.map(row => [...row]);
        const source = rows.findIndex(row => row.includes(id));
        if (source < 0) return false;
        const destination = target.row;
        if (target.kind === 'side') {
            if (!rows[destination] || rows[destination].filter(item => item !== id).length >= max) return false;
            const sourceIndex = rows[source].indexOf(id);
            let slot = target.slot;
            if (source === destination && sourceIndex < slot) slot--;
            rows[source].splice(sourceIndex, 1);
            rows[destination].splice(slot, 0, id);
        } else {
            rows[source] = rows[source].filter(item => item !== id);
            rows.splice(destination, 0, [id]);
        }
        const next = rows.filter(row => row.length);
        if (JSON.stringify(next) === JSON.stringify(state.rows)) return false;
        state.rows = next;
        render();
        announce();
        return true;
    };
    const hide = id => {
        state.rows = state.rows.map(row => row.filter(item => item !== id)).filter(row => row.length);
        if (!state.hidden.includes(id)) state.hidden.push(id);
        render();
        announce();
        tray.querySelector('[data-restore-widget="' + id + '"]').focus();
    };
    const restore = id => {
        if (!state.hidden.includes(id)) return;
        state.hidden = state.hidden.filter(item => item !== id);
        state.rows.push([id]);
        render();
        announce();
        widgets.get(id).querySelector('[data-widget-handle]').focus();
    };
    edit.addEventListener('click', () => setEditing(true));
    editor.querySelector('[data-layout-cancel]').addEventListener('click', () => {
        state = structuredClone(initial);
        render();
        setEditing(false);
        edit.focus();
    });
    tray.addEventListener('click', event => {
        const button = event.target.closest('[data-restore-widget]');
        if (button) restore(button.dataset.restoreWidget);
    });
    editor.addEventListener('click', event => {
        const button = event.target.closest('[data-widget-hide]');
        if (editing && button) hide(button.closest('[data-widget-id]').dataset.widgetId);
    });

    // Determine a real insertion boundary using current row and widget geometry.
    // The top/bottom edges always create a new row; the middle shares a row.
    const locate = (x, y, id) => {
        const root = grid.getBoundingClientRect();
        if (x < root.left - 18 || x > root.right + 18 || y < root.top - 24 || y > root.bottom + 24) return null;
        const rows = [...grid.querySelectorAll('[data-widget-row]')];
        const horizontal = (row, at) => ({kind: 'row', row, x: root.left, y: at - 2, w: root.width, h: 4});
        for (let i = 0; i < rows.length; i++) {
            const rect = rows[i].getBoundingClientRect();
            const children = [...rows[i].children];
            const topEdge = Math.min(20, ...children.map(child => child.getBoundingClientRect().height * .25));
            const bottomEdge = Math.min(20, rect.height * .25);
            if (y < rect.top + topEdge) return horizontal(i, rect.top - 5);
            if (y > rect.bottom - bottomEdge && y <= rect.bottom + 5) return horizontal(i + 1, rect.bottom + 5);
            if (y > rect.bottom + 5) continue;
            if (state.rows[i].filter(item => item !== id).length >= max) {
                return y < rect.top + rect.height / 2 ? horizontal(i, rect.top - 5) : horizontal(i + 1, rect.bottom + 5);
            }
            const stacked = children.length > 1 && Math.abs(children[0].getBoundingClientRect().top - children[1].getBoundingClientRect().top) > 5;
            if (stacked) {
                const slot = children.findIndex(child => y < child.getBoundingClientRect().top + child.getBoundingClientRect().height / 2);
                const index = slot < 0 ? children.length : slot;
                const anchor = children[Math.min(index, children.length - 1)].getBoundingClientRect();
                return {kind: 'side', row: i, slot: index, x: anchor.left, y: (index === children.length ? anchor.bottom : anchor.top) - 2, w: anchor.width, h: 4};
            }
            const slot = children.findIndex(child => x < child.getBoundingClientRect().left + child.getBoundingClientRect().width / 2);
            const index = slot < 0 ? children.length : slot;
            const anchor = children[Math.min(index, children.length - 1)].getBoundingClientRect();
            return {kind: 'side', row: i, slot: index, x: (index === children.length ? anchor.right : anchor.left) - 2, y: rect.top, w: 4, h: rect.height};
        }
        return horizontal(rows.length, root.bottom + 5);
    };
    const preview = () => {
        if (!drag?.started) return;
        const target = locate(drag.x, drag.y, drag.id);
        drag.target = target;
        ghost.style.transform = 'translate(' + (drag.x + 14) + 'px,' + (drag.y + 14) + 'px)';
        line.hidden = !target;
        if (target) {
            Object.assign(line.style, {left: target.x + 'px', top: target.y + 'px', width: target.w + 'px', height: target.h + 'px'});
            line.dataset.dropKind = target.kind;
        }
    };
    const scrollTick = () => {
        if (!drag?.started) return;
        const border = 64;
        const speed = drag.y < border ? -Math.ceil((border - drag.y) / 5)
            : drag.y > window.innerHeight - border ? Math.ceil((drag.y - window.innerHeight + border) / 5) : 0;
        if (speed) {
            window.scrollBy(0, speed);
            preview();
        }
        drag.frame = requestAnimationFrame(scrollTick);
    };
    const finish = (event, commit) => {
        if (!drag || (event && event.pointerId !== drag.pointer)) return;
        const current = drag;
        drag = null;
        if (current.frame) cancelAnimationFrame(current.frame);
        if (current.handle.hasPointerCapture(current.pointer)) current.handle.releasePointerCapture(current.pointer);
        current.node.classList.remove('is-dragging');
        ghost.hidden = true;
        line.hidden = true;
        editor.classList.remove('is-dragging');
        if (commit && current.started) {
            applyMove(current.id, current.target);
            current.handle.focus({preventScroll: true});
        }
    };
    editor.addEventListener('pointerdown', event => {
        const handle = event.target.closest('[data-widget-handle]');
        if (!handle || !event.isPrimary || event.button !== 0 || drag) return;
        const node = handle.closest('[data-widget-id]');
        drag = {id: node.dataset.widgetId, node, handle, pointer: event.pointerId, startX: event.clientX, startY: event.clientY, x: event.clientX, y: event.clientY, started: false, target: null};
        handle.setPointerCapture(event.pointerId);
        event.preventDefault();
    });
    editor.addEventListener('pointermove', event => {
        if (!drag || event.pointerId !== drag.pointer) return;
        drag.x = event.clientX;
        drag.y = event.clientY;
        if (!drag.started && Math.hypot(drag.x - drag.startX, drag.y - drag.startY) >= 5) {
            drag.started = true;
            setEditing(true);
            drag.node.classList.add('is-dragging');
            editor.classList.add('is-dragging');
            ghost.textContent = drag.node.dataset.widgetLabel;
            ghost.hidden = false;
            drag.frame = requestAnimationFrame(scrollTick);
        }
        preview();
    });
    editor.addEventListener('pointerup', event => {
        if (drag && !drag.started && event.pointerId === drag.pointer) {
            const handle = drag.handle;
            finish(event, false);
            setEditing(true);
            handle.focus();
            return;
        }
        finish(event, true);
    });
    editor.addEventListener('pointercancel', event => finish(event, false));
    editor.addEventListener('lostpointercapture', event => finish(event, false));
    editor.addEventListener('keydown', event => {
        if (event.key === 'Escape' && drag) { finish(null, false); return; }
        const handle = event.target.closest('[data-widget-handle]');
        if (!handle || !['ArrowUp','ArrowDown','ArrowLeft','ArrowRight','Enter',' '].includes(event.key)) return;
        event.preventDefault();
        setEditing(true);
        const id = handle.closest('[data-widget-id]').dataset.widgetId;
        const row = state.rows.findIndex(items => items.includes(id));
        const slot = state.rows[row].indexOf(id);
        const length = state.rows[row].length;
        let target = null;
        if (event.key === 'ArrowUp') target = {kind: 'row', row: row === 0 ? 0 : row - (length === 1 ? 1 : 0)};
        if (event.key === 'ArrowDown') target = {kind: 'row', row: Math.min(state.rows.length, row + (length === 1 ? 2 : 1))};
        if (event.key === 'ArrowLeft') {
            if (slot > 0) target = {kind: 'side', row, slot: slot - 1};
            else if (row > 0) target = {kind: 'side', row: row - 1, slot: state.rows[row - 1].length};
        }
        if (event.key === 'ArrowRight') {
            if (slot < length - 1) target = {kind: 'side', row, slot: slot + 2};
            else if (row + 1 < state.rows.length) target = {kind: 'side', row: row + 1, slot: 0};
        }
        if (applyMove(id, target)) handle.focus({preventScroll: true});
    });
    sync();
})();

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
        empty.hidden = state.bands.length !== 0;
        for (const node of widgets.values()) node.querySelector('.dashboard-widget-tools').hidden = !editing;
    };
    const render = () => {
        // Keep real widget DOM nodes, links and current content; never rebuild their HTML.
        for (const node of widgets.values()) stash.append(node);
        grid.querySelectorAll('[data-widget-row]').forEach(row => row.remove());
        for (const columns of state.bands) {
            const row = document.createElement('div');
            row.className = 'dashboard-widget-row';
            row.dataset.widgetRow = '';
            row.style.setProperty('--widget-count', String(columns.length));
            for (const ids of columns) {
                const column = document.createElement('div');
                column.className = 'dashboard-widget-column';
                column.dataset.widgetColumn = '';
                for (const id of ids) column.append(widgets.get(id));
                row.append(column);
            }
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
    const clean = bands => bands.map(band => band.filter(column => column.length)).filter(band => band.length);
    const position = (id, bands = state.bands) => {
        for (let b = 0; b < bands.length; b++) {
            for (let c = 0; c < bands[b].length; c++) {
                const slot = bands[b][c].indexOf(id);
                if (slot !== -1) return {band: b, column: c, slot};
            }
        }
        return null;
    };
    const applyMove = (id, target) => {
        if (!target) return false;
        const bands = structuredClone(state.bands);
        const source = position(id, bands);
        if (!source) return false;
        const origin = bands[source.band][source.column];
        const destination = bands[target.band];
        if (target.kind === 'side') {
            if (!destination || destination.filter((col, i) => !(source.band === target.band && source.column === i && col.length === 1)).length >= max) return false;
            origin.splice(source.slot, 1);
            destination.splice(target.slot, 0, [id]);
        } else if (target.kind === 'stack') {
            const column = destination?.[target.column];
            if (!column) return false;
            let slot = target.slot;
            if (column === origin && source.slot < slot) slot--;
            origin.splice(source.slot, 1);
            column.splice(slot, 0, id);
        } else {
            origin.splice(source.slot, 1);
            bands.splice(target.band, 0, [[id]]);
        }
        const next = clean(bands);
        if (JSON.stringify(next) === JSON.stringify(state.bands)) return false;
        state.bands = next;
        render();
        announce();
        return true;
    };
    const hide = id => {
        state.bands = clean(state.bands.map(band => band.map(column => column.filter(item => item !== id))));
        if (!state.hidden.includes(id)) state.hidden.push(id);
        render();
        announce();
        tray.querySelector('[data-restore-widget="' + id + '"]').focus();
    };
    const restore = id => {
        if (!state.hidden.includes(id)) return;
        state.hidden = state.hidden.filter(item => item !== id);
        state.bands.push([[id]]);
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

    // Outer gaps insert a full-width band. Within a band, the top/bottom
    // of a card inserts into its own column, while the sides create a column.
    const locate = (x, y, id) => {
        const root = grid.getBoundingClientRect();
        if (x < root.left - 18 || x > root.right + 18 || y < root.top - 24 || y > root.bottom + 24) return null;
        const bands = [...grid.querySelectorAll('[data-widget-row]')];
        const horizontal = (band, at) => ({kind:'row', band, x:root.left, y:at-2, w:root.width, h:4});
        const source = position(id);
        for (let b=0;b<bands.length;b++) {
            const rect = bands[b].getBoundingClientRect();
            if (y < rect.top) return horizontal(b,rect.top-6);
            if (y > rect.bottom) continue;
            const columns = [...bands[b].children];
            const stacked = columns.length>1 && Math.abs(columns[0].getBoundingClientRect().top-columns[1].getBoundingClientRect().top)>5;
            let c = columns.findIndex(col => {
                const r=col.getBoundingClientRect();
                return stacked ? y<=r.bottom+6 : x<=r.right+6;
            });
            if (c<0) c=columns.length-1;
            const col=columns[c].getBoundingClientRect();
            const cards=[...columns[c].children];
            const canSide = state.bands[b].length - (source.band===b && state.bands[b][source.column].length===1 ? 1:0) < max;
            // Keep the entire empty part of a column available for stacking.
            const hit=cards.findIndex(card=>{const r=card.getBoundingClientRect();return y>=r.top && y<=r.bottom;});
            if (canSide && !stacked && hit>=0) {
                const r=cards[hit].getBoundingClientRect();
                const edge=Math.min(48,col.width*.20);
                const verticalEdge=Math.min(16,r.height*.20);
                if (y>r.top+verticalEdge && y<r.bottom-verticalEdge && (x<col.left+edge || x>col.right-edge)) {
                    const left=x<col.left+edge;
                    return {kind:'side',band:b,slot:c+(left?0:1),x:(left?col.left:col.right)-2,y:rect.top,w:4,h:rect.height};
                }
            }
            const before=cards.findIndex(card=>{const r=card.getBoundingClientRect();return y<r.top+r.height/2;});
            const slot=before<0?cards.length:before;
            const anchor=cards[Math.min(slot,cards.length-1)].getBoundingClientRect();
            return {kind:'stack',band:b,column:c,slot,x:col.left,y:(slot===cards.length?anchor.bottom+5:anchor.top-5)-2,w:col.width,h:4};
        }
        return horizontal(bands.length,root.bottom+6);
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
        if (!editing || !handle || !event.isPrimary || event.button !== 0 || drag) return;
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
        const {band,column,slot} = position(id);
        const stack = state.bands[band][column];
        let target = null;
        if (event.key === 'ArrowUp') {
            target = slot>0 ? {kind:'stack',band,column,slot:slot-1}
                : {kind:'row',band:Math.max(0,band-(stack.length===1 && state.bands[band].length===1?1:0))};
        }
        if (event.key === 'ArrowDown') {
            target = slot<stack.length-1 ? {kind:'stack',band,column,slot:slot+2}
                : {kind:'row',band:Math.min(state.bands.length,band+(stack.length===1 && state.bands[band].length===1?2:1))};
        }
        if (event.key === 'ArrowLeft') {
            target = column>0 ? {kind:'stack',band,column:column-1,slot:state.bands[band][column-1].length}
                : {kind:'side',band,slot:0};
        }
        if (event.key === 'ArrowRight') {
            target = column<state.bands[band].length-1 ? {kind:'stack',band,column:column+1,slot:state.bands[band][column+1].length}
                : {kind:'side',band,slot:column+1};
        }
        if (applyMove(id, target)) handle.focus({preventScroll: true});
    });
    sync();
})();

// Native dialog lifecycle. Independent of Alpine and Livewire initialization.
export function installMobileBottomSheets(root = document) {
    const states = new WeakMap();
    const selector = 'dialog.tris-mobile-bottom-sheet';
    const stateFor = sheet => {
        if (!states.has(sheet)) states.set(sheet, { drag: null, timer: null });
        return states.get(sheet);
    };
    const sync = sheet => {
        const id = sheet.id;
        root.querySelectorAll('[data-sheet-open]').forEach(button => {
            if (button.dataset.sheetOpen === id) button.setAttribute('aria-expanded', String(sheet.open));
        });
    };
    const reset = sheet => {
        const state = stateFor(sheet);
        clearTimeout(state.timer);
        state.timer = null;
        state.drag = null;
        delete sheet.dataset.state;
        delete sheet.dataset.sheetEntered;
        sheet.style.removeProperty('--sheet-offset');
        sync(sheet);
    };
    const open = sheet => {
        if (!sheet || !sheet.matches(selector) || sheet.open) return;
        reset(sheet);
        sheet.showModal();
        sync(sheet);
    };
    const close = sheet => {
        if (!sheet.open || sheet.dataset.state === 'closing') return;
        const state = stateFor(sheet);
        state.drag = null;
        sheet.dataset.state = 'closing';
        const finish = () => {
            if (sheet.open) sheet.close();
            reset(sheet);
        };
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) finish();
        else state.timer = setTimeout(finish, 280);
    };

    root.addEventListener('click', event => {
        const trigger = event.target.closest?.('[data-sheet-open]');
        if (trigger) {
            const sheet = root.getElementById(trigger.dataset.sheetOpen);
            if (sheet?.matches(selector)) {
                event.preventDefault();
                event.stopPropagation();
                open(sheet);
            }
            return;
        }
        const closeButton = event.target.closest?.('[data-sheet-close]');
        const sheet = closeButton?.closest(selector) || (event.target.matches?.(selector) ? event.target : null);
        if (sheet) {
            event.preventDefault();
            event.stopPropagation();
            close(sheet);
        }
    }, true);
    root.addEventListener('tris-sheet-open', event => {
        if (event.target.matches?.(selector)) open(event.target);
    }, true);
    root.addEventListener('animationend', event => {
        if (event.target.matches?.(selector) && event.animationName === 'tris-sheet-enter') {
            event.target.dataset.sheetEntered = 'true';
        }
    });
    root.addEventListener('cancel', event => {
        if (!event.target.matches?.(selector)) return;
        event.preventDefault();
        close(event.target);
    }, true);
    root.addEventListener('close', event => {
        if (event.target.matches?.(selector)) reset(event.target);
    }, true);
    root.addEventListener('pointerdown', event => {
        const handle = event.target.closest?.('[data-sheet-handle]');
        const sheet = handle?.closest(selector);
        if (!sheet?.open || sheet.dataset.state === 'closing' || !event.isPrimary || event.button !== 0) return;
        const state = stateFor(sheet);
        state.drag = { id: event.pointerId, y: event.clientY, time: performance.now(), offset: 0 };
        sheet.dataset.sheetEntered = 'true';
        sheet.dataset.state = 'dragging';
        handle.setPointerCapture(event.pointerId);
    });
    root.addEventListener('pointermove', event => {
        const sheet = event.target.closest?.(selector);
        if (!sheet) return;
        const drag = stateFor(sheet).drag;
        if (!drag || drag.id !== event.pointerId) return;
        drag.offset = Math.max(0, event.clientY - drag.y);
        sheet.style.setProperty('--sheet-offset', drag.offset + 'px');
    });
    const endDrag = (event, cancelled) => {
        const sheet = event.target.closest?.(selector);
        if (!sheet) return;
        const state = stateFor(sheet);
        const drag = state.drag;
        if (!drag || drag.id !== event.pointerId) return;
        state.drag = null;
        const velocity = drag.offset / Math.max(1, performance.now() - drag.time);
        if (!cancelled && (drag.offset > 100 || (drag.offset > 35 && velocity > 0.6))) close(sheet);
        else {
            delete sheet.dataset.state;
            sheet.style.removeProperty('--sheet-offset');
        }
    };
    root.addEventListener('pointerup', event => endDrag(event, false));
    root.addEventListener('pointercancel', event => endDrag(event, true));
    root.addEventListener('lostpointercapture', event => endDrag(event, true));
    root.addEventListener('livewire:navigating', () => {
        root.querySelectorAll(selector + '[open]').forEach(sheet => {
            sheet.close();
            reset(sheet);
        });
    });
}

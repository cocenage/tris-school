// Long press is an alternative to ordinary navigation, never a replacement.
export function installDockQuickActions(root = document) {
    const selector = '[data-dock-quick]';
    const HOLD = 480;
    const MOVE = 10;
    let press = null, timer = null, suppressed = null, until = 0;
    const cancel = () => { clearTimeout(timer); timer = null; press = null; };
    const open = link => {
        const sheet = root.getElementById(link.dataset.dockQuick);
        if (!link.isConnected || !sheet || sheet.open || root.querySelector('dialog[open]')) return false;
        sheet.dispatchEvent(new CustomEvent('tris-sheet-open', { bubbles: true }));
        return sheet.open;
    };
    root.addEventListener('pointerdown', event => {
        cancel();
        suppressed = null;
        const link = event.target.closest?.(selector);
        if (!link || !event.isPrimary || event.button !== 0) return;
        press = { link, id: event.pointerId, x: event.clientX, y: event.clientY };
        timer = setTimeout(() => {
            if (!press) return;
            const candidate = press;
            cancel();
            if (open(candidate.link)) {
                suppressed = candidate;
                until = performance.now() + 1800;
            }
        }, HOLD);
    }, { capture: true, passive: true });
    root.addEventListener('pointermove', event => {
        if (press && event.pointerId === press.id && Math.hypot(event.clientX - press.x, event.clientY - press.y) > MOVE) cancel();
    }, { capture: true, passive: true });
    root.addEventListener('pointerup', event => {
        if (press?.id === event.pointerId) cancel();
        if (suppressed?.id === event.pointerId) until = performance.now() + 500;
    }, true);
    root.addEventListener('pointercancel', event => {
        if (press?.id === event.pointerId) cancel();
        if (suppressed?.id === event.pointerId) until = performance.now() + 500;
    }, true);
    root.addEventListener('click', event => {
        if (!suppressed || performance.now() > until) return;
        // The release may be retargeted to the newly opened native dialog.
        suppressed = null;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
    root.addEventListener('contextmenu', event => {
        const link = event.target.closest?.(selector);
        if (!link && !(suppressed && performance.now() <= until)) return;
        event.preventDefault();
        if (link && !press && !(suppressed && performance.now() <= until) && event.pointerType !== 'touch') open(link);
    }, true);
    root.addEventListener('keydown', event => {
        if (!(event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10'))) return;
        const link = event.target.closest?.(selector);
        if (link && open(link)) event.preventDefault();
    }, true);
    root.addEventListener('scroll', cancel, { capture: true, passive: true });
    root.addEventListener('visibilitychange', cancel);
    root.addEventListener('livewire:navigating', () => { cancel(); suppressed = null; });
}

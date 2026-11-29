// One controller per shell; Livewire SPA navigation replaces the scroll surface.
(() => {
    if (window.__trisDockInstalled) return;
    window.__trisDockInstalled = true;
    let dispose = () => {};
    function mount() {
        dispose();
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) return;
        const controller = new AbortController();
        const opts = {passive:true,signal:controller.signal};
        let surface = main.querySelector('#control-scroll-area') || main;
        let last = surface.scrollTop, delta = 0, direction = 0, frame = 0;
        const show = () => { shell.dataset.dockHidden = 'false'; delta = 0; };
        const tick = () => {
            frame = 0;
            const y = Math.max(0, surface.scrollTop);
            const movement = y - last;
            last = y;
            if (y <= 8 || surface.scrollHeight <= surface.clientHeight + 32) { show(); return; }
            if (!movement || shell.querySelector('dialog[open]') || shell.dataset.keyboardOpen === 'true') return;
            const next = Math.sign(movement);
            if (next !== direction) { delta = 0; direction = next; }
            delta += Math.abs(movement);
            if (delta >= 24) { shell.dataset.dockHidden = String(next > 0); delta = 0; }
        };
        main.addEventListener('scroll', event => {
            const target = event.target;
            if (target !== main && target.id !== 'control-scroll-area') return;
            if (target !== surface) {
                surface = target; last = Math.max(0, surface.scrollTop);
                delta = 0; direction = 0;
            }
            if (!frame) frame = requestAnimationFrame(tick);
        }, {...opts,capture:true});
        const viewport = window.visualViewport;
        function keyboard() {
            const input = document.activeElement;
            const typing = input?.matches?.('input:not([type=checkbox]):not([type=radio]):not([type=button]),textarea,[contenteditable=true]');
            shell.dataset.keyboardOpen = String(!!(typing && viewport && window.innerHeight - viewport.height > 120));
        }
        viewport?.addEventListener('resize', keyboard, opts);
        document.addEventListener('focusin', keyboard, opts);
        document.addEventListener('focusout', () => requestAnimationFrame(keyboard), opts);
        shell.addEventListener('focusin', e => { if(e.target.closest?.('.tris-dock')) show(); }, opts);
        const selected = shell.querySelector('.tris-dock [aria-current=page]');
        const scroll = shell.querySelector('.tris-dock-scroll');
        if (selected && scroll && scroll.scrollWidth > scroll.clientWidth) {
            scroll.scrollLeft = Math.max(0,selected.offsetLeft + selected.offsetWidth / 2 - scroll.clientWidth / 2);
        }
        show(); keyboard();
        dispose = () => {controller.abort(); if(frame)cancelAnimationFrame(frame);};
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount,{once:true}); else mount();
    document.addEventListener('livewire:navigating',()=>dispose());
    document.addEventListener('livewire:navigated',mount);
})();

// One controller per shell; Livewire SPA navigation replaces the scroll surface.
(() => {
    if (window.__trisDockInstalled) return;
    window.__trisDockInstalled = true;
    let dispose = () => {};
    let previousSection = null;
    let previousPage = null;
    let pendingPage = null;
    let mountedMain = null;
    const reducedMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
    function pageState() {
        return document.querySelector('.tris-app-shell') ? {path:location.pathname} : null;
    }

    // Reveal the incoming content without changing its layout or stacking context.
    // In particular, fixed page actions, native dialogs and the dock remain stable.
    // Livewire owns the swap; never hold up the request for an exit animation.
    let pageReveal = null;
    function clearPageReveal() {
        if (!pageReveal) return;
        const {veil, animation} = pageReveal;
        pageReveal = null;
        animation.cancel();
        veil.remove();
    }
    function revealPage(shell, main) {
        clearPageReveal();
        if (reducedMotion() || typeof main.animate !== 'function') return;
        const bounds = main.getBoundingClientRect();
        const shellBounds = shell.getBoundingClientRect();
        if (!bounds.width || !bounds.height) return;
        const veil = document.createElement('div');
        veil.className = 'tris-page-reveal';
        veil.setAttribute('aria-hidden', 'true');
        Object.assign(veil.style, {
            top: (bounds.top - shellBounds.top) + 'px',
            left: (bounds.left - shellBounds.left) + 'px',
            width: bounds.width + 'px',
            height: bounds.height + 'px',
            backgroundColor: getComputedStyle(main).backgroundColor
        });
        shell.appendChild(veil);
        const animation = veil.animate([
            {opacity:.58, offset:0},
            {opacity:.18, offset:.44},
            {opacity:0, offset:1}
        ], {duration:210, easing:'cubic-bezier(.22,.61,.36,1)', fill:'both'});
        pageReveal = {veil, animation};
        const clean = () => {
            veil.remove();
            if (pageReveal?.animation === animation) pageReveal = null;
        };
        animation.finished.then(clean, clean);
    }
    function mount() {
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) { clearPageReveal(); dispose(); mountedMain = null; previousPage = null; previousSection = null; pendingPage = null; return; }
        if (main === mountedMain) return;
        dispose();
        mountedMain = main;
        const currentPage = pageState();
        const from = pendingPage?.from || previousPage;
        if (pendingPage && from && currentPage && from.path !== currentPage.path) {
            revealPage(shell, main);
        }
        previousPage = currentPage;
        pendingPage = null;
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
            if (shell.dataset.dockAutohide !== 'true') { show(); return; }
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
        const section = selected?.getAttribute('aria-label');
        const track = shell.querySelector('.tris-dock-track');
        const scroll = shell.querySelector('.tris-dock-scroll');
        const pills = [...(track?.querySelectorAll('[data-dock-route]') || [])];
        const outgoing = pills.find(item => item.getAttribute('aria-label') === previousSection);
        const animations = [];
        const duration = 240;
        const easing = 'cubic-bezier(.22,.61,.36,1)';
        const measure = () => {
            pills.forEach(pill => {
                const label = pill.querySelector('.tris-dock-label');
                if (!label?.firstElementChild) return;
                label.style.setProperty('--tris-label-width', Math.ceil(label.firstElementChild.getBoundingClientRect().width) + 'px');
            });
        };
        const centerSelected = () => {
            if (!selected || !scroll || scroll.scrollWidth <= scroll.clientWidth) return;
            scroll.scrollLeft = Math.max(0,selected.offsetLeft + selected.offsetWidth / 2 - scroll.clientWidth / 2);
        };
        measure();
        if (outgoing && selected && outgoing !== selected && !reducedMotion()) {
            for (const pill of [outgoing, selected]) {
                const label = pill.querySelector('.tris-dock-label');
                if (!label?.firstElementChild || typeof label.animate !== 'function') continue;
                const full = Math.ceil(label.firstElementChild.getBoundingClientRect().width);
                const closed = {width:'0px',marginLeft:'0px',opacity:0};
                const opened = {width:full+'px',marginLeft:'5px',opacity:1};
                animations.push(label.animate(pill===outgoing?[opened,closed]:[closed,opened],{duration,easing,fill:'backwards'}));
            }
            Promise.allSettled(animations.map(animation=>animation.finished)).then(()=>{
                if(!controller.signal.aborted)centerSelected();
            });
        } else centerSelected();
        const refresh = () => {
            if(controller.signal.aborted)return;
            measure();centerSelected();
        };
        window.addEventListener('resize',refresh,opts);
        document.fonts?.ready?.then(refresh).catch(()=>{});
        previousSection = section;
        show(); keyboard();
        dispose = () => {controller.abort(); if(frame)cancelAnimationFrame(frame); animations.forEach(animation=>animation.cancel());};
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount,{once:true}); else mount();
    document.addEventListener('livewire:navigating',()=>{
        pendingPage = {from:previousPage || pendingPage?.from || pageState()};
        clearPageReveal();
        dispose(); mountedMain = null;
    });
    document.addEventListener('livewire:navigate', () => {
        pendingPage = {from:previousPage || pageState()};
    });
    document.addEventListener('livewire:navigated',mount);
})();

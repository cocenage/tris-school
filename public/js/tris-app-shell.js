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
    const pageDepth = path => path.split('/').filter(Boolean).length;
    function pageState() {
        const shell = document.querySelector('.tris-app-shell');
        const active = shell?.querySelector('.tris-dock [aria-current=page]');
        const items = [...(shell?.querySelectorAll('[data-dock-route]') || [])];
        return shell ? {path:location.pathname, index:items.indexOf(active), section:active?.getAttribute('aria-label')} : null;
    }
    function transitionDirection(from, to, history) {
        if (from.index >= 0 && to.index >= 0 && from.index !== to.index) return to.index > from.index ? 1 : -1;
        if (pageDepth(from.path) !== pageDepth(to.path)) return pageDepth(to.path) > pageDepth(from.path) ? 1 : -1;
        return history ? -1 : 1;
    }
    function mount() {
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) { dispose(); mountedMain = null; previousPage = null; previousSection = null; pendingPage = null; return; }
        if (main === mountedMain) return;
        dispose();
        mountedMain = main;
        const currentPage = pageState();
        const from = pendingPage?.from || previousPage;
        if (pendingPage && from && currentPage && from.path !== currentPage.path && !reducedMotion()) {
            const direction = transitionDirection(from, currentPage, pendingPage.history);
            // Animate layout margins rather than transform: fixed page actions
            // and overlays must keep their viewport containing block.
            if (typeof main.animate === 'function') {
                main.animate([
                    {marginLeft: direction * 14 + 'px', marginRight: -direction * 14 + 'px', opacity: .78},
                    {marginLeft: '0px', marginRight: '0px', opacity: 1}
                ], {duration: 180, easing: 'cubic-bezier(.16,1,.3,1)'});
            }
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
        const canMove = !!(track && selected && outgoing && outgoing !== selected && !reducedMotion());
        const animations = [];
        let indicatorFrame = 0;
        const duration = 240;
        const easing = 'cubic-bezier(.22,.61,.36,1)';
        const setIndicator = (left, width) => {
            track.style.setProperty('--tris-indicator-x', left + 'px');
            track.style.setProperty('--tris-indicator-width', width + 'px');
        };
        const measure = () => {
            pills.forEach(pill => {
                const label = pill.querySelector('.tris-dock-label');
                if (!label?.firstElementChild) return;
                const width = Math.ceil(label.firstElementChild.getBoundingClientRect().width);
                label.style.setProperty('--tris-label-width', width + 'px');
            });
        };
        const centerSelected = (behavior = 'auto') => {
            if (!selected || !scroll || scroll.scrollWidth <= scroll.clientWidth) return;
            const left = Math.max(0, selected.offsetLeft + selected.offsetWidth / 2 - scroll.clientWidth / 2);
            if (typeof scroll.scrollTo === 'function') scroll.scrollTo({left, behavior});
            else scroll.scrollLeft = left;
        };
        const settleIndicator = () => {
            if (!track || !selected) return;
            setIndicator(selected.offsetLeft, selected.offsetWidth);
            delete track.dataset.indicatorMoving;
            pills.forEach(pill => delete pill.dataset.indicatorOver);
            track.dataset.indicatorReady = 'true';
        };
        if (track && selected) {
            measure();
            if (canMove && typeof selected.animate === 'function') {
                // Rebuild the outgoing visual state before painting the new SPA page.
                // A pixel width remains interpolable even when a label starts closed.
                for (const pill of [outgoing, selected]) {
                    const label = pill.querySelector('.tris-dock-label');
                    if (!label?.firstElementChild || typeof label.animate !== 'function') continue;
                    const full = Math.ceil(label.firstElementChild.getBoundingClientRect().width);
                    const closed = {width:'0px', marginLeft:'0px', opacity:0};
                    const opened = {width:full+'px', marginLeft:'5px', opacity:1};
                    animations.push(label.animate(pill === outgoing ? [opened,closed] : [closed,opened],
                        {duration,easing,fill:'backwards'}));
                }
                track.dataset.indicatorMoving = 'true';
                track.dataset.indicatorReady = 'true';
                const start = performance.now();
                const draw = now => {
                    const t = Math.max(0, Math.min(1,(now-start)/duration));
                    // A smooth, non-overshooting slide between the moving capsule bounds.
                    const progress = 1-Math.pow(1-t,3);
                    const left = outgoing.offsetLeft + (selected.offsetLeft-outgoing.offsetLeft)*progress;
                    const width = outgoing.offsetWidth + (selected.offsetWidth-outgoing.offsetWidth)*progress;
                    setIndicator(left,width);
                    pills.forEach(pill => {
                        const middle = pill.offsetLeft + pill.offsetWidth/2;
                        pill.dataset.indicatorOver = String(middle >= left && middle <= left+width);
                    });
                    if(t<1) indicatorFrame=requestAnimationFrame(draw);
                    else { indicatorFrame=0; settleIndicator(); centerSelected(reducedMotion()?'auto':'smooth'); }
                };
                draw(start);
            } else {
                settleIndicator();
                centerSelected();
            }
            // The active pill can change size after the app font loads or on rotation.
            const refresh = () => {
                if (controller.signal.aborted || indicatorFrame) return;
                measure(); settleIndicator(); centerSelected();
            };
            window.addEventListener('resize',refresh,opts);
            document.fonts?.ready?.then(refresh).catch(()=>{});
        }
        previousSection = section;
        show(); keyboard();
        dispose = () => {controller.abort(); if(frame)cancelAnimationFrame(frame); if(indicatorFrame)cancelAnimationFrame(indicatorFrame); animations.forEach(animation=>animation.cancel());};
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount,{once:true}); else mount();
    document.addEventListener('livewire:navigating',()=>{
        pendingPage = {from:previousPage || pendingPage?.from || pageState(), history:!!pendingPage?.history};
        dispose(); mountedMain = null;
    });
    document.addEventListener('livewire:navigate', event => {
        // Record history direction, but never cancel or delay Livewire navigation.
        pendingPage = {from:previousPage || pageState(), history:!!event.detail?.history};
    });
    document.addEventListener('livewire:navigated',mount);
})();

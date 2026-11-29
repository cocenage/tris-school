// One controller per shell; Livewire SPA navigation replaces the scroll surface.
(() => {
    if (window.__trisDockInstalled) return;
    window.__trisDockInstalled = true;
    let dispose = () => {};
    let swipeDirection = null;
    let previousSection = null;
    function mount() {
        dispose();
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) return;
        if (swipeDirection) { shell.dataset.swipeEnter = swipeDirection; swipeDirection = null; main.addEventListener('animationend', () => { delete shell.dataset.swipeEnter; }, {once:true}); }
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
        // A horizontal swipe changes top-level sections only, never a form or article.
        // The menu is a sheet, not a page, so it is not a swipe destination.
        let gesture = null;
        const excluded = 'input,textarea,select,button,a,[contenteditable],dialog,[data-no-page-swipe],[role=slider],[role=tablist],video';
        const horizontallyScrollable = node => {
            for (let el = node; el && el !== main; el = el.parentElement) {
                if (el.scrollWidth > el.clientWidth + 8 && /auto|scroll/.test(getComputedStyle(el).overflowX)) return true;
            }
            return false;
        };
        main.addEventListener('touchstart', e => {
            gesture = null;
            if (shell.dataset.pageSwipe !== 'true' || e.touches.length !== 1 || shell.querySelector('dialog[open]')) return;
            const t = e.touches[0];
            if (t.clientX < 24 || t.clientX > innerWidth - 24 || e.target.closest?.(excluded) || horizontallyScrollable(e.target)) return;
            gesture = {x:t.clientX,y:t.clientY,at:performance.now()};
        }, opts);
        main.addEventListener('touchmove', e => {
            if (!gesture || e.touches.length !== 1) { gesture = null; return; }
            const t=e.touches[0], dx=Math.abs(t.clientX-gesture.x), dy=Math.abs(t.clientY-gesture.y);
            if (dy > 14 && dy > dx) gesture = null;
        }, opts);
        main.addEventListener('touchcancel', () => { gesture=null; }, opts);
        main.addEventListener('touchend', e => {
            const g=gesture; gesture=null;
            if(!g || !e.changedTouches.length || shell.querySelector('dialog[open]')) return;
            const t=e.changedTouches[0], dx=t.clientX-g.x, dy=t.clientY-g.y;
            const threshold=performance.now()-g.at<280?52:82;
            if(Math.abs(dx)<threshold || Math.abs(dx)<Math.abs(dy)*1.7) return;
            const pages=[...shell.querySelectorAll('[data-dock-route]')];
            const index=pages.findIndex(a=>a.getAttribute('aria-current')==='page');
            const dest=index<0?null:pages[index+(dx<0?1:-1)];
            if(!dest)return;
            swipeDirection=dx<0?'left':'right';
            if(window.Livewire?.navigate) window.Livewire.navigate(dest.href);
            else location.assign(dest.href);
        }, opts);
        const selected = shell.querySelector('.tris-dock [aria-current=page]');
        const section = selected?.getAttribute('aria-label');
        if (selected && section !== previousSection && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
            const label = selected.querySelector('.tris-dock-label');
            if (label && typeof label.animate === 'function') {
                label.animate([{gridTemplateColumns:'0fr',opacity:0,marginLeft:'0px'}, {gridTemplateColumns:'1fr',opacity:1,marginLeft:'5px'}], {duration:250,easing:'cubic-bezier(.22,.61,.36,1)'});
            }
        }
        previousSection = section;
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

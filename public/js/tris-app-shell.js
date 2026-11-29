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
        // Recognize horizontal swipes over ordinary cards and links, without
        // intercepting vertical scroll, text input, carousels or system edge gestures.
        let gesture = null, suppressClickUntil = 0;
        const excluded = 'input,textarea,select,[contenteditable=true],dialog,[data-no-page-swipe],[role=slider],[role=tablist],video';
        const pages = [...shell.querySelectorAll('[data-dock-route]')];
        const currentIndex = pages.findIndex(a => a.getAttribute('aria-current') === 'page');
        const destination = dx => currentIndex < 0 ? null : pages[currentIndex + (dx < 0 ? 1 : -1)];
        const horizontallyScrollable = node => {
            for (let el = node; el && el !== main; el = el.parentElement) {
                if (el.scrollWidth > el.clientWidth + 8 && /auto|scroll/.test(getComputedStyle(el).overflowX)) return true;
            }
            return false;
        };
        const available = () => shell.dataset.pageSwipe === 'true' && shell.dataset.keyboardOpen !== 'true'
            && !shell.querySelector('dialog[open]') && currentIndex >= 0;
        const start = (x, y, target, id) => {
            gesture = null;
            if (!available() || !main.contains(target) || x < 18 || x > innerWidth - 18) return;
            if (target.closest?.(excluded) || horizontallyScrollable(target)) return;
            gesture = {x,y,id,at:performance.now(),axis:null};
        };
        const move = (x,y,event) => {
            if (!gesture) return;
            const dx=x-gesture.x, dy=y-gesture.y, ax=Math.abs(dx), ay=Math.abs(dy);
            if (!gesture.axis && Math.max(ax,ay)>9) {
                if (ax>ay*1.25) gesture.axis='x';
                else if (ay>ax*1.1) gesture.axis='y';
            }
            if (gesture.axis==='y') { gesture=null; return; }
            if (gesture.axis==='x' && event.cancelable) event.preventDefault();
        };
        const finish = (x,y,event) => {
            const g=gesture; gesture=null;
            if (!g || !available()) return;
            const dx=x-g.x, dy=y-g.y;
            const threshold=performance.now()-g.at<350?40:64;
            if (g.axis!=='x' || Math.abs(dx)<threshold || Math.abs(dx)<Math.abs(dy)*1.35) return;
            if(event.cancelable) event.preventDefault();
            suppressClickUntil=performance.now()+450;
            const dest=destination(dx);
            if(!dest)return;
            swipeDirection=dx<0?'left':'right';
            if(typeof window.Livewire?.navigate==='function') window.Livewire.navigate(dest.href);
            else location.assign(dest.href);
        };
        // Capture document-level events: a gesture may start on a link, or end
        // outside the original card. Keep touch listeners non-passive on movement.
        const capture={capture:true,signal:controller.signal,passive:false};
        document.addEventListener('touchstart',e=>{
            if(e.touches.length!==1){gesture=null;return;}
            const t=e.touches[0]; start(t.clientX,t.clientY,e.target,t.identifier);
        },{...capture,passive:true});
        document.addEventListener('touchmove',e=>{
            if(!gesture)return;
            if(e.touches.length!==1){gesture=null;return;}
            const t=e.touches[0]; if(t.identifier===gesture.id)move(t.clientX,t.clientY,e);
        },capture);
        document.addEventListener('touchend',e=>{
            if(!gesture)return;
            const t=[...e.changedTouches].find(t=>t.identifier===gesture.id);
            if(t)finish(t.clientX,t.clientY,e);
        },capture);
        document.addEventListener('touchcancel',()=>{gesture=null;},capture);
        // Also support mouse/pen drags in desktop device testing.
        document.addEventListener('pointerdown',e=>{
            if(e.pointerType==='touch'||!e.isPrimary||e.button!==0)return;
            start(e.clientX,e.clientY,e.target,e.pointerId);
        },capture);
        document.addEventListener('pointermove',e=>{
            if(e.pointerType!=='touch'&&gesture?.id===e.pointerId)move(e.clientX,e.clientY,e);
        },capture);
        document.addEventListener('pointerup',e=>{
            if(e.pointerType!=='touch'&&gesture?.id===e.pointerId)finish(e.clientX,e.clientY,e);
        },capture);
        document.addEventListener('pointercancel',e=>{if(e.pointerType!=='touch')gesture=null;},capture);
        document.addEventListener('click',e=>{
            if(performance.now()<suppressClickUntil&&main.contains(e.target)){
                e.preventDefault();e.stopImmediatePropagation();
            }
        },capture);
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

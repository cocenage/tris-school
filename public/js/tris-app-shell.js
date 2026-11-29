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

    // Shared document flights. Snapshot before Livewire swaps the DOM, animate
    // independent inert copies afterwards. No delay to navigation or fetch.
    let docSnapshot = null;
    const docFlights = new Set();
    function clearDocumentFlights() {
        for (const flight of [...docFlights]) flight.cancel();
    }
    function documentRect(node, reader = false) {
        const r = node.getBoundingClientRect();
        if (reader) {
            const title = node.querySelector('h1');
            if (title) {
                const heading = title.getBoundingClientRect();
                const size = parseFloat(getComputedStyle(title).fontSize);
                const width = Math.min(r.width, size / .09);
                const height = width * 4 / 3;
                return {width, height, x:heading.left + width * .425, y:heading.top - width * .075 + height / 2, angle:0};
            }
        }
        const width = reader ? r.width : node.offsetWidth;
        const height = width * 4 / 3;
        const angle = reader ? 0 : Number(node.closest('[data-tris-doc-angle]')?.dataset.trisDocAngle || 0);
        return {width, height, x:r.left + r.width / 2, y:reader ? r.top + height / 2 : r.top + r.height / 2, angle};
    }
    function visibleDocument(node, main) {
        const a = node.getBoundingClientRect(), b = main.getBoundingClientRect();
        return a.width > 0 && a.height > 0 && a.bottom > b.top && a.top < b.bottom && a.right > b.left && a.left < b.right;
    }
    function captureDocuments() {
        if (reducedMotion()) return null;
        const main = document.querySelector('.tris-app-shell > main');
        if (!main) return null;
        const reader = main.querySelector('[data-tris-doc-reader]');
        if (reader) return visibleDocument(reader.querySelector('h1') || reader, main) ? {reader:{id:reader.dataset.trisDocReader, rect:documentRect(reader,true)}} : null;
        const nodes = [...main.querySelectorAll('[data-tris-doc]')].filter(node => visibleDocument(node,main)).slice(0,18);
        return {docs:nodes.map(node => ({id:node.dataset.trisDoc, mode:node.dataset.trisDocMode, rect:documentRect(node), copy:node.cloneNode(true)}))};
    }
    function flyDocument(shell, copy, from, to, target, kind, index = 0) {
        if (!from.width || !to.width) return false;
        const flight = document.createElement('div');
        flight.className = 'tris-document-flight';
        flight.setAttribute('aria-hidden','true');
        flight.inert = true;
        copy.removeAttribute('data-tris-doc');
        copy.querySelectorAll('img').forEach(img => img.loading = 'eager');
        flight.append(copy);
        const base = kind === 'open' ? from : to;
        Object.assign(flight.style,{width:base.width+'px',height:base.height+'px',left:(base.x-base.width/2)+'px',top:(base.y-base.height/2)+'px'});
        const transform = rect => 'translate('+(rect.x-base.x)+'px,'+(rect.y-base.y)+'px) rotate('+rect.angle+'deg) scale('+(rect.width/base.width)+')';
        // Do not hide the real reader: the enlarged paper crossfades onto it.
        const oldVisibility = target?.style.visibility;
        if (target && kind !== 'open') target.style.visibility = 'hidden';
        shell.append(flight);
        const frames = kind === 'open'
            ? [{transform:transform(from),opacity:1},{transform:transform(to),opacity:1,offset:.74},{transform:transform(to),opacity:0}]
            : [{transform:transform(from),opacity:1},{transform:transform(to),opacity:1}];
        const animation = flight.animate(frames,{duration:kind === 'open' ? 420 : 340,delay:Math.min(index*18,54),easing:'cubic-bezier(.22,.75,.22,1)',fill:'both'});
        const readerReveal = kind === 'open' && target ? target.animate([{opacity:0},{opacity:0,offset:.55},{opacity:1}],{duration:420,easing:'linear',fill:'both'}) : null;
        let done = false;
        const clean = () => {
            if (done) return;
            done = true;
            flight.remove();
            readerReveal?.cancel();
            if (target && kind !== 'open') target.style.visibility = oldVisibility;
            docFlights.delete(handle);
        };
        const handle = {cancel:()=>{animation.cancel();clean();}};
        docFlights.add(handle);
        animation.finished.then(clean,clean);
        return true;
    }
    function revealDocuments(shell, main, snapshot) {
        if (!snapshot || reducedMotion() || typeof main.animate !== 'function') return false;
        const reader = main.querySelector('[data-tris-doc-reader]');
        const nodes = [...main.querySelectorAll('[data-tris-doc]')].filter(node => visibleDocument(node,main));
        if (reader && snapshot.docs) {
            const source = snapshot.docs.find(doc => doc.mode === 'card' && doc.id === reader.dataset.trisDocReader);
            return source ? flyDocument(shell,source.copy,source.rect,documentRect(reader,true),reader,'open') : false;
        }
        if (snapshot.reader) {
            const target = nodes.find(node=>node.dataset.trisDocMode === 'card' && node.dataset.trisDoc === snapshot.reader.id);
            if (target) return flyDocument(shell,target.cloneNode(true),snapshot.reader.rect,documentRect(target),target,'close');
            return false;
        }
        let count = 0;
        for (const source of snapshot.docs || []) {
            const target = nodes.find(node=>node.dataset.trisDoc === source.id && node.dataset.trisDocMode !== source.mode);
            if (target && flyDocument(shell,source.copy,source.rect,documentRect(target),target,'sheet',count)) count++;
        }
        return count > 0;
    }

    function mount() {
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) { clearDocumentFlights(); docSnapshot = null; clearPageReveal(); dispose(); mountedMain = null; previousPage = null; previousSection = null; pendingPage = null; return; }
        if (main === mountedMain) return;
        dispose();
        mountedMain = main;
        const currentPage = pageState();
        const from = pendingPage?.from || previousPage;
        if (pendingPage && from && currentPage && from.path !== currentPage.path) {
            if (!revealDocuments(shell, main, docSnapshot)) revealPage(shell, main);
        }
        docSnapshot = null;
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
        clearDocumentFlights();
        docSnapshot = captureDocuments();
        clearPageReveal();
        dispose(); mountedMain = null;
    });
    document.addEventListener('livewire:navigate', () => {
        pendingPage = {from:previousPage || pageState()};
    });
    document.addEventListener('livewire:navigated',mount);
})();

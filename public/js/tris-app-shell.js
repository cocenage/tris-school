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

    // Only a single article opens as a shared surface. Collection/category
    // navigation keeps the normal page reveal, regardless of preview count.
    let docSnapshot = null;
    let docReturn = null;
    let docMotion = null;
    const docEasing = 'cubic-bezier(.22,.75,.22,1)';
    function clearDocumentFlights() {
        docMotion?.cancel();
        docMotion = null;
    }
    function bounds(node) {
        const r = node.getBoundingClientRect();
        return {left:r.left,top:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height};
    }
    function visibleDocument(node, main) {
        const a = bounds(node), b = bounds(main);
        return a.width > 0 && a.height > 0 && a.bottom > b.top && a.top < b.bottom && a.right > b.left && a.left < b.right;
    }
    function titleGeometry(node) {
        if (!node) return null;
        const r = bounds(node);
        const size = parseFloat(getComputedStyle(node).fontSize);
        return r.width && size ? {left:r.left,top:r.top,size} : null;
    }
    function captureDocuments() {
        if (reducedMotion()) return null;
        const main = document.querySelector('.tris-app-shell > main');
        if (!main) return null;
        const reader = main.querySelector('[data-tris-doc-reader]');
        if (reader) {
            const title = reader.querySelector('h1');
            return title && visibleDocument(title,main) ? {reader:{id:reader.dataset.trisDocReader,title:titleGeometry(title)}} : null;
        }
        const nodes = [...main.querySelectorAll('[data-tris-doc-mode="card"]')].filter(node => visibleDocument(node,main));
        return nodes.length ? {path:location.pathname+location.search,scrollTop:main.scrollTop,docs:nodes.map(node => ({
            id:node.dataset.trisDoc, rect:bounds(node), title:titleGeometry(node.querySelector('.tris-document-title'))
        }))} : null;
    }
    function trackMotion(animations, cleanup) {
        let done = false;
        const finish = () => {
            if (done) return;
            done = true;
            animations.forEach(animation => animation.cancel());
            cleanup();
            if (docMotion === handle) docMotion = null;
        };
        const handle = {cancel:finish};
        docMotion = handle;
        Promise.allSettled(animations.map(animation => animation.finished)).then(finish);
        return true;
    }
    function openDocument(shell, main, reader, source) {
        const viewport = bounds(main), article = bounds(reader);
        const title = titleGeometry(reader.querySelector('h1'));
        if (!source.title || !title || !viewport.width || !viewport.height) return false;
        const scale = source.title.size / title.size;
        if (!(scale > .12 && scale < 1.05)) return false;
        const x = source.title.left - article.left - (title.left-article.left)*scale;
        const y = source.title.top - article.top - (title.top-article.top)*scale;
        const r = source.rect;
        const clip = 'inset('+Math.max(0,r.top-viewport.top)+'px '+Math.max(0,viewport.right-r.right)+'px '+Math.max(0,viewport.bottom-r.bottom)+'px '+Math.max(0,r.left-viewport.left)+'px round '+Math.round(r.width*.08)+'px)';
        const backdrop = document.createElement('div');
        backdrop.className = 'tris-document-backdrop';
        backdrop.setAttribute('aria-hidden','true');
        const sr = bounds(shell);
        Object.assign(backdrop.style,{left:(viewport.left-sr.left)+'px',top:(viewport.top-sr.top)+'px',width:viewport.width+'px',height:viewport.height+'px'});
        shell.insertBefore(backdrop,main);
        const oldBackground = shell.style.backgroundColor;
        shell.style.backgroundColor = '#F5F5F5';
        const options = {duration:360,easing:docEasing,fill:'both'};
        const animations = [
            main.animate([{clipPath:clip},{clipPath:'inset(0px 0px 0px 0px round 0px)'}],options),
            reader.animate([{transformOrigin:'top left',transform:'translate('+x+'px,'+y+'px) scale('+scale+')'},{transformOrigin:'top left',transform:'none'}],options)
        ];
        return trackMotion(animations,()=>{backdrop.remove();shell.style.backgroundColor=oldBackground;});
    }
    function closeDocument(shell, main, target, source) {
        const dest = bounds(target), title = titleGeometry(target.querySelector('.tris-document-title'));
        if (!source.title || !title || !dest.width) return false;
        const scale = source.title.size/title.size;
        if (!(scale > .95 && scale < 6)) return false;
        const left = source.title.left-(title.left-dest.left)*scale;
        const top = source.title.top-(title.top-dest.top)*scale;
        const flight = document.createElement('div');
        flight.className = 'tris-document-flight';
        flight.setAttribute('aria-hidden','true');
        flight.inert = true;
        const copy = target.cloneNode(true);
        copy.removeAttribute('data-tris-doc');
        copy.querySelectorAll('img').forEach(img => img.loading='eager');
        flight.append(copy);
        Object.assign(flight.style,{left:dest.left+'px',top:dest.top+'px',width:dest.width+'px',height:dest.height+'px',transformOrigin:'top left'});
        const oldVisibility = target.style.visibility;
        target.style.visibility = 'hidden';
        shell.append(flight);
        const options = {duration:320,easing:docEasing,fill:'both'};
        const animations = [
            flight.animate([{transform:'translate('+(left-dest.left)+'px,'+(top-dest.top)+'px) scale('+scale+')'},{transform:'none'}],options),
            main.animate([{opacity:.3},{opacity:1}],{duration:320,easing:'ease-out',fill:'both'})
        ];
        return trackMotion(animations,()=>{flight.remove();target.style.visibility=oldVisibility;});
    }
    function revealDocuments(shell, main, snapshot) {
        if (!snapshot || reducedMotion() || typeof main.animate !== 'function') return false;
        const reader = main.querySelector('[data-tris-doc-reader]');
        if (reader && snapshot.docs) {
            const source = snapshot.docs.find(doc => doc.id === reader.dataset.trisDocReader);
            if (source) {
                docReturn = {id:source.id,path:snapshot.path,scrollTop:snapshot.scrollTop};
                return openDocument(shell,main,reader,source);
            }
        }
        if (snapshot.reader) {
            if (docReturn?.id === snapshot.reader.id && docReturn.path === location.pathname+location.search) main.scrollTop=docReturn.scrollTop;
            const target = [...main.querySelectorAll('[data-tris-doc-mode="card"]')].find(node=>node.dataset.trisDoc === snapshot.reader.id && visibleDocument(node,main));
            docReturn = null;
            if (target) return closeDocument(shell,main,target,snapshot.reader);
        }
        return false;
    }

    function mount() {
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) { clearDocumentFlights(); docSnapshot = null; docReturn = null; clearPageReveal(); dispose(); mountedMain = null; previousPage = null; previousSection = null; pendingPage = null; return; }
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

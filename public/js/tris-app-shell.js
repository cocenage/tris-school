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
        return document.querySelector('.tris-app-shell') ? {path:location.pathname,url:location.pathname+location.search} : null;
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
    // Capture only visible pieces of the category, not the entire SPA or its
    // Livewire state. The temporary layer is inert and contains no live forms.
    function staticCopy(node) {
        const copy = node.cloneNode(true);
        copy.querySelectorAll('script,style,template,dialog,iframe,video,audio,form').forEach(el=>el.remove());
        for (const el of [copy,...copy.querySelectorAll('*')]) {
            for (const attr of [...el.attributes]) {
                if (/^(?:wire:|x-|x:|@|:|on)/i.test(attr.name) || ['id','name','href','for','autofocus','tabindex','data-tris-doc'].includes(attr.name)) el.removeAttribute(attr.name);
            }
            if (el.tagName === 'IMG') el.loading='eager';
        }
        return copy;
    }
    function captureGrid(main, category, nodes) {
        const viewport = bounds(main);
        const wrapper = category.firstElementChild;
        const header = wrapper ? [...wrapper.children].filter(el=>!el.querySelector('[data-tris-doc-mode="card"]') && visibleDocument(el,main)) : [];
        const pieces = [...header,...nodes.slice(0,12)].map(node=>({
            id:node.dataset.trisDoc || null,
            rect:bounds(node), copy:staticCopy(node)
        }));
        return {viewport,pieces};
    }
    function captureDocuments() {
        if (reducedMotion()) return null;
        const main = document.querySelector('.tris-app-shell > main');
        if (!main) return null;
        const reader = main.querySelector('[data-tris-doc-reader]');
        if (reader) {
            const title = reader.querySelector('h1');
            return {reader:{id:reader.dataset.trisDocReader,title:title && visibleDocument(title,main) ? titleGeometry(title) : null}};
        }
        const category = main.querySelector('[data-tris-knowledge-category]');
        if (!category) return null;
        const nodes = [...category.querySelectorAll('[data-tris-doc-mode="card"]')].filter(node=>visibleDocument(node,main));
        if (!nodes.length) return null;
        const path = pendingPage?.from?.url || location.pathname+location.search;
        return {path,scrollTop:main.scrollTop,grid:captureGrid(main,category,nodes),docs:nodes.map(node=>({
            id:node.dataset.trisDoc,rect:bounds(node),title:titleGeometry(node.querySelector('.tris-document-title'))
        }))};
    }
    function gridBackdrop(shell,main,grid,selectedId) {
        if (!grid) return null;
        const v=grid.viewport, sr=bounds(shell);
        const layer=document.createElement('div');
        layer.className='tris-document-grid-backdrop';
        layer.setAttribute('aria-hidden','true');
        layer.inert=true;
        Object.assign(layer.style,{left:(v.left-sr.left)+'px',top:(v.top-sr.top)+'px',width:v.width+'px',height:v.height+'px'});
        for (const piece of grid.pieces) {
            if (piece.id===selectedId) continue;
            const r=piece.rect, copy=piece.copy;
            Object.assign(copy.style,{position:'absolute',margin:'0',left:(r.left-v.left)+'px',top:(r.top-v.top)+'px',width:r.width+'px',height:r.height+'px',transform:'none'});
            layer.append(copy);
        }
        shell.append(layer);
        return layer;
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
    function openDocument(shell, main, reader, source, grid) {
        const viewport = bounds(main), article = bounds(reader);
        const title = titleGeometry(reader.querySelector('h1'));
        if (!source.title || !title || !viewport.width || !viewport.height) return false;
        const scale = source.title.size / title.size;
        if (!(scale > .12 && scale < 1.05)) return false;
        const x = source.title.left - article.left - (title.left-article.left)*scale;
        const y = source.title.top - article.top - (title.top-article.top)*scale;
        const r = source.rect;
        const clip = 'inset('+Math.max(0,r.top-viewport.top)+'px '+Math.max(0,viewport.right-r.right)+'px '+Math.max(0,viewport.bottom-r.bottom)+'px '+Math.max(0,r.left-viewport.left)+'px round '+Math.round(r.width*.08)+'px)';
        const layer=gridBackdrop(shell,main,grid,source.id);
        const oldBackground=shell.style.backgroundColor;
        const oldPosition=main.style.position, oldZ=main.style.zIndex;
        shell.style.backgroundColor='#F5F5F5';
        if (layer) {main.style.position='relative'; main.style.zIndex='29';}
        const options={duration:440,easing:'cubic-bezier(.2,.8,.2,1)',fill:'both'};
        const animations=[
            main.animate([{clipPath:clip},{clipPath:'inset(0px 0px 0px 0px round 0px)'}],options),
            reader.animate([{transformOrigin:'top left',transform:'translate('+x+'px,'+y+'px) scale('+scale+')'},{transformOrigin:'top left',transform:'none'}],options)
        ];
        if (layer) animations.push(layer.animate([
            {transform:'scale(1)',opacity:1},
            {transform:'scale(.965)',opacity:.82,offset:.38},
            {transform:'scale(.94)',opacity:0}
        ],options));
        return trackMotion(animations,()=>{
            layer?.remove();shell.style.backgroundColor=oldBackground;
            main.style.position=oldPosition;main.style.zIndex=oldZ;
        });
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
        const options = {duration:380,easing:docEasing,fill:'both'};
        const animations = [
            flight.animate([{transform:'translate('+(left-dest.left)+'px,'+(top-dest.top)+'px) scale('+scale+')'},{transform:'none'}],options),
            main.animate([{opacity:.72,transform:'scale(.965)'},{opacity:1,transform:'none'}],{duration:380,easing:docEasing,fill:'both'})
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
                // Preserve the exact category URL (tab, sort) for the floating Back button.
                const back=shell.querySelector('[data-tris-page-actions] a[aria-label="Назад"]');
                if (back) {
                    const original=new URL(back.href,location.href), saved=new URL(snapshot.path,location.origin);
                    if (saved.origin===location.origin && original.pathname===saved.pathname) back.href=saved.pathname+saved.search;
                }
                return openDocument(shell,main,reader,source,snapshot.grid);
            }
        }
        if (snapshot.reader) {
            if (docReturn?.id === snapshot.reader.id && docReturn.path === location.pathname+location.search) main.scrollTop=docReturn.scrollTop;
            const target = [...main.querySelectorAll('[data-tris-doc-mode="card"]')].find(node=>node.dataset.trisDoc === snapshot.reader.id && visibleDocument(node,main));
            docReturn = null;
            if (target && snapshot.reader.title) return closeDocument(shell,main,target,snapshot.reader);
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
        pendingPage = {from:pendingPage?.from || previousPage || pageState()};
        clearDocumentFlights();
        docSnapshot = captureDocuments();
        clearPageReveal();
        dispose(); mountedMain = null;
    });
    document.addEventListener('livewire:navigate', () => {
        pendingPage = {from:pageState() || previousPage};
    });
    document.addEventListener('livewire:navigated',mount);
})();

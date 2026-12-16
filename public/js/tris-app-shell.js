// One controller per shell; Livewire SPA navigation replaces the scroll surface.
(() => {
    if (window.__trisDockInstalled) return;
    window.__trisDockInstalled = true;
    let dispose = () => {};
    let previousSection = null;
    let previousPage = null;
    let pendingPage = null;
    let mountedMain = null;
    // Keep positions in the current SPA session, not persistent storage.
    // Forward links start at the top; contextual back links and browser history
    // restore their exact destination, including filters and section query params.
    const returnPositions = new Map();
    let clickedBack = null;
    const returnScope = path => /^\/(?:apartments|checks|users|profile|antigoccia|coachings)(?:\/|$)/.test(path);
    function positionKey(value) {
        try {
            const url = new URL(value, location.origin);
            if (url.origin !== location.origin) return null;
            url.searchParams.sort();
            return url.pathname + url.search;
        } catch { return null; }
    }
    function rememberPosition(from, main) {
        if (!from || !main || !returnScope(from.path)) return;
        const key = positionKey(from.url);
        if (!key) return;
        returnPositions.delete(key);
        returnPositions.set(key, main.scrollTop);
        while (returnPositions.size > 48) returnPositions.delete(returnPositions.keys().next().value);
    }
    document.addEventListener('click', event => {
        const link = event.target.closest?.('a[href]');
        clickedBack = link?.matches('.tris-action-back, [data-tris-restore-scroll]') && event.button === 0
            && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey
            ? positionKey(link.href) : null;
    }, true);
    const reducedMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
    function pageState() {
        return document.querySelector('.tris-app-shell') ? {path:location.pathname,url:location.pathname+location.search} : null;
    }

    // Focus motion: only the page title changes optical focus. Content gets
    // a short, light reveal below the header/search; the dock never moves.
    // Livewire owns the swap; animations never delay or block interaction.
    let pageReveal = null;
    let shiftEntrance = null;
    function captureShiftEntrance() {
        const date=document.querySelector('[data-focus-date]');
        const panel=document.querySelector('.tris-focus-panel');
        if(!date || !panel || reducedMotion()) return null;
        return {day:date.dataset.focusDate, panelTop:panel.getBoundingClientRect().top};
    }
    function revealShiftEntrance(main, source) {
        const date=main.querySelector('[data-shift-date]');
        const body=main.querySelector('[data-shift-body]');
        if(!source || !date || !body || reducedMotion() || !body.animate) return false;
        const options={duration:420,easing:'cubic-bezier(.22,.75,.22,1)'};
        const rise=Math.max(0, source.panelTop-body.getBoundingClientRect().top);
        body.animate([{transform:'translateY('+rise+'px)',opacity:.78},{transform:'translateY(0)',opacity:1}],options);
        const oldDay=new Date(source.day+'T12:00:00Z');
        if(!Number.isFinite(oldDay.getTime()) || source.day===date.dataset.shiftDate)return true;
        const format=(field)=>new Intl.DateTimeFormat('ru-RU',{[field]:'long',timeZone:'Europe/Rome'}).format(oldDay);
        const values=[...source.day.slice(-2),format('month'),format('weekday')];
        const direction=source.day<date.dataset.shiftDate?1:-1;
        date.querySelectorAll('[data-shift-date-part]').forEach((part,index)=>{
            const child=part.firstElementChild, old=values[index];
            if(!child || !old || child.textContent.trim().toLowerCase()===old.toLowerCase())return;
            const copy=document.createElement('span');
            copy.textContent=old;
            copy.setAttribute('aria-hidden','true');
            Object.assign(copy.style,{position:'absolute',inset:'0',textAlign:part.dataset.shiftDatePart==='digit'?'center':'right',pointerEvents:'none'});
            part.append(copy);
            const incoming=child.animate([{transform:'translateY('+90*direction+'%)',opacity:0,filter:'blur(2px)'},{transform:'none',opacity:1,filter:'none'}],options);
            const outgoing=copy.animate([{transform:'none',opacity:1},{transform:'translateY('+(-90*direction)+'%)',opacity:0,filter:'blur(2px)'}],{...options,fill:'forwards'});
            Promise.allSettled([incoming.finished,outgoing.finished]).then(()=>copy.remove());
        });
        return true;
    }
    function clearPageReveal() {
        pageReveal?.cancel();
        pageReveal = null;
    }
    function revealPage(shell, main) {
        clearPageReveal();
        if (reducedMotion() || typeof main.animate !== 'function') return;
        const viewport = main.getBoundingClientRect();
        const shellBounds = shell.getBoundingClientRect();
        if (!viewport.width || !viewport.height) return;
        const animations = [];
        let veil = null;
        let revealTop = viewport.top;
        const title = [...main.querySelectorAll('h1:not(.sr-only)')].find(node =>
            !node.closest('[aria-hidden="true"], [inert], dialog, .article-body') && visibleDocument(node, main)
        );
        if (title) {
            const header = title.parentElement;
            const headerRect = header && header.matches('.flex.items-baseline') ? header.getBoundingClientRect() : title.getBoundingClientRect();
            revealTop = Math.max(revealTop, headerRect.bottom);
            animations.push(title.animate([
                {opacity:.72, filter:'blur(1.5px)'},
                {opacity:1, filter:'blur(0px)'}
            ], {duration:200, easing:'cubic-bezier(.22,.75,.22,1)', fill:'both'}));
        }
        const search = [...main.querySelectorAll('input[type="search"]')].find(node =>
            !node.closest('dialog, [aria-hidden="true"], [inert]') && visibleDocument(node, main)
        );
        if (search) {
            const row = search.closest('.tris-mobile-search') || search.parentElement || search;
            revealTop = Math.max(revealTop, row.getBoundingClientRect().bottom);
        }
        if (revealTop < viewport.bottom) {
            const first = main.firstElementChild;
            const surface = first ? getComputedStyle(first).backgroundColor : '';
            const background = surface && surface !== 'transparent' && surface !== 'rgba(0, 0, 0, 0)'
                ? surface : getComputedStyle(main).backgroundColor;
            veil = document.createElement('div');
            veil.className = 'tris-page-reveal';
            veil.setAttribute('aria-hidden', 'true');
            Object.assign(veil.style, {
                top: (revealTop - shellBounds.top) + 'px',
                left: (viewport.left - shellBounds.left) + 'px',
                width: viewport.width + 'px',
                height: (viewport.bottom - revealTop) + 'px',
                backgroundColor: background
            });
            shell.appendChild(veil);
            const fade = veil.animate([{opacity:.16},{opacity:0}], {
                duration:160, easing:'ease-out', fill:'both'
            });
            animations.push(fade);
            fade.finished.then(()=>veil?.remove(),()=>veil?.remove());
        }
        if (!animations.length) return;
        let done = false;
        const clean = () => {
            if (done) return;
            done = true;
            animations.forEach(animation=>animation.cancel());
            veil?.remove();
            if (pageReveal === handle) pageReveal = null;
        };
        const handle = {cancel:clean};
        pageReveal = handle;
        Promise.allSettled(animations.map(animation=>animation.finished)).then(clean);
    }

    // Shared surfaces: a whole collection opens as a folder, then a single article opens as paper.
    let docSnapshot = null;
    let docReturn = null;
    let collectionReturn = null;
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
                if (/^(?:wire:|x-|x:|@|:|on)/i.test(attr.name) || ['id','name','href','for','autofocus','tabindex','data-tris-doc','data-tris-collection','data-tris-doc-mode'].includes(attr.name)) el.removeAttribute(attr.name);
            }
            if (el.tagName === 'IMG') el.loading='eager';
        }
        return copy;
    }
    function captureGrid(main, category, nodes) {
        const viewport = bounds(main);
        const wrapper = category.firstElementChild;
        const header = wrapper ? [...wrapper.children].filter(el=>!el.querySelector('[data-tris-doc-mode="card"], [data-tris-collection]') && visibleDocument(el,main)) : [];
        const pieces = [...header,...nodes.slice(0,12)].map(node=>({
            id:node.dataset.trisDoc || node.dataset.trisCollection || null,
            rect:bounds(node), copy:staticCopy(node)
        }));
        return {viewport,pieces};
    }
    function captureCollections(main,root) {
        const cards=[...root.querySelectorAll('[data-tris-collection]')].filter(node=>visibleDocument(node,main));
        return {path:pendingPage?.from?.url || location.pathname+location.search,scrollTop:main.scrollTop,
            collections:cards.map(node=>({id:node.dataset.trisCollection,rect:bounds(node),copy:staticCopy(node)})),
            grid:captureGrid(main,root,cards)};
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
        const root = main.querySelector('[data-tris-knowledge-root]');
        if (root) return captureCollections(main,root);
        const category = main.querySelector('[data-tris-knowledge-category]');
        if (!category) return null;
        const nodes = [...category.querySelectorAll('[data-tris-doc-mode="card"]')].filter(node=>visibleDocument(node,main));
        const path = pendingPage?.from?.url || location.pathname+location.search;
        return {categoryId:category.dataset.trisKnowledgeCategory,path,scrollTop:main.scrollTop,grid:captureGrid(main,category,nodes),docs:nodes.map(node=>({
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
        const options={duration:300,easing:docEasing,fill:'both'};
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
        const options = {duration:280,easing:docEasing,fill:'both'};
        const animations = [
            flight.animate([{transform:'translate('+(left-dest.left)+'px,'+(top-dest.top)+'px) scale('+scale+')'},{transform:'none'}],options),
            main.animate([{opacity:.72,transform:'scale(.965)'},{opacity:1,transform:'none'}],{duration:280,easing:docEasing,fill:'both'})
        ];
        return trackMotion(animations,()=>{flight.remove();target.style.visibility=oldVisibility;});
    }
    function folderClip(rect,viewport,radius=24) {
        return 'inset('+Math.max(0,rect.top-viewport.top)+'px '+Math.max(0,viewport.right-rect.right)+'px '+Math.max(0,viewport.bottom-rect.bottom)+'px '+Math.max(0,rect.left-viewport.left)+'px round '+radius+'px)';
    }
    function folderOpen(shell,main,category,source,grid) {
        const viewport=bounds(main);
        if (!viewport.width || !source.rect.width) return false;
        const layer=gridBackdrop(shell,main,grid,source.id);
        const oldPosition=main.style.position, oldZ=main.style.zIndex;
        main.style.position='relative';main.style.zIndex='29';
        const oldBackground=shell.style.backgroundColor;
        shell.style.backgroundColor='#F5F5F5';
        const options={duration:320,easing:docEasing,fill:'both'};
        const animations=[main.animate([
            {clipPath:folderClip(source.rect,viewport)},
            {clipPath:'inset(0px 0px 0px 0px round 0px)'}
        ],options)];
        if (layer) animations.push(layer.animate([{transform:'scale(1)',opacity:1},{transform:'scale(.965)',opacity:0}],options));
        const r=source.rect,sr=bounds(shell);
        const cover=document.createElement('div');
        cover.className='tris-folder-cover';
        cover.setAttribute('aria-hidden','true');cover.inert=true;
        Object.assign(cover.style,{left:(r.left-sr.left)+'px',top:(r.top-sr.top)+'px',width:r.width+'px',height:r.height+'px'});
        Object.assign(source.copy.style,{width:'100%',height:'100%',margin:'0',transform:'none'});
        cover.append(source.copy);shell.append(cover);
        animations.push(cover.animate([
            {opacity:1,transform:'scale(1)'},
            {opacity:0,transform:'scale(1.035)',offset:.55},
            {opacity:0,transform:'scale(1.035)'}
        ],options));
        const wrapper=category.firstElementChild;
        if (wrapper) for (const el of [...wrapper.children].filter(el=>!el.querySelector('[data-tris-doc-mode="card"]'))) {
            animations.push(el.animate([{opacity:0,transform:'translateY(5px)'},{opacity:1,transform:'none'}],{duration:240,easing:docEasing,fill:'both'}));
        }
        const cards=[...category.querySelectorAll('[data-tris-doc-mode="card"]')].filter(el=>visibleDocument(el,main));
        cards.forEach(el=>{
            animations.push(el.animate([{opacity:0,transform:'translateY(8px) scale(.98)'},{opacity:1,transform:'none'}],
                {duration:260,easing:docEasing,fill:'both'}));
        });
        return trackMotion(animations,()=>{layer?.remove();cover.remove();main.style.position=oldPosition;main.style.zIndex=oldZ;shell.style.backgroundColor=oldBackground;});
    }
    function folderClose(shell,main,target,snapshot) {
        if (!snapshot.grid) return false;
        const viewport=bounds(main), r=bounds(target);
        const layer=gridBackdrop(shell,main,snapshot.grid,null);
        if (!layer) return false;
        // Keep the outgoing page as one surface, not three independently flying documents.
        const oldZ=layer.style.zIndex;
        layer.style.zIndex='29';
        const options={duration:280,easing:docEasing,fill:'both'};
        const animations=[
            layer.animate([{clipPath:'inset(0px 0px 0px 0px round 0px)',opacity:1},
                {clipPath:folderClip(r,snapshot.grid.viewport),opacity:1,offset:.7},
                {clipPath:folderClip(r,snapshot.grid.viewport),opacity:0}],options),
            target.animate([{opacity:.5,transform:'scale(.98)'},{opacity:1,transform:'none'}],options)
        ];
        return trackMotion(animations,()=>{layer.style.zIndex=oldZ;layer.remove();});
    }
    function revealFolders(shell,main,snapshot) {
        const category=main.querySelector('[data-tris-knowledge-category]');
        const root=main.querySelector('[data-tris-knowledge-root]');
        if (category && snapshot?.collections) {
            const source=snapshot.collections.find(item=>item.id===category.dataset.trisKnowledgeCategory);
            if (source) {
                collectionReturn={id:source.id,path:snapshot.path,scrollTop:snapshot.scrollTop};
                const back=shell.querySelector('[data-tris-page-actions] a[aria-label="Назад"]');
                if (back) {
                    const saved=new URL(snapshot.path,location.origin), original=new URL(back.href,location.href);
                    if (saved.origin===location.origin && saved.pathname===original.pathname) back.href=saved.pathname+saved.search;
                }
                return folderOpen(shell,main,category,source,snapshot.grid);
            }
        }
        if (root && snapshot?.categoryId) {
            if(collectionReturn?.id===snapshot.categoryId && collectionReturn.path===location.pathname+location.search) main.scrollTop=collectionReturn.scrollTop;
            const target=[...root.querySelectorAll('[data-tris-collection]')].find(el=>el.dataset.trisCollection===snapshot.categoryId && visibleDocument(el,main));
            collectionReturn=null;
            if(target) return folderClose(shell,main,target,snapshot);
        }
        return false;
    }
    function revealDocuments(shell, main, snapshot) {
        if (!snapshot || reducedMotion() || typeof main.animate !== 'function') return false;
        if (revealFolders(shell,main,snapshot)) return true;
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

    // Survives Livewire navigation while the software keyboard is open.
    const keyboardState = {width: window.innerWidth, height: window.innerHeight, open: false, nativeOpen: false};

    function mount() {
        const shell = document.querySelector('.tris-app-shell');
        const main = shell?.querySelector(':scope > main');
        if (!main) { clearDocumentFlights(); docSnapshot = null; docReturn = null; collectionReturn = null; clearPageReveal(); dispose(); mountedMain = null; previousPage = null; previousSection = null; pendingPage = null; returnPositions.clear(); clickedBack = null; return; }
        if (main === mountedMain) return;
        dispose();
        mountedMain = main;
        const currentPage = pageState();
        const from = pendingPage?.from || previousPage;
        const currentKey = currentPage && positionKey(currentPage.url);
        const returning = !!(pendingPage?.restore && currentKey && pendingPage.target === currentKey && returnPositions.has(currentKey));
        if (returning) {
            const top = returnPositions.get(currentKey);
            main.scrollTop = top;
            // Livewire and the browser can restore scroll during the first paint.
            // Reapply once, unless the user has already started interacting.
            let interrupted = false;
            const stop = () => { interrupted = true; };
            for (const event of ['pointerdown', 'wheel', 'touchstart', 'keydown']) {
                main.addEventListener(event, stop, {once:true, passive:true});
            }
            requestAnimationFrame(() => requestAnimationFrame(() => {
                if (!interrupted && mountedMain === main && positionKey(location.href) === currentKey) main.scrollTop = top;
                for (const event of ['pointerdown', 'wheel', 'touchstart', 'keydown']) main.removeEventListener(event, stop);
            }));
        } else if (pendingPage && from && currentPage && from.path !== currentPage.path) {
            if (!revealShiftEntrance(main, shiftEntrance) && !revealDocuments(shell, main, docSnapshot)) revealPage(shell, main);
        }
        docSnapshot = null;
        shiftEntrance = null;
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
        let keyboardFrame = 0;
        function keyboard() {
            if (controller.signal.aborted) return;
            const input = document.activeElement;
            const typing = !!input?.matches?.('input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]):not([type=reset]):not([type=file]):not([readonly]):not([disabled]),textarea:not([readonly]):not([disabled]),[contenteditable=true],[contenteditable=plaintext-only]');
            const unzoomed = !viewport || Math.abs(viewport.scale - 1) < .02;
            const height = Math.min(window.innerHeight, unzoomed && viewport ? viewport.height : window.innerHeight);
            if (Math.abs(keyboardState.width - window.innerWidth) > 30) {
                keyboardState.width = window.innerWidth;
                keyboardState.height = height;
                keyboardState.open = false;
            }
            // Android adjustResize can shrink innerHeight and visualViewport together.
            // Compare against the last full-height viewport as well as the visual gap.
            const shrunk = unzoomed && (keyboardState.height - height > 120 || window.innerHeight - height > 120);
            const wasOpen = keyboardState.open || shell.dataset.keyboardOpen === 'true';
            const open = keyboardState.nativeOpen || (shrunk && (typing || wasOpen));
            if (!open && !typing && unzoomed) keyboardState.height = Math.max(keyboardState.height, height);
            keyboardState.open = open;
            shell.dataset.keyboardOpen = String(open);
            // Compensate only for an overlay IME. adjustResize already shrinks innerHeight.
            const gap = open && unzoomed && viewport
                ? Math.max(0, window.innerHeight - viewport.offsetTop - viewport.height)
                : 0;
            if (main.querySelector('[data-tris-global-search]')) {
                shell.style.setProperty('--tris-search-ime-gap', Math.round(gap) + 'px');
            } else {
                shell.style.removeProperty('--tris-search-ime-gap');
            }
            const requestForm = main.querySelector('.tris-request-form:has(.tris-composer-actions)');
            if (requestForm) {
                shell.style.setProperty('--tris-request-ime-gap', Math.round(gap) + 'px');
            } else {
                shell.style.removeProperty('--tris-request-ime-gap');
            }
            if (wasOpen && !open) {
                show();
                last = Math.max(0, surface.scrollTop);
                direction = 0;
                if (frame) cancelAnimationFrame(frame);
                frame = 0;
            }
        }
        function scheduleKeyboard() {
            if (keyboardFrame) cancelAnimationFrame(keyboardFrame);
            keyboardFrame = requestAnimationFrame(() => { keyboardFrame = 0; keyboard(); });
        }
        // Optional native events; viewport measurement also works without the plugin.
        function nativeShow() { keyboardState.nativeOpen = true; keyboard(); }
        function nativeHide() { keyboardState.nativeOpen = false; keyboard(); }
        window.addEventListener('keyboardWillShow', nativeShow, opts);
        window.addEventListener('keyboardDidShow', nativeShow, opts);
        window.addEventListener('keyboardDidHide', nativeHide, opts);
        window.addEventListener('resize', keyboard, opts);
        viewport?.addEventListener('resize', keyboard, opts);
        viewport?.addEventListener('scroll', scheduleKeyboard, opts);
        document.addEventListener('focusin', keyboard, opts);
        document.addEventListener('focusout', scheduleKeyboard, opts);
        shell.addEventListener('focusin', e => { if(e.target.closest?.('.tris-dock')) show(); }, opts);
        const selected = shell.querySelector('.tris-dock [aria-current=page]');
        const section = selected?.getAttribute('aria-label');
        const track = shell.querySelector('.tris-dock-track');
        const scroll = shell.querySelector('.tris-dock-scroll');
        const pills = [...(track?.querySelectorAll('[data-dock-route]') || [])];
        const outgoing = pills.find(item => item.getAttribute('aria-label') === previousSection);
        const animations = [];
        const duration = 200;
        const easing = 'cubic-bezier(.22,.61,.36,1)';
        const measure = () => {
            pills.forEach(pill => {
                const label = pill.querySelector('.tris-dock-label');
                if (!label?.firstElementChild) return;
                label.style.setProperty('--tris-label-width', Math.ceil(label.firstElementChild.getBoundingClientRect().width) + 'px');
            });
        };
        const syncActionGrid = () => {
            if (!track || !scroll) return;
            const tr = track.getBoundingClientRect(), sr = scroll.getBoundingClientRect();
            const left = Math.max(tr.left, sr.left + scroll.clientLeft + 4);
            const right = Math.min(tr.right, sr.right - 4);
            if (right <= left) return;
            shell.style.setProperty('--tris-nav-track-width', Math.floor(right - left) + 'px');
            shell.style.setProperty('--tris-nav-track-center', ((left + right) / 2) + 'px');
        };
        syncActionGrid();
        const gridObserver = typeof ResizeObserver === 'function' && track ? new ResizeObserver(syncActionGrid) : null;
        gridObserver?.observe(track);
        if (gridObserver && scroll) gridObserver.observe(scroll);
        scroll?.addEventListener('scroll', syncActionGrid, opts);
        const centerSelected = () => {
            syncActionGrid();
            if (!selected || !scroll || scroll.scrollWidth <= scroll.clientWidth) return;
            scroll.scrollLeft = Math.max(0,selected.offsetLeft + selected.offsetWidth / 2 - scroll.clientWidth / 2);
            syncActionGrid();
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
        dispose = () => {gridObserver?.disconnect();controller.abort(); if(frame)cancelAnimationFrame(frame); if(keyboardFrame)cancelAnimationFrame(keyboardFrame); animations.forEach(animation=>animation.cancel());};
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount,{once:true}); else mount();
    document.addEventListener('livewire:navigating',()=>{
        pendingPage = {...pendingPage, from:pendingPage?.from || previousPage || pageState()};
        rememberPosition(pendingPage.from, mountedMain);
        clearDocumentFlights();
        docSnapshot = captureDocuments();
        clearPageReveal();
        dispose(); mountedMain = null;
    });
    document.addEventListener('livewire:navigate', event => {
        const target = positionKey(event.detail?.url || location.href);
        shiftEntrance = target?.split('?')[0] === '/shift-plan' ? captureShiftEntrance() : null;
        const history = !!event.detail?.history;
        const live = pageState();
        // On popstate, the address bar may already point at the destination
        // while the outgoing DOM is still mounted.
        const from = history && live && positionKey(live.url) === target
            ? previousPage || live : live || previousPage;
        pendingPage = {from, target, restore:history || (!!clickedBack && clickedBack === target)};
        clickedBack = null;
    });
    document.addEventListener('livewire:navigated',mount);
})();

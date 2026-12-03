// One continuous card: interpolate the white surface, image and unchanged title.
const DURATION = 400;
const EASING = 'cubic-bezier(.22,.75,.22,1)';
const box = el => {
    const {left, top, width, height} = el.getBoundingClientRect();
    return {left, top, width, height};
};
const relative = (rect, origin) => ({...rect, left: rect.left-origin.left, top: rect.top-origin.top});
const px = rect => Object.fromEntries(Object.entries(rect).map(([key,value]) => [key, value+'px']));
const visible = rect => rect.width > 0 && rect.height > 0;
const intersects = (a,b) => a.left < b.left+b.width && a.left+a.width > b.left && a.top < b.top+b.height && a.top+a.height > b.top;

function visualCopy(el) {
    const copy = el.cloneNode(true);
    copy.querySelectorAll('template,script,style,dialog').forEach(node => node.remove());
    for (const node of [copy,...copy.querySelectorAll('*')]) {
        for (const attr of [...node.attributes]) {
            if (/^(wire:|x-|x:|@|:|on)/i.test(attr.name) || ['id','href','autofocus','data-guide-target','data-inventory-product','data-inventory-card'].includes(attr.name)) node.removeAttribute(attr.name);
        }
        if (node.tagName === 'IMG') node.loading = 'eager';
    }
    copy.inert = true;
    copy.setAttribute('aria-hidden','true');
    return copy;
}

function typography(from,to) {
    const style = getComputedStyle(from);
    for (const prop of ['fontFamily','fontSize','fontWeight','fontStyle','lineHeight','letterSpacing','textAlign','color','overflowWrap','whiteSpace']) {
        to.style[prop] = style[prop];
    }
}

export function trisInventory() {
    let root, overlay, disposed = false;
    const animations = new Set(), hidden = new Map();
    const hide = el => {
        if (!el || hidden.has(el)) return;
        hidden.set(el,el.style.visibility);
        el.style.visibility = 'hidden';
    };
    const restore = el => {
        if (!hidden.has(el)) return;
        el.style.visibility = hidden.get(el);
        hidden.delete(el);
    };
    const cleanup = () => {
        for (const animation of animations) animation.cancel();
        animations.clear();
        for (const el of [...hidden.keys()]) restore(el);
        overlay?.remove();
        overlay = null;
    };
    const animate = (el,frames,options={}) => {
        const motion = el.animate(frames,{duration:DURATION,easing:EASING,fill:'forwards',...options});
        animations.add(motion);
        return motion;
    };
    const wait = (...motions) => Promise.all(motions.filter(Boolean).map(motion => motion.finished.catch(()=>{})));
    return {
        screen:'catalog', product:null, choice:null, quantity:1, busy:false, scrollPosition:0,
        init() {
            root = this.$el;
            const requested = new URLSearchParams(location.search).get('product');
            if (!requested || !/^\d+$/.test(requested)) return;
            this.$nextTick(() => {
                if (disposed) return;
                const card = [...root.querySelectorAll('[data-inventory-card]')].find(el => el.dataset.inventoryCard === requested);
                if (!card) return;
                try {
                    const item = JSON.parse(card.dataset.inventoryProduct);
                    this.product = item;
                    this.choice = item.variants[0]?.key;
                    this.quantity = 1;
                    this.screen = 'product';
                } catch { /* Missing or stale product: keep the catalog visible. */ }
            });
        },
        destroy() { disposed = true; cleanup(); },
        get variants() { return this.product?.variants ?? []; },
        get groups() {
            const keys = [...new Set(this.variants.flatMap(v => Object.keys(v.attributes || {})))];
            return keys.map(key => ({key, values:[...new Set(this.variants.map(v => v.attributes?.[key]).filter(Boolean))]}));
        },
        get currentVariant() { return this.variants.find(v => v.key === this.choice); },
        changeOption(key,value) {
            const candidates = this.variants.filter(v => v.attributes?.[key] === value);
            if (!candidates.length) return;
            const previous = this.currentVariant?.attributes || {};
            const score = v => Object.keys(previous).filter(k => k !== key && previous[k] === v.attributes?.[k]).length;
            candidates.sort((a,b) => score(b)-score(a));
            this.choice = candidates[0].key;
        },
        openProduct(card) {
            const item = JSON.parse(card.dataset.inventoryProduct);
            return this.move('product',item,card);
        },
        async move(next,item=null,clickedCard=null) {
            if (disposed || this.busy || this.screen === next) return;
            this.busy = true;
            const previous = this.screen;
            const main = root.closest('main');
            const host = root.closest('.tris-app-shell') || document.body;
            const id = item?.id ?? this.product?.id;
            const panel = name => root.querySelector('[data-inventory-panel="'+name+'"]');
            const findCard = name => [...(panel(name)?.querySelectorAll('[data-inventory-card]') ?? [])].find(el => el.dataset.inventoryCard === String(id));
            const shared = id && ((previous === 'catalog' && next === 'product') || (previous === 'product' && next === 'catalog'));
            const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (previous === 'catalog') this.scrollPosition = main?.scrollTop ?? 0;
            const switchScreen = async () => {
                if (disposed) return;
                if (item) { this.product = item; this.choice = item.variants[0]?.key; this.quantity = 1; }
                this.screen = next;
                await this.$nextTick();
                if (main) main.scrollTo({top:next === 'catalog' ? this.scrollPosition : 0,behavior:'instant'});
            };
            try {
                const source = shared ? (clickedCard || findCard(previous)) : null;
                if (!source || !main || reduced || typeof source.animate !== 'function') {
                    await switchScreen();
                    return;
                }
                const sourceArt = source.querySelector('[data-inventory-photo]');
                const sourceTitle = source.querySelector('[data-inventory-title]');
                const before = panel(previous);
                const viewport = box(main), from = box(source);
                if (!sourceArt || !sourceTitle || !visible(from) || !intersects(from,viewport)) {
                    await switchScreen();
                    return;
                }
                const fromArt = relative(box(sourceArt),from), fromTitle = relative(box(sourceTitle),from);

                // Keep the old page visible while the destination is laid out.
                overlay = document.createElement('div');
                overlay.className = 'tris-inventory-motion-overlay';
                overlay.setAttribute('aria-hidden','true');
                Object.assign(overlay.style,px(viewport));
                typography(root,overlay);
                const backdrop = document.createElement('div');
                backdrop.className = 'tris-inventory-motion-backdrop';
                const oldPage = visualCopy(before);
                const sourceIndex = [...before.querySelectorAll('[data-inventory-card]')].indexOf(source);
                // The copy has its Alpine/Livewire identifiers removed; visual cards remain in order.
                const oldCard = oldPage.querySelectorAll('.tris-inventory-card')[sourceIndex];
                if (oldCard) oldCard.style.visibility = 'hidden';
                Object.assign(oldPage.style,px(relative(box(before),viewport)),{position:'absolute',margin:'0',maxWidth:'none'});
                backdrop.append(oldPage);
                overlay.append(backdrop);

                const flight = document.createElement('div');
                flight.className = 'tris-inventory-motion-card';
                Object.assign(flight.style,px(relative(from,viewport)));
                typography(source,flight);
                const art = visualCopy(sourceArt), title = visualCopy(sourceTitle);
                Object.assign(art.style,px(fromArt),{position:'absolute',margin:'0',aspectRatio:'auto',maxWidth:'none'});
                Object.assign(title.style,px(fromTitle),{position:'absolute',margin:'0',height:'auto'});
                typography(sourceTitle,title);
                flight.append(art,title);
                const sourceDetails = source.querySelector('[data-inventory-details]');
                let closingDetails;
                if (sourceDetails) {
                    closingDetails = visualCopy(sourceDetails);
                    Object.assign(closingDetails.style,px(relative(box(sourceDetails),from)),{position:'absolute',margin:'0'});
                    flight.append(closingDetails);
                }
                overlay.append(flight);
                host.append(overlay);
                await switchScreen();
                if (disposed) return;

                const target = findCard(next);
                const targetArt = target?.querySelector('[data-inventory-photo]');
                const targetTitle = target?.querySelector('[data-inventory-title]');
                if (!target || !targetArt || !targetTitle || !visible(box(target))) return;

                // Both pages are ready before the animation starts. The actual destination
                // stays hidden underneath the moving card until the final frame.
                const to = box(target);
                const toArt = relative(box(targetArt),to), toTitle = relative(box(targetTitle),to);
                const details = target.querySelector('[data-inventory-details]');
                hide(target);
                hide(details);

                const moveCard = animate(flight,[px(relative(from,viewport)),px(relative(to,viewport))]);
                const moveArt = animate(art,[px(fromArt),px(toArt)]);
                const moveTitle = animate(title,[
                    px({left:fromTitle.left,top:fromTitle.top,width:fromTitle.width}),
                    px({left:toTitle.left,top:toTitle.top,width:toTitle.width})
                ]);
                const fadePage = animate(backdrop,[{opacity:1},{opacity:0}],{easing:'ease-out'});
                const fadeDetails = closingDetails && animate(closingDetails,[{opacity:1},{opacity:0}],{duration:120,easing:'ease-out'});
                await wait(moveCard,moveArt,moveTitle,fadePage,fadeDetails);
                if (disposed) return;

                // Atomic handoff: the card matches the destination's measured geometry.
                restore(target);
                overlay.remove();
                overlay = null;
                if (details) {
                    const reveal = animate(details,[{opacity:0,transform:'translateY(6px)'},{opacity:1,transform:'translateY(0)'}],{duration:130,easing:'ease-out'});
                    restore(details);
                    await wait(reveal);
                }
            } catch (error) {
                console.warn('TRIS inventory transition skipped',error);
                if (this.screen !== next && !disposed) await switchScreen();
            } finally {
                cleanup();
                this.busy = false;
            }
        },
        async add() {
            if (!this.currentVariant || this.busy) return;
            this.busy = true;
            try { await this.$wire.addToCart(this.choice,this.quantity); }
            finally { this.busy = false; }
            await this.move('catalog');
        },
        back() {
            if (this.busy || disposed) return;
            if (this.screen !== 'catalog') this.move('catalog');
            else if (window.Livewire?.navigate) window.Livewire.navigate(root.dataset.backUrl);
            else location.href = root.dataset.backUrl;
        }
    };
}

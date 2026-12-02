// Same-page shared image transition for transparent product cutouts.
const easing = 'cubic-bezier(.22,.75,.22,1)';
const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

function staticCopy(node) {
    const copy = node.cloneNode(true);
    copy.querySelectorAll('script,style,template,dialog').forEach(el => el.remove());
    for (const el of [copy, ...copy.querySelectorAll('*')]) {
        for (const attr of [...el.attributes]) {
            if (/^(wire:|x-|x:|@|:|on)/i.test(attr.name) || ['id','data-inventory-card','data-inventory-product','tabindex','href','autofocus'].includes(attr.name)) el.removeAttribute(attr.name);
        }
        if (el.tagName === 'IMG') el.loading = 'eager';
    }
    copy.inert = true;
    copy.setAttribute('aria-hidden','true');
    return copy;
}

function animate(el, frames, options) {
    if (typeof el?.animate !== 'function') return null;
    return el.animate(frames, options);
}

export function trisInventory() {
    let root, activeFlight, activeVeil, disposed = false;
    const cleanup = () => {
        activeFlight?.remove();
        activeVeil?.remove();
        activeFlight = activeVeil = null;
    };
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
            const id = item?.id ?? this.product?.id;
            const panel = name => root.querySelector('[data-inventory-panel="'+name+'"]');
            const findCard = name => [...(panel(name)?.querySelectorAll('[data-inventory-card]') ?? [])].find(el => el.dataset.inventoryCard === String(id));
            const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
            const duration = next === 'catalog' ? 350 : 450;
            const shared = !reduced && id && ((previous === 'catalog' && next === 'product') || (previous === 'product' && next === 'catalog'));
            if (previous === 'catalog') this.scrollPosition = main?.scrollTop ?? 0;
            let targetPhoto, oldRect, outgoingPhoto;
            const photoIn = card => card?.querySelector('[data-inventory-photo]');
            const switchScreen = async () => {
                if (item) { this.product = item; this.choice = item.variants[0]?.key; this.quantity = 1; }
                this.screen = next;
                await this.$nextTick();
                if (main) main.scrollTo({ top: next === 'catalog' ? this.scrollPosition : 0, behavior:'instant' });
            };
            try {
                // Capture the outgoing screen before Alpine changes its visibility.
                // Keep it above the new screen until the full transition has finished.
                if (!reduced && main) {
                    const before = panel(previous);
                    const viewport = main.getBoundingClientRect();
                    const panelRect = before?.getBoundingClientRect();
                    if (panelRect?.width && panelRect?.height) {
                        const source = shared ? (clickedCard || findCard(previous)) : null;
                        const sourcePhoto = photoIn(source);
                        oldRect = sourcePhoto?.getBoundingClientRect();
                        const veil = document.createElement('div');
                        veil.className = 'tris-inventory-veil';
                        veil.setAttribute('aria-hidden','true');
                        Object.assign(veil.style,{left:viewport.left+'px',top:viewport.top+'px',width:viewport.width+'px',height:viewport.height+'px'});
                        const old = staticCopy(before);
                        Object.assign(old.style,{position:'absolute',margin:0,left:(panelRect.left-viewport.left)+'px',top:(panelRect.top-viewport.top)+'px',width:panelRect.width+'px'});
                        if (oldRect?.width && oldRect?.height) {
                            const flight = staticCopy(sourcePhoto);
                            flight.classList.add('tris-inventory-flight');
                            Object.assign(flight.style,{left:oldRect.left+'px',top:oldRect.top+'px',width:oldRect.width+'px',height:oldRect.height+'px',aspectRatio:'auto'});
                            const index = [...before.querySelectorAll('[data-inventory-photo]')].indexOf(sourcePhoto);
                            const copyPhoto = old.querySelectorAll('[data-inventory-photo]')[index];
                            if (copyPhoto) {
                                outgoingPhoto = copyPhoto;
                                outgoingPhoto.style.visibility = 'hidden';
                            }
                            activeFlight = flight;
                        }
                        veil.appendChild(old);
                        document.body.appendChild(veil);
                        activeVeil = veil;
                        if (activeFlight) document.body.appendChild(activeFlight);
                    }
                }
                await switchScreen();
                if (disposed) return;
                const incoming = panel(next);
                targetPhoto = shared ? photoIn(findCard(next)) : null;
                let rect = targetPhoto?.getBoundingClientRect();
                if (activeFlight && (!rect?.width || !rect?.height)) {
                    await frame();
                    targetPhoto = photoIn(findCard(next));
                    rect = targetPhoto?.getBoundingClientRect();
                }
                if (activeFlight && rect?.width && rect?.height) {
                    targetPhoto.style.visibility = 'hidden';
                    const flight = activeFlight;
                    const image = targetPhoto.querySelector('img');
                    if (image?.decode) await Promise.race([image.decode().catch(()=>{}),delay(200)]);
                    if (disposed) return;
                    rect = targetPhoto.getBoundingClientRect();
                    const scale = Math.min(rect.width/oldRect.width, rect.height/oldRect.height);
                    const dx = rect.left + (rect.width-oldRect.width*scale)/2-oldRect.left;
                    const dy = rect.top + (rect.height-oldRect.height*scale)/2-oldRect.top;
                    const destination = 'translate3d('+dx+'px,'+dy+'px,0) scale('+scale+')';
                    const motion = animate(flight,[{transform:'translate3d(0,0,0) scale(1)'},{transform:destination}],{duration,easing,fill:'forwards'});
                    const fade = animate(activeVeil,[{opacity:1},{opacity:0}],{duration,easing,fill:'forwards'});
                    const details = incoming?.querySelector('[data-inventory-details]');
                    const reveal = details && animate(details,[{opacity:0,transform:'translateY(8px)'},{opacity:1,transform:'translateY(0)'}],{duration,easing});
                    if (motion && fade) await Promise.all([motion.finished.catch(()=>{}),fade.finished.catch(()=>{}),reveal?.finished.catch(()=>{})]);
                    else {
                        flight.style.transition = 'transform '+duration+'ms '+easing;
                        activeVeil.style.transition = 'opacity '+duration+'ms '+easing;
                        await frame();
                        flight.style.transform = destination;
                        activeVeil.style.opacity = '0';
                        await delay(duration);
                    }
                    // Restore the real image and remove its flight in the same frame.
                } else if (activeVeil) {
                    if (outgoingPhoto) outgoingPhoto.style.visibility = '';
                    activeFlight?.remove();
                    activeFlight = null;
                    const fade = animate(activeVeil,[{opacity:1},{opacity:0}],{duration:240,easing,fill:'forwards'});
                    if (fade) await fade.finished.catch(()=>{});
                    else {
                        activeVeil.style.transition = 'opacity 240ms '+easing;
                        await frame();
                        activeVeil.style.opacity = '0';
                        await delay(240);
                    }
                }
            } catch(error) {
                console.warn('TRIS inventory transition skipped',error);
                if (this.screen !== next && !disposed) await switchScreen();
            } finally {
                if (targetPhoto) targetPhoto.style.visibility = '';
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

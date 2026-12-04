// Expand the real catalog article in place. No clone, second product panel or image handoff.
const DURATION = 400;
const EASING = 'cubic-bezier(.22,.75,.22,1)';
const box = el => {
    const {left,top,width,height} = el.getBoundingClientRect();
    return {left,top,width,height};
};
const px = rect => Object.fromEntries(Object.entries(rect).map(([key,value]) => [key,Math.max(key === 'width' || key === 'height' ? 0 : -Infinity,value)+'px']));
const artSize = rect => ({width:rect.width,height:rect.height});
const reducedMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

export function trisInventory() {
    let root, main, disposed = false, resizeHandler, cartObserver;
    const motions = new Set();
    const cancelMotions = () => {
        for (const motion of motions) motion.cancel();
        motions.clear();
    };
    const catalog = () => root?.querySelector('[data-inventory-panel="catalog"]');
    const cardById = id => [...(catalog()?.querySelectorAll('[data-inventory-card]') ?? [])].find(el => el.dataset.inventoryCard === String(id));
    const destination = (card, art) => {
        const bounds = box(main || root);
        const panel = box(catalog());
        const dock = root.querySelector('.tris-inventory-actions');
        const dockTop = dock?.getBoundingClientRect().top;
        const pageInset = parseFloat(getComputedStyle(root).paddingTop) || 42;
        const top = Math.max(0,bounds.top)+Math.min(pageInset,Math.max(16,bounds.height*.15));
        const bottom = Math.min(innerHeight,bounds.top+bounds.height, dockTop > top ? dockTop-18 : Infinity);
        const width = Math.max(1,panel.width);
        const available = Math.max(1,bottom-top);
        if (!card || !art) return {left:panel.left,top,width,height:available};
        // Measure the real expanded article without the animation's fixed height.
        const cardCss = card.style.cssText, artCss = art.style.cssText;
        const rect = {left:panel.left,top,width,height:available};
        try {
            Object.assign(card.style,px(rect),{height:'auto',maxHeight:'none'});
            Object.assign(art.style,px(expandedArt(rect)));
            const natural = Math.ceil(card.getBoundingClientRect().height);
            return {...rect,height:Math.min(available,Math.max(1,natural))};
        } finally {
            card.style.cssText = cardCss;
            art.style.cssText = artCss;
        }
    };
    const expandedArt = rect => {
        const side = Math.max(1,Math.min(248,rect.width-28));
        return {width:side,height:side};
    };
    const run = (el,from,to) => {
        if (!el || reducedMotion() || typeof el.animate !== 'function') return null;
        const motion = el.animate([px(from),px(to)],{duration:DURATION,easing:EASING,fill:'both'});
        motions.add(motion);
        return motion;
    };
    return {
        screen:'catalog', product:null, choice:null, quantity:1, busy:false, submitting:false, scrollPosition:0, cartCount:0,
        openId:null, catalogMuted:false, detailsVisible:false, cardStyle:{}, artStyle:{}, slotStyle:{},
        init() {
            root = this.$el;
            main = root.closest('main');
            this.syncCartCount();
            if (typeof MutationObserver === 'function') {
                cartObserver = new MutationObserver(() => this.syncCartCount());
                cartObserver.observe(root,{attributes:true,attributeFilter:['data-inventory-cart-count']});
            }
            resizeHandler = () => {
                if (disposed || this.busy || this.openId === null || !catalog()) return;
                const card = cardById(this.openId);
                const art = card?.querySelector('[data-inventory-photo]');
                if (!card || !art) return;
                const end = destination(card,art);
                this.cardStyle = px(end);
                this.artStyle = px(expandedArt(end));
            };
            window.addEventListener('resize',resizeHandler);
            const requested = new URLSearchParams(location.search).get('product');
            if (!requested || !/^\d+$/.test(requested)) return;
            this.$nextTick(() => {
                if (!disposed) {
                    const card = cardById(requested);
                    if (card) this.openProduct(card);
                }
            });
        },
        destroy() {
            disposed = true;
            cancelMotions();
            window.removeEventListener('resize',resizeHandler);
            cartObserver?.disconnect();
        },
        syncCartCount() {
            if (disposed || !root) return;
            this.cartCount = Math.max(0,Number(root.dataset.inventoryCartCount) || 0);
            if (this.cartCount === 0 && this.screen === 'cart' && !this.busy) {
                this.move('catalog');
            }
        },
        get actionMode() {
            if (this.screen === 'cart' && this.cartCount > 0) return 'cart';
            return this.catalogMuted ? 'product' : 'catalog';
        },
        get actionText() {
            if (this.actionMode === 'product') return 'В корзину';
            if (this.actionMode === 'cart') return this.submitting ? 'Отправляем…' : 'Отправить';
            return 'Корзина';
        },
        get actionCount() {
            if (this.actionMode === 'product') return this.quantity;
            return this.actionMode === 'catalog' ? this.cartCount : 0;
        },
        async primaryAction() {
            if (disposed || this.busy) return;
            this.syncCartCount();
            if (this.actionMode === 'catalog') {
                if (this.cartCount > 0) await this.move('cart');
            } else if (this.actionMode === 'product') {
                await this.add();
            } else if (this.screen === 'cart' && this.cartCount > 0) {
                this.busy = true;
                this.submitting = true;
                try {
                    await this.$wire.submit();
                } finally {
                    this.submitting = false;
                    this.busy = false;
                    this.syncCartCount();
                }
            }
        },
        isOpen(id) { return this.openId !== null && this.openId === String(id); },
        get variants() { return this.product?.variants ?? []; },
        get groups() {
            const keys = [...new Set(this.variants.flatMap(v => Object.keys(v.attributes || {})))];
            return keys.map(key => ({key,values:[...new Set(this.variants.map(v => v.attributes?.[key]).filter(Boolean))]}));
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
        async openProduct(card) {
            if (disposed || this.busy || this.openId !== null || !card) return;
            let item;
            try { item = JSON.parse(card.dataset.inventoryProduct); } catch { return; }
            const art = card.querySelector('[data-inventory-photo]');
            const slot = card.closest('[data-inventory-slot]');
            if (!art || !slot) return;
            this.busy = true;
            const from = box(card), fromArt = artSize(box(art));
            this.scrollPosition = main?.scrollTop ?? 0;
            this.product = item;
            this.choice = item.variants[0]?.key;
            this.quantity = 1;
            this.slotStyle = {height:box(slot).height+'px'};
            this.cardStyle = px(from);
            this.artStyle = px(fromArt);
            this.openId = String(item.id);
            this.catalogMuted = true;
            try {
                await this.$nextTick();
                if (disposed) return;
                const to = destination(card,art), toArt = expandedArt(to);
                const moves = [run(card,from,to),run(art,fromArt,toArt)].filter(Boolean);
                await Promise.all(moves.map(motion => motion.finished.catch(()=>{})));
                if (disposed) return;
                this.cardStyle = px(to);
                this.artStyle = px(toArt);
                await this.$nextTick();
                cancelMotions();
                this.detailsVisible = true;
                this.screen = 'product';
            } catch (error) {
                console.warn('TRIS inventory expansion failed',error);
                this.resetExpansion();
            } finally {
                cancelMotions();
                this.busy = false;
            }
        },
        resetExpansion() {
            this.detailsVisible = false;
            this.catalogMuted = false;
            this.openId = null;
            this.cardStyle = {};
            this.artStyle = {};
            this.slotStyle = {};
            this.product = null;
            this.choice = null;
            this.quantity = 1;
            this.screen = 'catalog';
        },
        async closeProduct() {
            if (disposed || this.busy || this.openId === null) return;
            this.busy = true;
            const card = cardById(this.openId);
            const slot = card?.closest('[data-inventory-slot]');
            const art = card?.querySelector('[data-inventory-photo]');
            try {
                this.detailsVisible = false;
                this.catalogMuted = false;
                if (card && slot && art) {
                    card.scrollTop = 0;
                    if (main) main.scrollTop = this.scrollPosition;
                    const from = box(card), to = box(slot);
                    const fromArt = artSize(box(art));
                    const style = getComputedStyle(card);
                    const side = Math.max(1,to.width-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight));
                    const toArt = {width:side,height:side};
                    const moves = [run(card,from,to),run(art,fromArt,toArt)].filter(Boolean);
                    await Promise.all(moves.map(motion => motion.finished.catch(()=>{})));
                    if (disposed) return;
                    this.cardStyle = px(to);
                    this.artStyle = px(toArt);
                    await this.$nextTick();
                }
            } catch (error) {
                console.warn('TRIS inventory collapse failed',error);
            } finally {
                if (!disposed) {
                    this.resetExpansion();
                    await this.$nextTick();
                    if (main) main.scrollTop = this.scrollPosition;
                }
                cancelMotions();
                this.busy = false;
            }
        },
        async move(next) {
            if (disposed || this.busy || this.screen === next) return;
            if (this.openId !== null) {
                if (next === 'catalog') await this.closeProduct();
                return;
            }
            if (next !== 'catalog' && next !== 'cart') return;
            if (next === 'cart' && Math.max(0,Number(root.dataset.inventoryCartCount) || 0) === 0) return;
            if (this.screen === 'catalog') this.scrollPosition = main?.scrollTop ?? 0;
            this.screen = next;
            await this.$nextTick();
            if (main) main.scrollTop = next === 'catalog' ? this.scrollPosition : 0;
        },
        async add() {
            if (!this.currentVariant || this.busy) return;
            this.busy = true;
            const variantKey = this.currentVariant.key;
            const requestedQuantity = this.quantity;
            try {
                const count = await this.$wire.addToCart(variantKey,requestedQuantity);
                if (Number.isInteger(count)) this.cartCount = count;
                else this.syncCartCount();
            }
            catch (error) {
                console.warn('TRIS inventory add failed',error);
                return;
            } finally { this.busy = false; }
            await this.closeProduct();
        },
        back() {
            if (this.busy || disposed) return;
            if (this.openId !== null) this.closeProduct();
            else if (this.screen !== 'catalog') this.move('catalog');
            else if (window.Livewire?.navigate) window.Livewire.navigate(root.dataset.backUrl);
            else location.href = root.dataset.backUrl;
        }
    };
}

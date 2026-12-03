// Native shared-element transition of the entire inventory card, including its title.
export function trisInventory() {
    let root, activeTransition, disposed = false;
    const namedCards = new Set();
    const clearNames = () => {
        for (const card of namedCards) card.style.removeProperty('view-transition-name');
        namedCards.clear();
        document.documentElement.classList.remove('tris-inventory-transition');
    };
    const nameCard = card => {
        if (!card) return;
        card.style.setProperty('view-transition-name','tris-inventory-card');
        namedCards.add(card);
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
        destroy() { disposed = true; activeTransition?.skipTransition(); clearNames(); },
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
            const shared = id && ((previous === 'catalog' && next === 'product') || (previous === 'product' && next === 'catalog'));
            const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (previous === 'catalog') this.scrollPosition = main?.scrollTop ?? 0;
            const switchScreen = async () => {
                if (disposed) return;
                if (item) { this.product = item; this.choice = item.variants[0]?.key; this.quantity = 1; }
                this.screen = next;
                await this.$nextTick();
                if (main) main.scrollTop = next === 'catalog' ? this.scrollPosition : 0;
            };
            try {
                const source = shared ? (clickedCard || findCard(previous)) : null;
                if (shared && source && !reduced && typeof document.startViewTransition === 'function') {
                    // The browser snapshots the real complete card, not a cloned image.
                    // Give the destination the same name only after the old snapshot.
                    document.documentElement.classList.add('tris-inventory-transition');
                    nameCard(source);
                    activeTransition = document.startViewTransition(async () => {
                        source.style.removeProperty('view-transition-name');
                        await switchScreen();
                        if (!disposed) nameCard(findCard(next));
                    });
                    await activeTransition.finished;
                } else {
                    // A direct switch on older WebViews avoids a visible artificial splice.
                    await switchScreen();
                }
            } catch (error) {
                console.warn('TRIS inventory transition skipped',error);
                if (this.screen !== next && !disposed) await switchScreen();
            } finally {
                activeTransition = null;
                clearNames();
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

export function controlMediaGallery() {
    return {
        items: [],
        index: -1,
        failed: false,
        swipe: null,
        trigger: null,
        title: '',

        get current() {
            return this.items[this.index] ?? null;
        },

        open(trigger) {
            this.openGroup(trigger.closest('[data-media-group]'), trigger);
        },

        openFinding(trigger) {
            const groups = [...this.$el.querySelectorAll('[data-media-group]')];
            const group = groups.find(group => group.dataset.mediaGroup === trigger.dataset.findingMedia);
            this.openGroup(group, trigger);
        },

        openGroup(group, trigger) {
            if (!group) return;

            const buttons = [...group.querySelectorAll('[data-control-media]')];
            if (!buttons.length) return;

            this.openItems({ items: buttons.map(button => ({ ...button.dataset })), index: Math.max(0, buttons.indexOf(trigger)), title: group.dataset.mediaTitle, trigger });
        },

        openItems({ items, index = 0, title = '', trigger = null }) {
            if (!items?.length) return;
            this.items = items;
            this.index = Math.min(Math.max(0, index), items.length - 1);
            this.title = title;
            this.trigger = trigger;
            this.failed = false;
            this.$refs.viewer.showModal();
            this.$nextTick(() => this.$refs.viewer.querySelector('[autofocus]')?.focus());
        },

        imageError(event) {
            const fallback = this.current?.fallback_url;
            if (fallback && event.target.getAttribute('src') !== fallback) {
                this.current.url = fallback;
            } else {
                this.failed = true;
            }
        },

        replaceCurrent(event) {
            if (!this.current?.replaceable || !event.target.files?.length) return;
            window.dispatchEvent(new CustomEvent('tris-focus-media-replace', { detail: { key: this.current.key, event } }));
            this.close();
        },

        close() {
            this.$refs.viewer.close();
        },

        reset() {
            this.index = -1;
            this.items = [];
            this.title = '';
            this.failed = false;
            this.cancelSwipe();
            this.trigger?.focus({ preventScroll: true });
            this.trigger = null;
        },

        step(direction) {
            const next = this.index + direction;
            if (next < 0 || next >= this.items.length) return;

            this.failed = false;
            this.index = next;
        },

        handleKey(event) {
            if (event.target.tagName === 'VIDEO') return;
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;

            event.preventDefault();
            this.step(event.key === 'ArrowLeft' ? -1 : 1);
        },

        beginSwipe(event) {
            if (event.pointerType !== 'touch' || !event.isPrimary || this.current?.kind === 'video') return;

            this.swipe = { id: event.pointerId, x: event.clientX, y: event.clientY };
        },

        endSwipe(event) {
            const start = this.swipe;
            this.cancelSwipe();
            if (!start || event.pointerId !== start.id) return;

            const horizontal = event.clientX - start.x;
            const vertical = event.clientY - start.y;
            if (Math.abs(horizontal) >= 48 && Math.abs(horizontal) > Math.abs(vertical) * 1.5) {
                this.step(horizontal < 0 ? 1 : -1);
            }
        },

        cancelSwipe() {
            this.swipe = null;
        },
    };
}

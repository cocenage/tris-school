export function controlMediaGallery() {
    return {
        items: [],
        index: -1,
        failed: false,
        previewUrl: '',
        swipe: null,
        trigger: null,
        title: '',
        closing: false,
        closeTimer: null,
        backdropPress: null,
        ignoreBackdropClick: false,

        get current() {
            return this.items[this.index] ?? null;
        },

        get displayUrl() {
            return this.previewUrl || this.current?.url || '';
        },

        get downloadUrl() {
            if (!this.current?.url || this.current.downloadable === '0') return '';
            const url = new URL(this.current.downloadUrl || this.current.url, window.location.href);
            if (!['http:', 'https:'].includes(url.protocol) || url.origin !== window.location.origin) return '';
            url.searchParams.delete('thumbnail');
            url.searchParams.set('download', '1');
            return url.href;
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
            const viewer = this.$refs.viewer;
            clearTimeout(this.closeTimer);
            this.closeTimer = null;
            this.closing = false;
            delete viewer.dataset.state;
            this.backdropPress = null;
            this.ignoreBackdropClick = false;
            this.items = items;
            this.index = Math.min(Math.max(0, index), items.length - 1);
            this.title = title;
            this.trigger = trigger;
            this.failed = false;
            this.previewUrl = '';
            this.cancelSwipe();
            if (!viewer.open) viewer.showModal();
            this.$nextTick(() => this.$refs.viewer.querySelector('[autofocus]')?.focus());
        },

        imageError(event) {
            const fallback = this.current?.fallbackUrl || this.current?.fallback_url;
            if (fallback && this.displayUrl !== fallback) {
                this.previewUrl = fallback;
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
            const viewer = this.$refs.viewer;
            if (!viewer?.open || this.closing) return;
            this.closing = true;
            viewer.dataset.state = 'closing';
            // Stop video immediately, but retain the media until the exit animation ends.
            viewer.querySelectorAll('video').forEach(video => video.pause());
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                viewer.close();
                return;
            }
            this.closeTimer = setTimeout(() => {
                this.closeTimer = null;
                if (viewer.open) viewer.close();
            }, 180);
        },

        beginBackdropPress(event) {
            if (!event.isPrimary) {
                this.cancelBackdropPress();
                return;
            }
            this.ignoreBackdropClick = false;
            this.backdropPress = { id: event.pointerId, x: event.clientX, y: event.clientY };
        },

        endBackdropPress(event) {
            const start = this.backdropPress;
            this.backdropPress = null;
            if (!start || start.id !== event.pointerId) return;
            if (Math.hypot(event.clientX - start.x, event.clientY - start.y) > 10) {
                this.ignoreBackdropClick = true;
            }
        },

        cancelBackdropPress() {
            this.backdropPress = null;
            this.ignoreBackdropClick = true;
        },

        backdropClick(event) {
            if (this.closing || this.ignoreBackdropClick || event.defaultPrevented) return;
            if (event.target.closest?.('[data-media-viewer-keep], button, a, input, label, select, textarea, video, audio, [role="button"]')) return;
            if (event.target === this.$refs.viewer || event.target.matches?.('[data-media-viewer-backdrop]')) this.close();
        },

        reset() {
            clearTimeout(this.closeTimer);
            this.closeTimer = null;
            this.closing = false;
            if (this.$refs.viewer) delete this.$refs.viewer.dataset.state;
            this.backdropPress = null;
            this.ignoreBackdropClick = false;
            this.index = -1;
            this.items = [];
            this.title = '';
            this.failed = false;
            this.previewUrl = '';
            this.cancelSwipe();
            this.trigger?.focus({ preventScroll: true });
            this.trigger = null;
        },

        step(direction) {
            if (this.closing) return;
            const next = this.index + direction;
            if (next < 0 || next >= this.items.length) return;

            this.$refs?.viewer?.querySelectorAll?.('video')?.forEach(video => video.pause());
            this.failed = false;
            this.previewUrl = '';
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

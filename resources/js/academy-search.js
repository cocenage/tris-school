export function academySearch(options) {
    return {
        focused: false, query: '', hint: 'Найти в Академии',
        words: options.words || ['Найти в Академии'],
        historyKey: options.historyKey,
        allowHistory: options.allowHistory,
        word: 0, length: 0, deleting: false, timer: null,
        debounce: null, historyTimer: null, requestTimeout: null, sequence: 0,
        pending: false, error: false, group: '', history: [], opened: [], recent: [],
        loadingTimer: null, showLoading: false, completedQuery: '', completedGroup: '',
        activeSearch: null,
        recentPending: false, recentError: false, recentSequence: 0,
        keyboardObserver: null, fadeObserver: null, disposed: false, scrollFrame: 0,
        fadeTop: 1, fadeBottom: 1,

        init() {
            const freshMenu = window.__trisFreshMenuEntry === true;
            delete window.__trisFreshMenuEntry;
            if (this.allowHistory) {
                try {
                    const state = JSON.parse(localStorage.getItem(this.historyKey) || '{}');
                    this.history = Array.isArray(state.queries) ? state.queries.filter(value => typeof value === 'string').slice(0, 8) : [];
                    this.opened = Array.isArray(state.opened) ? state.opened.filter(value => value && typeof value.query === 'string' && typeof value.url === 'string').slice(0, 5) : [];
                    const saved = JSON.parse(sessionStorage.getItem(this.historyKey + '-return') || 'null');
                    sessionStorage.removeItem(this.historyKey + '-return');
                    if (!freshMenu && saved && typeof saved.query === 'string' && saved.query.trim().length >= 2) {
                        this.query = saved.query.slice(0, 200);
                        this.group = typeof saved.group === 'string' ? saved.group : '';
                        this.runSearch(this.group, Number(saved.scroll) || 0);
                    }
                } catch {}
            }
            this.startTyping();
            this.$nextTick(() => {
                if (this.disposed) return;
                const surface = this.$refs.resultsScroll;
                if (!surface?.closest('.tris-app-shell')) return;
                this.updateScrollFade();
                if (typeof ResizeObserver === 'function') {
                    this.fadeObserver = new ResizeObserver(() => this.updateScrollFade());
                    this.fadeObserver.observe(surface);
                    Array.from(surface.children).forEach(child => this.fadeObserver.observe(child));
                }
            });

            const shell = this.$el.closest('.tris-app-shell');
            if (shell) {
                let wasOpen = shell.dataset.keyboardOpen === 'true';
                this.keyboardObserver = new MutationObserver(() => {
                    const open = shell.dataset.keyboardOpen === 'true';
                    if (wasOpen && !open && this.focused) this.$refs.searchInput?.blur();
                    wasOpen = open;
                });
                this.keyboardObserver.observe(shell, {attributes: true, attributeFilter: ['data-keyboard-open']});
            }
        },
        destroy() {
            this.disposed = true; this.sequence++; this.recentSequence++;
            [this.timer, this.debounce, this.historyTimer, this.requestTimeout, this.loadingTimer].forEach(clearTimeout);
            this.keyboardObserver?.disconnect();
            this.fadeObserver?.disconnect();
            cancelAnimationFrame(this.scrollFrame);
        },
        updateScrollFade() {
            if (this.disposed) return;
            const surface = this.$refs.resultsScroll;
            if (!surface?.closest('.tris-app-shell')) return;
            // Interpolate the mask opacity over the final 64px instead of
            // switching the entire gradient on/off at a 1px threshold.
            const opacityAtEdge = distance => {
                const t = Math.min(1, Math.max(0, distance / 64));
                return 1 - t * t * (3 - 2 * t);
            };
            this.fadeTop = opacityAtEdge(surface.scrollTop);
            this.fadeBottom = opacityAtEdge(surface.scrollHeight - surface.clientHeight - surface.scrollTop);
        },
        resultsViewport() {
            const surface = this.$refs.resultsScroll;
            return surface?.closest('.tris-app-shell') ? surface : surface?.closest('main');
        },
        // New results start at the top of their independent scroll surface.
        scrollToResults(scrollTop = 0) {
            this.$nextTick(() => {
                if (this.disposed) return;
                cancelAnimationFrame(this.scrollFrame);
                this.scrollFrame = requestAnimationFrame(() => {
                    this.scrollFrame = 0;
                    if (this.disposed) return;
                    const scroll = this.resultsViewport();
                    if (scroll) scroll.scrollTop = Math.max(0, scrollTop);
                    this.updateScrollFade();
                });
            });
        },
        startTyping() {
            clearTimeout(this.timer);
            if (this.focused || this.query.trim()) return;
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
                this.hint = 'Найти в Академии'; return;
            }
            this.word = 0; this.length = this.words[0].length; this.deleting = true;
            this.hint = this.words[0];
            this.timer = setTimeout(() => this.tick(), 2300);
        },
        tick() {
            if (this.disposed || this.focused || this.query.trim()) return;
            const text = this.words[this.word];
            this.hint = text.slice(0, this.length);
            let delay = 75;
            if (!this.deleting && this.length < text.length) this.length++;
            else if (!this.deleting) { this.deleting = true; delay = 2300; }
            else if (this.length > 0) { this.length--; delay = 40; }
            else { this.deleting = false; this.word = (this.word + 1) % this.words.length; delay = 260; }
            this.timer = setTimeout(() => this.tick(), delay);
        },
        focusSearch() {
            this.focused = true; clearTimeout(this.timer);
            if (!this.query.trim()) {
                this.loadRecent();
                this.scrollToResults();
            }
        },
        blurSearch() {
            this.focused = false; this.startTyping();
        },
        setPending(value) {
            if (this.pending === value) return;
            this.pending = value;
            clearTimeout(this.loadingTimer);
            this.showLoading = false;
            if (value) {
                this.loadingTimer = setTimeout(() => {
                    if (!this.disposed && this.pending) this.showLoading = true;
                }, 180);
            }
        },
        canShowResults(serverQuery, serverGroup) {
            if (this.error || this.query.trim().length < 2 || !this.completedQuery) return false;
            if (serverQuery !== this.completedQuery || serverGroup !== this.completedGroup) return false;
            return this.pending || (this.query.trim() === this.completedQuery && this.group === this.completedGroup);
        },
        queueSearch(value) {
            this.query = String(value).slice(0, 200);
            this.group = ''; this.error = false;
            clearTimeout(this.timer); clearTimeout(this.debounce); clearTimeout(this.historyTimer); clearTimeout(this.requestTimeout);
            this.sequence++;
            this.setPending(this.query.trim().length >= 2);
            if (this.query.trim().length < 2) {
                this.completedQuery = ''; this.completedGroup = '';
                this.scrollToResults();
            }
            if (!this.query.trim()) {
                this.setPending(false);
                if (this.focused) this.loadRecent();
                else this.startTyping();
                return;
            }
            if (this.query.trim().length < 2) return;
            this.debounce = setTimeout(() => this.runSearch(), 250);
        },
        async runSearch(group = '', restoreScroll = 0) {
            clearTimeout(this.debounce);
            const value = this.query.trim();
            if (value.length < 2) { this.setPending(false); return; }
            if (this.activeSearch?.query === value && this.activeSearch.group === group && this.activeSearch.seq === this.sequence && !this.error) return;
            if (!this.pending && !this.error && this.completedQuery === value && this.completedGroup === group) return;
            clearTimeout(this.historyTimer); clearTimeout(this.requestTimeout);
            const seq = ++this.sequence;
            this.activeSearch = {query: value, group, seq};
            this.setPending(true); this.error = false; this.group = group;
            if (navigator.onLine === false) { this.setPending(false); this.error = true; this.activeSearch = null; return; }
            this.requestTimeout = setTimeout(() => {
                if (seq === this.sequence) { this.setPending(false); this.error = true; this.activeSearch = null; }
            }, 12000);
            try {
                const recentUrls = this.allowHistory
                    ? this.opened.slice(0, 5).map(item => item.url).filter(url => typeof url === 'string' && url.length <= 2048)
                    : [];
                const response = await this.$wire.$call('runSearch', value, group, recentUrls);
                if (this.disposed || seq !== this.sequence) return;
                clearTimeout(this.requestTimeout);
                this.error = response?.ok !== true;
                if (!this.error) {
                    this.completedQuery = value; this.completedGroup = group;
                }
                this.setPending(false);
                if (!this.error) {
                    this.historyTimer = setTimeout(() => {
                        if (seq === this.sequence) this.saveQuery(value);
                    }, 1000);
                    this.scrollToResults(restoreScroll);
                }
            } catch {
                if (seq === this.sequence) {
                    clearTimeout(this.requestTimeout); this.setPending(false); this.error = true;
                }
            } finally {
                if (this.activeSearch?.seq === seq) this.activeSearch = null;
            }
        },
        enter() {
            if (this.query.trim().length < 2) return;
            this.runSearch(this.group); this.$refs.searchInput?.blur();
        },
        clearQuery() {
            this.queueSearch('');
            this.$refs.searchInput?.focus();
        },
        resetMenu() {
            // A deliberate tap on Menu is not a return to a previous result.
            // Keep the search history, but leave the search session.
            try { sessionStorage.removeItem(this.historyKey + '-return'); } catch {}
            this.focused = false;
            this.queueSearch('');
            this.$refs.searchInput?.blur();
            this.scrollToResults();
        },
        choose(value) {
            this.queueSearch(value); this.runSearch();
        },
        persistHistory() {
            if (!this.allowHistory) return;
            try { localStorage.setItem(this.historyKey, JSON.stringify({queries: this.history, opened: this.opened})); } catch {}
        },
        saveQuery(value = this.query.trim()) {
            if (!this.allowHistory || value.length < 2) return;
            value = value.slice(0, 200);
            this.history = [value, ...this.history.filter(item => item.toLocaleLowerCase() !== value.toLocaleLowerCase())].slice(0, 8);
            this.persistHistory();
        },
        rememberResult(url, query = this.query.trim()) {
            if (!this.allowHistory || query.length < 2 || !url) return;
            this.saveQuery(query);
            this.opened = [{query, url, opened_at: Date.now()}, ...this.opened.filter(item => item.url !== url)].slice(0, 5);
            this.persistHistory();
            this.rememberNavigation(query);
        },
        rememberNavigation(query = this.query.trim()) {
            if (!this.allowHistory || query.length < 2) return;
            this.saveQuery(query);
            try {
                sessionStorage.setItem(this.historyKey + '-return', JSON.stringify({
                    query, group: this.query.trim() ? this.group : '', scroll: this.resultsViewport()?.scrollTop || 0
                }));
            } catch {}
        },
        async loadRecent() {
            if (!this.allowHistory || !this.opened.length || this.recentPending) return;
            const seq = ++this.recentSequence;
            this.recentPending = true; this.recentError = false; this.recent = [];
            try {
                const result = await this.$wire.$call('loadRecent', this.opened.slice(0, 5));
                if (this.disposed || seq !== this.recentSequence) return;
                this.recent = Array.isArray(result) ? result : [];
                if (this.focused && !this.query.trim()) this.scrollToResults();
            } catch {
                if (seq === this.recentSequence) this.recentError = true;
            } finally {
                if (seq === this.recentSequence) this.recentPending = false;
            }
        },
        removeQuery(value) {
            this.history = this.history.filter(item => item !== value); this.persistHistory();
        },
        clearQueries() { this.history = []; this.persistHistory(); },
        clearOpened() {
            this.recentSequence++; this.recentPending = false; this.recentError = false;
            this.opened = []; this.recent = []; this.persistHistory();
        },
        openRecent(item) {
            this.rememberResult(item.url, item.query);
            if (item.full_navigation || !window.Livewire?.navigate) window.location.assign(item.url);
            else window.Livewire.navigate(item.url);
        },
        recentTime(item) {
            if (!item.opened_at) return '';
            const date = new Date(item.opened_at);
            if (!Number.isFinite(date.getTime())) return '';
            const today = new Date();
            if (date.toDateString() === today.toDateString()) return date.toLocaleTimeString('ru-RU', {hour:'2-digit', minute:'2-digit'});
            return date.toLocaleDateString('ru-RU', {day:'numeric', month:'short'});
        },
    };
}

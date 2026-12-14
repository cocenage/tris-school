// Keep the guide outside the HTML attribute so Vite validates ordinary JavaScript.
export function trisSpotlightGuide(config) {
    return {
        open: false,
        seen: config.seen,
        guideKey: config.guideKey,
        eventName: config.eventName,
        steps: config.steps,
        current: 0,
        mandatory: config.mandatory,
        resumeStep: config.resumeStep,
        saving: false,
        saveError: '',
        ready: false,
        replay: false,
        entryKey: config.entryKey,
        quickItems: [],
        quickIndex: 0,
        lockedElements: [],
        focusTimer: null,
        navigationTimer: null,
        unanchored: false,
        focusAttempts: 0,
        moving: false,
        get nativeWidgets() {
            const cap = window.Capacitor;
            return !!document.querySelector('[data-tris-widget-session]') && !!(cap?.Plugins?.TrisWidgets || cap?.isPluginAvailable?.('TrisWidgets'));
        },
        panes: [],
        lastRect: '',
        highlightStyle: '',
        popupStyle: '',
        reduced: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        init() {
            this.onOpen = event => {
                if (!this.open && !this.saving) this.start();
                if (this.open || this.saving) event.preventDefault();
            };
            this.onClose = event => { if (this.open || this.eventName === 'open-guide') this.close(!this.mandatory && (event.detail?.save ?? true)); };
            this.onReposition = () => { if (this.open) window.requestAnimationFrame(() => this.measure()); };
            window.addEventListener(this.eventName, this.onOpen);
            window.addEventListener('close-guide', this.onClose);
            window.addEventListener('resize', this.onReposition);
            window.addEventListener('scroll', this.onReposition, true);
            this.observer = new MutationObserver(this.onReposition);
            this.observer.observe(document.body, { childList: true, subtree: true });
            if (typeof ResizeObserver !== 'undefined') this.popupObserver = new ResizeObserver(() => {
                if (this.open) window.requestAnimationFrame(() => this.measure());
            });
            this.$nextTick(() => {
                if (this.$refs.popup) this.popupObserver?.observe(this.$refs.popup);
            });
            if (this.mandatory) {
                try {
                    const raw = sessionStorage.getItem(this.entryKey);
                    sessionStorage.removeItem(this.entryKey);
                    const intent = raw ? JSON.parse(raw) : null;
                    if (intent && Date.now() >= intent.stamp && Date.now() - intent.stamp < 60000) {
                        this.$nextTick(() => this.start(intent));
                    }
                } catch {}
            } else if (!this.mandatory && config.autoStart && !this.seen) {
                this.autoTimer = window.setTimeout(() => this.start(), 350);
            }
        },
        destroy() {
            window.removeEventListener(this.eventName, this.onOpen);
            window.removeEventListener('close-guide', this.onClose);
            window.removeEventListener('resize', this.onReposition);
            window.removeEventListener('scroll', this.onReposition, true);
            window.clearTimeout(this.autoTimer);
            window.clearTimeout(this.focusTimer);
            window.clearTimeout(this.navigationTimer);
            this.unlockPage();
            this.observer?.disconnect();
            this.popupObserver?.disconnect();
        },
        lockPage() {
            if (!this.mandatory) return;
            this.lockedElements = [...document.querySelectorAll('.tris-app-shell > main, [data-tris-dock]')].filter(el => !el.inert);
            this.lockedElements.forEach(el => { el.inert = true; });
        },
        unlockPage() {
            this.lockedElements.forEach(el => { el.inert = false; });
            this.lockedElements = [];
        },
        start(intent = null) {
            if (!this.steps.length || this.open || this.saving) return;
            if (this.mandatory) {
                const url = new URL(location.href);
                if (url.searchParams.has('guide')) {
                    url.searchParams.delete('guide');
                    history.replaceState(history.state, '', url.pathname + url.search + url.hash);
                }
            }
            if (this.mandatory && Number.isInteger(intent?.progress)) this.resumeStep = Math.max(this.resumeStep, Math.min(this.steps.length, intent.progress));
            this.replay = this.mandatory && this.resumeStep >= this.steps.length;
            const requested = Number.isInteger(intent?.current) ? intent.current : null;
            const fallback = this.mandatory && !this.replay ? Math.min(this.resumeStep, this.steps.length - 1) : 0;
            this.current = requested !== null && requested >= 0 && requested < this.steps.length && (this.replay || requested <= this.resumeStep) ? requested : fallback;
            this.saveError = '';
            this.popupStyle = 'width:min(340px,calc(100vw - 32px));left:16px;bottom:calc(80px + env(safe-area-inset-bottom,0px))';
            this.open = true;
            this.lockPage();
            this.$nextTick(() => {
                if (this.mandatory) this.$refs.popup?.querySelector('button')?.focus({preventScroll:true});
                this.focusStep();
            });
        },
        stepTarget() {
            const step = this.steps[this.current];
            const primary = document.querySelector('[data-guide-target=' + step.target + ']');
            if (primary && primary.getBoundingClientRect().width > 0 && primary.getBoundingClientRect().height > 0) return primary;
            return this.focusAttempts >= 4 && step.fallback ? document.querySelector('[data-guide-target=' + step.fallback + ']') : primary;
        },
        focusStep() {
            window.clearTimeout(this.focusTimer);
            this.lastRect = '';
            this.ready = false;
            this.unanchored = false;
            this.panes = [];
            this.highlightStyle = 'display:none';
            this.focusAttempts = 0;
            const step = this.steps[this.current];
            if (this.mandatory && step.url && new URL(step.url, location.origin).pathname !== location.pathname) {
                try {
                    sessionStorage.setItem(this.entryKey, JSON.stringify({stamp: Date.now(), current: this.current, progress: this.resumeStep}));
                    this.moving = true;
                    // Deliberate route changes only, never submission of operational forms.
                    if (window.Livewire?.navigate) {
                        this.navigationTimer = window.setTimeout(() => {
                            if (this.open && this.moving) location.assign(step.url);
                        }, 3000);
                        window.Livewire.navigate(step.url);
                    } else location.assign(step.url);
                    return;
                } catch {
                    this.moving = false;
                    this.saveError = 'Не удалось открыть раздел. Закрой обучение и продолжи позже.';
                    return;
                }
            }
            this.moving = false;
            this.quickItems = step.demo === 'quick' ? [...document.querySelectorAll('[data-dock-quick]')].map(link => ({
                title: link.getAttribute('aria-label'),
                items: [...(document.getElementById(link.dataset.dockQuick)?.querySelectorAll('[role=menuitem]:not([hidden])') || [])].map(item => (item.innerText.trim() || item.textContent.trim()).replace(/\s+/g,' ')).filter(Boolean),
            })) : [];
            this.quickIndex = Math.max(0, this.quickItems.findIndex(group => group.title === 'Трис'));
            const attempt = () => {
                if (!this.open || this.moving) return;
                this.focusAttempts++;
                window.dispatchEvent(new CustomEvent('guide-step-target', { detail: step.target }));
                const target = this.stepTarget();
                if (target) {
                    target.scrollIntoView({ behavior: this.reduced ? 'instant' : 'smooth', block: 'center', inline: 'nearest' });
                    this.measure();
                }
                if (!this.ready && this.focusAttempts < 12) this.focusTimer = window.setTimeout(attempt, 200);
                else if (!this.ready && this.mandatory) this.showWithoutTarget();
            };
            this.$nextTick(attempt);
        },
        showWithoutTarget() {
            if (this.unanchored) return;
            this.unanchored = true;
            this.ready = true;
            this.lastRect = '';
            this.highlightStyle = 'display:none';
            this.panes = [{top:0,left:0,width:window.innerWidth,height:window.innerHeight}];
            this.popupStyle = 'width:min(340px,calc(100vw - 32px));left:50%;top:50%;transform:translate(-50%,-50%)';
        },
        measure() {
            if (!this.open || this.moving) return;
            const target = this.stepTarget();
            const rect = target?.getBoundingClientRect();
            const visible = !!rect && rect.width > 0 && rect.height > 0 && rect.bottom > 0 && rect.top < window.innerHeight;
            if (!visible) {
                this.ready = this.unanchored;
                if (this.mandatory && this.focusAttempts >= 12) this.showWithoutTarget();
                return;
            }
            this.unanchored = false;
            this.ready = true;
            const height = this.$refs.popup?.offsetHeight || 210;
            const signature = [this.current, rect.left, rect.top, rect.right, rect.bottom, window.innerWidth, window.innerHeight, height].join(':');
            if (signature === this.lastRect) return;
            this.lastRect = signature;
            const left = Math.max(0, rect.left - 6);
            const top = Math.max(0, rect.top - 6);
            const right = Math.min(window.innerWidth, rect.right + 6);
            const bottom = Math.min(window.innerHeight, rect.bottom + 6);
            this.panes = [
                { top: 0, left: 0, width: window.innerWidth, height: top },
                { top: bottom, left: 0, width: window.innerWidth, height: window.innerHeight - bottom },
                { top, left: 0, width: left, height: bottom - top },
                { top, left: right, width: window.innerWidth - right, height: bottom - top },
            ];
            this.highlightStyle = `top:${top}px;left:${left}px;width:${right - left}px;height:${bottom - top}px`;
            const width = Math.min(340, window.innerWidth - 32);
            const popupLeft = Math.max(16, Math.min(window.innerWidth - width - 16, (left + right - width) / 2));
            const preferredPopupTop = window.innerHeight - bottom >= top
                ? bottom + 12 : top - height - 12;
            const maxPopupTop = Math.max(16, window.innerHeight - height - 16);
            const popupTop = Math.max(16, Math.min(maxPopupTop, preferredPopupTop));
            this.popupStyle = `width:${width}px;left:${popupLeft}px;top:${popupTop}px`;
        },
        async next() {
            if (this.moving || this.saving || (this.mandatory && !this.ready)) return;
            if (this.mandatory && !this.replay && this.current >= this.resumeStep) {
                this.saving = true;
                this.saveError = '';
                try {
                    const response = await fetch(config.academyEndpoint, {
                        method: 'POST', credentials: 'same-origin', cache: 'no-store',
                        headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content ?? ''},
                        body: JSON.stringify({lesson: this.steps[this.current].id}),
                    });
                    const result = await response.json();
                    if (!response.ok || !result.ok || result.progress < this.current + 1) throw new Error('not confirmed');
                    this.resumeStep = result.progress;
                    this.seen = result.complete;
                    if (result.complete) window.dispatchEvent(new Event('tris:academy-guide-completed'));
                } catch {
                    this.saveError = 'Не удалось сохранить шаг. Проверь подключение и повтори.';
                    return;
                } finally {
                    this.saving = false;
                }
            }
            if (!this.open) return;
            if (this.current === this.steps.length - 1) return this.close(!this.mandatory);
            this.current++;
            this.focusStep();
        },
        back() {
            if (this.current === 0 || this.moving || this.saving) return;
            this.current--;
            this.focusStep();
        },
        close(save = true) {
            this.open = false;
            this.panes = [];
            this.moving = false;
            window.clearTimeout(this.focusTimer);
            window.clearTimeout(this.navigationTimer);
            this.unlockPage();
            if (this.mandatory) { try { sessionStorage.removeItem(this.entryKey); } catch {} }
            if (this.mandatory) window.dispatchEvent(new Event('tris:academy-guide-closed'));
            if (this.mandatory || !save || this.seen) return;
            this.seen = true;
            fetch(config.seenEndpoint, {
                method: 'POST', credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                },
                body: JSON.stringify({ guide_key: this.guideKey }),
            }).catch(() => {});
        }
    };
}

// Acknowledge the manual launch, or preserve it across a reload before Alpine is ready.
export function openAcademyGuide(target = window, doc = document) {
    const event = new target.Event('open-tris-guide', {cancelable:true});
    if (!target.dispatchEvent(event)) return true;
    const host = doc.querySelector('[data-tris-academy-guide]');
    if (!host?.dataset.guideEntryKey || !host.dataset.guideHome) return false;
    try {
        target.sessionStorage.setItem(host.dataset.guideEntryKey, JSON.stringify({stamp:Date.now()}));
        target.location.assign(host.dataset.guideHome);
        return true;
    } catch { return false; }
}

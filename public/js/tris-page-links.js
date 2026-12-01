(() => {
    if (window.__trisPageLinks) return;
    window.__trisPageLinks = true;

    function notify(message, type = 'success') {
        if (document.querySelector('[data-tris-toast]')) {
            window.dispatchEvent(new CustomEvent('toast', {detail:{type,title:message,duration:1800}}));
            return;
        }
        let node = document.getElementById('tris-link-feedback');
        if (!node) {
            node = document.createElement('div');
            node.id = 'tris-link-feedback';
            node.setAttribute('role', 'status');
            node.style.cssText = 'position:fixed;bottom:calc(80px + env(safe-area-inset-bottom, 0px));left:50%;transform:translateX(-50%);max-width:90vw;z-index:9999;padding:12px 18px;border-radius:14px;background:#111;color:white;font:inherit;pointer-events:none';
            document.body.append(node);
        }
        node.textContent = message;
        clearTimeout(node._hideTimer);
        node._hideTimer = setTimeout(() => node.remove(), 2400);
    }

    function pageUrl() {
        // Never include query parameters, fragments, credentials or unsaved form state.
        const page = new URL(location.href);
        page.search = '';
        page.hash = '';
        page.username = '';
        page.password = '';
        return page.href;
    }

    function copyViaField(url) {
        const field = document.createElement('textarea');
        field.value = url;
        field.readOnly = true;
        field.style.cssText = 'position:fixed;left:0;top:0;width:1px;height:1px;opacity:0;font-size:16px;pointer-events:none';
        const focused = document.activeElement;
        let handled = false;
        // Allow only our temporary URL field through the protected-reader
        // copy handler. Never unblock selection/copy of article text.
        const onCopy = event => {
            if (document.activeElement !== field) return;
            if (event.clipboardData) {
                event.clipboardData.setData('text/plain', url);
                event.preventDefault();
                handled = true;
            }
            event.stopImmediatePropagation();
        };
        const onSelect = event => {
            if (event.target === field) event.stopImmediatePropagation();
        };
        window.addEventListener('copy', onCopy, true);
        window.addEventListener('selectstart', onSelect, true);
        document.body.append(field);
        try {
            field.focus({preventScroll:true});
            field.select();
            field.setSelectionRange(0, url.length);
            return document.execCommand('copy') || handled;
        } finally {
            field.remove();
            window.removeEventListener('copy', onCopy, true);
            window.removeEventListener('selectstart', onSelect, true);
            if (focused instanceof HTMLElement && focused.isConnected) focused.focus({preventScroll:true});
        }
    }

    async function copyPageLink({haptic = false} = {}) {
        const url = pageUrl();
        try {
            let copied = false;
            if (navigator.clipboard?.writeText) {
                try { await navigator.clipboard.writeText(url); copied = true; } catch { /* try legacy clipboard */ }
            }
            if (!copied) copied = copyViaField(url);
            if (!copied) throw new Error('Clipboard unavailable');
            notify('Ссылка скопирована');
            if (haptic) {
                try { navigator.vibrate?.(12); } catch { /* optional feedback */ }
            }
        } catch {
            window.prompt('Скопируйте ссылку на страницу', url);
        }
    }

    document.addEventListener('click', event => {
        if (event.target.closest?.('[data-tris-copy-page]')) void copyPageLink();
    });

    // Persist favorites on the authenticated account, including SPA replacements.
    document.addEventListener('click', async event => {
        const button = event.target.closest?.('[data-favorite-url]');
        if (!button || button.disabled) return;
        const saved = button.dataset.saved !== 'true';
        button.disabled = true;
        try {
            const response = await fetch(button.dataset.favoriteUrl, {
                method: 'PUT', credentials: 'same-origin',
                headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''},
                body: JSON.stringify({saved})
            });
            if (!response.ok) throw new Error('Favorite request failed');
            const result = await response.json();
            if (typeof result.saved !== 'boolean') throw new Error('Invalid response');
            button.dataset.saved = String(result.saved);
            button.setAttribute('aria-pressed', String(result.saved));
            button.setAttribute('aria-label', result.saved ? 'Убрать из избранного' : 'В избранное');
            button.title = button.getAttribute('aria-label');
            notify(result.saved ? 'Добавлено в избранное' : 'Удалено из избранного');
        } catch { notify('Не удалось изменить избранное', 'error'); }
        finally { button.disabled = false; }
    });

    // One delegated long-press recognizer for every visible H1 in the mobile
    // shell, including pages replaced by Livewire. Copy on release so the
    // clipboard action keeps the genuine pointer gesture's activation.
    const HOLD_MS = 500, MOVE_LIMIT = 10;
    let hold = null;
    let suppressClick = null;
    function headingOf(target) {
        const heading = target.closest?.('.tris-app-shell h1');
        if (!heading || heading.closest('[aria-hidden="true"],[inert],dialog') || heading.matches('.sr-only,[data-tris-no-heading-copy]')) return null;
        if (target.closest?.('a,button,input,textarea,select,[contenteditable="true"]')) return null;
        const r = heading.getBoundingClientRect();
        return r.width > 1 && r.height > 1 ? heading : null;
    }
    function cancelHold() {
        if (!hold) return;
        clearTimeout(hold.timer);
        hold.heading.removeAttribute('data-tris-heading-held');
        hold = null;
    }
    document.addEventListener('pointerdown', event => {
        cancelHold();
        suppressClick = null;
        if (!event.isPrimary || event.button !== 0) return;
        const heading = headingOf(event.target);
        if (!heading) return;
        const state = {heading,id:event.pointerId,x:event.clientX,y:event.clientY,start:performance.now(),ready:false,timer:null,url:location.href};
        hold = state;
        state.timer = setTimeout(() => {
            if (hold !== state || !heading.isConnected || location.href !== state.url) { if (hold === state) cancelHold(); return; }
            state.ready = true;
            heading.setAttribute('data-tris-heading-held','true');
        }, HOLD_MS);
    }, {capture:true,passive:true});
    document.addEventListener('pointermove', event => {
        if (!hold || hold.id !== event.pointerId) return;
        if (Math.hypot(event.clientX-hold.x,event.clientY-hold.y)>MOVE_LIMIT) cancelHold();
    }, {capture:true,passive:true});
    document.addEventListener('pointerup', event => {
        if (!hold || hold.id !== event.pointerId) return;
        const state = hold;
        const ready = (state.ready || performance.now()-state.start>=HOLD_MS) && state.heading.isConnected && state.url===location.href &&
            Math.hypot(event.clientX-state.x,event.clientY-state.y)<=MOVE_LIMIT;
        cancelHold();
        if (!ready) return;
        suppressClick = {heading:state.heading,until:performance.now()+750};
        void copyPageLink({haptic:true});
    }, true);
    // A long press must not also open a native text menu or trigger the
    // protected reader's screenshot-style overlay.
    window.addEventListener('contextmenu', event => {
        if (headingOf(event.target)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
    window.addEventListener('selectstart', event => {
        if (headingOf(event.target)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
    document.addEventListener('click', event => {
        if (suppressClick && performance.now() < suppressClick.until && suppressClick.heading.contains(event.target)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            suppressClick = null;
        }
    }, true);
    document.addEventListener('pointercancel', cancelHold, true);
    document.addEventListener('scroll', cancelHold, {capture:true,passive:true});
    document.addEventListener('livewire:navigate', cancelHold);
    document.addEventListener('livewire:navigating', cancelHold);
    document.addEventListener('visibilitychange', cancelHold);
    window.addEventListener('blur', cancelHold);
    window.addEventListener('resize', cancelHold, {passive:true});

    // Capacitor App handles verified HTTPS links delivered by Android.
    const cap = window.Capacitor;
    if (!cap?.isNativePlatform?.()) return;
    const app = cap.Plugins?.App;
    const listen = app?.addListener ? (name, callback) => app.addListener(name, callback) : (name, callback) => cap.addListener('App', name, callback);
    const launch = app?.getLaunchUrl ? () => app.getLaunchUrl() : () => cap.nativePromise('App', 'getLaunchUrl', {});
    if (!app && !(cap.isPluginAvailable?.('App') && cap.addListener && cap.nativePromise)) return;

    function targetOf(raw) {
        try {
            const url = new URL(raw);
            if (url.origin !== location.origin || url.protocol !== 'https:' || url.username || url.password) return null;
            // Only accept same-origin HTTPS links; Telegram login callback is a separate host.
            return url.href;
        } catch { return null; }
    }

    function open(raw, cold = false) {
        const target = targetOf(raw);
        if (!target) return;
        if (cold) {
            try {
                const key = 'tris-consumed-launch-url';
                if (sessionStorage.getItem(key) === target) return;
                sessionStorage.setItem(key, target);
            } catch { /* storage unavailable */ }
        }
        if (target === location.href) return;
        if (cold) location.replace(target);
        else location.assign(target);
    }

    Promise.resolve(listen('appUrlOpen', ({ url }) => open(url))).catch(() => {});
    Promise.resolve(launch()).then((result) => open(result?.url, true)).catch(() => {});
})();

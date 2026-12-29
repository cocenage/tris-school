// DEV-only bridge: same-origin session fetch; CSRF for task actions stays in native memory, never on disk.
(() => {
    if (window.__trisDevWidgets || !['http://127.0.0.1:8765', 'https://academy.trisservice.eu'].includes(location.origin)) return;
    const cap = window.Capacitor;
    if (cap?.getPlatform?.() !== 'android') return;
    const plugin = cap.Plugins?.TrisWidgets;
    if (!plugin && !(cap.isPluginAvailable?.('TrisWidgets') && cap.nativePromise)) return;
    window.__trisDevWidgets = true;
    const call = (method, args = {}) => plugin?.[method] ? plugin[method](args) : cap.nativePromise('TrisWidgets', method, args);
    let generation = 0, pending, loggingOut = false;
    let shortcutRole = null, shortcutRevision = 0;
    const supports = method => typeof plugin?.[method] === 'function' || typeof cap.nativePromise === 'function';
    function syncShortcuts(forceClear = false) {
        if (!supports('syncShortcuts')) return;
        const role = forceClear || loggingOut ? '' : (document.querySelector('[data-tris-widget-session]')?.dataset?.trisWidgetRole ?? '');
        if (role === shortcutRole) return;
        shortcutRole = role;
        const revision = ++shortcutRevision;
        Promise.resolve(call('syncShortcuts', {role})).catch(() => {
            if (shortcutRevision === revision) shortcutRole = null;
        });
    }
    if (supports('getAtmosphere') && supports('setAtmosphere')) {
        window.TrisWidgetAppearance = {
            async getEnabled() { return (await call('getAtmosphere')).enabled === true; },
            async setEnabled(enabled) { return (await call('setAtmosphere',{enabled:enabled === true})).enabled === true; }
        };
    }
    // Optional native setting must never interfere with mounting the profile.
    function bindWidgetAppearance() {
        const panel = document.querySelector('[data-tris-widget-weather-setting]');
        const bridge = window.TrisWidgetAppearance;
        if (!panel || !bridge || panel.dataset.bound === '1') return;
        const button = panel.querySelector('[data-tris-widget-weather-toggle]');
        const track = panel.querySelector('[data-tris-widget-weather-track]');
        const thumb = panel.querySelector('[data-tris-widget-weather-thumb]');
        const error = panel.querySelector('[data-tris-widget-weather-error]');
        if (!button || !track || !thumb || !error) return;
        panel.dataset.bound = '1';
        let enabled = false;
        const paint = value => {
            enabled = value === true;
            button.setAttribute('aria-checked', String(enabled));
            track.style.background = enabled ? '#A7CEF5' : '#E4E4E4';
            thumb.style.transform = enabled ? 'translateX(20px)' : 'translateX(0)';
        };
        Promise.resolve().then(() => bridge.getEnabled()).then(value => {
            if (!panel.isConnected) return;
            paint(value);
            panel.style.display = '';
            button.disabled = false;
            button.addEventListener('click', async () => {
                if (button.disabled) return;
                button.disabled = true;
                error.style.display = 'none';
                try { paint(await bridge.setEnabled(!enabled)); }
                catch { error.style.display = ''; }
                finally { button.disabled = false; }
            });
        }).catch(() => { delete panel.dataset.bound; });
    }
    let consuming = false, navigating = null, navigationTimer = null, pendingHome = null;
    function applyHome(mode) {
        const accepted = !window.dispatchEvent(new CustomEvent('tris:widget-open-home', {
            detail: { mode }, cancelable: true
        }));
        if (accepted) pendingHome = null;
        return accepted;
    }
    function requestHome(mode) {
        // Pulse.vue may still be mounting on a cold start. Keep intent until it is ready.
        pendingHome = mode;
        applyHome(mode);
    }
    window.addEventListener('tris:widget-home-ready', () => {
        if (pendingHome && allowed() && location.pathname === '/home') {
            applyHome(pendingHome);
        }
    });
    function clearNavigation() {
        clearTimeout(navigationTimer);
        navigationTimer = null;
        navigating = null;
        document.documentElement?.classList.remove('tris-widget-navigation');
    }
    function openDestination(result) {
        const shortcut = result?.shortcut;
        if (['search','control','coaching','supervisor','admin'].includes(shortcut) && allowed()) {
            location.assign('/mobile/quick-action/' + shortcut);
            return;
        }
        const path = result?.path;
        if (typeof path !== 'string' || !allowed()) return;
        if (!['/home','/home?widget=planner','/shift-plan'].includes(path) && !/^\/tasks\/[1-9][0-9]{0,17}$/.test(path)) return;
        const home = path === '/home' || path === '/home?widget=planner';
        const mode = path === '/home?widget=planner' ? 'planner' : 'focus';
        if (home && location.pathname === '/home') {
            requestHome(mode);
            return;
        }
        if (location.pathname + location.search === path) {
            return;
        }
        if (window.Livewire?.navigate) {
            navigating = { path, home, mode };
            document.documentElement?.classList.add('tris-widget-navigation');
            // No artificial delay; release the navigation lock if an existing route guard cancels it.
            navigationTimer = setTimeout(clearNavigation, 15000);
            try {
                window.Livewire.navigate(path);
                return;
            } catch {
                clearNavigation();
            }
        }
        // Cold document without the SPA runtime: ordinary authorized navigation.
        location.assign(path);
    }
    function consumeDestination(nativeLaunch = false) {
        // A widget intent may arrive before Android marks the existing WebView visible.
        if (!allowed() || (document.hidden && nativeLaunch !== true) || consuming || navigating) return;
        consuming = true;
        Promise.resolve(call('consumeDestination')).then(openDestination).catch(() => {}).finally(() => { consuming = false; });
    }
    function didNavigate() {
        const target = navigating;
        clearNavigation();
        bindWidgetAppearance();
        syncShortcuts();
        if (target && allowed()) {
            if (target.home && location.pathname === '/home') requestHome(target.mode);
        }
        if (pendingHome && location.pathname !== '/home') pendingHome = null;
        consumeDestination();
        void refresh();
    }
    let chain = Promise.resolve();
    const allowed = () => !loggingOut && !!document.querySelector('[data-tris-widget-session]');
    function enqueue(method, args, token) {
        chain = chain.catch(() => {}).then(() => {
            if (method === 'clear' || token === generation) return call(method, args);
        }).catch(() => {});
        return chain;
    }
    function clear() {
        const token = ++generation;
        pending?.abort();
        pending = undefined;
        return enqueue('clear', {}, token);
    }
    const pick = (item, done = false) => ({
        title: item.title, time: item.time ?? null, url: item.url ?? null, label: item.label ?? null, type: item.type ?? null,
        ...(done ? {done: item.done, kind:item.kind, type_label:item.type_label, overdue:item.overdue,
            id:item.id, editable:item.editable === true, completion_url:item.completion_url ?? null} : {})
    });
    async function refresh() {
        if (!allowed()) return clear();
        if (document.hidden || pending) return;
        const startedAt = String(Date.now());
        const request = new AbortController();
        const token = ++generation;
        pending = request;
        const timeout = setTimeout(() => request.abort(), 15_000);
        try {
            const date = new Intl.DateTimeFormat('sv-SE', {timeZone:'Europe/Rome'}).format(new Date());
            const url = new URL('/focus/pulse', location.origin);
            url.search = new URLSearchParams({focus:'1',planner_date:date,scope:'mine'});
            if (document.querySelector('[data-tris-widget-session]')?.dataset.trisWidgetRole === 'admin') {
                url.searchParams.set('widget_status', '1');
            }
            const response = await fetch(url, {credentials:'same-origin', redirect:'error', cache:'no-store', headers:{Accept:'application/json'}, signal:request.signal});
            if (!response.ok) throw new Error('Snapshot rejected');
            const data = await response.json();
            if (token !== generation || !allowed()) return;
            const projection = {schema_version:data.schema_version,date:data.date,
                widget_weather_demo:data.widget_weather_demo ?? null,
                widget_status:data.widget_status ?? null,
                segments:data.segments.map(({id,text,accent,icon})=>({id,text,accent,icon})),
                focus:{birthday_key:data.focus.birthday_key ?? null,tasks:data.focus.tasks.map(item=>pick(item,true))},
                planner:{date:data.planner.date,scope:data.planner.scope,events:data.planner.events.map(item=>pick(item))}};
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? null;
            await enqueue('publish', {snapshot:JSON.stringify(projection), csrf, startedAt}, token);
        } catch {
            if (token === generation) await clear();
        } finally {
            clearTimeout(timeout);
            if (pending === request) pending = undefined;
        }
    }
    document.addEventListener('submit', event => {
        try {
            const path = new URL(event.target.action, location.origin).pathname;
            if (path === '/logout') { loggingOut = true; syncShortcuts(true); pendingHome = null; clearNavigation(); void clear(); }
        } catch {}
    }, true);
    document.addEventListener('livewire:navigating', () => { void clear(); });
    document.addEventListener('livewire:navigated', didNavigate);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { syncShortcuts(); consumeDestination(); void refresh(); } });
    window.addEventListener('pageshow', () => { syncShortcuts(); consumeDestination(); void refresh(); });
    window.addEventListener('online', () => { void refresh(); });
    window.addEventListener('offline', () => { void clear(); });
    setInterval(refresh, 30_000);
    const init = () => { bindWidgetAppearance(); syncShortcuts(); consumeDestination(); void refresh(); };
    if (plugin?.addListener) Promise.resolve(plugin.addListener('widgetDestination', () => consumeDestination(true))).catch(() => {});
    else if (cap.addListener) Promise.resolve(cap.addListener('TrisWidgets', 'widgetDestination', () => consumeDestination(true))).catch(() => {});
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
})();

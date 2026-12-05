// DEV-only bridge: same-origin session fetch; CSRF for task actions stays in native memory, never on disk.
(() => {
    if (window.__trisDevWidgets || location.origin !== 'http://127.0.0.1:8765') return;
    const cap = window.Capacitor;
    if (cap?.getPlatform?.() !== 'android') return;
    const plugin = cap.Plugins?.TrisWidgets;
    if (!plugin && !(cap.isPluginAvailable?.('TrisWidgets') && cap.nativePromise)) return;
    window.__trisDevWidgets = true;
    const call = (method, args = {}) => plugin?.[method] ? plugin[method](args) : cap.nativePromise('TrisWidgets', method, args);
    let generation = 0, pending, loggingOut = false;
    let opening = false;
    function openDestination(result) {
        const path = result?.path;
        if (opening || typeof path !== 'string' || !allowed()) return;
        if (!['/home','/home?widget=planner','/shift-plan'].includes(path) && !/^\/tasks\/[1-9][0-9]{0,17}$/.test(path)) return;
        opening = true;
        if (location.pathname + location.search === path) location.reload();
        else location.assign(path);
    }
    function consumeDestination() {
        if (allowed()) Promise.resolve(call('consumeDestination')).then(openDestination).catch(() => {});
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
            const response = await fetch(url, {credentials:'same-origin', redirect:'error', cache:'no-store', headers:{Accept:'application/json'}, signal:request.signal});
            if (!response.ok) throw new Error('Snapshot rejected');
            const data = await response.json();
            if (token !== generation || !allowed()) return;
            const projection = {schema_version:data.schema_version,date:data.date,
                segments:data.segments.map(({id,text,accent})=>({id,text,accent})),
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
            if (path === '/logout') { loggingOut = true; void clear(); }
        } catch {}
    }, true);
    document.addEventListener('livewire:navigating', () => { void clear(); });
    document.addEventListener('livewire:navigated', () => { consumeDestination(); void refresh(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { consumeDestination(); void refresh(); } });
    window.addEventListener('pageshow', () => { consumeDestination(); void refresh(); });
    window.addEventListener('online', () => { void refresh(); });
    window.addEventListener('offline', () => { void clear(); });
    setInterval(refresh, 30_000);
    const init = () => { consumeDestination(); void refresh(); };
    if (plugin?.addListener) Promise.resolve(plugin.addListener('widgetDestination', consumeDestination)).catch(() => {});
    else if (cap.addListener) Promise.resolve(cap.addListener('TrisWidgets', 'widgetDestination', consumeDestination)).catch(() => {});
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
})();

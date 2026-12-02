// DEV-only bridge: same-origin session fetch, no cookies or tokens sent to native.
(() => {
    if (window.__trisDevWidgets || location.origin !== 'http://127.0.0.1:8765') return;
    const cap = window.Capacitor;
    if (cap?.getPlatform?.() !== 'android') return;
    const plugin = cap.Plugins?.TrisWidgets;
    if (!plugin && !(cap.isPluginAvailable?.('TrisWidgets') && cap.nativePromise)) return;
    window.__trisDevWidgets = true;
    const call = (method, args = {}) => plugin?.[method] ? plugin[method](args) : cap.nativePromise('TrisWidgets', method, args);
    let generation = 0, pending, loggingOut = false;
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
        title: item.title, time: item.time ?? null, ...(done ? {done: item.done} : {})
    });
    async function refresh() {
        if (!allowed()) return clear();
        if (document.hidden || pending) return;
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
                segments:data.segments.map(({text})=>({text})),
                focus:{tasks:data.focus.tasks.map(item=>pick(item,true))},
                planner:{date:data.planner.date,scope:data.planner.scope,events:data.planner.events.map(item=>pick(item))}};
            await enqueue('publish', {snapshot:JSON.stringify(projection)}, token);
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
    document.addEventListener('livewire:navigated', () => { void refresh(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void refresh(); });
    window.addEventListener('pageshow', () => { void refresh(); });
    window.addEventListener('online', () => { void refresh(); });
    window.addEventListener('offline', () => { void clear(); });
    setInterval(refresh, 30_000);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refresh, {once:true});
    else void refresh();
})();

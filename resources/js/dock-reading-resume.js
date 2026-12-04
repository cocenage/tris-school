// Store only the reading pointer, never article contents or form responses.
export function installDockReadingResume(root = document) {
    const nav = () => root.querySelector('[data-dock-resume-user]');
    const key = () => { const user = nav()?.dataset.dockResumeUser; return user ? 'tris.reading.v1.' + user : null; };
    let active = null, frame = 0, pending = null;
    function load(k) {
        try {
            const item = k && JSON.parse(localStorage.getItem(k) || 'null');
            if (!item || typeof item.path !== 'string' || typeof item.top !== 'number' ||
                !/^\/home\/instructions\/[^/?#]+$/.test(item.path) || !Number.isFinite(item.top)) return null;
            return item;
        } catch (_) { return null; }
    }
    function syncMenu() {
        const item = load(key());
        const row = root.querySelector('[data-dock-reading-resume]');
        const show = !!item && item.path !== location.pathname;
        if (row) {
            row.hidden = !show;
            if (show) {
                row.href = item.path;
                row.querySelector('[data-dock-reading-title]').textContent = String(item.title || 'Инструкция').slice(0, 100);
            }
        }
        for (const element of root.querySelectorAll('[data-dock-reading-dot], [data-dock-reading-divider]')) element.hidden = !show;
    }
    function save() {
        if (!active || !active.main.isConnected || active.path !== location.pathname) return;
        const { main, k, path, title } = active;
        const top = main.scrollTop;
        const range = main.scrollHeight - main.clientHeight;
        try {
            if (range > 120 && top > 80 && top < range - 24) {
                localStorage.setItem(k, JSON.stringify({path, title, top}));
            } else if (load(k)?.path === path) localStorage.removeItem(k);
        } catch (_) {}
    }
    function onScroll() {
        if (frame) return;
        frame = requestAnimationFrame(() => { frame = 0; save(); });
    }
    function detach() {
        save();
        active?.main.removeEventListener('scroll', onScroll);
        if (frame) cancelAnimationFrame(frame);
        active = null; frame = 0;
    }
    function mount() {
        detach();
        const article = root.querySelector('[data-tris-doc-reader]');
        const main = article?.closest('main');
        const k = key();
        if (main && k && /^\/home\/instructions\/[^/?#]+$/.test(location.pathname)) {
            const title = article.querySelector('h1')?.textContent?.trim() || 'Инструкция';
            active = {main, k, path:location.pathname, title};
            const item = pending && pending.path === location.pathname && pending.k === k ? pending : null;
            pending = null;
            if (item) {
                const state = active;
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (active === state) main.scrollTop = Math.max(0, item.top);
                }));
            }
            main.addEventListener('scroll', onScroll, {passive:true});
        } else pending = null;
        syncMenu();
    }
    // Called before navigation, including the continuous hold-and-release path.
    root.addEventListener('tris-dock-resume-reading', () => {
        const k = key(), item = load(k);
        if (item) pending = {...item, k};
    });
    root.addEventListener('livewire:navigating', detach);
    root.addEventListener('livewire:navigated', mount);
    root.addEventListener('visibilitychange', () => { if (document.hidden) save(); });
    window.addEventListener('pagehide', save);
    if (document.readyState === 'loading') root.addEventListener('DOMContentLoaded', mount, {once:true});
    else mount();
}

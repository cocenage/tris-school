// The dock is outside the Livewire request list; refresh from the same
// server count after a read, native push, navigation or returning to the app.
export function installDockNotifications(root = document) {
    if (root.__trisDockNotifications) return;
    root.__trisDockNotifications = true;
    let controller, generation = 0;
    async function refresh() {
        const badge = root.querySelector('[data-tris-request-badge]');
        if (!badge || root.hidden) return;
        const token = ++generation;
        controller?.abort();
        const active = new AbortController();
        controller = active;
        try {
            const response = await fetch(badge.dataset.summaryUrl, {
                credentials:'same-origin', cache:'no-store', redirect:'error',
                headers:{Accept:'application/json'}, signal:active.signal,
            });
            if (token !== generation || !badge.isConnected) return;
            if ([401,403,404].includes(response.status)) { badge.hidden = true; return; }
            if (!response.ok) return;
            const data = await response.json();
            if (token !== generation || !badge.isConnected || !Number.isSafeInteger(data.requests) || data.requests < 0) return;
            badge.textContent = data.requests > 9 ? '9+' : String(data.requests);
            badge.setAttribute('aria-label', 'Непрочитанные заявки: ' + data.requests);
            badge.hidden = data.requests === 0;
        } catch { /* Retain the last confirmed value while offline. */ }
        finally { if (controller === active) controller = null; }
    }
    function cancel() { ++generation; controller?.abort(); controller = null; }
    root.addEventListener('livewire:navigating', cancel);
    root.addEventListener('livewire:navigated', refresh);
    root.addEventListener('visibilitychange', () => { if (!root.hidden) refresh(); });
    window.addEventListener('tris-notifications-changed', refresh);
    window.addEventListener('online', refresh);
    window.addEventListener('pagehide', cancel);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    setInterval(refresh, 60_000);
    if (root.readyState === 'loading') root.addEventListener('DOMContentLoaded', refresh, {once:true});
    else refresh();
}

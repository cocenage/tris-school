<script data-navigate-once>
(() => {
    if (window.trisWebVersionMonitor) return;
    window.trisWebVersionMonitor = true;
    const version = @json(\App\Support\AcademyWebVersion::current());
    const dirty = new Set();
    let checking = false, newer = null, reloading = false;
    document.addEventListener('input', event => {
        if (event.target.matches('input, textarea, select, [contenteditable=true]')) dirty.add(event.target);
    }, true);
    function reloadWhenSafe() {
        for (const element of dirty) if (!element.isConnected) dirty.delete(element);
        if (!newer || dirty.size || reloading) return;
        reloading = true;
        const url = new URL(location.href);
        url.searchParams.set('_tris_v', newer);
        location.replace(url.href);
    }
    async function check() {
        if (checking || reloading || document.hidden) return;
        checking = true;
        try {
            const response = await fetch('/__version?t=' + Date.now(), {cache: 'no-store', credentials: 'same-origin'});
            if (!response.ok) return;
            const data = await response.json();
            if (typeof data.version === 'string' && data.version !== version) {
                newer = data.version;
                reloadWhenSafe();
            }
        } catch (_) {} finally { checking = false; }
    }
    document.addEventListener('livewire:navigated', () => { reloadWhenSafe(); check(); });
    document.addEventListener('visibilitychange', check);
    window.addEventListener('pageshow', check);
    setInterval(check, 60000);
    check();
})();
</script>

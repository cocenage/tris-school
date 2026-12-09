// Active-session notification only. Never transfer a comparison code or claim a login.
(() => {
    if (window.__trisDeviceLinkProbe) return;
    window.__trisDeviceLinkProbe = true;
    const marker = () => document.querySelector('[data-tris-device-probe]');
    let current = null, controller = null, last = 0;
    const clear = () => {
        document.querySelector('[data-tris-device-notice]')?.remove();
    };
    const reset = () => {
        controller?.abort();
        controller = null;
        current = null;
        last = 0;
        clear();
    };
    function render(node, count) {
        if (node.dataset.renderedCount !== undefined) {
            clear();
            // Never interrupt a user entering their comparison code.
            if (Math.min(count, 20) !== Number(node.dataset.renderedCount)
                && ![...document.querySelectorAll('input[name="comparison_code"]')].some(input => input.value.trim())
                && !document.querySelector('[aria-invalid="true"]')) {
                location.reload();
            }
            return;
        }
        if (!count) { clear(); return; }
        let notice = document.querySelector('[data-tris-device-notice]');
        if (!notice) {
            notice = document.createElement('a');
            notice.dataset.trisDeviceNotice = '';
            notice.setAttribute('role', 'status');
            notice.href = node.dataset.devicePage;
            Object.assign(notice.style, {
                position:'fixed', top:'max(12px, env(safe-area-inset-top))', left:'50%',
                transform:'translateX(-50%)', width:'min(92%, 430px)', zIndex:'9999',
                borderRadius:'18px', background:'#fff', color:'#171717', padding:'14px 18px',
                boxShadow:'0 4px 24px #0002', textDecoration:'none', fontSize:'14px', fontWeight:'600'
            });
            document.body.append(notice);
        }
        notice.textContent = 'Запрос на вход по TRIS ID · Открыть';
    }
    async function check(force = false) {
        const node = marker();
        if (!node || document.hidden) { if (!node) reset(); return; }
        if (current !== node) { reset(); current = node; }
        if (controller || (!force && Date.now() - last < 9000)) return;
        if (Date.now() - last < 1500) return;
        last = Date.now();
        const request = new AbortController();
        controller = request;
        const timeout = setTimeout(() => request.abort(), 8000);
        try {
            const response = await fetch(node.dataset.trisDeviceProbe, {
                credentials:'same-origin', cache:'no-store', redirect:'error',
                headers:{Accept:'application/json'}, signal:request.signal
            });
            if (marker() !== node || request.signal.aborted) return;
            if (!response.ok) { clear(); return; }
            const result = await response.json();
            if (marker() !== node || request.signal.aborted) return;
            if (Number.isSafeInteger(result.pending) && result.pending >= 0) render(node, result.pending);
            else clear();
        } catch { if (marker() === node) clear(); }
        finally { clearTimeout(timeout); if (controller === request) controller = null; }
    }
    document.addEventListener('livewire:navigating', reset);
    document.addEventListener('livewire:navigated', () => check(true));
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) reset(); else check(true);
    });
    window.addEventListener('pageshow', () => check(true));
    window.addEventListener('pagehide', reset);
    setInterval(() => check(), 10000);
    check(true);
})();

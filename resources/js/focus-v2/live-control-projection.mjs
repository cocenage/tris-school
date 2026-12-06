// Optional DEV-only view of the existing transfer queue, never a transfer service.
export function createLiveControlProjection(win = globalThis.window) {
    let batch = null;
    const call = (method, args = {}) => {
        if (win?.location?.origin !== 'http://127.0.0.1:8765') return;
        try {
            const cap = win.Capacitor;
            if (cap?.getPlatform?.() !== 'android') return;
            const plugin = cap.Plugins?.TrisWidgets;
            const result = typeof plugin?.[method] === 'function' ? plugin[method](args)
                : cap.isPluginAvailable?.('TrisWidgets') && cap.nativePromise
                    ? cap.nativePromise('TrisWidgets',method,args) : null;
            Promise.resolve(result).catch(() => {});
        } catch { /* Notification failure must not affect media or drafts. */ }
    };
    return {
        update({pending, failed, percent, online}) {
            if (!pending && !failed) {
                if (batch) {
                    call('updateLiveControl',{batch,pending:0,failed:0,percent:0,online:!!online});
                    batch = null;
                }
                return;
            }
            if (!batch) batch = win?.crypto?.randomUUID?.() || ('b-'+Date.now()+'-'+Math.random().toString(36).slice(2));
            call('updateLiveControl', {batch,pending:Math.min(1000,Math.max(0,Math.trunc(pending))),
                failed:Math.min(1000,Math.max(0,Math.trunc(failed))),
                percent:Math.min(99,Math.max(0,Math.trunc(percent))),online:!!online});
        },
        clear() {
            if (!batch) return;
            batch = null;
            call('clearLiveControl');
        },
    };
}

// Device preference: all callers share one gate, independent of Livewire navigation.
const KEY = 'tris.haptics.enabled.v1';
let enabled = true;
try { enabled = localStorage.getItem(KEY) !== '0'; } catch (_) {}
let lastTick = -Infinity;
const native = () => window.Capacitor?.isNativePlatform?.() ? window.Capacitor?.Plugins?.Haptics : null;
function invoke(method, options, fallback) {
    if (!enabled || document.hidden) return;
    try {
        const plugin = native();
        if (typeof plugin?.[method] === 'function') {
            Promise.resolve(plugin[method](options)).catch(() => {});
            return;
        }
        // Older DEV builds and Android browsers: optional, best-effort fallback.
        if (fallback && navigator.vibrate && window.matchMedia('(pointer: coarse)').matches) {
            navigator.vibrate(fallback);
        }
    } catch (_) {}
}
export const trisHaptics = {
    get enabled() { return enabled; },
    setEnabled(value) {
        enabled = !!value;
        try { localStorage.setItem(KEY, enabled ? '1' : '0'); } catch (_) {}
        if (!enabled) {
            try { navigator.vibrate?.(0); } catch (_) {}
        }
        return enabled;
    },
    light() { invoke('impact', {style:'LIGHT'}, 9); },
    selectionStart() { invoke('selectionStart', {}, 0); },
    selectionChanged() {
        const now = performance.now();
        if (!enabled || now - lastTick < 45) return;
        lastTick = now;
        invoke('selectionChanged', {}, 6);
    },
    // End the native selection session even if the user disabled feedback meanwhile.
    selectionEnd() {
        try { Promise.resolve(native()?.selectionEnd?.()).catch(() => {}); } catch (_) {}
    },
    success() { invoke('notification', {type:'SUCCESS'}, [10, 35, 14]); },
    error() { invoke('notification', {type:'ERROR'}, [18, 35, 18]); },
};

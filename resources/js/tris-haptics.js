// Device preference: all callers share one gate, independent of Livewire navigation.
const KEY = 'tris.haptics.enabled.v1';
let enabled = true;
try { enabled = localStorage.getItem(KEY) !== '0'; } catch (_) {}
let lastTick = -Infinity;
let lastPulse = -Infinity;
const native = () => window.Capacitor?.isNativePlatform?.() ? window.Capacitor?.Plugins?.Haptics : null;
function fallback(pattern) {
    if (!enabled || document.hidden) return;
    try {
        if (pattern && navigator.vibrate && window.matchMedia('(pointer: coarse)').matches) navigator.vibrate(pattern);
    } catch (_) {}
}
function invoke(method, options, pattern) {
    if (!enabled || document.hidden) return;
    try {
        const plugin = native();
        if (typeof plugin?.[method] === 'function') {
            Promise.resolve(plugin[method](options)).catch(() => fallback(pattern));
            return;
        }
    } catch (_) {}
    fallback(pattern);
}
function tick(duration, style) {
    // Android actuators can swallow the very short built-in selection/impact
    // patterns. Request a defined pulse instead, without stacking two effects.
    if (window.Capacitor?.getPlatform?.() === 'android' || /Android/i.test(navigator.userAgent)) {
        // Match the notification path that is already audible/tactile on this DEV device.
        // Do not stack notification patterns while sliding across several rows.
        const now = performance.now();
        if (now - lastPulse < 140) return;
        lastPulse = now;
        invoke('notification', {type:'SUCCESS'}, [10, 35, 14]);
    } else {
        invoke('impact', {style}, duration);
    }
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
    light() { tick(32, 'LIGHT'); },
    selectionStart() { lastTick = performance.now(); },
    selectionChanged() {
        const now = performance.now();
        if (!enabled || now - lastTick < 60) return;
        lastTick = now;
        tick(24, 'LIGHT');
    },
    selectionEnd() { lastTick = -Infinity; },
    success() { invoke('notification', {type:'SUCCESS'}, [10, 35, 14]); },
    error() { invoke('notification', {type:'ERROR'}, [18, 35, 18]); },
};

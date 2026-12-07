import { createApp } from 'vue';
import Pulse from './Pulse.vue';
import Journal from './Journal.vue';

let mounted;
let root;
// Only the current authenticated SPA session gets a short-lived in-memory snapshot.
let focusCache = null;
window.addEventListener('profile-avatar-saved', () => { focusCache = null; });
let updatesApp, updatesRoot;

export function unmountUpdates() {
    updatesApp?.unmount();
    updatesApp = undefined;
    updatesRoot = undefined;
}

export function mountUpdates() {
    const next = document.querySelector('[data-tris-updates]');
    if (!next || next === updatesRoot) return;
    unmountUpdates();
    updatesRoot = next;
    updatesApp = createApp(Journal, { endpoint: next.dataset.endpoint, updatesOnly: true });
    updatesApp.mount(next);
}

export function unmountPulse() {
    mounted?.unmount();
    mounted = undefined;
    root = undefined;
}

export function mountPulse() {
    const next = document.querySelector('[data-tris-pulse]');
    if (!next || next === root) return;
    unmountPulse();
    root = next;
    const iconTemplates = Object.fromEntries([...next.querySelectorAll('template[data-focus-icon]')]
        .map(template => [template.dataset.focusIcon, template.innerHTML.trim()]));
    const preludeVisible = !!next.querySelector('[data-focus-prelude]');
    const focusMode = next.dataset.focus === 'true';
    let greeting = [];
    try { greeting = JSON.parse(next.dataset.focusGreeting || '[]'); } catch {}
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const key = focusMode && next.dataset.focusUser && token
        ? JSON.stringify([next.dataset.focusUser, next.dataset.endpoint, token, next.dataset.avatar || '', next.dataset.focusGreeting || '']) : null;
    const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Rome' }).format(new Date());
    if (!key || focusCache?.key !== key || focusCache.snapshot.date !== today || focusCache.expires <= Date.now()) focusCache = null;
    const initialSnapshot = focusCache?.snapshot ? JSON.parse(JSON.stringify(focusCache.snapshot)) : null;
    const rememberSnapshot = value => {
        if (!key || !value?.focus) { focusCache = null; return; }
        const expires = Math.min(Date.now() + 30000, Date.parse(value.valid_until));
        if (!Number.isFinite(expires) || expires <= Date.now()) { focusCache = null; return; }
        // Never retain an expanded team/employee planner projection.
        const { planner, ...todaySnapshot } = value;
        focusCache = { key, expires, snapshot: JSON.parse(JSON.stringify(todaySnapshot)) };
    };
    mounted = createApp(Pulse, { endpoint: next.dataset.endpoint, focusMode, preludeVisible, greeting, initialSnapshot, rememberSnapshot, avatar: next.dataset.avatar || '', iconTemplates, journalEndpoint: next.dataset.journalEndpoint || '' });
    mounted.mount(next);
}

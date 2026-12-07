import { createApp } from 'vue';
import Pulse from './Pulse.vue';
import Journal from './Journal.vue';

let mounted;
let root;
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
    mounted = createApp(Pulse, { endpoint: next.dataset.endpoint, focusMode: next.dataset.focus === 'true', preludeVisible, avatar: next.dataset.avatar || '', iconTemplates, journalEndpoint: next.dataset.journalEndpoint || '' });
    mounted.mount(next);
}

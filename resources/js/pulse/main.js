import { createApp } from 'vue';
import Pulse from './Pulse.vue';

let mounted;
let root;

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
    mounted = createApp(Pulse, { endpoint: next.dataset.endpoint, focusMode: next.dataset.focus === 'true', avatar: next.dataset.avatar || '', iconTemplates, journalEndpoint: next.dataset.journalEndpoint || '' });
    mounted.mount(next);
}

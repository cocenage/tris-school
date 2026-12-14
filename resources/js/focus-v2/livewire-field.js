import { createApp, h, shallowReactive } from 'vue';
import FocusSearchSelect from './FocusSearchSelect.vue';
import FocusDateSelect from './FocusDateSelect.vue';
import CoachingMediaField from './CoachingMediaField.vue';

// The Livewire component owns the data and validation. Vue owns only the
// ignored field subtree (including the teleported selector/calendar).
export function mountLivewireFocusField(host, wire) {
    const target = host.querySelector('[data-focus-field-mount]');
    if (!target) return () => {};
    const read = () => JSON.parse(host.dataset.focusProps || '{}');
    const props = shallowReactive(read());
    const component = host.dataset.focusField === 'media' ? CoachingMediaField : host.dataset.focusField === 'date' ? FocusDateSelect : FocusSearchSelect;
    let pending = false;
    const sync = () => {
        const next = read();
        for (const key of Object.keys(props)) {
            if (!(key in next)) delete props[key];
        }
        Object.assign(props, next);
    };
    const observer = new MutationObserver(sync);
    observer.observe(host, { attributes: true, attributeFilter: ['data-focus-props'] });
    async function change(value) {
        if (pending) return;
        pending = true;
        try {
            if (host.dataset.focusField === 'date') {
                await wire.$set(host.dataset.focusAction, value);
            } else {
                await wire.$call(host.dataset.focusAction, value);
            }
        } finally {
            pending = false;
            sync();
        }
    }
    const app = createApp({
        render() {
            return h(component, {
                ...props,
                onStatus: detail => host.dispatchEvent(new CustomEvent('tris-media-status', {bubbles:true,detail})),
                onSelect: change,
                'onUpdate:modelValue': change,
            });
        },
    });
    app.mount(target);
    return () => {
        observer.disconnect();
        app.unmount();
    };
}

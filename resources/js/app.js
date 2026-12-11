import './bootstrap';
import { trisInventory } from './tris-inventory';
import { controlMediaGallery } from './control-media-gallery';
import { academySearch } from './academy-search';
import { trisSpotlightGuide, openAcademyGuide } from './spotlight-guide';
import { installMobileBottomSheets } from './mobile-bottom-sheet';
import { installDockQuickActions } from './dock-quick-actions';
import { trisHaptics } from './tris-haptics';
import { installDockReadingResume } from './dock-reading-resume';
import { installDockNotifications } from './dock-notifications';

window.TrisHaptics = trisHaptics;
window.TrisOpenAcademyGuide = () => openAcademyGuide();

installDockReadingResume();
installDockQuickActions();
installDockNotifications();
// Focus Control V2 is a standalone Vue document, not a Livewire page.
// Keep the full document boundary so Vue/Alpine and upload lifecycles do not mix.
document.addEventListener('livewire:navigate', event => {
    const url = event.detail?.url;
    if (!url || !/^\/checks\/control\/focus-v2(?:\/|$)/.test(url.pathname)) return;
    event.preventDefault();
    if (event.detail.history) window.location.replace(url.href);
    else window.location.assign(url.href);
});
installMobileBottomSheets();

document.addEventListener('alpine:init', () => {
    window.Alpine.data('controlMediaGallery', controlMediaGallery);
    window.Alpine.data('academySearch', academySearch);
    window.Alpine.data('trisSpotlightGuide', trisSpotlightGuide);
    window.Alpine.data('trisInventory', trisInventory);
    window.Alpine.data('trisFocusField', () => {
        let dispose;
        let destroyed = false;
        return {
            async init() {
                const host = this.$el;
                const wire = this.$wire;
                try {
                    const { mountLivewireFocusField } = await import('./focus-v2/livewire-field.js');
                    if (!destroyed && host.isConnected) dispose = mountLivewireFocusField(host, wire);
                } catch (error) {
                    console.error('Unable to mount Focus field', error);
                    if (!destroyed) {
                        const target = host.querySelector('[data-focus-field-mount]');
                        if (target) target.textContent = 'Не удалось загрузить поле. Обновите страницу.';
                    }
                }
            },
            destroy() {
                destroyed = true;
                dispose?.();
            },
        };
    });
});

// Mount the Vue island only on pages which own a Pulse root.
let pulseModule;
let pulseGeneration = 0;
async function syncPulse() {
    const current = ++pulseGeneration;
    if (!document.querySelector('[data-tris-pulse], [data-tris-updates]')) return;
    pulseModule ??= import('./pulse/main.js');
    const pulse = await pulseModule;
    if (current === pulseGeneration) { pulse.mountPulse(); pulse.mountUpdates(); }
}
function disposePulse() {
    pulseGeneration++;
    pulseModule?.then(pulse => { pulse.unmountPulse(); pulse.unmountUpdates(); });
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', syncPulse, { once: true });
else syncPulse();
document.addEventListener('livewire:navigating', disposePulse);
document.addEventListener('livewire:navigated', syncPulse);

import { createApp } from 'vue';
import Alpine from 'alpinejs';
import { controlMediaGallery } from '../control-media-gallery';
import { installDockQuickActions } from '../dock-quick-actions';
import { installDockReadingResume } from '../dock-reading-resume';
import { installDockNotifications } from '../dock-notifications';

if (document.querySelector('[data-tris-dock]')) {
    installDockReadingResume();
    installDockQuickActions();
    installDockNotifications();
}


if (document.getElementById('focus-shared-media-viewer')) {
    if (!window.Alpine) {
        window.Alpine = Alpine;
        Alpine.data('controlMediaGallery', controlMediaGallery);
        Alpine.start();
    } else {
        window.Alpine.data('controlMediaGallery', controlMediaGallery);
    }
}
import FocusV2App from './FocusV2App.vue';

const root = document.getElementById('focus-v2-app');
if (root) {
    createApp(FocusV2App, {
        bootstrapUrl: root.dataset.bootstrapUrl,
        draftUrl: root.dataset.draftUrl,
        resetUrl: root.dataset.resetUrl,
        sessionUrl: root.dataset.sessionUrl || '',
        sessionViewerId: root.dataset.sessionViewerId || '',
        submitUrl: root.dataset.submitUrl,
        reviewStatusUrl: root.dataset.reviewStatusUrl || '',
        mediaStartUrl: root.dataset.mediaStartUrl,
        classicUrl: root.dataset.classicUrl,
    }).mount(root);
}

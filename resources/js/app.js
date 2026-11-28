import './bootstrap';
import { controlMediaGallery } from './control-media-gallery';
import { installMobileBottomSheets } from './mobile-bottom-sheet';

installMobileBottomSheets();

document.addEventListener('alpine:init', () => {
    window.Alpine.data('controlMediaGallery', controlMediaGallery);
});

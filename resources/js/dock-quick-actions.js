import { trisHaptics } from './tris-haptics';

// Tap navigates normally; hold opens the same compact menu for touch, mouse and keyboard.
// Align to the visible position of the pill, including after horizontal scrolling.
export function dockQuickLeft(rect, menuWidth, viewportWidth) {
    const center = (rect.left + rect.right) / 2;
    const preferred = center < viewportWidth / 3 ? rect.left
        : center > viewportWidth * 2 / 3 ? rect.right - menuWidth
        : center - menuWidth / 2;
    return Math.max(8, Math.min(viewportWidth - menuWidth - 8, preferred));
}

export function installDockQuickActions(root = document) {
    if (root.__trisDockQuickActions) return;
    root.__trisDockQuickActions = true;
    const selector = '[data-dock-quick]';
    // Dock clicks are handled below; prevent Livewire from also navigating on mouseup.
    root.addEventListener('mousedown', event => {
        if (event.target.closest?.('[data-dock-route]') && event.button === 0
            && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.stopImmediatePropagation();
        }
    }, true);
    const HOLD = 420, MOVE = 18;
    let press = null, timer = null, menu = null, anchor = null, hovered = null;
    let suppressUntil = 0, backdrop = null, keyboardInput = false;
    let heldTouch = null, menuMarker = null, dismissUntil = 0;
    function setInputMode(keyboard) {
        keyboardInput = keyboard;
        root.documentElement?.toggleAttribute('data-tris-dock-pointer', !keyboard);
    }
    function navigate(link) {
        const href = link?.href;
        if (!href) return;
        // The Academy guide may acknowledge a real dock selection before navigation.
        if (!window.dispatchEvent(new CustomEvent('tris:before-dock-navigate', { cancelable: true, detail: { link } }))) return;
        const destination = new URL(href, location.href);
        if (link.hasAttribute('data-tris-menu-entry') && destination.origin === location.origin && destination.pathname === '/menu') {
            if (location.pathname === '/menu' && root.querySelector('[data-tris-global-search]')) {
                window.dispatchEvent(new Event('tris:menu-entry'));
                return;
            }
            window.__trisFreshMenuEntry = true;
        }
        const standalone = link.hasAttribute('data-dock-full-navigation') || root.querySelector('#focus-v2-app') || /^\/checks\/control\/focus-v2(?:\/|$)/.test(destination.pathname);
        if (!standalone && destination.origin === location.origin && window.Livewire?.navigate) window.Livewire.navigate(href);
        else window.location.assign(href);
    }
    function clearPress() {
        clearTimeout(timer);
        timer = null;
        const previous = press;
        press = null;
        try {
            if (previous?.link.hasPointerCapture?.(previous.id)) previous.link.releasePointerCapture(previous.id);
        } catch (_) {}
    }
    function highlight(item) {
        if (hovered === item) return;
        hovered?.removeAttribute('data-quick-active');
        hovered = item;
        hovered?.setAttribute('data-quick-active', '');
        if (hovered && press?.opened) trisHaptics.selectionChanged();
    }
    function close(restore = false) {
        const previous = anchor;
        heldTouch = null;
        if (menu) trisHaptics.selectionEnd();
        highlight(null);
        if (menu) { menu.hidden = true; if (menuMarker?.isConnected) menuMarker.replaceWith(menu); else if (menuMarker) menu.remove(); }
        menuMarker = null;
        backdrop?.remove(); backdrop = null;
        anchor?.setAttribute('aria-expanded', 'false');
        menu = anchor = null;
        if (restore && keyboardInput) previous?.focus({ preventScroll: true });
    }
    function place() {
        if (!menu || !anchor) return;
        const rect = anchor.getBoundingClientRect();
        menu.style.maxHeight = Math.max(46, rect.top - 16) + 'px';
        const width = menu.offsetWidth;
        const viewport = document.documentElement.clientWidth;
        menu.style.left = dockQuickLeft(rect, width, viewport) + 'px';
        menu.style.bottom = Math.max(8, window.innerHeight - rect.top + 8) + 'px';
    }
    function open(link, keyboard = false, demo = false) {
        const target = root.getElementById(link.dataset.dockQuick);
        if (!link.isConnected || !target || !target.querySelector('[role="menuitem"]:not([hidden])') || root.querySelector('dialog[open]')) return false;
        const originalTouch = heldTouch?.link === link ? heldTouch : null;
        close();
        heldTouch = originalTouch;
        menu = target; anchor = link;
        backdrop = document.createElement('div');
        backdrop.className = 'tris-dock-quick-backdrop';
        backdrop.setAttribute('aria-hidden', 'true');
        menuMarker = document.createComment('dock-menu');
        menu.before(menuMarker);
        document.body.append(backdrop, menu);
        menu.hidden = false;
        anchor.setAttribute('aria-expanded', 'true');
        place();
        if (!keyboard && !demo) { trisHaptics.light(); trisHaptics.selectionStart(); }
        if (keyboard && !demo) menu.querySelector('[role="menuitem"]:not([hidden])')?.focus({ preventScroll: true });
        return true;
    }
    // The timer and Android's native contextmenu may race. Open only once.
    function openHeld(current) {
        if (!current || current !== press || current.moved || current.scrolling) return false;
        if (current.opened) return true;
        if (!open(current.link)) return false;
        current.opened = true;
        clearTimeout(timer);
        timer = null;
        suppressUntil = Infinity;
        if (!current.touch) { try { current.link.setPointerCapture(current.id); } catch (_) {} }
        return true;
    }
    function hit(x, y) {
        if (!menu) return null;
        const item = document.elementFromPoint(x, y)?.closest('[role="menuitem"]');
        if (item && menu.contains(item)) return item;
        // A captured finger can be reported over the blurred backdrop in WebView.
        const bounds = menu.getBoundingClientRect();
        if (x < bounds.left || x > bounds.right || y < bounds.top || y > bounds.bottom) return null;
        return Array.from(menu.querySelectorAll('[role="menuitem"]:not([hidden])')).find(candidate => {
            const r = candidate.getBoundingClientRect();
            return r.width > 0 && r.height > 0 && x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;
        }) || null;
    }
    root.addEventListener('pointerdown', event => {
        if (event.pointerType === 'touch' || !event.isPrimary || event.button !== 0) return;
        setInputMode(false);
        clearPress();
        suppressUntil = 0;
        if (menu) {
            if (menu.contains(event.target)) return;
            event.preventDefault(); event.stopImmediatePropagation();
            dismissUntil = performance.now() + 550;
            close(true); return;
        }
        const link = event.target.closest?.(selector);
        if (!link) return;
        const scroller = link.closest('.tris-dock-scroll');
        press = { link, id: event.pointerId, x: event.clientX, y: event.clientY, opened: false, moved: false, scrolling: false, scroller, scrollLeft: scroller?.scrollLeft ?? 0, touch: event.pointerType === 'touch' };
        const current = press;
        timer = setTimeout(() => openHeld(current), HOLD);
    }, { capture: true, passive: false });
    root.addEventListener('pointermove', event => {
        if (!press || press.id !== event.pointerId) return;
        const moved = Math.hypot(event.clientX - press.x, event.clientY - press.y) > MOVE;
        if (!press.opened) {
            const dx = event.clientX - press.x, dy = event.clientY - press.y;
            if (press.scrolling || (moved && press.touch && press.scroller && press.scroller.scrollWidth > press.scroller.clientWidth + 2 && Math.abs(dx) > Math.abs(dy))) {
                clearTimeout(timer); timer = null;
                press.scrolling = true;
                press.scroller.scrollLeft = press.scrollLeft - dx;
                if (event.cancelable) event.preventDefault();
            } else if (moved) {
                clearTimeout(timer); timer = null;
                press.moved = true;
            }
            return;
        }
        press.moved ||= moved;
        highlight(hit(event.clientX, event.clientY));
        if (event.cancelable) event.preventDefault();
    }, { capture: true, passive: false });
    root.addEventListener('pointerup', event => {
        if (press?.id !== event.pointerId) return;
        const current = press;
        if (!current.opened) {
            if (current.scrolling || current.moved) suppressUntil = performance.now() + 550;
            clearPress(); return;
        }
        const item = hit(event.clientX, event.clientY);
        suppressUntil = performance.now() + 550;
        if (event.cancelable) event.preventDefault();
        clearPress();
        highlight(null);
        trisHaptics.selectionEnd();
        if (item) {
            close();
            navigate(item);
        } else if (current.moved) close();
        // Releasing on the original dock button leaves the menu open for ordinary taps.
    }, true);
    root.addEventListener('pointercancel', event => {
        if (press?.id !== event.pointerId) return;
        if (press.opened || press.scrolling || press.moved) suppressUntil = performance.now() + 550;
        // WebView can cancel a stationary touch after delivering contextmenu.
        // Leave an already-open menu available for a second tap; a real drag cancels.
        if (press.opened && press.touch && heldTouch) {
            // Android can cancel Pointer Events while the original finger is still down.
            // Continue with the matching native Touch Events until release.
            clearPress();
            suppressUntil = Infinity;
            return;
        }
        if (press.opened && (press.moved || press.scrolling)) close();
        clearPress();
    }, true);
    // Touch owns its entire gesture; do not race the browser's Pointer Events.
    // Cancel default scrolling on the original dock pill, then emulate only
    // horizontal dock scrolling and a normal tap until the hold opens.
    root.addEventListener('touchstart', event => {
        if (menu && !menu.contains(event.target)) {
            if (event.cancelable) event.preventDefault();
            event.stopImmediatePropagation();
            clearPress(); close(true);
            suppressUntil = 0; dismissUntil = performance.now() + 550;
            return;
        }
        if (event.touches.length !== 1) { clearPress(); close(); return; }
        const link = event.target.closest?.(selector);
        if (!link || (menu && menu.contains(event.target))) return;
        if (!event.cancelable) return;
        event.preventDefault();
        setInputMode(false);
        clearPress();
        close();
        suppressUntil = Infinity;
        link.dispatchEvent(new MouseEvent('mouseenter'));
        const t = event.changedTouches[0];
        const scroller = link.closest('.tris-dock-scroll');
        heldTouch = { id: t.identifier, link, x: t.clientX, y: t.clientY };
        press = { ...heldTouch, id: 'touch:' + t.identifier, opened: false, moved: false,
            scrolling: false, scroller, scrollLeft: scroller?.scrollLeft ?? 0, touch: true };
        const current = press;
        timer = setTimeout(() => openHeld(current), HOLD);
    }, { capture: true, passive: false });
    root.addEventListener('touchmove', event => {
        if (!heldTouch || !press?.touch) return;
        const t = Array.from(event.touches).find(t => t.identifier === heldTouch.id);
        if (!t) return;
        const dx = t.clientX - press.x, dy = t.clientY - press.y;
        const moved = Math.hypot(dx, dy) > MOVE;
        if (press.opened) {
            press.moved ||= moved;
            highlight(hit(t.clientX, t.clientY));
        } else if (press.scrolling || (moved && Math.abs(dx) > Math.abs(dy) && press.scroller
            && press.scroller.scrollWidth > press.scroller.clientWidth + 2)) {
            clearTimeout(timer); timer = null;
            press.scrolling = true;
            press.scroller.scrollLeft = press.scrollLeft - dx;
        } else if (moved) {
            clearTimeout(timer); timer = null;
            press.moved = true;
        }
        if (event.cancelable) event.preventDefault();
    }, { capture: true, passive: false });
    root.addEventListener('touchend', event => {
        if (!heldTouch || !press?.touch) return;
        const t = Array.from(event.changedTouches).find(t => t.identifier === heldTouch.id);
        if (!t) return;
        const prefetchLink = heldTouch.link;
        setTimeout(() => prefetchLink.dispatchEvent(new MouseEvent('mouseleave')), 150);
        const current = press;
        const item = current.opened ? hit(t.clientX, t.clientY) : null;
        const moved = current.moved || Math.hypot(t.clientX - current.x, t.clientY - current.y) > MOVE;
        heldTouch = null;
        clearPress();
        suppressUntil = performance.now() + 550;
        if (event.cancelable) event.preventDefault();
        highlight(null);
        trisHaptics.selectionEnd();
        if (item) { close(); navigate(item); }
        else if (current.opened) { if (moved) close(); }
        else if (!moved && !current.scrolling) { close(); navigate(current.link); }
    }, { capture: true, passive: false });
    root.addEventListener('touchcancel', () => {
        if (!heldTouch) return;
        heldTouch = null;
        clearPress();
        highlight(null);
        suppressUntil = performance.now() + 550;
    }, { capture: true, passive: true });
    root.addEventListener('click', event => {
        if (event.isTrusted && event.detail !== 0 && performance.now() <= dismissUntil) {
            event.preventDefault(); event.stopImmediatePropagation(); dismissUntil = 0; return;
        }
        if (menu && !menu.contains(event.target)) {
            event.preventDefault(); event.stopImmediatePropagation(); clearPress(); close(true); suppressUntil = 0; return;
        }
        if (event.isTrusted && event.detail !== 0 && performance.now() <= suppressUntil &&
            (event.target === backdrop || event.target.closest?.('[data-dock-quick], [data-dock-quick-menu]'))) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (backdrop === event.target) {
            event.preventDefault(); event.stopImmediatePropagation(); close(true); return;
        }
        const item = menu?.contains(event.target) ? event.target.closest('[role="menuitem"]') : null;
        const link = item || event.target.closest?.(selector) || event.target.closest?.('[data-tris-menu-entry]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault(); event.stopImmediatePropagation();
        close(); navigate(link);
    }, true);
    root.addEventListener('contextmenu', event => {
        const link = event.target.closest?.(selector);
        if (!link && !press?.opened) return;
        event.preventDefault();
        if (!link) return;
        const touchContext = event.pointerType === 'touch' || event.sourceCapabilities?.firesTouchEvents;
        if (press?.link === link && (press.touch || touchContext)) {
            openHeld(press);
            return;
        }
        // Some Android WebViews emit contextmenu after pointercancel.
        // Only accept a native touch contextmenu, not an ordinary synthetic click.
        if (!press && touchContext) {
            if (anchor !== link && !open(link)) return;
            suppressUntil = performance.now() + 550;
        } else if (!press && (event.pointerType === 'mouse' || (keyboardInput && !event.pointerType))) {
            open(link, keyboardInput);
        }
    }, true);
    root.addEventListener('keydown', event => {
        if (!event.ctrlKey && !event.metaKey && !event.altKey) setInputMode(true);
        if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
            const link = event.target.closest?.(selector);
            if (link && open(link, true)) event.preventDefault();
            return;
        }
        if (!menu) return;
        if (event.key === 'Escape') { event.preventDefault(); close(true); return; }
        if (event.key === 'Tab') { close(); return; }
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
        const items = [...menu.querySelectorAll('[role="menuitem"]:not([hidden])')];
        if (!items.length) return;
        event.preventDefault();
        const index = items.indexOf(document.activeElement);
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 :
            index < 0 ? (event.key === 'ArrowDown' ? 0 : items.length - 1) :
            (index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
        items[next].focus({ preventScroll: true });
    }, true);
    root.addEventListener('scroll', event => {
        if (!press || press.opened || press.scrolling || event.target !== press.scroller) return;
        if (Math.abs(press.scroller.scrollLeft - press.scrollLeft) <= MOVE) return;
        clearTimeout(timer);
        timer = null;
        press.moved = true;
    }, { capture: true, passive: true });
    // Open the existing role-filtered native menu for the live tour, without
    // synthesizing a press, vibrating, focusing or executing any menu item.
    let guideDemo = false;
    window.addEventListener('tris:guide-quick-open', event => {
        if (!root.querySelector('[data-tris-academy-guide]:not([hidden])')) return;
        const link = root.querySelector('[data-guide-target="academy-focus"][data-dock-quick]')
            || root.querySelector('[data-dock-quick]');
        if (link && open(link, false, true)) { guideDemo = true; event.preventDefault(); }
    });
    window.addEventListener('tris:guide-quick-close', () => {
        if (guideDemo) close();
        guideDemo = false;
    });
    window.addEventListener('resize', place);
    root.addEventListener('visibilitychange', () => { clearPress(); close(); suppressUntil = 0; });
    root.addEventListener('livewire:navigating', () => { clearPress(); close(); suppressUntil = 0; dismissUntil = 0; });
}

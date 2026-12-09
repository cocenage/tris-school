(() => {
    if (window.__trisPushBridge) return;
    const cap = window.Capacitor;
    if (cap?.getPlatform?.() !== 'android') {
        const status = document.getElementById('tris-push-status');
        if (status) status.textContent = 'Регистрация доступна в Android APK.';
        return;
    }
    const native = cap.Plugins?.PushNotifications;
    if (!native && !(cap.isPluginAvailable?.('PushNotifications') && cap.nativePromise && cap.addListener)) {
        const status = document.getElementById('tris-push-status');
        if (status) status.textContent = 'Push-плагин не установлен в APK.';
        return;
    }
    window.__trisPushBridge = true;
    const meta = () => document.querySelector('meta[name="tris-mobile-push"]');
    const status = (message) => {
        const target = document.getElementById('tris-push-status');
        if (target) target.textContent = message;
    };
    const call = (method) => native?.[method] ? native[method]() : cap.nativePromise('PushNotifications', method, {});
    const listen = (name, handler) => native?.addListener ? native.addListener(name, handler) : cap.addListener('PushNotifications', name, handler);
    async function post(path, body = {}) {
        if (!meta()) throw new Error('No authenticated push page');
        const response = await fetch('/profile/push/' + path, {
            method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
            body: JSON.stringify(body),
        });
        if (!response.ok) throw new Error('Push request rejected');
        const result = await response.json();
        if (!result.ok) throw new Error('Push request rejected');
        return result;
    }
    let enabled = meta()?.content === 'enabled';
    function paintControls() {
        const registered = meta()?.content === 'enabled';
        const on = document.getElementById('tris-push-enable');
        const off = document.getElementById('tris-push-disable');
        if (on) on.hidden = registered;
        if (off) off.hidden = !registered;
    }
    let registering = false;
    let generation = 0;
    let operations = Promise.resolve();
    const queue = operation => { operations = operations.catch(() => {}).then(operation); return operations; };
    const show = (message, path) => {
        if (document.querySelector('[data-tris-toast]')) {
            window.dispatchEvent(new CustomEvent('toast', {detail:{
                type:'info', title:message.replace(/^TRIS (?:DEV|Academy) · /, ''), path, duration:6000
            }}));
            return;
        }
        const toast = document.createElement('button');
        toast.textContent = message;
        Object.assign(toast.style, { position: 'fixed', top: '20px', left: '16px', right: '16px', zIndex: '999999', padding: '16px', border: '0', borderRadius: '22px', background: '#EAEAEA', color: '#2A1F1A', fontFamily: 'Manrope, system-ui, sans-serif' });
        toast.onclick = () => location.assign(path);
        document.body.append(toast);
        setTimeout(() => toast.remove(), 6000);
    };
    async function event(notification, name) {
        const data = notification?.data;
        if (!meta() || !/^[0-9a-f-]{36}$/i.test(data?.notification_id ?? '')) return;
        const requestKinds = ['inventory', 'salary', 'day_off', 'vacation', 'schedule', 'feedback', 'apartment_access'];
        let path = '/profile/push';
        let message = 'Получено тестовое уведомление';
        if (data.kind === 'tris_request') {
            if (!requestKinds.includes(data.request_kind) || !/^[1-9][0-9]{0,17}$/.test(data.request_id ?? '')) return;
            path = '/applications?request=' + encodeURIComponent(data.request_kind + ':' + data.request_id);
            message = 'Новый ответ на заявку';
        } else if (data.kind === 'tris_operations') {
            path = '/admin';
            message = 'TRIS Status · Требуется проверка';
        } else if (data.kind !== 'tris_test') return;
        // Do not display or follow callbacks from a previous login or revoked device.
        if (!enabled || meta()?.content !== 'enabled') return;
        let result;
        try { result = await post('event', { id: data.notification_id, event: name }); } catch { return; }
        if (!result.authorized || !enabled || meta()?.content !== 'enabled') return;
        window.dispatchEvent(new CustomEvent('tris-notifications-changed'));
        if (name === 'opened') location.assign(path);
        else if (result.fresh) { status('Уведомление получено.'); show(message, path); }
    }
    async function register(ask = false) {
        if (registering || !meta()) return;
        registering = true;
        const attempt = ++generation;
        try {
            let perm = await call('checkPermissions');
            if (ask && ['prompt', 'prompt-with-rationale'].includes(perm.receive)) perm = await call('requestPermissions');
            if (attempt !== generation || !meta()) return;
            if (perm.receive !== 'granted') {
                status('Уведомления запрещены. Разрешите их в настройках Android.');
                if (enabled) { enabled = false; await queue(() => post('revoke')); if (meta()) meta().content = 'available'; }
                paintControls();
                return;
            }
            enabled = true;
            status('Регистрируем устройство…');
            await call('register');
        } catch { status('Не удалось зарегистрировать устройство. Попробуйте ещё раз.'); }
        finally { registering = false; }
    }
    async function init() {
        await listen('registration', async ({ value }) => {
            if (!enabled || !meta()) return;
            const attempt = generation;
            try {
                await queue(async () => {
                    if (!enabled || attempt !== generation || !meta()) return;
                    await post('register', { token: value });
                    if (!enabled || attempt !== generation || !meta()) return;
                    meta().content = 'enabled';
                    status('Устройство зарегистрировано.');
                    paintControls();
                });
            } catch { status('Сервер не принял регистрацию.'); }
        });
        await listen('registrationError', () => status('Firebase не зарегистрировал устройство. Проверьте сеть и конфигурацию.'));
        await listen('pushNotificationReceived', notification => event(notification, 'received'));
        await listen('pushNotificationActionPerformed', action => event(action.notification, 'opened'));
        const bind = () => {
            if (!meta()) { enabled = false; ++generation; return; }
            enabled = meta().content === 'enabled';
            const on = document.getElementById('tris-push-enable');
            const off = document.getElementById('tris-push-disable');
            if (on) { on.disabled = false; on.onclick = () => register(true); }
            if (off) {
                off.disabled = false;
                off.onclick = async () => {
                    enabled = false;
                    ++generation;
                    try { await queue(() => post('revoke')); if (meta()) meta().content = 'available'; status('Уведомления отключены на этом устройстве.'); paintControls(); }
                    catch { status('Не удалось отключить на сервере. Повторите попытку.'); }
                };
            }
            paintControls();
            if (enabled) register();
            else status('Включите уведомления на этом устройстве.');
        };
        bind();
        document.addEventListener('livewire:navigated', bind);
    }
    init().catch(() => status('Не удалось инициализировать Push-плагин.'));
})();

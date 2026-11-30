(() => {
    if (window.__trisNativeLoginInit) { window.__trisNativeLoginInit(); return; }
    function bind() {
    const section = document.getElementById('tris-native-telegram');
    if (!section || section.dataset.bound === 'true') return;
    const cap = window.Capacitor;
    if (cap?.getPlatform?.() !== 'android') return;
    const button = section.querySelector('button');
    const status = section.querySelector('[role="status"]');
    if (!button || !status) return;
    const browser = document.getElementById('browser-login');
    if (browser) browser.style.display = 'none';
    if (!cap.isPluginAvailable?.('TrisTelegramLogin') && !cap.Plugins?.TrisTelegramLogin?.login) {
        section.hidden = false;
        button.disabled = true;
        status.textContent = 'Нативный вход недоступен. Обновите DEV APK или подключите аккаунт по TRIS ID.';
        return;
    }
    button.disabled = false;
    section.dataset.bound = 'true';
    section.hidden = false;
    status.textContent = '';
    async function post(path, payload) {
        const response = await fetch(path, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            body: JSON.stringify(payload),
        });
        if (!response.ok) throw new Error('SERVER_' + response.status);
        return response.json();
    }
    const original = button.innerHTML;
    const setButton = (message) => {
        if (!button.hasAttribute('data-auth-native-button')) return;
        button.replaceChildren();
        const spinner = document.createElement('span');
        spinner.className = 'tris-auth-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        button.append(spinner, document.createTextNode(message));
    };
    button.addEventListener('click', async () => {
        button.disabled = true;
        setButton('Подключаемся…');
        status.textContent = button.hasAttribute('data-auth-native-button') ? '' : 'Открываем Telegram…';
        try {
            const start = await post('/telegram/native/start', {});
            const payload = { clientId: start.client_id };
            const plugin = cap.Plugins?.TrisTelegramLogin;
            const result = plugin?.login ? await plugin.login(payload) : await cap.nativePromise('TrisTelegramLogin', 'login', payload);
            setButton('Проверяем вход…');
            status.textContent = button.hasAttribute('data-auth-native-button') ? '' : 'Проверяем вход…';
            const complete = await post('/telegram/native/complete', { attempt: start.attempt, id_token: result.idToken });
            if (!complete.ok || typeof complete.redirect !== 'string' || !complete.redirect.startsWith('/') || complete.redirect.startsWith('//')) throw new Error('BAD_REDIRECT');
            if (typeof window.trisAuthNavigate === 'function') {
                await window.trisAuthNavigate(complete.redirect);
            } else {
                location.replace(complete.redirect);
            }
        } catch (error) {
            const code = String(error?.message || '');
            const safe = /^(SERVER_[0-9]{3}|LOGIN_TIMEOUT|LOGIN_ALREADY_RUNNING|TELEGRAM_LOGIN_FAILED|TELEGRAM_START_FAILED|TELEGRAM_CALLBACK_FAILED|LOGIN_PAGE_CHANGED|INVALID_DEV_ORIGIN_OR_CLIENT|ACTIVITY_DESTROYED|EMPTY_ID_TOKEN)$/.test(code) ? ' (' + code + ')' : '';
            status.textContent = 'Не удалось войти. Повторите попытку.' + safe;
            button.innerHTML = original;
            button.disabled = false;
        }
    });
    }
    window.__trisNativeLoginInit = bind;
    bind();
    document.addEventListener('DOMContentLoaded', bind, { once: true });
    window.addEventListener('load', bind, { once: true });
    document.addEventListener('livewire:navigated', bind);
    document.addEventListener('tris:auth-content', bind);
})();

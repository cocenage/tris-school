(() => {
    const button = document.getElementById('preview-telegram');
    const status = document.getElementById('preview-status');
    const cap = window.Capacitor;
    if (!button || !status) return;
    if (cap?.getPlatform?.() !== 'android' || !cap.isPluginAvailable?.('TrisPreviewLogin')) {
        status.textContent = 'Для входа через Telegram откройте приложение TRIS. Также доступен TRIS ID.';
        return;
    }
    const post = async (path, body) => {
        const response = await fetch(path, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body: JSON.stringify(body),
        });
        if (!response.ok) throw new Error('HTTP_' + response.status);
        return response.json();
    };
    button.disabled = false;
    button.addEventListener('click', async () => {
        button.disabled = true; status.textContent = 'Подключаемся…';
        try {
            const start = await post('/telegram/preview/start', {});
            const result = await cap.Plugins.TrisPreviewLogin.login({ url: start.authorization_url, state: start.state });
            status.textContent = 'Проверяем вход…';
            const complete = await post('/telegram/preview/complete', { state: result.state, code: result.code });
            if (!complete.ok || typeof complete.redirect !== 'string' || !complete.redirect.startsWith('/') || complete.redirect.startsWith('//')) throw new Error('BAD_REDIRECT');
            location.replace(complete.redirect);
        } catch (error) {
            status.textContent = error?.message === 'HTTP_403' ? 'Доступ к тестовой версии не разрешён.' : 'Не удалось войти. Повторите попытку или используйте TRIS ID.';
            button.disabled = false;
        }
    });
})();

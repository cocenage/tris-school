(() => {
    const button = document.getElementById('preview-telegram');
    const status = document.getElementById('preview-status');
    const cap = window.Capacitor;
    if (!button || !status) return;

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const post = async (path, body) => {
        const response = await fetch(path, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify(body),
        });
        if (!response.ok) throw new Error('HTTP_' + response.status);
        return response.json();
    };

    const native = cap?.getPlatform?.() === 'android' && cap.isPluginAvailable?.('TrisPreviewLogin');

    if (native) {
        button.disabled = false;
        button.addEventListener('click', async () => {
            button.disabled = true;
            status.textContent = 'Подключаемся…';
            try {
                const start = await post('/telegram/preview/start', {});
                const result = await cap.Plugins.TrisPreviewLogin.login({ url: start.authorization_url, state: start.state });
                status.textContent = 'Проверяем вход…';
                const complete = await post('/telegram/preview/complete', { state: result.state, code: result.code });
                if (!complete.ok || typeof complete.redirect !== 'string' || !complete.redirect.startsWith('/') || complete.redirect.startsWith('//')) {
                    throw new Error('BAD_REDIRECT');
                }
                location.replace(complete.redirect);
            } catch (error) {
                status.textContent = error?.message === 'HTTP_403'
                    ? 'Доступ к тестовой версии не разрешён.'
                    : 'Не удалось войти. Повторите попытку или используйте TRIS ID.';
                button.disabled = false;
            }
        });
        return;
    }

    button.disabled = false;
    button.addEventListener('click', async () => {
        button.disabled = true;
        status.textContent = 'Открываем Telegram…';

        // Open synchronously from the click so popup blockers do not discard the OAuth window.
        const popup = window.open('about:blank', 'trisTelegramOAuth', 'popup,width=520,height=680');
        if (!popup) {
            status.textContent = 'Разрешите всплывающие окна для academy.trisservice.eu и повторите вход.';
            button.disabled = false;
            return;
        }

        let finished = false;
        const finish = (message) => {
            finished = true;
            if (popup && !popup.closed) popup.close();
            status.textContent = message;
            button.disabled = false;
        };

        try {
            const start = await post('/telegram/oauth/start', {});
            if (typeof start.url !== 'string' || !start.url.startsWith('https://oauth.telegram.org/auth?')) {
                throw new Error('BAD_AUTH_URL');
            }
            popup.location.replace(start.url);
            status.textContent = 'Подтвердите вход в Telegram…';

            const deadline = Date.now() + 5 * 60 * 1000;
            const poll = async () => {
                if (finished) return;
                if (Date.now() >= deadline) {
                    finish('Время входа истекло. Попробуйте ещё раз.');
                    return;
                }
                try {
                    const response = await fetch('/telegram/oauth/poll', {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Accept': 'application/json' },
                    });
                    if (!response.ok) throw new Error('HTTP_' + response.status);
                    const result = await response.json();
                    if (result.status === 'ready') {
                        finished = true;
                        if (popup && !popup.closed) popup.close();
                        if (typeof result.redirect !== 'string' || !result.redirect.startsWith('/') || result.redirect.startsWith('//')) {
                            throw new Error('BAD_REDIRECT');
                        }
                        location.replace(result.redirect);
                        return;
                    }
                    if (result.status === 'failed' || result.status === 'expired') {
                        finish('Не удалось подтвердить вход. Повторите попытку.');
                        return;
                    }
                } catch (_) {
                    // Temporary network errors are retried until the server-side OAuth attempt expires.
                }
                if (!finished) window.setTimeout(poll, 1200);
            };
            window.setTimeout(poll, 500);
        } catch (error) {
            finish(error?.message === 'HTTP_403'
                ? 'Доступ к тестовой версии не разрешён.'
                : 'Не удалось начать вход через Telegram. Повторите попытку.');
        }
    });
})();

<div class="tris-auth-welcome" data-tris-auth-welcome>
    <div class="tris-auth-ocean" aria-hidden="true">
        <div class="tris-auth-swell"></div>
        <div class="tris-auth-foam"></div>
        <div class="tris-auth-light"></div>
    </div>
    <div class="tris-auth-intro">
        <div class="tris-auth-brand">
            <x-mobile.dock-icon name="tris" />
            <span>TRIS<small>ACADEMY</small></span>
        </div>
        <h1>Всё для твоего<br>рабочего дня</h1>
        <p>Работа, обучение и команда в одном приложении.</p>
    </div>
    <div class="tris-auth-actions">
        <div id="app-loading" class="hidden" role="status" aria-live="polite">Выполняем вход через Telegram…</div>
        @if(config('native_telegram.enabled'))
            <section id="tris-native-telegram" hidden>
                <button class="tris-auth-button tris-auth-primary" type="button" disabled>
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M21.7 3.4 2.8 10.7c-1.3.5-1.3 1.2-.2 1.5l4.9 1.5L19 6.5c.5-.3.9-.1.5.3l-9.3 8.4-.4 4.9c.6 0 .8-.3 1.1-.6l2.4-2.4 5 3.7c.9.5 1.5.2 1.7-.9l3.1-14.7c.3-1.3-.5-2.1-1.4-1.8Z"/></svg>
                    Войти через Telegram
                </button>
                <p class="tris-auth-status" role="status" aria-live="polite"></p>
            </section>
            <script src="{{ asset('js/tris-native-telegram.js').'?v='.filemtime(public_path('js/tris-native-telegram.js')) }}" defer></script>
        @endif
        <div id="browser-login" class="hidden tris-auth-browser">
            @if(config('services.telegram.bot_username'))
                <script async src="https://telegram.org/js/telegram-widget.js?22"
                    data-telegram-login="{{ config('services.telegram.bot_username') }}"
                    data-size="large" data-radius="999"
                    data-auth-url="{{ route('telegram.login.widget') }}"
                    data-request-access="write"></script>
            @else
                <p class="tris-auth-status" role="status">Для входа через Telegram запустите DEV APK с параметром -NativeTelegram.</p>
            @endif
        </div>
        <a class="tris-auth-button tris-auth-secondary" href="{{ route('access.connect') }}">
            <x-heroicon-o-identification /> Войти по TRIS ID
        </a>
        <pre id="debug" class="hidden tris-auth-status" role="alert"></pre>
    </div>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <script>
        (() => {
        const appLoading = document.getElementById('app-loading');
        const browserLogin = document.getElementById('browser-login');
        const debug = document.getElementById('debug');

        function showBrowser(message = null) {
            appLoading.classList.add('hidden');
            browserLogin.classList.remove('hidden');

            if (message) {
                debug.classList.remove('hidden');
                debug.textContent = message;
            }
        }

        async function sendWriteAccessGranted() {
            try {
                await fetch('{{ route('telegram.write-access') }}', {
                    method: 'POST',
                    credentials: 'include',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        granted: true,
                    }),
                });
            } catch (e) {
                console.error('write access save error', e);
            }
        }

        async function tryRequestWriteAccess(tg) {
            if (!tg || typeof tg.requestWriteAccess !== 'function') {
                return;
            }

            try {
                tg.requestWriteAccess(function (granted) {
                    if (granted) {
                        sendWriteAccessGranted();
                    }
                });
            } catch (e) {
                console.error('requestWriteAccess error', e);
            }
        }

        async function loginViaMiniApp() {
            const tg = window.Telegram?.WebApp;

            if (!tg || !tg.initData || tg.initData.length === 0) {
                showBrowser();
                return;
            }

            appLoading.classList.remove('hidden');

            try {
                tg.ready();

                const startParam = String(tg.initDataUnsafe?.start_param ?? '');
                const openingCompactForm = startParam.startsWith('oks_') || startParam.startsWith('salary_') || startParam.startsWith('schedule_') || startParam.startsWith('feedback_') || startParam.startsWith('review_');
                if (!openingCompactForm && typeof tg.expand === 'function') {
                    tg.expand();
                }

                const response = await fetch('{{ route('telegram.auth') }}', {
                    method: 'POST',
                    credentials: 'include',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        init_data: tg.initData,
                    }),
                });

                const data = await response.json();

                if (!response.ok) {
                    throw new Error(data.message || 'Ошибка авторизации');
                }

                if (!openingCompactForm) {
                    await tryRequestWriteAccess(tg);
                }

                if (data.redirect) {
                    window.location.replace(data.redirect);
                    return;
                }

                throw new Error('Сервер не вернул redirect.');
            } catch (e) {
                console.error(e);
                showBrowser('Mini App auth error: ' + e.message);
            }
        }

        if (window.Capacitor?.getPlatform?.() !== 'android' || !document.getElementById('tris-native-telegram')) loginViaMiniApp();
        })();
    </script>
</div>

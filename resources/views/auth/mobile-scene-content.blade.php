@if($state === 'welcome')
    <div class="tris-auth-middle">
        @include('auth.mobile-scene-brand')
        <h1>Твой рабочий день.<br>Всё под рукой.</h1>
    </div>
    <div class="tris-auth-actions">
        @if(config('native_telegram.enabled'))
            <section id="tris-native-telegram" hidden>
                <button class="tris-auth-button tris-auth-primary" type="button" data-auth-native-button disabled>
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M21.7 3.4 2.8 10.7c-1.3.5-1.3 1.2-.2 1.5l4.9 1.5L19 6.5c.5-.3.9-.1.5.3l-9.3 8.4-.4 4.9c.6 0 .8-.3 1.1-.6l2.4-2.4 5 3.7c.9.5 1.5.2 1.7-.9l3.1-14.7c.3-1.3-.5-2.1-1.4-1.8Z"/></svg>
                    Войти через Telegram
                </button>
                <p class="tris-auth-status" role="status" aria-live="polite"></p>
            </section>
        @endif
        <div id="browser-login" class="tris-auth-browser" data-bot="{{ config('services.telegram.bot_username') }}" data-widget-url="{{ route('telegram.login.widget') }}" data-mini-url="{{ route('telegram.auth') }}" data-write-url="{{ route('telegram.write-access') }}">
            <button type="button" class="tris-auth-button tris-auth-primary" disabled>Войти через Telegram</button>
            <p class="tris-auth-status">Проверяем доступность Telegram…</p>
        </div>
        <a class="tris-auth-button tris-auth-secondary" href="{{ route('access.connect') }}" data-auth-link>Войти по TRIS ID</a>
    </div>
@elseif($state === 'registration')
    <form class="tris-auth-form tris-auth-registration" action="{{ route('access.registration.store') }}" method="POST" data-auth-form>
        @csrf
        <div class="tris-auth-registration-header">
            @include('auth.mobile-scene-brand')
            <h1>Личные данные</h1>
            <p>Проверьте данные и заполните недостающие поля.</p>
        </div>
        @include('auth.mobile-scene-errors')
        <div class="tris-auth-registration-fields">
            <label>Имя и фамилия<input name="name" required maxlength="200" value="{{ old('name', $user->name ?: trim(($user->telegram_first_name ?? '').' '.($user->telegram_last_name ?? ''))) }}" autocomplete="name"></label>
            <label>Дата рождения<input name="birthday" type="date" required value="{{ old('birthday', $user->birthday?->toDateString()) }}" max="{{ now()->subDay()->toDateString() }}"></label>
            <label>Телефон<input name="contact_phone" type="tel" required maxlength="32" value="{{ old('contact_phone', $telegramPhone ?? '') }}" placeholder="+39" autocomplete="tel"></label>
            <label>Telegram<input name="contact_username" maxlength="33" value="{{ old('contact_username', $user->telegram_username ? '@'.$user->telegram_username : '') }}" placeholder="@username" autocapitalize="none" autocomplete="off"></label>
            <label>Город проживания<input name="city" required maxlength="120" value="{{ old('city') }}" placeholder="Укажите город" autocomplete="address-level2"></label>
            <label>Район проживания<input name="residence_area" required maxlength="150" value="{{ old('residence_area') }}" placeholder="Район или ближайшее метро" autocomplete="address-level3"></label>
        </div>
        <div class="tris-auth-registration-actions">
            <button class="tris-auth-button tris-auth-primary" type="submit" data-busy-text="Отправляем…">Подтвердить данные</button>
        </div>
    </form>
    <form action="{{ route('logout') }}" method="POST" data-auth-form class="tris-auth-registration-exit">
        @csrf
        <button type="submit" data-busy-text="Выходим…">Выйти</button>
    </form>
@elseif($state === 'connect')
    @php($waiting = $link && $link->expires_at->isFuture() && in_array($link->status, ['pending', 'approved'], true))
    <div class="tris-auth-middle">
        @include('auth.mobile-scene-brand')
        <h1>{{ $waiting ? 'Ожидание подтверждения' : 'Подключение' }}</h1>
        @include('auth.mobile-scene-errors')
        @if($waiting)
            <p>На основном устройстве открой Профиль → Подключение устройств. Введи код:</p>
            <strong class="tris-auth-code">{{ $link->comparison_code }}</strong>
            <p>Запрос действует пять минут. Никому не сообщай код, если не подключаешь устройство сам.</p>
        @elseif($link)
            <p>Запрос завершён или истёк. Создай новый.</p>
        @else
            <p>Введи свой TRIS ID.</p>
        @endif
    </div>
    <div class="tris-auth-actions">
        @if($waiting)
            <form action="{{ route('access.connect.claim') }}" method="POST" data-auth-form data-auth-poll-claim>
                @csrf
                <button class="tris-auth-button tris-auth-primary" type="submit" data-busy-text="Проверяем…">Проверить подтверждение</button>
            </form>
        @else
            <form action="{{ route('access.connect.start') }}" method="POST" data-auth-form>
                @csrf
                <label class="sr-only" for="tris-id">TRIS ID</label>
                <input id="tris-id" name="tris_id" inputmode="numeric" pattern="[1-9][0-9]{7}" maxlength="8" required autocomplete="off" placeholder="TRIS ID">
                <button class="tris-auth-button tris-auth-primary" type="submit" data-busy-text="Подключаемся…">Продолжить</button>
            </form>
        @endif
        <a class="tris-auth-button tris-auth-secondary" href="{{ route('landing.page') }}" data-auth-link>Назад</a>
    </div>
@elseif($state === 'pending')
    <div class="tris-auth-middle">
        @include('auth.mobile-scene-brand')
        <h1>Заявка отправлена</h1>
        <p>Ожидаем подтверждения доступа.</p>
    </div>
    <div class="tris-auth-actions">
        <button type="button" disabled class="tris-auth-button tris-auth-primary"><span class="tris-auth-spinner" aria-hidden="true"></span> Ожидаем одобрения</button>
        @if(!$user->hasTelegramWriteAccess() && config('services.telegram.bot_username'))
            <a class="tris-auth-button tris-auth-secondary" href="https://t.me/{{ config('services.telegram.bot_username') }}" target="_blank" rel="noopener noreferrer">Открыть бота для уведомлений</a>
        @endif
        @include('auth.mobile-scene-logout')
    </div>
@elseif($state === 'rejected')
    <div class="tris-auth-middle">
        @include('auth.mobile-scene-brand')
        <h1>Доступ не одобрен</h1>
        <p>Свяжитесь с администратором, чтобы уточнить причину.</p>
    </div>
    <div class="tris-auth-actions">
        @if($contact)
            <a class="tris-auth-button tris-auth-primary" href="{{ $contact }}" target="_blank" rel="noopener noreferrer"><x-heroicon-o-paper-airplane /> Написать администратору</a>
        @else
            <p class="tris-auth-status">Контакт администратора пока не настроен.</p>
        @endif
        @include('auth.mobile-scene-logout')
    </div>
@endif

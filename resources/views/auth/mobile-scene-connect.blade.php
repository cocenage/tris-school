@php($waiting = $link && $link->expires_at->isFuture() && in_array($link->status, ['pending', 'approved'], true))
<div class="tris-auth-middle tris-connect-intro">
    @include('auth.mobile-scene-brand')
    <h1>{{ $waiting ? 'Подтверди вход' : 'Войти по TRIS ID' }}</h1>
    @if($waiting)
        <p>Открой на основном устройстве<br>Профиль → Подключённые устройства.</p>
        <div class="tris-connect-code-panel">
            <span>Код подтверждения</span>
            <strong class="tris-auth-code" aria-label="Код подтверждения: {{ $link->comparison_code }}">{{ $link->comparison_code }}</strong>
        </div>
        <p>Введи этот код на основном устройстве. Запрос действует пять минут.</p>
    @elseif($link)
        <p>Запрос завершён или истёк.<br>Создай новый запрос на вход.</p>
    @else
        <p>Введи свой восьмизначный TRIS ID.<br>Он находится в профиле Академии.</p>
    @endif
</div>
<div class="tris-auth-actions tris-connect-actions">
    @include('auth.mobile-scene-errors')
    @if($waiting)
        <div class="tris-connect-status" role="status"><span class="tris-auth-spinner" aria-hidden="true"></span> Ожидание подтверждения</div>
        <p class="tris-connect-security">Никому не сообщай код, если не подключаешь устройство сам.</p>
        <form id="claim" action="{{ route('access.connect.claim') }}" method="POST" data-auth-form data-auth-poll-claim>
            @csrf
            <button class="tris-auth-button tris-auth-primary" type="submit" data-busy-text="Проверяем…">Проверить подтверждение</button>
        </form>
    @else
        <form action="{{ route('access.connect.start') }}" method="POST" data-auth-form>
            @csrf
            <label class="tris-connect-label" for="tris-id">TRIS ID</label>
            <input id="tris-id" name="tris_id" type="text" inputmode="numeric" pattern="[1-9][0-9]{7}" maxlength="8" required autocomplete="off" placeholder="00000000" value="{{ old('tris_id') }}" @error('tris_id') aria-invalid="true" @enderror>
            <button class="tris-auth-button tris-auth-primary" type="submit" data-busy-text="Подключаемся…">Продолжить</button>
        </form>
    @endif
    <a class="tris-auth-button tris-auth-secondary" href="{{ route('landing.page') }}" data-auth-link>Назад</a>
</div>

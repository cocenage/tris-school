@extends('layouts.tris-recovery')
@section('title', 'Подключение устройств')
@section('content')
    @if(app(\App\Services\RolePreviewContext::class)->displayRole() === null)
        <span hidden data-tris-device-probe="{{ route('profile.devices.pending', [], false) }}" data-device-page="{{ route('profile.devices', [], false) }}" data-rendered-count="{{ $links->count() }}"></span>
        <script src="{{ asset('js/tris-device-link.js').'?v='.filemtime(public_path('js/tris-device-link.js')) }}" defer></script>
    @endif
    <header class="actions" style="align-items:center">
        <a class="button back" href="{{ route('page-profile') }}" aria-label="Назад">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>
        </a>
        <h1 style="flex:1; min-width:0">Устройства</h1>
    </header>
    <div class="card">
        <p class="muted">Ваш TRIS ID</p>
        <p class="device-id">{{ $user->tris_id }}</p>
        <p class="muted">Подтверждайте только подключения, которые вы начали самостоятельно. Введите код с нового устройства.</p>
    </div>
    @if(session('tris_device_notice'))
        <p class="notice" role="status">{{ session('tris_device_notice') }}</p>
    @endif
    @if($errors->any())
        <p class="danger" role="alert">Проверьте шестизначный код и повторите попытку.</p>
    @endif
    @forelse ($links as $link)
        <form class="card" action="{{ route('profile.devices.decision', $link) }}" method="POST" autocomplete="off">
            @csrf
            <h2>Новое устройство</h2>
            <p class="muted">Запрос в {{ $link->created_at->format('H:i') }} · до {{ $link->expires_at->format('H:i') }}</p>
            <label for="device-code-{{ $link->id }}">Код с нового устройства
                <input class="code" id="device-code-{{ $link->id }}" name="comparison_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off" placeholder="000000" @if(($wrongCodeLink ?? null) === $link->id) aria-invalid="true" aria-describedby="device-error-{{ $link->id }}" @endif>
            </label>
            @if(($wrongCodeLink ?? null) === $link->id)
                <p class="danger" role="alert" id="device-error-{{ $link->id }}">Код не совпадает. Проверьте код на новом устройстве.</p>
            @endif
            <button type="submit" class="button primary full" name="decision" value="approve">Подтвердить</button>
            <button type="submit" class="button secondary full" name="decision" value="reject" formnovalidate>Отклонить</button>
        </form>
    @empty
        <div class="card">
            <h2>Нет ожидающих запросов</h2>
            <p class="muted">Начните вход по TRIS ID на новом устройстве, затем обновите эту страницу.</p>
        </div>
    @endforelse
    <div class="actions bottom">
        <a class="button full" href="{{ route('profile.devices') }}">Обновить</a>
    </div>
@endsection

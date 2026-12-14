@if((app()->environment('mobiledev') || \App\Services\MobilePreview::active(request())) && auth()->user()?->isApproved())
@component('layouts.app', ['title' => 'Подключённые устройства'])
    @slot('header')
        <div class="hidden"></div>
    @endslot
    <div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#171717]">
        <x-mobile.page-header title="Подключённые устройства" class="mb-5" />
        <div class="mb-5 flex items-center gap-3 rounded-[24px] bg-white p-4">
            <x-mobile.profile-data-icon name="identification" />
            <div class="min-w-0 flex-1">
                <p class="text-[13px] text-[#777777]">TRIS ID</p>
                <p class="break-words text-[18px] font-semibold">{{ $user->tris_id }}</p>
            </div>
        </div>
        @if(session('tris_device_notice'))
            <p class="mb-3 rounded-[18px] bg-white p-3 text-[14px] text-[#166534]" role="status">{{ session('tris_device_notice') }}</p>
        @endif
        @if($errors->any())
            <p class="mb-3 rounded-[18px] bg-white p-3 text-[14px] text-[#9B1C1C]" role="alert">Проверьте шестизначный код и повторите попытку.</p>
        @endif
        <section class="flex flex-col gap-3">
            <h2 class="px-1 text-[13px] font-medium text-[#777777]">Запросы на подключение</h2>
            @forelse($links as $link)
                <form action="{{ route('profile.devices.decision', $link) }}" method="POST" autocomplete="off" class="flex flex-col gap-3 rounded-[24px] bg-white p-4">
                    @csrf
                    <div class="flex items-center gap-3">
                        <x-mobile.profile-data-icon name="device-phone-mobile" />
                        <div class="min-w-0 flex-1">
                            <h3 class="text-[15px] font-semibold">Новое устройство</h3>
                            <p class="mt-1 text-[13px] text-[#777777]">Запрос в {{ $link->created_at->format('H:i') }} · до {{ $link->expires_at->format('H:i') }}</p>
                        </div>
                    </div>
                    <p class="text-[13px] leading-5 text-[#777777]">Подтверждайте только свои запросы.</p>
                    <label for="device-code-{{ $link->id }}" class="text-[14px] font-medium">Код с нового устройства</label>
                    <input id="device-code-{{ $link->id }}" name="comparison_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off" placeholder="000000" class="min-h-12 w-full rounded-[16px] border-0 bg-[#F5F5F5] px-4 text-center text-[20px] tracking-[0.16em] focus:ring-2 focus:ring-[#317AB4]" @if(($wrongCodeLink ?? null) === $link->id) aria-invalid="true" aria-describedby="device-error-{{ $link->id }}" @endif>
                    @if(($wrongCodeLink ?? null) === $link->id)
                        <p class="text-[13px] text-[#9B1C1C]" role="alert" id="device-error-{{ $link->id }}">Код не совпадает. Проверьте код на новом устройстве.</p>
                    @endif
                    <button type="submit" class="tris-action-primary w-full" name="decision" value="approve">Подтвердить</button>
                    <button type="submit" class="tris-mobile-press min-h-11 w-full rounded-full bg-[#F5F5F5] text-[14px] font-medium text-[#9B1C1C]" name="decision" value="reject" formnovalidate>Отклонить</button>
                </form>
            @empty
                <div class="rounded-[24px] bg-white p-4 text-[15px] text-[#777777]">Нет ожидающих запросов</div>
            @endforelse
            <a href="{{ route('profile.devices') }}" class="tris-mobile-press flex min-h-12 items-center justify-center gap-2 rounded-[24px] bg-white px-4 text-[14px] font-medium"><x-heroicon-o-arrow-path class="size-5" /> Обновить</a>
        </section>
        <x-mobile.page-action-bar :back="route('page-profile')" class="tris-article-actions" style="bottom:calc(var(--tris-dock-bottom) + var(--tris-nav-height) + var(--tris-nav-gap))" />
    </div>
@endcomponent
@else
@section('title', 'Подключённые устройства')
@section('content')
    @if(app(\App\Services\RolePreviewContext::class)->displayRole() === null)
        <span hidden data-tris-device-probe="{{ route('profile.devices.pending', [], false) }}" data-device-page="{{ route('profile.devices', [], false) }}" data-rendered-count="{{ $links->count() }}"></span>
        <script src="{{ asset('js/tris-device-link.js').'?v='.filemtime(public_path('js/tris-device-link.js')) }}" defer></script>
    @endif
    <header class="actions" style="align-items:center">
        <a class="button back" href="{{ route('page-profile') }}" aria-label="Назад">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>
        </a>
        <h1 style="flex:1; min-width:0">Подключённые устройства</h1>
    </header>
    <div class="card">
        <p class="muted">Ваш TRIS ID</p>
        <p class="device-id">{{ $user->tris_id }}</p>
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
            <p class="muted">Подтверждайте только свои запросы.</p>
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
        </div>
    @endforelse
    <div class="actions bottom">
        <a class="button full" href="{{ route('profile.devices') }}">Обновить</a>
    </div>
@endsection

@include('layouts.tris-recovery')
@endif

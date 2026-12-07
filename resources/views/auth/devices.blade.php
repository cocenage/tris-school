@component('layouts.app', ['title' => 'Подключённые устройства'])
    @slot('header')
        <div class="hidden"></div>
    @endslot

    <div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#171717]">
        <x-mobile.page-header title="Подключённые устройства" class="mb-5" />

        <section class="mb-6 rounded-[24px] bg-white p-4">
            <div class="flex items-center gap-3">
                <x-mobile.profile-data-icon name="device-phone-mobile" class="size-8" />
                <div class="min-w-0 flex-1">
                    <p class="text-[15px] font-medium">Текущее устройство</p>
                    <p class="mt-1 break-words text-[13px] text-[#777777]">TRIS ID: {{ $user->tris_id }}</p>
                </div>
                <x-heroicon-o-check-circle class="size-6 shrink-0 text-[#478760]" />
            </div>
        </section>

        <section class="flex flex-col gap-2.5">
            <h2 class="px-1 text-[13px] font-medium text-[#777777]">Запросы на подключение</h2>

            @forelse ($links as $link)
                <div class="rounded-[24px] bg-white p-4">
                    <div class="mb-4 flex items-center gap-3">
                        <x-mobile.profile-data-icon name="device-phone-mobile" class="size-8" />
                        <div class="min-w-0 flex-1">
                            <p class="text-[15px] font-medium">Новое устройство</p>
                            <p class="mt-1 text-[13px] text-[#777777]">Запрос в {{ $link->created_at->format('H:i') }} · до {{ $link->expires_at->format('H:i') }}</p>
                        </div>
                    </div>
                    <p class="mb-3 text-[13px] leading-relaxed text-[#777777]">Подтверждайте только подключения, которые вы начали самостоятельно.</p>
                    <form action="{{ route('profile.devices.decision', $link) }}" method="POST" class="flex flex-col gap-3">
                        @csrf
                        <label for="comparison-code-{{ $link->id }}" class="text-[14px] font-medium">Код нового устройства</label>
                        <input id="comparison-code-{{ $link->id }}" name="comparison_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off" placeholder="000000" class="min-h-12 w-full rounded-[16px] border-0 bg-[#F5F5F5] px-4 text-[18px] tracking-[0.2em] text-[#171717] focus:ring-2 focus:ring-[#2A1F1A]">
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" name="decision" value="approve" class="tris-mobile-press min-h-11 flex-1 rounded-full bg-[#2A1F1A] px-4 text-[14px] font-medium text-white">Подтвердить</button>
                            <button type="submit" name="decision" value="reject" formnovalidate class="tris-mobile-press min-h-11 flex-1 rounded-full bg-[#F5F5F5] px-4 text-[14px] font-medium text-[#B74646]">Отклонить</button>
                        </div>
                    </form>
                </div>
            @empty
                <div class="rounded-[24px] bg-white p-4">
                    <p class="text-[15px] text-[#777777]">Нет ожидающих запросов.</p>
                </div>
            @endforelse

            @if ($errors->any())
                <p role="alert" class="rounded-[16px] bg-white p-3 text-[14px] text-[#B74646]">{{ $errors->first() }}</p>
            @endif
            <a href="{{ route('profile.devices') }}" class="tris-mobile-press flex min-h-12 items-center justify-center gap-2 rounded-[24px] bg-white px-4 text-[14px] font-medium">
                <x-heroicon-o-arrow-path class="size-5" /> Обновить
            </a>
        </section>

        @if ((app()->environment('mobiledev') || \App\Services\MobilePreview::active(request())) && auth()->user()?->isApproved())
            <x-mobile.page-action-bar :back="route('page-profile')" class="tris-article-actions" />
        @else
            <a href="{{ route('page-profile') }}" class="mt-5 inline-flex min-h-11 items-center gap-2 rounded-full bg-white px-4 text-[14px] font-medium"><x-heroicon-o-arrow-left class="size-5" /> Назад</a>
        @endif
    </div>
@endcomponent

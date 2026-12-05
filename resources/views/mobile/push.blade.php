@component('layouts.app', ['title' => 'Уведомления · TRIS Academy'])
    <section class="tris-push-settings tris-request-form min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]">
        <x-mobile.page-header title="Уведомления" class="mb-6" />
        <div class="rounded-[24px] bg-white px-4 py-4">
            <div class="flex items-start gap-3">
                <x-mobile.profile-data-icon name="bell" />
                <div class="min-w-0 flex-1">
                    <h2 class="text-[16px] font-semibold">Push-уведомления</h2>
                    <p class="mt-1 text-[14px] leading-5 text-[#777777]">Ответы на заявки на этом устройстве, даже когда Академия закрыта.</p>
                </div>
            </div>
            <p id="tris-push-status" class="mt-4 border-t border-dashed border-[#EAEAEA] pt-3 text-[14px] text-[#777777]" role="status">Проверяем Android…</p>
            <div class="mt-4">
                <button id="tris-push-enable" class="tris-action-primary flex min-h-12 w-full justify-center rounded-full" type="button" disabled @if(session('mobile_push_opted_in')) hidden @endif>Включить уведомления</button>
                <button id="tris-push-disable" class="tris-mobile-press min-h-12 w-full rounded-full bg-[#F5F5F5] px-4 text-[14px] font-semibold" type="button" disabled @unless(session('mobile_push_opted_in')) hidden @endunless>Отключить уведомления</button>
            </div>
        </div>
        <p class="mt-4 px-1 text-[13px] leading-5 text-[#777777]">Все ответы остаются в заявках и журнале Академии. Отключение push не удаляет их.</p>
        @if($history->isNotEmpty())
            <details class="mt-6 rounded-[24px] bg-white px-4 py-4">
                <summary class="cursor-pointer text-[14px] font-medium">Диагностика доставки</summary>
                <p class="mt-3 text-[12px] leading-5 text-[#777777]">Принято Firebase не означает, что уведомление было доставлено на телефон.</p>
                @foreach($history as $item)
                    <div class="mt-3 border-t border-dashed border-[#EAEAEA] pt-3 text-[13px]">
                        <p>{{ ['pending'=>'В обработке','accepted'=>'Принято Firebase','failed'=>'Ошибка отправки'][$item->status] ?? $item->status }}</p>
                        <p class="text-[#777777]">{{ \Carbon\Carbon::parse($item->created_at)->timezone('Europe/Rome')->format('d.m.Y H:i') }}</p>
                        @if($item->received_at)<p class="text-[#777777]">Получено в приложении</p>@endif
                        @if($item->opened_at)<p class="text-[#777777]">Открыто</p>@endif
                    </div>
                @endforeach
            </details>
        @endif
        <x-mobile.page-action-bar :back="route('page-profile')" />
    </section>
@endcomponent

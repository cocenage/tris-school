@php
    $config = ['steps' => array_values($steps), 'progress' => $guideProgress, 'endpoint' => route('form-guides.academy', [], false), 'home' => route('page-home', [], false)];
    $entryKey = 'tris.guide.manual.v3.'.auth()->id().'.'.auth()->user()?->role;
@endphp
<div data-tris-academy-guide data-guide-config="{{ json_encode($config, JSON_INVALID_UTF8_SUBSTITUTE) }}" data-guide-entry-key="{{ $entryKey }}" data-guide-home="{{ $config['home'] }}" class="tris-native-guide" hidden>
    <div data-guide-pane></div><div data-guide-pane></div><div data-guide-pane></div><div data-guide-pane></div>
    <div data-guide-highlight hidden></div>
    <div data-guide-card class="tris-native-guide-card" role="dialog" aria-modal="true" aria-labelledby="tris-native-guide-title">
        <p data-guide-chapter class="mb-1 text-[11px] font-medium text-[#858585]"></p>
        <div class="mb-2 flex items-start justify-between gap-3">
            <h2 id="tris-native-guide-title" data-guide-title class="text-[16px] font-semibold"></h2>
            <button type="button" data-guide-close class="text-[14px] text-[#52627A]">Закрыть</button>
        </div>
        <p data-guide-text class="text-[14px] leading-[1.5] text-[#555]"></p>
        <div data-guide-demo="planner" class="tris-guide-demo" hidden><div class="tris-guide-demo-planner"><span>06</span><span class="tris-guide-demo-tap"></span><span class="tris-guide-demo-sheet"><x-heroicon-o-chevron-up class="size-4" />Задачи</span></div></div>
        <div data-guide-demo="swipe" class="tris-guide-demo" hidden><div class="tris-guide-demo-swipe"><span class="tris-guide-demo-done"><x-heroicon-o-check class="size-5" />Готово</span><span class="tris-guide-demo-row"><x-heroicon-o-home class="size-5" />Уборка</span></div></div>
        <div data-guide-demo="hold quick" class="tris-guide-demo" hidden><div class="tris-guide-demo-hold"><span class="tris-guide-demo-hold-icon"><x-heroicon-o-hand-raised class="size-5" /><i></i></span><span>Удерживай → выбери → отпусти</span></div></div>
        <div data-guide-demo="quick" class="tris-guide-quick-preview" hidden><div data-guide-quick-tabs class="tris-guide-quick-tabs" role="group" aria-label="Примеры быстрых действий"></div><div data-guide-quick-items class="tris-guide-quick-example"></div><p class="mt-1 text-[11px] text-[#777]">Рабочие действия не выполняются.</p></div>
        <div data-guide-demo="search" class="tris-guide-demo" hidden><div class="tris-guide-search-example"><x-heroicon-o-magnifying-glass class="size-4" />Инвентарь</div><div class="tris-guide-search-categories"><span>Все</span><span>Инструкции</span><span>Заявки</span><span>Разделы</span></div><p class="mt-2 text-[11px] text-[#777]">Пример категорий результатов.</p></div>
        <div data-guide-demo="widgets" class="tris-guide-widget-grid" hidden><div><div class="tris-guide-widget-preview"><strong>07</strong><small>Добрый день!</small></div><span>Фокус</span></div><div><div class="tris-guide-widget-preview tris-guide-widget-planner"><i></i><i></i><i></i></div><span>Планер</span></div><div><div class="tris-guide-widget-preview"><strong>07</strong><small>Добрый день!</small><div class="tris-guide-widget-planner"><i></i><i></i></div></div><span>Фокус + Планер</span></div></div>
        <p data-guide-error class="mt-2 text-[13px] text-[#C53B32]" role="alert" hidden></p>
        <div class="mt-4 flex items-center justify-between gap-3"><span data-guide-progress class="text-[12px] text-[#7D8CA3]"></span><div class="flex gap-2"><button type="button" data-guide-back class="rounded-full bg-[#F1F4F8] px-4 py-2 text-[14px]">Назад</button><button type="button" data-guide-next class="tris-action-primary">Далее</button></div></div>
    </div>
</div>

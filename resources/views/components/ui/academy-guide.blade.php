@php
    $config = ['steps' => array_values($steps), 'progress' => $guideProgress, 'endpoint' => route('form-guides.academy', [], false), 'home' => route('page-home', [], false), 'release' => route('page-menu', [], false).'#academy-release'];
    $entryKey = 'tris.guide.manual.v3.'.auth()->id().'.'.auth()->user()?->role;
@endphp
<div data-tris-academy-guide data-guide-config="{{ json_encode($config, JSON_INVALID_UTF8_SUBSTITUTE) }}" data-guide-entry-key="{{ $entryKey }}" data-guide-home="{{ $config['home'] }}" class="tris-native-guide" hidden>
    <div data-guide-pane></div><div data-guide-pane></div><div data-guide-pane></div><div data-guide-pane></div>
    <div data-guide-highlight hidden></div>
    <section data-guide-card class="tris-native-guide-card" role="dialog" aria-labelledby="tris-native-guide-title">
        <div class="tris-guide-topline">
            <span data-guide-chapter></span><span data-guide-progress></span>
            <button type="button" data-guide-close aria-label="Закрыть обучение"><x-heroicon-o-x-mark class="size-4" /></button>
        </div>
        <h2 id="tris-native-guide-title" data-guide-title></h2>
        <p data-guide-text></p>
        <div data-guide-overview class="tris-guide-overview" hidden>
            <div><x-heroicon-o-book-open class="size-5" /><span><b>База</b><small>Рабочие инструкции и обучение</small></span></div>
            <div><x-heroicon-o-magnifying-glass class="size-5" /><span><b>Меню</b><small>{{ auth()->user()->role === 'cleaner' ? 'Отдел качества' : 'Пользователи' }}, квартиры, новости и поиск</small></span></div>
            <div><x-heroicon-o-home class="size-5" /><span><b>Трис</b><small>Фокус, Планер; удержание — профиль</small></span></div>
            <div><x-heroicon-o-document-text class="size-5" /><span><b>Заявки</b><small>Создание и отслеживание заявок</small></span></div>
            <div><x-heroicon-o-clipboard-document-check class="size-5" /><span><b>Контроли</b><small>{{ auth()->user()->role === 'cleaner' ? 'Твои результаты и рекомендации' : 'Проверки, коучинги и Антикапля' }}</small></span></div>
        </div>
        <div data-guide-demo="swipe" class="tris-guide-practice" hidden>
            <div class="tris-guide-practice-caption">Пример · не рабочая задача</div>
            <div class="tris-guide-practice-track">
                <span aria-hidden="true"><x-heroicon-o-check class="size-5" /> Готово</span>
                <button type="button" data-guide-practice class="tris-guide-practice-row" aria-label="Отметить демонстрационную задачу выполненной">
                    <x-heroicon-o-clipboard-document-check class="size-5 shrink-0" />
                    <span>Попробуй свайп вправо</span><x-heroicon-o-arrow-right class="size-4 shrink-0" />
                </button>
            </div>
        </div>
        <div data-guide-demo="widgets" class="tris-guide-widget-grid" hidden>
            <div><div class="tris-guide-widget-preview"><strong>07</strong><small>Добрый день!</small></div><span>Фокус</span></div>
            <div><div class="tris-guide-widget-preview tris-guide-widget-planner"><i></i><i></i><i></i></div><span>Планер</span></div>
            <div><div class="tris-guide-widget-preview"><strong>07</strong><small>Добрый день!</small><div class="tris-guide-widget-planner"><i></i><i></i></div></div><span>Фокус + Планер</span></div>
        </div>
        <p data-guide-error class="tris-guide-error" role="alert" hidden></p>
        <div class="tris-guide-actions">
            <button type="button" data-guide-back class="tris-guide-back">Назад</button>
            <button type="button" data-guide-next class="tris-guide-primary">Начать</button>
        </div>
        <div data-guide-finish class="tris-guide-finish" hidden>
            <div class="tris-guide-release-title">TRIS Academy 1.0! 🎰😳😍</div>
            <p>Все подробности — в статье о новой Академии.</p>
            <button type="button" data-guide-article class="tris-guide-primary">Читать статью <x-heroicon-o-arrow-up-right class="size-4" /></button>
            <button type="button" data-guide-done class="tris-guide-back">Завершить обучение</button>
        </div>
    </section>
</div>

@php
    $config = ['steps' => array_values($steps), 'progress' => $guideProgress, 'endpoint' => route('form-guides.academy', [], false), 'home' => route('page-home', [], false), 'release' => route('page-menu', [], false).'#academy-release'];
    $entryKey = 'tris.guide.manual.v3.'.auth()->id().'.'.auth()->user()?->role;
    $cleaner = auth()->user()->role === 'cleaner';
    $exampleDate = now('Europe/Rome')->locale('ru');
@endphp
<dialog data-tris-academy-guide data-guide-config="{{ json_encode($config, JSON_INVALID_UTF8_SUBSTITUTE) }}" data-guide-entry-key="{{ $entryKey }}" data-guide-home="{{ $config['home'] }}" class="tris-story-guide" aria-label="Знакомство с Академией" hidden>
    <div class="tris-story-top">
        <div class="tris-story-bars" aria-hidden="true">@for($i = 0; $i < 6; $i++)<i data-story-bar></i>@endfor</div>
        <div class="tris-story-meta"><span>TRIS Academy</span><span data-guide-progress></span><button type="button" data-guide-close aria-label="Закрыть обучение"><x-heroicon-o-x-mark class="size-5" /></button></div>
    </div>
    <div class="tris-story-scroll" data-story-scroll>
        <section data-story-slide class="tris-story-slide" aria-labelledby="tris-story-day">
            <div class="tris-story-art">
                <span class="tris-story-example-label">Пример рабочего дня</span>
                <div class="tris-story-focus">
                    <div class="tris-story-date"><strong>{{ $exampleDate->format('d') }}</strong><span>{{ \Illuminate\Support\Str::ucfirst($exampleDate->translatedFormat('l')) }}<br><small>{{ \Illuminate\Support\Str::ucfirst($exampleDate->translatedFormat('F')) }}</small></span></div>
                    <p class="tris-story-pulse">Доброе утро! <span>Сегодня у тебя <x-mobile.dock-icon name="clipboard" /> <b>3 уборки</b> и <x-mobile.dock-icon name="approved" /> <b>1 задача.</b></span></p>
                    <div class="tris-story-planner">
                        <div class="tris-story-handle"></div><div class="tris-story-task"><x-mobile.task-icon type="cleaning" /><span>Уборка<small>Учебная квартира 01 · 09:00</small></span></div>
                        <div class="tris-story-task"><x-mobile.dock-icon name="approved" /><span>Рабочая задача</span></div>
                    </div>
                </div>
            </div>
            <div class="tris-story-copy"><span>01 · Фокус и Планер</span><h2 id="tris-story-day">Твой день.<br>Всё важное.</h2><p>Фокус собирает сводку на сегодня. Нажми на дату или потяни Планер вверх, чтобы увидеть задачи и календарь.</p></div>
        </section>
        <section data-story-slide class="tris-story-slide" aria-labelledby="tris-story-gestures" hidden>
            <div class="tris-story-art tris-story-gestures">
                <div class="tris-story-swipe"><div class="tris-story-swipe-result"><x-heroicon-o-check class="size-6" /> Готово</div><div class="tris-story-swipe-row"><x-mobile.task-icon type="cleaning" /><span>Уборка</span><x-heroicon-o-arrow-right class="size-5" /></div></div>
                <div class="tris-story-mini-menu"><div><x-mobile.profile-data-icon name="user" /> Профиль</div>@if(auth()->user()->canManageTasks())<div><x-mobile.dock-icon name="approved" /> Создать задачу</div>@endif</div>
                <div class="tris-story-dock" aria-hidden="true">
                    @foreach(['book-3' => 'База', 'app' => 'Меню', 'tris' => 'Трис', 'clipboard' => 'Заявки', 'approved' => 'Контроли'] as $icon => $label)
                        <div @class(['tris-story-dock-active' => $icon === 'tris'])><x-mobile.dock-icon :name="$icon" /><small>{{ $label }}</small>@if($icon === 'tris')<i></i>@endif</div>
                    @endforeach
                </div>
            </div>
            <div class="tris-story-copy"><span>02 · Жесты</span><h2 id="tris-story-gestures">Одним<br>движением.</h2><p>Свайп вправо завершает обычную задачу, влево — открывает привязанный чат. Удерживай кнопку навбара для быстрых действий.</p></div>
        </section>
        <section data-story-slide class="tris-story-slide" aria-labelledby="tris-story-tools" hidden>
            <div class="tris-story-art tris-story-tool-list">
                <div><x-mobile.dock-icon name="clipboard" /><span><b>Заявки</b><small>Инвентарь, зарплата, выходной, отпуск, график, обратная связь</small></span></div>
                <div><x-mobile.dock-icon name="approved" /><span><b>Контроли</b><small>{{ $cleaner ? 'Результаты, фото и рекомендации' : 'Проверки, коучинги и Антикапля' }}</small></span></div>
                <div><x-mobile.dock-icon name="book-3" /><span><b>База знаний</b><small>Инструкции и профессиональное обучение</small></span></div>
            </div>
            <div class="tris-story-copy"><span>03 · Рабочие инструменты</span><h2 id="tris-story-tools">Всё для<br>работы.</h2><p>Создавай заявки, следи за качеством и находи рабочие инструкции. Каждый инструмент — в своём разделе.</p></div>
        </section>
        <section data-story-slide class="tris-story-slide" aria-labelledby="tris-story-search" hidden>
            <div class="tris-story-art tris-story-search-art">
                <div class="tris-story-tiles"><div><x-mobile.profile-data-icon name="team" /><b>{{ $cleaner ? 'Отдел качества' : 'Пользователи' }}</b></div><div><x-heroicon-o-home class="size-8" /><b>Квартиры</b></div></div>
                <div class="tris-story-search-field"><x-mobile.dock-icon name="search" /><span>Инвентарь</span></div>
                <div class="tris-story-chips"><span>Все</span><span>Инструкции</span><span>Заявки</span></div>
                <div class="tris-story-result"><x-mobile.dock-icon name="book-3" /><span>Инструкция по инвентарю<small>База знаний · пример</small></span></div>
                <div class="tris-story-result"><x-mobile.profile-data-icon name="user" /><span>Твой профиль<small>Имя в Фокусе или удержание Трис</small></span></div>
            </div>
            <div class="tris-story-copy"><span>04 · Меню, поиск и профиль</span><h2 id="tris-story-search">Всё<br>под рукой.</h2><p>В Меню — квартиры, справочники и глобальный поиск по доступным данным. Нажми на своё имя в Фокусе, чтобы открыть профиль.</p></div>
        </section>
        <section data-story-slide class="tris-story-slide" aria-labelledby="tris-story-widgets" hidden>
            <div class="tris-story-art tris-story-widgets-art">
                <div class="tris-story-widget"><span>Фокус</span><div><strong>{{ $exampleDate->format('d') }}</strong><small>Сегодня 3 задачи</small></div></div>
                <div class="tris-story-widget"><span>Планер</span><div class="tris-story-widget-tasks"><p><x-mobile.task-icon type="cleaning" /> Уборка</p><p><x-mobile.dock-icon name="approved" /> Рабочая задача</p></div></div>
                <div class="tris-story-widget tris-story-widget-combined"><span>Фокус + Планер</span><div><strong>{{ $exampleDate->format('d') }}</strong><small>Доброе утро!</small><div class="tris-story-widget-tasks"><p><x-mobile.task-icon type="cleaning" /> Уборка</p></div></div></div>
            </div>
            <div class="tris-story-copy"><span>05 · Android</span><h2 id="tris-story-widgets">Академия<br>всегда рядом.</h2><p>В Android-сборке с поддержкой виджетов удерживай рабочий стол → Виджеты → TRIS Academy. Выбери один из трёх и настрой размер.</p></div>
        </section>
        <section data-story-slide class="tris-story-slide tris-story-final" aria-labelledby="tris-story-finish" hidden>
            <div class="tris-story-art tris-story-final-art"><x-mobile.dock-icon name="tris" /><strong>1.0</strong><span>TRIS Academy</span></div>
            <div class="tris-story-copy"><span>06 · Добро пожаловать</span><h2 id="tris-story-finish">Новая<br>Академия.</h2><p>Ты знаешь главное. Продолжай работу или открой статью о релизе. Вернуться к знакомству можно из профиля.</p></div>
        </section>
    </div>
    <div class="tris-story-footer">
        <p data-guide-error class="tris-guide-error" role="status" hidden></p>
        <button type="button" data-guide-article class="tris-story-article" hidden>Читать статью <x-heroicon-o-arrow-up-right class="size-4" /></button>
        <div class="tris-story-actions"><button type="button" data-guide-back class="tris-story-back">Назад</button><button type="button" data-guide-next class="tris-story-next">Далее</button></div>
    </div>
</dialog>

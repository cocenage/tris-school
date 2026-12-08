@php
    $user = auth()->user();
    $cleaner = $user->role === 'cleaner';
    $people = $cleaner
        ? (\App\Services\QualityDepartment::canView($user) ? 'Отдел качества — команда, к которой можно обратиться по вопросам качества.' : 'В меню доступны только разрешённые тебе справочники.')
        : ($user->canViewAllStaffActivity() ? 'Пользователи — сотрудники, их профили и доступные рабочие данные.' : 'В меню доступны только разрешённые тебе справочники.');
    $section = match (request()->route()?->getName()) {
        'page-menu' => [
            'id' => 'menu', 'title' => 'Меню и поиск', 'target' => 'academy-search-field',
            'lines' => [$people, 'Квартиры — доступные карточки и материалы. Ниже — новости и уведомления.', 'Строка внизу — глобальный поиск по Академии.'],
        ],
        'page-applications' => [
            'id' => 'requests', 'title' => 'Твои заявки', 'target' => 'academy-requests',
            'lines' => ['Здесь заявки на инвентарь, зарплату, выходной, отпуск, график и обратную связь.', 'Удерживай Заявки в навбаре, чтобы создать новую или продолжить черновик. В списке смотри статус и используй поиск и фильтры.'],
        ],
        'page-checks' => [
            'id' => 'checks', 'title' => $cleaner ? 'Твоё качество' : 'Контроли и качество', 'target' => 'academy-checks',
            'lines' => $cleaner
                ? ['Здесь твои результаты контролей, коучингов и Антикапли.', 'Открой результат, чтобы посмотреть замечания, фотографии и рекомендации.']
                : ['Переключайся между контролями, коучингами и Антикаплей.', 'Используй поиск и фильтры. Удержание кнопки Контроли открывает доступные быстрые действия.'],
        ],
        'page-home.instructions' => [
            'id' => 'knowledge', 'title' => 'База знаний', 'target' => 'academy-base',
            'lines' => ['Открывай категории и инструкции по работе. Доступные материалы зависят от роли.', 'В статье можно перейти к нужному разделу, воспользоваться поиском и сообщить об ошибке.'],
        ],
        'page-apartments' => [
            'id' => 'apartments', 'title' => 'Квартиры', 'target' => 'academy-apartments-page',
            'lines' => ['Здесь карточки квартир и доступная рабочая информация.', 'Используй поиск. Если нужная квартира закрыта и доступен запрос доступа, запроси его из карточки.'],
        ],
        'page-profile' => [
            'id' => 'profile', 'title' => 'Твой профиль', 'target' => 'academy-profile-page',
            'lines' => ['Здесь твои данные, показатели качества и развитие.', 'В Данных можно изменить личную информацию, настройки интерфейса и управлять подключёнными устройствами.'],
        ],
        default => null,
    };
    $sections = $section ? [$section] : [];
    if ($section && $section['id'] === 'menu') {
        $sections[] = [
            'id' => 'search', 'title' => 'Глобальный поиск', 'target' => 'academy-search-field', 'trigger' => 'search',
            'lines' => [$cleaner
                ? 'Ищи доступные квартиры, инструкции, заявки, результаты проверок и отдел качества.'
                : 'Ищи доступных сотрудников, квартиры, инструкции, заявки, контроли и задачи.',
                'Введи хотя бы два символа. Категории сужают выдачу, а история помогает вернуться к недавнему.'],
        ];
    }
    $seenKeys = collect();
    try {
        $keys = array_map(fn ($item) => 'tris-academy-page-v1-'.$user->role.'-'.$item['id'], $sections);
        if ($keys) {
            $seenKeys = \App\Models\UserFormGuide::query()->where('user_id', $user->id)
                ->whereIn('form_key', $keys)->whereNotNull('seen_at')->pluck('form_key');
        }
    } catch (\Throwable) {
        // Keep the application available if the guide table is not ready.
    }
@endphp
@foreach($sections as $section)
    @php
        $hintKey = 'tris-academy-page-v1-'.$user->role.'-'.$section['id'];
    @endphp
    @continue($seenKeys->contains($hintKey))
    <aside class="tris-native-guide-card tris-page-hint" data-tris-page-hint
        data-hint-user="{{ $user->id }}" data-hint-trigger="{{ $section['trigger'] ?? 'entry' }}" data-hint-key="{{ $hintKey }}" data-hint-endpoint="{{ route('form-guides.seen', [], false) }}"
        data-hint-target="{{ $section['target'] }}" role="dialog" aria-label="{{ $section['title'] }}" hidden>
        <div class="tris-guide-topline">
            <span>Первое знакомство с разделом</span>
            <button type="button" data-hint-close aria-label="Закрыть подсказку"><x-heroicon-o-x-mark class="size-4" /></button>
        </div>
        <h2>{{ $section['title'] }}</h2>
        <div class="tris-page-hint-copy">
            @foreach($section['lines'] as $line)
                <p>{{ $line }}</p>
            @endforeach
        </div>
        <p data-hint-error class="tris-guide-error" role="alert" hidden>Не удалось сохранить. Попробуй ещё раз.</p>
        <div class="tris-guide-actions"><button type="button" data-hint-done class="tris-guide-primary">Понятно</button></div>
    </aside>
@endforeach

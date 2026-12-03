<section id="supervisor-quality" class="space-y-4 scroll-mt-24" aria-labelledby="supervisor-quality-title">
    <div>
        <h2 id="supervisor-quality-title" class="text-xl font-semibold">Центр качества</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">Сигналы по доступным контролям команды за последние 30 дней.</p>
    </div>

    @if ($qualityUnavailable)
        <p class="rounded-2xl bg-white p-4 text-sm dark:bg-gray-900">Не удалось загрузить показатели качества. История контролей по-прежнему доступна.</p>
    @else
        <section class="space-y-3 rounded-2xl bg-white p-4 dark:bg-gray-900" aria-label="Динамика качества">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="font-semibold">Динамика качества</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $quality['trend_label'] }} · 7 дней против предыдущих 7</p>
                </div>
                <a class="text-sm font-medium underline" href="{{ route('page-analytics', ['tab' => 'quality']) }}">Аналитика</a>
            </div>
            @if ($quality['trend']['count'] > 0)
                <div class="flex flex-wrap items-baseline gap-3">
                    <span class="text-4xl font-semibold tabular-nums">{{ $quality['trend']['average'] === null ? '—' : $quality['trend']['average'].'%' }}</span>
                    @if ($quality['difference'] !== null)
                        <span @class(['text-sm font-medium tabular-nums', 'text-success-600 dark:text-success-400' => $quality['difference'] > 0, 'text-danger-600 dark:text-danger-400' => $quality['difference'] < 0])>{{ $quality['difference'] > 0 ? '+' : '' }}{{ $quality['difference'] }} п. п.</span>
                    @else
                        <span class="text-xs text-gray-500">Недостаточно данных для сравнения</span>
                    @endif
                    <span class="text-sm text-gray-500">Контролей: {{ $quality['trend']['count'] }}</span>
                </div>
                <div class="grid grid-cols-3 gap-2 text-sm">
                    @foreach (['green' => 'Зелёные', 'yellow' => 'Жёлтые', 'red' => 'Красные'] as $zone => $label)
                        <div class="min-w-0 rounded-xl bg-gray-50 p-3 dark:bg-gray-800">
                            <p @class(['text-xl font-semibold tabular-nums', 'text-success-600 dark:text-success-400' => $zone === 'green', 'text-warning-600 dark:text-warning-400' => $zone === 'yellow', 'text-danger-600 dark:text-danger-400' => $zone === 'red'])>{{ $quality['trend']['zones'][$zone] ?? 0 }}</p>
                            <p>{{ $label }}</p>
                        </div>
                    @endforeach
                </div>
                @if (($quality['trend']['zones']['unknown'] ?? 0) > 0)
                    <p class="text-xs text-gray-500">Без зоны: {{ $quality['trend']['zones']['unknown'] }}</p>
                @endif
            @else
                <p class="text-sm text-gray-500">За последние 7 дней нет завершённых контролей в этой выборке.</p>
            @endif
        </section>

        <div class="grid gap-4 lg:grid-cols-2">
            <section id="supervisor-coaching" class="min-w-0 space-y-3 rounded-2xl bg-white p-4 dark:bg-gray-900" aria-label="Кандидаты на коучинг">
                <div>
                    <h3 class="font-semibold">Рассмотреть коучинг @if ($quality['coaching_available']) · {{ $quality['coaching_count'] }} @endif</h3>
                    <p class="text-xs text-gray-500">Последний оценённый контроль: красная зона или отметка повтора / перепроверки. Без связанного завершённого коучинга.</p>
                </div>
                @if (! $quality['coaching_available'])
                    <p class="text-sm text-gray-500">Связи с коучингами недоступны. Рекомендации не рассчитаны.</p>
                @else
                    <div class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($quality['coaching'] as $item)
                            <div class="space-y-2 py-3">
                                <a href="{{ $item['control_url'] }}" class="block break-words font-medium">{{ $item['employee'] }}</a>
                                <p class="break-words text-xs text-gray-500">{{ $item['apartment'] }} · {{ $item['date'] }}</p>
                                <p class="text-sm">{{ $item['reason'] }}</p>
                                <a href="{{ $item['coaching_url'] }}" class="inline-flex items-center gap-1 text-sm font-medium underline">Провести коучинг <x-filament::icon icon="heroicon-o-chevron-right" class="h-4 w-4" /></a>
                            </div>
                        @empty
                            <p class="py-2 text-sm text-gray-500">Нет кандидатов по этим правилам.</p>
                        @endforelse
                    </div>
                    @if ($quality['coaching_count'] > count($quality['coaching']))
                        <p class="text-xs text-gray-500">Показаны 5 из {{ $quality['coaching_count'] }}. Остальные — в истории контролей.</p>
                    @endif
                @endif
            </section>

            <section class="min-w-0 space-y-3 rounded-2xl bg-white p-4 dark:bg-gray-900" aria-label="Повторные ошибки">
                <div>
                    <h3 class="font-semibold">Повторы и перепроверки</h3>
                    <p class="text-xs text-gray-500">Повторных ошибок: {{ $quality['repeat_count'] }} · отметок перепроверки: {{ $quality['recheck_count'] }}. История отметок, не список незакрытых задач.</p>
                </div>
                <div class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($quality['flags'] as $item)
                        <a href="{{ $item['control_url'] }}" class="block space-y-1 py-3">
                            <p class="break-words font-medium">{{ $item['employee'] }} · {{ $item['apartment'] }}</p>
                            <p class="text-xs text-gray-500">{{ $item['date'] }}</p>
                            @foreach ($item['findings'] as $finding)
                                <p class="break-words text-sm">{{ $finding['label'] }} <span class="text-xs text-gray-500">· {{ $finding['repeat'] ? 'Повтор' : '' }}{{ $finding['repeat'] && $finding['recheck'] ? ' / ' : '' }}{{ $finding['recheck'] ? 'Перепроверка' : '' }}</span></p>
                            @endforeach
                            @if ($item['finding_count'] > count($item['findings']))
                                <p class="text-xs text-gray-500">Ещё {{ $item['finding_count'] - count($item['findings']) }} в контроле</p>
                            @endif
                        </a>
                    @empty
                        <p class="py-2 text-sm text-gray-500">Таких отметок за период нет.</p>
                    @endforelse
                </div>
                <a class="text-sm underline" href="{{ route('page-checks', ['type' => 'control', 'completed' => '1', 'dateFrom' => $quality['from'], 'dateTo' => $quality['through']]) }}">История контролей за период</a>
            </section>
        </div>

        <section class="space-y-3 rounded-2xl bg-white p-4 dark:bg-gray-900" aria-label="Квартиры с замечаниями">
            <div>
                <h3 class="font-semibold">Квартиры с замечаниями · {{ $quality['apartment_count'] }}</h3>
                <p class="text-xs text-gray-500">Последние 30 дней. Сначала по числу красных, затем жёлтых контролей; это история, а не подтверждение текущего состояния квартиры.</p>
            </div>
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @forelse ($quality['apartments'] as $item)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div class="min-w-0">
                            <a href="{{ route('page-checks', ['type' => 'control', 'completed' => '1', 'apartmentId' => $item['apartment_id'], 'dateFrom' => $quality['from'], 'dateTo' => $quality['through']]) }}" class="break-words font-medium">{{ $item['name'] }}</a>
                            <p class="text-xs text-gray-500">Оценённых контролей: {{ $item['total'] }} · <a href="{{ $item['last_url'] }}" class="underline">Последнее замечание</a></p>
                        </div>
                        <div class="flex gap-3 text-sm tabular-nums">
                            <span class="text-danger-600 dark:text-danger-400">Красных: {{ $item['red'] }}</span>
                            <span class="text-warning-600 dark:text-warning-400">Жёлтых: {{ $item['yellow'] }}</span>
                        </div>
                    </div>
                @empty
                    <p class="py-2 text-sm text-gray-500">За период нет квартир с красными или жёлтыми контролями.</p>
                @endforelse
            </div>
            @if ($quality['apartment_count'] > count($quality['apartments']))
                <a class="text-sm underline" href="{{ route('page-checks', ['type' => 'control', 'completed' => '1', 'dateFrom' => $quality['from'], 'dateTo' => $quality['through']]) }}">История по всем квартирам</a>
            @endif
        </section>
    @endif
</section>

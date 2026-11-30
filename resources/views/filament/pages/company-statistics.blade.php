<x-filament-panels::page>
    @php
        $report = $this->report;
        $section = $report['section'];
        $quality = $report['quality'];
        $summary = $quality['summary'] ?? null;
        $sections = ['overview' => 'Обзор', 'quality' => 'Качество', 'supervisors' => 'Супервайзеры', 'districts' => 'Районы и квартиры', 'requests' => 'Заявки', 'staff' => 'Персонал'];
        $score = fn ($value) => $value === null ? '—' : number_format($value, 1, ',', ' ').'%';
        $count = fn ($value) => $value === null ? '—' : number_format($value, 0, ',', ' ');
        $controlUrl = fn ($id) => \App\Filament\Resources\ControlResponses\ControlResponseResource::getUrl('view', ['record' => $id], panel: 'admin');
        $tableClass = 'w-full text-sm text-start';
        $headClass = 'border-b border-gray-200 text-start text-gray-500 dark:border-gray-700 dark:text-gray-400';
        $rowClass = 'border-b border-gray-100 dark:border-gray-800';
        $cellClass = 'px-3 py-3 text-start tabular-nums';
    @endphp

    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $report['from']->format('d.m.Y') }} — {{ $report['through']->format('d.m.Y') }} · Europe/Rome</p>
            </div>
            <label class="flex items-center gap-2 text-sm">
                Период
                <select wire:model.live="period" class="rounded-lg border-gray-300 bg-white text-sm dark:border-gray-700 dark:bg-gray-900">
                    <option value="7">7 дней</option><option value="30">30 дней</option><option value="90">90 дней</option>
                </select>
            </label>
        </div>

        <div class="flex flex-wrap gap-2" aria-label="Разделы статистики">
            @foreach ($sections as $key => $label)
                <x-filament::button size="sm" :color="$section === $key ? 'primary' : 'gray'" wire:click="$set('section', '{{ $key }}')" :aria-pressed="$section === $key ? 'true' : 'false'">
                    {{ $label }}
                </x-filament::button>
            @endforeach
        </div>
        <p wire:loading class="text-sm text-gray-500" role="status">Обновление статистики…</p>

        @if (in_array($section, ['overview', 'quality', 'supervisors', 'districts'], true) && !$quality)
            <x-filament::section><p>Источник данных качества недоступен.</p></x-filament::section>
        @endif

        @if ($quality && in_array($section, ['overview', 'quality'], true))
            <x-filament::section heading="Качество контролей">
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 xl:grid-cols-5">
                    @foreach ([
                        ['Средняя оценка', $score($summary['average']), $summary['difference'] === null ? 'Нет сопоставимого периода' : sprintf('%+.1f п. п. к предыдущему периоду', $summary['difference'])],
                        ['Отправленные контроли', $count($summary['count']), 'С оценкой: '.$summary['scored']],
                        ['Охват клинеров', $score($summary['coverage']), $summary['checked'].' из '.$summary['eligible'].' действующих клинеров'],
                        ['Красная зона', $count($summary['zones']['red']), 'Критические ошибки в '.$summary['critical'].' контролях'],
                        ['Коучинги', $count($summary['coachings']), 'Отправленные записи'],
                    ] as [$label, $value, $note])
                        <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                            <div class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</div>
                            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $value }}</div>
                            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $note }}</div>
                        </div>
                    @endforeach
                </div>
                <p class="mt-3 text-xs text-gray-500">Охват рассчитан по текущему активному составу; это не историческая численность. Оценка отражает только проверенные уборки.</p>
                <div class="mt-5 flex h-3 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800" aria-hidden="true">
                    @foreach (['green' => '#16a34a', 'yellow' => '#eab308', 'red' => '#dc2626', 'unknown' => '#9ca3af'] as $zone => $color)
                        @if ($summary['zones'][$zone] > 0)
                            <span style="flex: {{ $summary['zones'][$zone] }}; background: {{ $color }}"></span>
                        @endif
                    @endforeach
                </div>
                <div class="mt-3 flex flex-wrap gap-4 text-sm">
                    @foreach (['green' => 'Зелёные', 'yellow' => 'Жёлтые', 'red' => 'Красные', 'unknown' => 'Без зоны'] as $zone => $label)
                        <span>{{ $label }}: <strong>{{ $summary['zones'][$zone] }}</strong></span>
                    @endforeach
                </div>
                <h3 class="mt-6 text-sm font-semibold">Средняя оценка по дням</h3>
                <div class="mt-3 flex h-28 items-end gap-px border-b border-gray-200 dark:border-gray-700">
                    @foreach ($quality['daily'] as $day)
                        <div class="flex h-full min-w-0 flex-1 items-end" title="{{ $day['date'] }} · {{ $score($day['average']) }} · контролей: {{ $day['count'] }}" aria-label="{{ $day['date'] }}: {{ $score($day['average']) }}">
                            @if ($day['average'] !== null)
                                <span class="w-full rounded-t-sm bg-sky-500" style="height: {{ max(0, min(100, $day['average'])) }}%"></span>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="mt-1 flex justify-between text-xs text-gray-500"><span>{{ $report['from']->format('d.m') }}</span><span>{{ $report['through']->format('d.m') }}</span></div>
                <p class="mt-2 text-xs text-gray-500">Пустой день означает отсутствие оценки, а не нулевое качество.</p>
            </x-filament::section>

            <x-filament::section heading="Клинеры без контроля за период">
                <p class="text-2xl font-semibold tabular-nums">{{ $quality['unchecked']->count() }}</p>
                <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @forelse ($quality['unchecked'] as $employee)
                        <a class="text-sm text-primary-600 hover:underline dark:text-primary-400" href="{{ \App\Filament\Resources\Users\UserResource::getUrl('index', ['tableSearch' => $employee->name], panel: 'admin') }}">{{ $employee->name }}</a>
                    @empty
                        <p class="text-sm text-gray-500">Нет сотрудников без контроля в текущем составе.</p>
                    @endforelse
                </div>
            </x-filament::section>
        @endif

        @if ($quality && $section === 'quality')
            <x-filament::section heading="Частые ошибки">
                <p class="mb-3 text-sm text-gray-500">Детализация доступна для {{ $quality['errors']['analyzed'] }} из {{ $quality['errors']['total'] }} контролей. Группировка по форме, помещению и тексту вопроса; частота, не доля ошибок.</p>
                <div class="overflow-x-auto">
                    <table class="{{ $tableClass }}">
                        <thead><tr class="{{ $headClass }}"><th class="{{ $cellClass }}">Помещение / вопрос</th><th class="{{ $cellClass }}">Ошибок</th><th class="{{ $cellClass }}">Критических</th><th class="{{ $cellClass }}">Примеры</th></tr></thead>
                        <tbody>
                        @forelse ($quality['errors']['rows']->take(30) as $item)
                            <tr class="{{ $rowClass }}">
                                <td class="{{ $cellClass }}"><div class="font-medium">{{ $item['question'] }}</div><div class="text-xs text-gray-500">{{ $item['room'] }} · форма #{{ $item['control_id'] }}</div></td>
                                <td class="{{ $cellClass }}">{{ $item['count'] }}</td><td class="{{ $cellClass }}">{{ $item['critical'] }}</td>
                                <td class="{{ $cellClass }}">@foreach ($item['examples'] as $id)<a class="me-2 text-primary-600 hover:underline dark:text-primary-400" href="{{ $controlUrl($id) }}">#{{ $id }}</a>@endforeach</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="{{ $cellClass }}">Нет доступных записей об ошибках.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
            <x-filament::section heading="Последние контроли за период">
                <div class="overflow-x-auto"><table class="{{ $tableClass }}">
                    <thead><tr class="{{ $headClass }}"><th class="{{ $cellClass }}">Дата</th><th class="{{ $cellClass }}">Сотрудник / квартира</th><th class="{{ $cellClass }}">Результат</th></tr></thead>
                    <tbody>@forelse ($quality['recent'] as $control)
                        <tr class="{{ $rowClass }}"><td class="{{ $cellClass }}">{{ substr($control->report_date, 0, 10) }}</td><td class="{{ $cellClass }}"><a class="text-primary-600 hover:underline dark:text-primary-400" href="{{ $controlUrl($control->id) }}">{{ $control->cleaner?->name ?? 'Не указан' }} · {{ $control->apartment?->name ?? 'Без квартиры' }}</a></td><td class="{{ $cellClass }}">{{ $control->result_zone_label }}</td></tr>
                    @empty<tr><td colspan="3" class="{{ $cellClass }}">Нет контролей.</td></tr>@endforelse</tbody>
                </table></div>
            </x-filament::section>
        @endif

        @if ($quality && $section === 'supervisors')
            <x-filament::section heading="Работа супервайзеров и других авторов">
                <p class="mb-3 text-sm text-gray-500">Уникальные проверенные клинеры — абсолютное число, не процент охвата закреплённой команды. Средняя оценка не является рейтингом супервайзера.</p>
                <div class="overflow-x-auto"><table class="{{ $tableClass }}">
                    <thead><tr class="{{ $headClass }}">@foreach (['Автор', 'Контроли', 'Клинеры', 'Коучинги', 'Средняя оценка', 'Последний контроль'] as $label)<th class="{{ $cellClass }}">{{ $label }}</th>@endforeach</tr></thead>
                    <tbody>@forelse ($quality['authors'] as $row)
                        <tr class="{{ $rowClass }}"><td class="{{ $cellClass }}">{{ $row['name'] }}</td><td class="{{ $cellClass }}">{{ $row['count'] }}</td><td class="{{ $cellClass }}">{{ $row['checked'] }}</td><td class="{{ $cellClass }}">{{ $count($row['coachings']) }}</td><td class="{{ $cellClass }}">{{ $score($row['average']) }}</td><td class="{{ $cellClass }}">{{ $row['latest'] ? substr($row['latest'], 0, 10) : '—' }}</td></tr>
                    @empty<tr><td colspan="6" class="{{ $cellClass }}">Нет данных.</td></tr>@endforelse</tbody>
                </table></div>
            </x-filament::section>
        @endif

        @if ($quality && $section === 'districts')
            @foreach (['districts' => 'Качество по районам', 'apartments' => 'Квартиры с контролями'] as $key => $heading)
                <x-filament::section :heading="$heading">
                    <div class="overflow-x-auto"><table class="{{ $tableClass }}">
                        <thead><tr class="{{ $headClass }}">@foreach (['Название', 'Контроли', 'Оценка', 'Красные', 'Ошибки'] as $label)<th class="{{ $cellClass }}">{{ $label }}</th>@endforeach</tr></thead>
                        <tbody>@forelse ($quality[$key] as $row)
                            <tr class="{{ $rowClass }}"><td class="{{ $cellClass }}">{{ $row['name'] }}</td><td class="{{ $cellClass }}">{{ $row['count'] }}</td><td class="{{ $cellClass }}">{{ $score($row['average']) }}</td><td class="{{ $cellClass }}">{{ $row['zones']['red'] }}</td><td class="{{ $cellClass }}">{{ $row['error_samples'] ? $row['errors'] : '—' }}</td></tr>
                        @empty<tr><td colspan="5" class="{{ $cellClass }}">Нет данных.</td></tr>@endforelse</tbody>
                    </table></div>
                </x-filament::section>
            @endforeach
        @endif

        @if ($section === 'districts')
            <x-filament::section heading="Операционные ситуации">
                <p class="mb-3 text-sm text-gray-500">Переходы состояния за период, включая повторные открытия; это не остаток нерешённых проблем.</p>
                @forelse ($report['operations'] ?? [] as $district)
                    <div class="flex flex-wrap justify-between gap-3 border-b border-gray-100 py-3 text-sm dark:border-gray-800"><strong>{{ $district['label'] }}</strong><span>Открытия: {{ $count($district['opened']) }} · Закрытия: {{ $count($district['closed']) }}</span></div>
                @empty<p>Источник операционного журнала недоступен.</p>@endforelse
            </x-filament::section>
        @endif

        @if (in_array($section, ['overview', 'requests'], true))
            <x-filament::section heading="Заявки">
                @if ($requests = $report['requests'])
                    <p class="mb-3 text-sm text-gray-500">Заявки, поступившие за период; состояние на текущий момент. Завершённое рассмотрение не всегда означает исполнение или решение вопроса.</p>
                    <div class="grid grid-cols-3 gap-3">
                        @foreach (['received' => 'Поступило', 'completed' => 'Рассмотрение завершено', 'active' => 'Открыты'] as $key => $label)
                            <div><p class="text-sm text-gray-500">{{ $label }}</p><p class="text-2xl font-semibold tabular-nums">{{ $requests['total'][$key] }}</p></div>
                        @endforeach
                    </div>
                    @if ($section === 'requests')
                        <div class="mt-4 overflow-x-auto"><table class="{{ $tableClass }}">
                            <thead><tr class="{{ $headClass }}">@foreach (['Категория', 'Поступило', 'Завершено', 'Открыты', 'Первый ответ, мин.', 'До завершения, мин.'] as $label)<th class="{{ $cellClass }}">{{ $label }}</th>@endforeach</tr></thead>
                            <tbody>@foreach ($requests['categories'] as $row)
                                <tr class="{{ $rowClass }}"><td class="{{ $cellClass }}">{{ $row['label'] }}</td><td class="{{ $cellClass }}">{{ $row['received'] }}</td><td class="{{ $cellClass }}">{{ $row['completed'] }}</td><td class="{{ $cellClass }}">{{ $row['active'] }}</td>
                                    @foreach (['first_response', 'resolution_time'] as $key)<td class="{{ $cellClass }}">{{ $count($row[$key]['minutes']) }} <span class="text-xs text-gray-500">(n={{ $row[$key]['count'] }})</span></td>@endforeach
                                </tr>
                            @endforeach</tbody>
                        </table></div>
                        <p class="mt-3 text-xs text-gray-500">Среднее только по записям с валидными отметками времени. n — размер выборки.</p>
                    @endif
                @else<p>Источник заявок недоступен.</p>@endif
            </x-filament::section>
        @endif

        @if (in_array($section, ['overview', 'staff'], true))
            <x-filament::section heading="Рабочий календарь">
                @if ($staff = $report['staff'])
                    <p class="mb-3 text-sm text-gray-500">{{ $staff['employee_count'] }} действующих сотрудников · суммарные человеко-дни, не фактическое присутствие.</p>
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                        @foreach (['planned_workdays' => 'По графику', 'regular_off_days' => 'Выходные', 'approved_absence_days' => 'Согласованные отсутствия', 'unknown_schedule_days' => 'График неизвестен'] as $key => $label)
                            <div><p class="text-sm text-gray-500">{{ $label }}</p><p class="text-2xl font-semibold tabular-nums">{{ $staff['totals'][$key] }}</p></div>
                        @endforeach
                    </div>
                    <a class="mt-4 inline-block text-sm text-primary-600 hover:underline dark:text-primary-400" href="{{ \App\Filament\Pages\EmployeeWorkCalendarReport::getUrl(panel: 'admin') }}">Подробный календарь</a>
                @else<p>Источник рабочего календаря недоступен.</p>@endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>

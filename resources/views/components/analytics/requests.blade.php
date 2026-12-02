@php
    $total = $requests['total'];
    $outcomes = ['positive' => 'Положительно', 'partial' => 'Частично', 'negative' => 'Отказано', 'reviewed' => 'Рассмотрено', 'cancelled' => 'Отменено', 'unknown' => 'Итог не указан'];
    $formatTime = static fn ($metric) => $metric['minutes'] === null ? '—' : ($metric['minutes'] < 60 ? $metric['minutes'].' мин' : intdiv($metric['minutes'], 60).' ч '.($metric['minutes'] % 60).' мин');
@endphp
<section aria-labelledby="analytics-requests" class="rounded-[28px] bg-white p-4 sm:p-6">
    <h2 id="analytics-requests" class="text-lg font-semibold">Обработка заявок</h2>
    <p class="mt-1 text-xs text-[#42556B]">Заявки, поданные за выбранный период, и их текущее состояние.</p>
    <dl class="mt-4 grid grid-cols-2 gap-4">
        <div><dt class="text-sm text-[#42556B]">Получено</dt><dd class="text-3xl font-semibold tabular-nums">{{ $total['received'] }}</dd></div>
        <div><dt class="text-sm text-[#42556B]">Завершено</dt><dd class="text-3xl font-semibold tabular-nums">{{ $total['completed'] }}</dd></div>
        <div><dt class="text-sm text-[#42556B]">До первого ответа · среднее</dt><dd class="text-xl font-semibold">{{ $formatTime($total['first_response']) }}</dd><dd class="text-xs text-[#42556B]">Известно: {{ $total['first_response']['count'] }} из {{ $total['received'] }}</dd></div>
        <div><dt class="text-sm text-[#42556B]">До завершения · среднее</dt><dd class="text-xl font-semibold">{{ $formatTime($total['resolution_time']) }}</dd><dd class="text-xs text-[#42556B]">Известно: {{ $total['resolution_time']['count'] }} из {{ $total['completed'] }}</dd></div>
    </dl>
    <h3 class="mt-5 text-sm font-semibold">Итоги завершённых заявок</h3>
    <dl class="mt-2 space-y-2 text-sm">
        @foreach($outcomes as $key => $label)
            <div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd class="font-semibold tabular-nums">{{ $total['outcomes'][$key] ?? 0 }}</dd></div>
        @endforeach
    </dl>
    <p class="mt-3 text-xs text-[#42556B]">Согласование инвентаря не означает выдачу. Рассмотрение обратной связи не означает реализацию предложения.</p>
    <h3 class="mt-5 text-sm font-semibold">По категориям</h3>
    <div class="mt-2 space-y-3">
        @foreach($requests['categories'] as $kind => $category)
            <div>
                <div class="flex flex-wrap items-baseline justify-between gap-1 text-sm">
                    <span class="font-medium">{{ $category['label'] }}</span>
                    <span class="text-xs tabular-nums text-[#42556B]">{{ $category['completed'] }} из {{ $category['received'] }} завершено · {{ $category['active'] }} активно</span>
                </div>
                @if($kind === 'inventory')
                    <div class="mt-1 text-xs text-[#42556B]">
                        Согласовано: {{ $category['result_statuses']['approved'] ?? 0 }} · Частично согласовано: {{ $category['result_statuses']['partially_approved'] ?? 0 }} · Выдано: {{ $category['result_statuses']['issued'] ?? 0 }} · Частично выдано: {{ $category['result_statuses']['partially_issued'] ?? 0 }}
                    </div>
                @endif
                <div class="mt-1 h-2 overflow-hidden rounded-full bg-[#E4EBF2]" aria-hidden="true">
                    <div class="h-full rounded-full bg-[#5289B5]" style="width: {{ $category['received'] ? 100 * $category['completed'] / $category['received'] : 0 }}%"></div>
                </div>
            </div>
        @endforeach
    </div>
</section>

<x-filament-widgets::widget>
    <div hidden>@include('filament.shared.workspace-bookmarks')</div>
    <div class="mx-auto max-w-6xl space-y-7">
        <section class="space-y-3" aria-labelledby="workspace-attention">
            <h2 id="workspace-attention" class="text-lg font-semibold">Требует внимания</h2>
            <div class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white dark:divide-gray-800 dark:bg-gray-900">
                @forelse ($attention as $item)
                    <a href="{{ $item['url'] }}" class="flex min-w-0 items-center gap-3 p-4 hover:bg-gray-50 dark:hover:bg-gray-800">
                        <span @class(['flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-100 dark:bg-gray-800', 'text-danger-600 dark:text-danger-400' => $item['critical']])>
                            <x-filament::icon :icon="$item['icon']" class="h-5 w-5" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ $item['label'] }}</span>
                            <span class="block text-sm text-gray-500 dark:text-gray-400">{{ $item['description'] }}</span>
                        </span>
                        <span @class(['shrink-0 text-xl font-semibold tabular-nums', 'text-danger-600 dark:text-danger-400' => $item['critical']])>{{ $item['value'] }}</span>
                        <x-filament::icon icon="heroicon-o-chevron-right" class="h-4 w-4 shrink-0 text-gray-400" />
                    </a>
                @empty
                    <div class="flex items-center gap-3 p-4">
                        <x-filament::icon icon="heroicon-o-check-circle" class="h-6 w-6 text-success-600" />
                        <div><p class="font-medium">Нет сигналов, требующих внимания</p><p class="text-sm text-gray-500 dark:text-gray-400">По доступным показателям</p></div>
                    </div>
                @endforelse
            </div>
        </section>

        @if ($metrics)
            <section class="space-y-3" aria-labelledby="workspace-today">
                <h2 id="workspace-today" class="text-lg font-semibold">Сегодня</h2>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
                    @foreach ($metrics as $item)
                        @if ($item['url'])
                            <a href="{{ $item['url'] }}" class="min-w-0 space-y-2 rounded-2xl bg-white p-4 hover:ring-1 hover:ring-gray-300 dark:bg-gray-900">
                        @else
                            <div class="min-w-0 space-y-2 rounded-2xl bg-white p-4 dark:bg-gray-900">
                        @endif
                            <x-filament::icon :icon="$item['icon']" class="h-5 w-5 text-gray-500" />
                            <p class="text-3xl font-semibold tabular-nums">{{ $item['value'] }}</p>
                            <p class="text-sm font-medium">{{ $item['label'] }}</p>
                            @if ($item['description'])<p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['description'] }}</p>@endif
                        @if ($item['url'])</a>@else</div>@endif
                    @endforeach
                </div>
            </section>
        @endif

        <section class="space-y-3" aria-labelledby="workspace-meetings">
            <h2 id="workspace-meetings" class="text-lg font-semibold">Встречи сегодня</h2>
            <div class="divide-y divide-gray-100 rounded-xl bg-white dark:divide-gray-800 dark:bg-gray-900">
                @forelse ($meetingsToday as $meeting)
                    <a href="{{ $meeting['url'] }}" class="flex items-center justify-between gap-3 p-3">
                        <span class="min-w-0">
                            <span class="block font-medium">{{ $meeting['type'] }} · {{ $meeting['person'] }}</span>
                            <span class="block text-sm text-gray-500">{{ $meeting['status'] }}@if ($meeting['time']) · {{ $meeting['time'] }}@endif</span>
                        </span>
                        <x-filament::icon icon="heroicon-o-chevron-right" class="h-4 w-4 shrink-0 text-gray-400" />
                    </a>
                @empty
                    <p class="p-3 text-sm text-gray-500">На сегодня встреч нет</p>
                @endforelse
            </div>
        </section>

        <section data-tris-shortcuts hidden class="space-y-2">
            <div data-tris-recent-section hidden>
                <h2 class="mb-2 text-lg font-semibold">Недавно открытые</h2>
                <div data-tris-recent-list class="divide-y divide-gray-100 rounded-xl bg-white dark:divide-gray-800 dark:bg-gray-900"></div>
            </div>
        </section>
        <div class="grid gap-6 lg:grid-cols-2">
            @if ($eventsUrl)
                <section class="min-w-0 space-y-3" aria-labelledby="workspace-events">
                    <div class="flex items-center justify-between gap-3">
                        <h2 id="workspace-events" class="text-lg font-semibold">Ближайшие события</h2>
                        <a href="{{ $eventsUrl }}" class="text-sm text-gray-500 underline">Календарь</a>
                    </div>
                    <div class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white dark:divide-gray-800 dark:bg-gray-900">
                        @if ($eventsUnavailable)
                            <p class="p-4 text-sm text-gray-500">Не удалось загрузить события</p>
                        @else
                            @forelse ($events as $item)
                                <a href="{{ $item['url'] }}" class="flex min-w-0 items-center gap-3 p-4 hover:bg-gray-50 dark:hover:bg-gray-800">
                                    <x-filament::icon icon="heroicon-o-calendar-days" class="h-5 w-5 shrink-0 text-gray-500" />
                                    <span class="min-w-0 flex-1"><span class="block break-words font-medium">{{ $item['label'] }}</span><span class="block text-sm text-gray-500 dark:text-gray-400">{{ $item['description'] }}</span></span>
                                    <span class="shrink-0 text-sm tabular-nums">{{ $item['time'] }}</span>
                                </a>
                            @empty
                                <p class="p-4 text-sm text-gray-500">Нет доступных событий на ближайшие семь дней</p>
                            @endforelse
                        @endif
                    </div>
                </section>
            @endif
            @if ($activityUrl)
                <section class="min-w-0 space-y-3" aria-labelledby="workspace-activity">
                    <div class="flex items-center justify-between gap-3">
                        <h2 id="workspace-activity" class="text-lg font-semibold">Последние действия в системе</h2>
                        <a href="{{ $activityUrl }}" class="text-sm text-gray-500 underline">Все</a>
                    </div>
                    <div class="divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white dark:divide-gray-800 dark:bg-gray-900">
                        @forelse ($activity as $item)
                            <a href="{{ $item['url'] }}" class="flex min-w-0 items-center gap-3 p-4 hover:bg-gray-50 dark:hover:bg-gray-800">
                                <span class="min-w-0 flex-1"><span class="block break-words font-medium">{{ $item['label'] }}</span><span class="block text-sm text-gray-500 dark:text-gray-400">{{ $item['description'] }}</span></span>
                                <span class="shrink-0 text-xs text-gray-500">{{ $item['time'] }}</span>
                            </a>
                        @empty
                            <p class="p-4 text-sm text-gray-500">Пока нет событий</p>
                        @endforelse
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-filament-widgets::widget>

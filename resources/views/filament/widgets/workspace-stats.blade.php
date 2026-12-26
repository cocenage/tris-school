<section class="tris-overview-stats" aria-label="Статистика Академии">
    <div class="tris-overview-chart">
        <div class="tris-overview-chart__summary">
            <span class="tris-overview-chart__eyebrow">Последние 7 дней</span>
            <h2>{{ $weeklyLabel }}</h2>
            <strong>{{ number_format($weeklyTotal, 0, ',', ' ') }}</strong>
            <span class="tris-overview-chart__caption">Всего за неделю</span>
        </div>
        <div class="tris-overview-chart__plot" aria-label="{{ $weeklyLabel }} по дням">
            @foreach ($weeklyActivity as $day)
                <div class="tris-overview-chart__day" title="{{ $day['label'] }} · {{ $day['count'] }}">
                    <span class="tris-overview-chart__bar-track">
                        <span class="tris-overview-chart__bar {{ $loop->last ? 'is-today' : '' }}" style="height: {{ $day['height'] }}%"></span>
                    </span>
                    <span class="tris-overview-chart__day-label">{{ $day['label'] }}</span>
                    <span class="sr-only">{{ $day['count'] }}</span>
                </div>
            @endforeach
        </div>
    </div>
    @if ($metrics)
        <div class="tris-overview-metrics">
            @foreach ($metrics as $item)
                <div class="tris-overview-metric">
                    @if ($item['url'])<a href="{{ $item['url'] }}" class="tris-overview-metric__link">@endif
                    <span class="tris-overview-metric__icon"><x-filament::icon :icon="$item['icon']" class="h-5 w-5" /></span>
                    <strong>{{ $item['value'] }}</strong>
                    <span class="tris-overview-metric__label">{{ $item['label'] }}</span>
                    @if ($item['description'])<span class="tris-overview-metric__caption">{{ $item['description'] }}</span>@endif
                    @if ($item['url'])</a>@endif
                </div>
            @endforeach
        </div>
    @endif
</section>

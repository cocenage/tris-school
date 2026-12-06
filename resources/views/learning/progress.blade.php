<div class="space-y-2">
    <p class="text-[14px] text-[#777]" role="status">Пройдено {{ $progress['completed'] }} из {{ $progress['total'] }} · {{ $progress['percent'] }}%</p>
    <div role="progressbar" aria-label="Прогресс курса" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}" class="h-[6px] overflow-hidden rounded-full bg-[#E4E4E4]">
        <div class="h-full rounded-full bg-[#317AB4]" style="width: {{ $progress['percent'] }}%"></div>
    </div>
    @if ($progress['total'] && $progress['completed'] === $progress['total'])
        <p class="text-[14px] font-semibold text-[#417850]">Курс завершён</p>
    @endif
</div>

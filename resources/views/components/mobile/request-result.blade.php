@props(['lifecycle', 'comment' => null])
<div {{ $attributes->class(['rounded-[14px] bg-[#F5F5F5] p-3 space-y-2']) }}>
    <div class="text-xs text-[#777777]">{{ $lifecycle['completed'] ? 'Результат рассмотрения' : 'Ход рассмотрения' }}</div>
    <div class="text-[14px] font-semibold text-[#2A1F1A]">{{ $lifecycle['label'] }}</div>
    @if($lifecycle['total_rows'] > 0)
        <div class="text-xs text-[#777777]">Рассмотрено: {{ $lifecycle['processed_rows'] }} из {{ $lifecycle['total_rows'] }}</div>
    @endif
    @if(filled($comment))
        <div class="whitespace-pre-wrap break-words text-[14px] leading-5 text-[#444444]">{{ $comment }}</div>
    @endif
    @if($lifecycle['completed'])
        <div class="flex flex-wrap items-baseline justify-between gap-2 border-t border-[#E5E5E5] pt-2 text-xs text-[#777777]">
            <span>Завершено</span>
            <span>{{ $lifecycle['resolved_at']?->timezone('Europe/Rome')->translatedFormat('j M Y, H:i') ?? 'Дата не зафиксирована' }}</span>
        </div>
    @elseif($lifecycle['latest_response_at'])
        <div class="flex flex-wrap items-baseline justify-between gap-2 border-t border-[#E5E5E5] pt-2 text-xs text-[#777777]">
            <span>Последний ответ</span>
            <span>{{ $lifecycle['latest_response_at']->timezone('Europe/Rome')->translatedFormat('j M Y, H:i') }}</span>
        </div>
    @endif
</div>

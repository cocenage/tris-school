@props(['lifecycle', 'comment' => null])
@if(filled($comment) || $lifecycle['completed'] || $lifecycle['latest_response_at'])
    <div {{ $attributes->class(['space-y-2']) }}>
        @if(filled($comment))
            <div class="rounded-[14px] bg-[#F5F5F5] p-3">
                <div class="text-xs text-[#777777]">Ответ</div>
                <div class="mt-1.5 whitespace-pre-wrap break-words text-[14px] leading-5 text-[#444444]">{{ $comment }}</div>
            </div>
        @endif
        @if($lifecycle['completed'])
            <div class="flex flex-wrap items-baseline justify-between gap-2 px-1 text-xs text-[#777777]">
                <span>Завершено</span>
                <span>{{ $lifecycle['resolved_at']?->timezone('Europe/Rome')->locale('ru')->translatedFormat('j M Y, H:i') ?? 'Дата не зафиксирована' }}</span>
            </div>
        @elseif($lifecycle['latest_response_at'])
            <div class="flex flex-wrap items-baseline justify-between gap-2 px-1 text-xs text-[#777777]">
                <span>Последний ответ</span>
                <span>{{ $lifecycle['latest_response_at']->timezone('Europe/Rome')->locale('ru')->translatedFormat('j M Y, H:i') }}</span>
            </div>
        @endif
    </div>
@endif

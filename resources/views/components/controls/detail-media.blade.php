@props(['item'])
<div data-media-group="{{ $item['room_index'] }}-{{ $item['question_index'] }}" data-media-title="{{ $item['room'] }} · {{ $item['question'] }}" class="grid grid-cols-2 gap-2 min-[420px]:grid-cols-3">
    @foreach($item['media'] as $file)
        @php
            $comment = trim((string) ($file['comment'] ?? ''));
            $video = str_starts_with((string) ($file['mime'] ?? ''), 'video/');
        @endphp
        <figure class="min-w-0">
            <button type="button" data-control-media data-url="{{ $file['url'] }}" data-kind="{{ $video ? 'video' : 'image' }}"
                data-fallback-url="{{ $video ? '' : $file['thumbnail_url'] }}" data-caption="{{ $comment }}" x-on:click="open($el)" aria-haspopup="dialog"
                aria-label="{{ $video ? 'Открыть видео' : 'Открыть фото' }} {{ $loop->iteration }}: {{ $item['question'] }}"
                class="tris-mobile-press block w-full overflow-hidden rounded-[14px] bg-[#EAEAEA] text-[#777777]">
                @if($video)
                    <span class="grid aspect-[4/3] place-content-center justify-items-center gap-1 text-xs"><x-heroicon-o-play-circle class="size-8" />Видео</span>
                @else
                    <img src="{{ $file['thumbnail_url'] }}" alt="" loading="lazy" decoding="async" class="aspect-[4/3] w-full object-cover" />
                @endif
            </button>
            @if($comment !== '')<figcaption class="mt-1.5 whitespace-pre-wrap break-words text-[12px] leading-4 text-[#777777]">{{ $comment }}</figcaption>@endif
        </figure>
    @endforeach
</div>

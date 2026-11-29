@props(['instruction', 'compact' => false, 'card' => false])
@php
    $photo = $instruction->cover_image;
    $excerpt = $instruction->short_description;
    foreach ($instruction->blocks ?? [] as $block) {
        $data = $block['data'] ?? [];
        if (!$photo && ($block['type'] ?? '') === 'image') {
            $photo = $data['image'] ?? null;
        }
        if (!$excerpt && ($block['type'] ?? '') === 'text' && is_string($data['content'] ?? null)) {
            $excerpt = $data['content'];
        }
    }
    $photo = is_array($photo) ? collect($photo)->first() : $photo;
    $excerpt = \Illuminate\Support\Str::limit(trim(html_entity_decode(strip_tags((string) $excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 320);
@endphp
@if (is_string($photo) && $photo !== '')
    <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($photo) }}" alt="" loading="lazy"
        class="h-full w-full object-cover {{ $card ? 'rounded-[14px]' : 'rounded-[8px]' }}">
@elseif ($card)
    <div class="flex h-full w-full items-end justify-center overflow-hidden rounded-[14px] bg-[#F2F2F2] px-3 pt-3" aria-hidden="true">
        <div class="relative h-full w-[76%] max-w-[110px] overflow-hidden rounded-t-[9px] bg-white px-[9px] pt-[10px] text-[#2A1F1A]">
            <div class="text-[9px] font-semibold leading-[12px] tracking-[-0.02em]">{{ $instruction->title }}</div>
            @if ($excerpt !== '')
                <div class="mt-[6px] break-words text-[7px] font-normal leading-[10px] text-[#777777]">{{ $excerpt }}</div>
            @endif
            <div class="pointer-events-none absolute inset-x-0 bottom-0 h-5 bg-gradient-to-t from-white to-transparent"></div>
        </div>
    </div>
@else
    <div class="h-full w-full overflow-hidden rounded-[7px] bg-white p-2 text-[#2A1F1A]" aria-hidden="true">
        <div class="{{ $compact ? 'text-[7px] leading-[9px]' : 'text-[10px] leading-[13px]' }} font-semibold">{{ $instruction->title }}</div>
        @if ($excerpt !== '')
            <div class="mt-1 break-words {{ $compact ? 'text-[6px] leading-[8px]' : 'text-[7px] leading-[10px]' }} text-[#777777]">{{ $excerpt }}</div>
        @endif
    </div>
@endif

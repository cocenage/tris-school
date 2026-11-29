@props(['instruction', 'compact' => false])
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
        class="h-full w-full rounded-[8px] object-cover">
@else
    <div class="h-full w-full overflow-hidden rounded-[7px] bg-white p-2 text-[#2A1F1A] shadow-sm" aria-hidden="true">
        <div class="{{ $compact ? 'text-[7px] leading-[9px]' : 'text-[10px] leading-[13px]' }} font-semibold">{{ $instruction->title }}</div>
        @if ($excerpt !== '')
            <div class="mt-1 break-words {{ $compact ? 'text-[5px] leading-[7px]' : 'text-[7px] leading-[10px]' }} text-[#777777]">{{ $excerpt }}</div>
        @endif
    </div>
@endif

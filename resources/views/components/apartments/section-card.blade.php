@props(['apartment', 'section', 'href'])
@php
    $thumbnail = $section->attachments->first(fn ($attachment) => in_array($attachment->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true));
    $images = $section->attachments->filter(fn ($attachment) => in_array($attachment->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true))->count();
@endphp
<a href="{{ $href }}" wire:navigate {{ $attributes->class(['tris-mobile-card-press block min-w-0 overflow-hidden rounded-[24px] bg-[#F5F5F5] text-[#2A1F1A]']) }}>
    @if($thumbnail)
        <div class="aspect-[4/3] overflow-hidden bg-[#EAEAEA]">
            <img src="{{ route('page-apartments.attachment', [$apartment, $thumbnail]) }}" alt="" loading="lazy" decoding="async" class="block h-full w-full object-cover" />
        </div>
    @else
        <div class="flex aspect-[4/3] items-center justify-center bg-[#EFEFEF]">
            <x-apartments.section-icon :type="$section->type" class="size-[44px]" />
        </div>
    @endif
    <div class="p-3.5">
        <h3 class="[overflow-wrap:anywhere] text-[15px] font-semibold leading-5">{{ $section->title }}</h3>
        @if(!$section->is_visible)
            <p class="mt-1 text-[12px] text-[#777777]">Скрытый раздел</p>
        @elseif($images > 0)
            <p class="mt-1 text-[12px] text-[#777777]">Фото: {{ $images }}</p>
        @elseif($section->attachments->isNotEmpty())
            <p class="mt-1 text-[12px] text-[#777777]">Вложения: {{ $section->attachments->count() }}</p>
        @endif
    </div>
</a>

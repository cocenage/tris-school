@props(['apartment', 'attachment'])
@php
    $url = route('page-apartments.attachment', [$apartment, $attachment]);
    $label = $attachment->caption ?: $attachment->original_name;
    $isImage = in_array($attachment->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true);
    $isPdf = $attachment->mime_type === 'application/pdf';
@endphp
@if($isImage)
    <figure id="attachment-{{ $attachment->id }}" class="min-w-0">
        <button type="button" class="block w-full overflow-hidden rounded-[20px] bg-[#F5F5F5]"
            data-control-media data-kind="image" data-url="{{ $url }}" data-caption="{{ $label }}"
            @click="open($el)" aria-label="Открыть фотографию: {{ $label }}">
            <img src="{{ $url }}" alt="{{ $label }}" loading="lazy" decoding="async" class="block max-h-[440px] w-full object-contain">
        </button>
        @if(filled($attachment->caption))
            <figcaption class="mt-2 text-[13px] leading-5 text-[#777777]">{{ $attachment->caption }}</figcaption>
        @endif
    </figure>
@else
    <a id="attachment-{{ $attachment->id }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="tris-mobile-press flex items-center gap-3 rounded-[18px] bg-[#F5F5F5] p-3 text-[#2A1F1A]">
        <x-mobile.dock-icon name="book-3" />
        <span class="min-w-0 flex-1">
            <span class="block break-words text-[14px] font-medium">{{ $label }}</span>
            <span class="block text-[12px] text-[#777777]">{{ $isPdf ? 'PDF-документ' : 'Файл' }}</span>
        </span>
        <x-heroicon-o-arrow-top-right-on-square class="size-4 shrink-0 text-[#777777]" />
    </a>
@endif

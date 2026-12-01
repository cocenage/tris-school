@props(['item', 'group', 'query' => ''])

@php
    $url = $item['url'].(isset($item['anchor']) ? '#'.$item['anchor'] : '');
    $fullNavigation = ($item['full_navigation'] ?? false) || isset($item['anchor']);
    $tokens = collect(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [])
        ->filter(fn ($token) => mb_strlen($token) >= 2)
        ->map(fn ($token) => preg_quote($token, '/'))->take(8)->implode('|');
    $parts = fn ($value) => $tokens !== '' ? (preg_split('/('.$tokens.')/iu', (string) $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [(string) $value]) : [(string) $value];
    $initials = collect(preg_split('/\s+/u', trim($item['title']), -1, PREG_SPLIT_NO_EMPTY) ?: [])->take(2)
        ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
@endphp

<a href="{{ $url }}" @unless($fullNavigation) wire:navigate @endunless
    x-on:click="rememberResult($el.href)"
    {{ $attributes->class(['tris-mobile-press flex min-h-[68px] min-w-0 items-center gap-3 px-3.5 py-3 text-left']) }}>
    @if($group === 'instructions' && isset($item['instruction']))
        <div class="h-[66px] w-[50px] shrink-0 overflow-hidden rounded-[8px] border border-[#EEEEEE]">
            <x-knowledge.document-preview :instruction="$item['instruction']" :compact="true"/>
        </div>
    @elseif($group === 'users')
        <span class="relative grid size-12 shrink-0 place-items-center overflow-hidden rounded-full bg-[#E4E4E4] text-[14px] font-semibold text-[#777777]">
            <span aria-hidden="true">{{ $initials ?: '—' }}</span>
            @if(filled($item['image'] ?? null))
                <img src="{{ $item['image'] }}" alt="" loading="lazy" decoding="async" class="absolute inset-0 size-full object-cover" x-on:error="$el.style.display = 'none'"/>
            @endif
        </span>
    @elseif($group === 'apartments')
        <span class="relative grid size-[62px] shrink-0 place-items-center overflow-hidden rounded-[14px] bg-[#F2F2F2] text-[#777777]">
            <x-heroicon-o-home-modern class="size-6"/>
            @if(filled($item['image'] ?? null))
                <img src="{{ $item['image'] }}" alt="" loading="lazy" decoding="async" class="absolute inset-0 size-full object-cover" x-on:error="$el.style.display = 'none'"/>
            @endif
        </span>
    @elseif(isset($item['request_kind']))
        <div class="grid w-9 shrink-0 place-items-center"><x-mobile.request-icon :type="$item['request_kind']" class="size-7"/></div>
    @elseif(isset($item['check_kind']))
        <div class="grid w-9 shrink-0 place-items-center"><x-controls.history-icon :type="$item['check_kind']" class="size-7"/></div>
    @elseif($group === 'attachments')
        <div class="flex w-10 shrink-0 flex-col items-center gap-0.5 text-[#555555]">
            <x-heroicon-o-document class="size-7"/>
            <span class="max-w-full truncate text-[10px] font-medium uppercase">{{ $item['file_type'] ?? 'Файл' }}</span>
        </div>
    @else
        <div class="grid w-9 shrink-0 place-items-center text-[#333333]">
            <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-7"/>
        </div>
    @endif
    <div class="min-w-0 flex-1">
        <p class="break-words text-[15px] font-medium leading-5 text-[#222222]">@foreach($parts($item['title']) as $i => $part)@if($i % 2 === 1)<strong class="font-bold">{{ $part }}</strong>@else{{ $part }}@endif{{-- --}}@endforeach</p>
        @if(filled($item['subtitle'] ?? null))
            <p class="mt-1 line-clamp-2 break-words text-[12px] leading-4 text-[#777777]">{{ $item['subtitle'] }}</p>
        @endif
        @if(filled($item['description'] ?? null))
            <p class="mt-1 line-clamp-2 break-words text-[13px] leading-[18px] text-[#777777]">@foreach($parts($item['description']) as $i => $part)@if($i % 2 === 1)<strong class="font-semibold text-[#333333]">{{ $part }}</strong>@else{{ $part }}@endif{{-- --}}@endforeach</p>
        @endif
        @if(filled($item['status'] ?? null))
            <x-mobile.status-chip :label="$item['status']" :tone="$item['tone'] ?? 'neutral'" class="mt-2"/>
        @endif
    </div>
    @if($group === 'actions')
        <x-heroicon-o-plus class="size-4 shrink-0 text-[#777777]"/>
    @elseif($fullNavigation)
        <x-heroicon-o-arrow-up-right class="size-4 shrink-0 text-[#999999]"/>
    @else
        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#AAAAAA]"/>
    @endif
</a>

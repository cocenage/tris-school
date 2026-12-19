@props(['type'])
<svg {{ $attributes->class(['size-6 shrink-0']) }} viewBox="0 0 24 24" fill="none" aria-hidden="true">
    @switch($type)
        @case('tea')
            <path d="M4 9h13v5a6 6 0 0 1-6 6h-1a6 6 0 0 1-6-6Z" fill="#b5b5b5"/>
            <path d="M17 10h1a3 3 0 0 1 0 6h-1M8 3v3m5-3v3M4 21h14" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('control')
            <rect x="4" y="4" width="16" height="18" rx="3" fill="#B5B5B5"/>
            <rect x="8" y="2" width="8" height="5" rx="2" fill="#222"/>
            <path d="m8 14 2.5 2.5L16 11" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('coaching')
            <circle cx="10" cy="10" r="8" fill="#B5B5B5"/>
            <path d="m6.8 10 2.2 2.2 4.5-4.5" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="m16 16 5 5" stroke="#222" stroke-width="3" stroke-linecap="round"/>
            @break
        @default
            <path d="M10 2C7 7 3 11 3 15a7 7 0 0 0 14 0c0-4-4-8-7-13Z" fill="#B5B5B5"/>
            <path d="M19 3c-1.5 2.5-4 5-4 7a4 4 0 0 0 8 0c0-2-2.5-4.5-4-7Z" fill="#222"/>
    @endswitch
</svg>

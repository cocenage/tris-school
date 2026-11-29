@props(['type'])
<svg {{ $attributes->class(['size-6 shrink-0']) }} viewBox="0 0 24 24" fill="none" aria-hidden="true">
    @switch($type)
        @case('control')
            <rect x="4" y="4" width="16" height="18" rx="3" fill="#B5B5B5"/>
            <rect x="8" y="2" width="8" height="5" rx="2" fill="#222"/>
            <path d="m8 14 2.5 2.5L16 11" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('coaching')
            <path d="M5 11v7c4 3 10 3 14 0v-7" fill="#B5B5B5"/>
            <path d="m1 8 11-5 11 5-11 5L1 8Z" fill="#222"/>
            <path d="M22 8v8" stroke="#222" stroke-width="1.7" stroke-linecap="round"/>
            @break
        @default
            <path d="M10 2C7 7 3 11 3 15a7 7 0 0 0 14 0c0-4-4-8-7-13Z" fill="#B5B5B5"/>
            <path d="M19 3c-1.5 2.5-4 5-4 7a4 4 0 0 0 8 0c0-2-2.5-4.5-4-7Z" fill="#222"/>
    @endswitch
</svg>

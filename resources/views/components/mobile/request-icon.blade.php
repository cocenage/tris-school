@props(['type'])
<svg {{ $attributes->class(['size-6 shrink-0']) }} viewBox="0 0 24 24" fill="none" aria-hidden="true">
    @switch($type)
        @case('attachment')
            <rect x="2.5" y="3.5" width="19" height="17" rx="4" fill="#B5B5B5"/>
            <circle cx="15.7" cy="8.5" r="2" fill="#222"/>
            <path d="m3.7 16 4.7-5a1.8 1.8 0 0 1 2.6 0l3.6 3.8 1.7-1.6a1.7 1.7 0 0 1 2.3 0l1.7 1.7v2.6a2.8 2.8 0 0 1-2.8 2.8H6.5a2.8 2.8 0 0 1-2.8-2.8V16Z" fill="#222"/>
            @break
        @case('apartment_access')
            <rect x="5" y="10" width="14" height="11" rx="3" fill="#B5B5B5"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('vacation')
            <rect x="3" y="7" width="18" height="13" rx="3" fill="#B5B5B5"/>
            <path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M8 10v7m8-7v7" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('inventory')
            <rect x="2" y="3" width="20" height="5" rx="1.5" fill="#222"/><rect x="3.5" y="9.5" width="17" height="11" rx="2" fill="#B5B5B5"/><path d="M10 13h4" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('salary')
            <circle cx="12" cy="12" r="10" fill="#B5B5B5"/><path d="M15.5 7.5a5 5 0 1 0 0 9M7 10.5h7M7 13.5h6" stroke="#222" stroke-width="1.8" stroke-linecap="round"/>
            @break
        @case('day_off')
            <circle cx="12" cy="12" r="4.5" fill="#B5B5B5"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('schedule')
            <rect x="2.5" y="5" width="19" height="16" rx="2.5" fill="#B5B5B5"/><path d="M2.5 8a3 3 0 0 1 3-3h13a3 3 0 0 1 3 3v2h-19V8Z" fill="#222"/><path d="M7 3v3m10-3v3" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @default
            <path d="M12 2a10 10 0 0 0-10 10v8l5-1a10 10 0 1 0 5-17Z" fill="#B5B5B5"/><path d="M8 10h7m-7 4h4" stroke="#222" stroke-width="2" stroke-linecap="round"/>
    @endswitch
</svg>

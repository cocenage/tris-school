@props(['name'])
<svg {{ $attributes->class(['size-6 shrink-0']) }} viewBox="0 0 24 24" fill="none" aria-hidden="true">
    @switch($name)
        @case('team')
            <circle cx="15.5" cy="7.5" r="4" fill="#B5B5B5"/><path d="M12 12c5-2 10 1 10 7h-8c0-3-1-5-2-7Z" fill="#B5B5B5"/><circle cx="8" cy="8" r="4" fill="#222"/><path d="M1 20v-2a7 7 0 0 1 14 0v2H1Z" fill="#222"/>
            @break
        @case('identification')
        @case('user')
        @case('users')
            <rect x="2" y="4" width="20" height="16" rx="4" fill="#B5B5B5"/><circle cx="9" cy="10" r="2.5" fill="#222"/><path d="M5 16c0-2 1.8-3 4-3s4 1 4 3h-8Z" fill="#222"/><path d="M15 9h4m-4 4h4" stroke="#222" stroke-width="1.7" stroke-linecap="round"/>
            @break
        @case('device-phone-mobile')
            <rect x="5" y="2" width="14" height="20" rx="4" fill="#B5B5B5"/><rect x="8" y="5" width="8" height="12" rx="1.5" fill="#fff"/><path d="M10 19h4" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('arrow-down-tray')
            <path d="M3 15v5h18v-5" stroke="#B5B5B5" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 3v12m-5-5 5 5 5-5" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('bell')
            <path d="M5 10a7 7 0 0 1 14 0v4l2 3H3l2-3v-4Z" fill="#B5B5B5"/><path d="M10 20h4M12 2v2" stroke="#222" stroke-width="2" stroke-linecap="round"/>
            @break
        @case('cog-6-tooth')
        @case('shield-check')
            <path d="M12 2 21 6v6c0 5-5 9-9 10-4-1-9-5-9-10V6l9-4Z" fill="#B5B5B5"/><path d="m8 12 3 3 5-6" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('academic-cap')
            <path d="m2 9 10-6 10 6-10 6-10-6Z" fill="#222"/><path d="M6 12v5c4 3 8 3 12 0v-5l-6 4-6-4Z" fill="#B5B5B5"/>
            @break
        @case('eye')
            <path d="M2 12c4-8 16-8 20 0-4 8-16 8-20 0Z" fill="#B5B5B5"/><circle cx="12" cy="12" r="4" fill="#222"/><circle cx="13" cy="11" r="1.3" fill="#fff"/>
            @break
        @case('arrow-right-on-rectangle')
            <rect x="3" y="3" width="12" height="18" rx="3" fill="#B5B5B5"/><path d="M10 12h11m-4-4 4 4-4 4" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @default
            <path d="M12 2a10 10 0 0 0-10 10v8l5-1a10 10 0 1 0 5-17Z" fill="#B5B5B5"/><path d="M8 10h7m-7 4h4" stroke="#222" stroke-width="2" stroke-linecap="round"/>
    @endswitch
</svg>

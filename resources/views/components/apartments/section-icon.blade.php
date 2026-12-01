@props(['type' => 'custom'])
<svg {{ $attributes->class(['shrink-0']) }} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
    @switch($type)
        @case('access')
            <path opacity=".3" d="M4 3h12a2 2 0 0 1 2 2v16H4z"/><path d="M7 2h7a2 2 0 0 1 2 2v18l-9-2z"/><circle cx="13" cy="12" r="1" fill="#fff"/><path d="M17 11h3l-1.5-1.5L20 8l4 4-4 4-1.5-1.5L20 13h-3z"/>
            @break
        @case('keys')
            <circle cx="8" cy="8" r="6" opacity=".3"/><path d="m11 10 10 10-2 2-3-3-2 2-2-2 2-2-5-5z"/><circle cx="8" cy="8" r="2.5"/>
            @break
        @case('waste')
            <path opacity=".3" d="m5 7 1 13a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-13z"/><path d="M9 2h6v2h5v2H4V4h5zm0 7h2v9H9zm4 0h2v9h-2z"/>
            @break
        @case('warnings')
            <path opacity=".3" d="M10.25 3.8a2 2 0 0 1 3.5 0l8 14.2a2 2 0 0 1-1.75 3H4a2 2 0 0 1-1.75-3z"/><path d="M11 8a1 1 0 0 1 2 0v5a1 1 0 1 1-2 0zm1 9a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4"/>
            @break
        @case('room')
            <rect x="3" y="3" width="18" height="18" rx="3" opacity=".3"/><path d="M12 3h2v9h7v2h-9zM3 12h6v2H3zm9 5h2v4h-2z"/>
            @break
        @case('wifi')
            <path opacity=".3" d="M1 7a17 17 0 0 1 22 0l-2 3a14 14 0 0 0-18 0z"/><path d="M5 12a11 11 0 0 1 14 0l-2 3a8 8 0 0 0-10 0z"/><circle cx="12" cy="19" r="2"/>
            @break
        @case('appliances')
            <rect x="4" y="2" width="16" height="20" rx="3" opacity=".3"/><circle cx="12" cy="14" r="5" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="8" cy="6" r="1"/><path d="M12 5h5v2h-5z"/>
            @break
        @case('supplies')
            <path opacity=".3" d="M3 8h18v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M8 3h8v4h5v3H3V7h5zm2 2v2h4V5zM9 14h6v3H9z"/>
            @break
        @case('laundry')
            <rect x="3" y="5" width="18" height="15" rx="3" opacity=".3"/><path d="M3 9h18v2H3zm4 4h13v2H7zm0 4h13v2H7z"/>
            @break
        @case('contacts')
            <circle cx="12" cy="7" r="5" opacity=".3"/><path d="M3 21v-2a7 7 0 0 1 7-7h4a7 7 0 0 1 7 7v2z"/>
            @break
        @default
            <rect x="4" y="2" width="16" height="20" rx="3" opacity=".3"/><path d="M8 7h8v2H8zm0 5h8v2H8zm0 5h5v2H8z"/>
    @endswitch
</svg>

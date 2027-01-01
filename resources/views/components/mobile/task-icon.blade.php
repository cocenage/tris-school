@props(['type' => 'general'])
@if(in_array($type, ['control', 'coaching', 'antigoccia'], true))
    <x-controls.history-icon :type="$type" {{ $attributes }} />
@elseif($type === 'inventory' || $type === 'shift_plan')
    <x-mobile.request-icon :type="$type === 'inventory' ? 'inventory' : 'schedule'" {{ $attributes }} />
@elseif($type === 'event')
    <x-heroicon-o-calendar-days {{ $attributes->class(['size-6 shrink-0']) }} />
@elseif($type === 'cleaning')
    <svg {{ $attributes->class(['size-6 shrink-0']) }} viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="m5 12 7 3-3 7H2l3-10Z" fill="currentColor" opacity=".3"/>
        <path d="m9 14 7-12M4 17h7M6 18l-1 3m3-3-1 3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        <path d="M19 8v6m-3-3h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </svg>
@else
    <span {{ $attributes->class(['inline-flex size-6 shrink-0 [&>svg]:size-full']) }}><x-mobile.dock-icon name="clipboard" /></span>
@endif

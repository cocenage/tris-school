@props(['employee', 'status' => 'unknown', 'size' => 'sm', 'showStatus' => true])

@php
    $ring = match ($status) {
        'work' => 'border-[#86B692]',
        'off' => 'border-[#B8B8B8]',
        'vacation' => 'border-[#85B3D3]',
        default => 'border-[#DCDCDC]',
    };
    $initials = collect(preg_split('/\s+/u', trim((string) $employee->name), -1, PREG_SPLIT_NO_EMPTY) ?: [])
        ->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    $statusLabel = $showStatus ? \App\Services\StaffDirectory::statusLabel($status) : 'Фото профиля';
@endphp

<span {{ $attributes->class(['relative inline-flex shrink-0 rounded-full border-2 p-[3px]', $ring, 'size-12' => $size === 'sm', 'size-[80px]' => $size === 'lg']) }} @if($showStatus) title="{{ $statusLabel }}" @endif role="img" aria-label="{{ $statusLabel }}">
    <span class="relative grid size-full place-items-center overflow-hidden rounded-full bg-[#E4E4E4] text-[14px] font-semibold text-[#777777]">
        <span aria-hidden="true" @class(['text-xl' => $size === 'lg'])>{{ $initials ?: '—' }}</span>
        @if(filled($employee->avatar_url))
            <img src="{{ $employee->avatar_url }}" alt="" loading="lazy" decoding="async" class="absolute inset-0 size-full object-cover" onerror="this.hidden=true">
        @endif
    </span>
</span>

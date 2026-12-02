@props(['paginator', 'livewire' => true, 'scrollTarget' => null])

@if($paginator->hasPages())
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pageName = $paginator->getPageName();
        $numbers = \App\Support\CollectionPagination::numbers($current, $last);
        $entries = array_merge([['page' => max(1, $current - 1), 'kind' => 'previous', 'disabled' => $current <= 1]], array_map(fn ($number) => ['page' => $number, 'kind' => 'number', 'disabled' => $number === $current], $numbers), [['page' => min($last, $current + 1), 'kind' => 'next', 'disabled' => $current >= $last]]);
    @endphp
    <nav {{ $attributes->class(['mx-auto flex w-full max-w-[640px] flex-col items-center gap-2 py-2']) }}
        aria-label="Пагинация" data-tris-pagination="{{ $pageName }}"
        @if($livewire)
            x-data="{ changing: false, async changePage(page) {
                if (this.changing) return;
                this.changing = true;
                try {
                    const root = $wire.$el;
                    await $wire.setPage(page, @js($pageName));
                    await this.$nextTick();
                    const target = @js($scrollTarget) ? document.getElementById(@js($scrollTarget)) : root;
                    if (target) {
                        target.scrollIntoView({block:'start', behavior:'instant'});
                        if (target === root && root.scrollHeight > root.clientHeight) root.scrollTop = 0;
                    }
                } finally { this.changing = false; }
            } }"
        @endif>
        <div class="flex max-w-full items-center justify-center gap-1">
            @foreach($entries as $entry)
                @php
                    $page = $entry['page'];
                    $kind = $entry['kind'];
                    $active = $kind === 'number' && $page === $current;
                    $label = match($kind) {
                        'previous' => 'Предыдущая страница',
                        'next' => 'Следующая страница',
                        default => 'Страница '.$page,
                    };
                    $classes = 'grid h-10 min-w-9 shrink-0 place-items-center rounded-full px-1.5 text-[14px] font-medium tabular-nums';
                    $classes .= $active ? ' bg-[#2A1F1A] text-white' : ' bg-white text-[#2A1F1A]';
                @endphp
                @if($page === '…')
                    <span class="grid h-10 min-w-9 shrink-0 place-items-center text-[14px] text-[#858585]" aria-hidden="true">…</span>
                @else
                    @if($active || $entry['disabled'])
                        <span class="{{ $classes }} {{ !$active ? 'opacity-40' : '' }}" @if($active) aria-current="page" @else aria-disabled="true" @endif aria-label="{{ $label }}">
                    @elseif($livewire)
                        <button type="button" class="{{ $classes }} tris-mobile-press" x-on:click="changePage({{ $page }})" x-bind:disabled="changing" aria-label="{{ $label }}">
                    @else
                        <a href="{{ $paginator->url($page) }}" class="{{ $classes }} tris-mobile-press" aria-label="{{ $label }}">
                    @endif
                        @if($kind === 'previous')
                            <x-heroicon-o-chevron-left class="size-4" aria-hidden="true"/>
                        @elseif($kind === 'next')
                            <x-heroicon-o-chevron-right class="size-4" aria-hidden="true"/>
                        @else
                            {{ $page }}
                        @endif
                    @if($active || $entry['disabled'])
                        </span>
                    @elseif($livewire)
                        </button>
                    @else
                        </a>
                    @endif
                @endif
            @endforeach
        </div>
        <p class="text-[12px] tabular-nums text-[#777777]" aria-live="polite">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} из {{ $paginator->total() }}</p>
    </nav>
@endif

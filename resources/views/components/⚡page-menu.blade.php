<?php

use App\Services\AcademySearch;
use App\Services\RolePreviewContext;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public string $search = '';
    public string $expandedGroup = '';

    public function boot(): void
    {
        abort_unless(auth()->user()?->isApproved(), 403);
    }

    public function updatedSearch(): void
    {
        $this->expandedGroup = '';
    }

    #[Computed]
    public function groups(): array
    {
        return app(AcademySearch::class)->search(auth()->user(), $this->search, $this->expandedGroup === '' ? 3 : 50);
    }

    #[Computed]
    public function directoryCards(): array
    {
        return app(AcademySearch::class)->directoryCards(auth()->user());
    }

};
?>

<x-slot:header><span class="sr-only">Меню</span></x-slot:header>

<section class="flex min-h-full flex-col bg-[#F2F2F2] px-5 pt-[86px] pb-8 text-[#222222]"
    x-data="{
        focused: false,
        query: '',
        hint: 'Найти в Академии',
        words: @js(app(RolePreviewContext::class)->isActive() ? ['Найти инструкцию', 'Поиск по Академии', 'Найти нужный раздел'] : array_merge(['Найти квартиру', 'Найти инструкцию', 'Поиск по адресам', 'Найти заявку на отпуск', 'Найти контроль'], auth()->user()->canViewAllStaffActivity() ? ['Найти сотрудника'] : [], ['Найти нужный файл', 'Поиск по Академии'])),
        word: 0,
        length: 0,
        deleting: false,
        timer: null,
        historyKey: @js('tris-global-search-v1-' . auth()->id()),
        allowHistory: @js(!app(RolePreviewContext::class)->isActive()),
        init() {
            this.query = $wire.search;
            if (this.allowHistory && !this.query) {
                try { this.query = sessionStorage.getItem(this.historyKey + '-query') || ''; } catch {}
                if (this.query) $wire.$set('search', this.query);
            }
            this.startTyping();
        },
        destroy() { clearTimeout(this.timer); },
        startTyping() {
            clearTimeout(this.timer);
            if (this.focused || this.query.trim()) return;
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) { this.hint = 'Найти в Академии'; return; }
            this.word = 0; this.length = this.words[0].length; this.deleting = true;
            this.hint = this.words[0];
            this.timer = setTimeout(() => this.tick(), 2300);
        },
        tick() {
            if (this.focused || this.query.trim()) return;
            const text = this.words[this.word];
            this.hint = text.slice(0, this.length);
            let delay = 75;
            if (!this.deleting && this.length < text.length) {
                this.length++;
            } else if (!this.deleting) {
                this.deleting = true; delay = 2300;
            } else if (this.length > 0) {
                this.length--; delay = 40;
            } else {
                this.deleting = false; this.word = (this.word + 1) % this.words.length; delay = 260;
            }
            this.timer = setTimeout(() => this.tick(), delay);
        },
        focusSearch() {
            this.focused = true;
            clearTimeout(this.timer);
        },
        blurSearch() {
            this.focused = false;
            this.startTyping();
        },
        onQueryChange() {
            if (!this.query.trim() && this.allowHistory) {
                try { sessionStorage.removeItem(this.historyKey + '-query'); } catch {}
            }
            $wire.$set('search', this.query);
            if (!this.focused) this.startTyping();
        },
        saveHistory() {
            if (!this.allowHistory || this.query.trim().length < 2) return;
            const value = this.query.trim().slice(0, 200);
            try { sessionStorage.setItem(this.historyKey + '-query', value); } catch {}
        },
        clearQuery() {
            this.query = ''; if (this.allowHistory) { try { sessionStorage.removeItem(this.historyKey + '-query'); } catch {} } $wire.$set('search', ''); this.$refs.searchInput.focus();
        }
    }"
    x-on:keydown.escape.prevent="clearQuery(); $refs.searchInput.blur()"
    x-on:keydown.window.ctrl.k.prevent="$refs.searchInput.focus()"
    x-on:keydown.window.meta.k.prevent="$refs.searchInput.focus()">
    <div class="mx-auto flex w-full max-w-[640px] flex-1 flex-col gap-5" :data-no-page-swipe="focused || query.trim() ? '' : null">
        <h1 class="sr-only">Поиск по Академии</h1>
        <div class="flex items-center gap-3">
            <div class="flex min-h-12 min-w-0 flex-1 items-center gap-3 rounded-full bg-[#E4E4E4] px-4" x-on:click.self="$refs.searchInput.focus()">
                <x-heroicon-o-magnifying-glass class="size-5 shrink-0 text-[#777777]" />
                <input x-ref="searchInput" type="search" maxlength="200" x-model="query"
                    x-on:focus="focusSearch()" x-on:blur="blurSearch()" x-on:input.debounce.300ms="onQueryChange()"
                    x-on:keydown.enter.prevent="saveHistory(); $wire.$set('search', query); $el.blur()"
                    placeholder="Найти в Академии" x-bind:placeholder="focused ? 'Найти в Академии' : hint"
                    aria-label="Глобальный поиск по Академии"
                    class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[15px] outline-none placeholder:text-[#777777] focus:ring-0 [&::-webkit-search-cancel-button]:hidden">
                <button type="button" x-cloak x-show="query.length" x-on:click="clearQuery()" aria-label="Очистить поиск" class="grid size-7 shrink-0 place-items-center rounded-full text-[#777777]">
                    <x-heroicon-o-x-mark class="size-5"/>
                </button>
            </div>
        </div>

        <div x-show="!query.trim()" class="mt-auto grid gap-2 pt-6">
            @foreach($this->directoryCards as $item)
                @php($isPeople = $item['title'] === 'Пользователи')
                <a href="{{ $item['url'] }}" wire:navigate class="tris-mobile-press flex min-h-[102px] min-w-0 items-center gap-4 overflow-hidden rounded-[20px] bg-white px-4 py-3 transition-transform active:scale-[.985]">
                    <div class="flex w-[104px] shrink-0 items-center justify-center sm:w-[120px]" aria-hidden="true">
                        @foreach($item['photos'] as $photo)
                            <div @class([
                                'relative shrink-0 overflow-hidden border-[2.5px] border-white bg-[#E4E4E4]',
                                'size-[46px] rounded-full' => $isPeople,
                                'h-[62px] w-[43px] rounded-[11px]' => !$isPeople,
                                '-ml-[18px]' => !$loop->first,
                                'rotate-[-9deg]' => !$isPeople && $loop->first && $loop->count > 1,
                                'rotate-[9deg]' => !$isPeople && $loop->last && $loop->count > 1,
                            ])>
                                <div class="absolute inset-0 grid place-items-center text-[#858585]">
                                    <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-5"/>
                                </div>
                                <img src="{{ $photo }}" alt="" loading="lazy" class="relative h-full w-full object-cover" x-on:error="$el.style.display = 'none'">
                            </div>
                        @endforeach
                        @if(empty($item['photos']))
                            <div @class(['grid size-[56px] place-items-center bg-[#F2F2F2] text-[#858585]', 'rounded-full' => $isPeople, 'rounded-[16px]' => !$isPeople])>
                                <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-7"/>
                            </div>
                        @endif
                    </div>
                    <div class="min-w-0 flex-1">
                        <span class="block break-words text-[15px] font-semibold leading-5">{{ $isPeople ? 'Все пользователи' : 'Квартиры' }}</span>
                        <div class="mt-2 flex items-end justify-between gap-2 border-t border-[#EEEEEE] pt-2">
                            <span class="text-[26px] font-semibold leading-none tracking-[-0.04em] tabular-nums">{{ $item['count'] ?? '—' }}</span>
                            <span class="grid size-8 shrink-0 place-items-center rounded-full border border-[#E4E4E4] text-[#777777]">
                                <x-heroicon-o-arrow-up-right class="size-4"/>
                            </span>
                        </div>
                    </div>
                </a>
            @endforeach
        </div>

        <p x-cloak x-show="query.trim().length === 1" class="py-6 text-center text-[14px] text-[#858585]">Введите хотя бы два символа.</p>
        <div x-cloak x-show="query.trim().length >= 2 && query.trim() !== $wire.search.trim()" class="space-y-2 animate-pulse" aria-label="Поиск">
            <div class="h-16 rounded-[22px] bg-white"></div>
            <div class="h-16 rounded-[22px] bg-white"></div>
        </div>
        <div x-cloak x-show="query.trim().length >= 2 && query.trim() === $wire.search.trim()" class="space-y-5" aria-live="polite" aria-atomic="false">
            @if(mb_strlen(trim($search)) >= 2)
                @forelse($this->groups as $key => $group)
                    @if($expandedGroup === '' || $expandedGroup === $key)
                        <section wire:key="global-group-{{ $key }}" class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <h2 class="text-[13px] font-medium text-[#777777]">{{ $group['label'] }}</h2>
                                @if($expandedGroup !== '')
                                    <button type="button" wire:click="$set('expandedGroup','')" class="text-[13px] text-[#555555]">Все категории</button>
                                @elseif($group['total'] > 3)
                                    <button type="button" wire:click="$set('expandedGroup', @js($key))" class="text-[13px] text-[#555555]">Все {{ $group['total'] }}</button>
                                @endif
                            </div>
                            @foreach($group['items'] as $item)
                                <a wire:key="global-result-{{ md5($item['url'].($item['anchor'] ?? '')) }}" href="{{ $item['url'].(isset($item['anchor']) ? '#'.$item['anchor'] : '') }}" @unless(isset($item['anchor'])) wire:navigate @endunless x-on:click="saveHistory()" class="flex min-h-16 items-center gap-3 rounded-[22px] bg-white p-3 transition-transform active:scale-[.985]">
                                    @if(in_array($key, ['apartments','users']) && filled($item['image'] ?? null))
                                        <img src="{{ $item['image'] }}" loading="lazy" alt="" @class(['size-[60px] shrink-0 object-cover bg-[#E4E4E4]', 'rounded-full' => $key === 'users', 'rounded-[14px]' => $key === 'apartments'])>
                                    @else
                                        <div @class(['grid shrink-0 place-items-center bg-[#F2F2F2] text-[#555555]', 'size-12 rounded-full' => $key === 'users', 'h-[60px] w-[46px] rounded-[10px]' => $key === 'instructions', 'size-11 rounded-[14px]' => !in_array($key,['users','instructions'])])>
                                            <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-6"/>
                                        </div>
                                    @endif
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words text-[15px] font-semibold leading-[20px]">{{ $item['title'] }}</p>
                                        @if(filled($item['subtitle']))<p class="mt-1 line-clamp-2 text-[12px] text-[#858585]">{{ $item['subtitle'] }}</p>@endif
                                        @if(filled($item['description'] ?? null))<p class="mt-1 line-clamp-2 text-[13px] leading-[18px] text-[#777777]">{{ $item['description'] }}</p>@endif
                                    </div>
                                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#858585]"/>
                                </a>
                            @endforeach
                            @if($expandedGroup === $key && $group['total'] > count($group['items']))
                                <p class="text-center text-[13px] text-[#858585]">Первые {{ count($group['items']) }} результатов. Уточните запрос.</p>
                            @endif
                        </section>
                    @endif
                @empty
                    <div class="rounded-[24px] bg-white p-6 text-center">
                        <p class="font-semibold">Ничего не найдено</p>
                        <p class="mt-2 text-[14px] text-[#858585]">Попробуйте другой запрос.</p>
                    </div>
                @endforelse
            @endif
        </div>
    </div>
</section>

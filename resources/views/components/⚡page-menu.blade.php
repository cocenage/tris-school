<?php

use App\Services\AcademySearch;
use App\Services\Analytics\SearchAnalytics;
use App\Services\RolePreviewContext;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Support\Str;
use Livewire\Component;

new class extends Component {
    #[Locked] public string $search = '';
    #[Locked] public string $expandedGroup = '';
    #[Locked] public array $recentUrls = [];

    public function boot(): void
    {
        abort_unless(auth()->user()?->isApproved(), 403);
    }

    public function runSearch(string $query, string $group = '', array $recentUrls = []): array
    {
        $this->search = trim(Str::limit($query, 200, ''));
        $this->expandedGroup = in_array($group, ['pages','actions','admin','apartments','users','quality','instructions','wiki','requests','controls','attachments','tasks','knowledge','inventory'], true) ? $group : '';
        $this->recentUrls = app(RolePreviewContext::class)->displayRole() === null
            ? array_values(array_filter(array_slice($recentUrls, 0, 5), fn ($url) => is_string($url) && strlen($url) <= 2048))
            : [];
        unset($this->searchResponse);
        $started = hrtime(true);
        $response = $this->searchResponse;
        $elapsed = (int) round((hrtime(true) - $started) / 1_000_000);
        if ($this->expandedGroup === '' && mb_strlen($this->search) >= 2 && app(RolePreviewContext::class)->displayRole() === null) {
            $query = $this->search;
            $role = (string) auth()->user()->role;
            $metrics = SearchAnalytics::metrics($query, $role, $response, $elapsed);
            \Illuminate\Support\defer(fn () => app(SearchAnalytics::class)->record($metrics));
        }
        return ['ok' => !$response['failed']];
    }

    #[Computed]
    public function searchResponse(): array
    {
        if (mb_strlen($this->search) < 2) {
            return ['groups' => [], 'failed' => false];
        }
        try {
            return ['groups' => app(AcademySearch::class)->search(auth()->user(), $this->search, $this->expandedGroup === '' ? 3 : 50, $this->recentUrls), 'failed' => false];
        } catch (\Throwable $exception) {
            report($exception);
            return ['groups' => [], 'failed' => true];
        }
    }

    public function loadRecent(array $entries): array
    {
        return app(AcademySearch::class)->recent(auth()->user(), $entries);
    }

    #[Computed]
    public function directoryCards(): array
    {
        return app(AcademySearch::class)->directoryCards(auth()->user());
    }

};
?>

<x-slot:header><span class="sr-only">Поиск</span></x-slot:header>

<section class="flex min-h-full flex-col bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]" data-tris-global-search
    x-data="academySearch({
        words: @js(app(RolePreviewContext::class)->isActive() ? ['Найти инструкцию', 'Поиск по Академии'] : array_merge(['Найти квартиру', 'Найти инструкцию', 'Найти заявку на отпуск', 'Найти нужный раздел'], auth()->user()->canViewAllStaffActivity() ? ['Найти сотрудника'] : ['Найти супервайзера'], ['Найти нужный файл', 'Поиск по Академии'])),
        historyKey: @js('tris-global-search-v2-' . auth()->id() . '-' . auth()->user()->role),
        allowHistory: @js(app(RolePreviewContext::class)->displayRole() === null)
    })"
    x-on:keydown.escape.prevent="clearQuery(); $refs.searchInput.blur()"
    x-on:keydown.window.ctrl.k.prevent="$refs.searchInput.focus()"
    x-on:keydown.window.meta.k.prevent="$refs.searchInput.focus()">
    <div class="mx-auto flex w-full max-w-[640px] flex-1 flex-col gap-5" :data-no-page-swipe="focused || query.trim() ? '' : null">
        <h1 class="sr-only">Поиск по Академии</h1>
        @php
            $groups = mb_strlen(trim($search)) >= 2 ? $this->searchResponse['groups'] : [];
        @endphp
        <x-mobile.page-action-bar class="tris-global-search-actions">
            <div class="flex w-full min-w-0 flex-1 flex-col gap-2">
                @if(mb_strlen(trim($search)) >= 2 && (count($groups) > 1 || $expandedGroup !== ''))
                    <div wire:key="global-search-category-tabs-{{ md5($search.'|'.$expandedGroup) }}" data-search-query="{{ trim($search) }}" data-search-group="{{ $expandedGroup }}" x-cloak :inert="pending" x-show="canShowResults($el.dataset.searchQuery, $el.dataset.searchGroup)" :data-global-search-tabs-visible="(canShowResults($el.dataset.searchQuery, $el.dataset.searchGroup)) ? 'true' : null" class="tris-scroll-tabs flex min-w-0 w-full flex-nowrap gap-[5px] overflow-x-auto pb-1" role="group" aria-label="Категории результатов" data-no-page-swipe>
                        <button type="button" x-on:click="runSearch()" aria-pressed="{{ $expandedGroup === '' ? 'true' : 'false' }}"
                            @class(['tris-mobile-press inline-flex h-9 shrink-0 items-center rounded-full px-[14px] text-[14px] font-medium leading-none', 'bg-[#2A1F1A] text-white' => $expandedGroup === '', 'bg-[#EAEAEA] text-[#666666]' => $expandedGroup !== ''])>Все</button>
                        @foreach($groups as $categoryKey => $categoryGroup)
                            <button type="button" x-on:click="runSearch(@js($categoryKey))" aria-pressed="{{ $expandedGroup === $categoryKey ? 'true' : 'false' }}"
                                @class(['tris-mobile-press inline-flex h-9 shrink-0 items-center whitespace-nowrap rounded-full px-[14px] text-[14px] font-medium leading-none', 'bg-[#2A1F1A] text-white' => $expandedGroup === $categoryKey, 'bg-[#EAEAEA] text-[#666666]' => $expandedGroup !== $categoryKey])>{{ $categoryGroup['label'] }}</button>
                        @endforeach
                    </div>
                @endif
                <div class="tris-mobile-search tris-global-search-field" x-on:click.self="$refs.searchInput.focus()">
                    <input x-ref="searchInput" type="search" maxlength="200" x-model="query"
                        x-on:focus="focusSearch()" x-on:blur="blurSearch()" x-on:input="queueSearch($event.target.value)"
                        x-on:keydown.enter.prevent="enter()"
                        placeholder="Найти в Академии" x-bind:placeholder="focused ? 'Найти в Академии' : hint"
                        aria-label="Глобальный поиск по Академии"
                        >
                    <button type="button" x-cloak x-show="query.length" x-on:pointerdown.prevent x-on:click="clearQuery()" aria-label="Очистить поиск" class="tris-mobile-press grid size-7 shrink-0 place-items-center rounded-full bg-[#EDEDED] text-[#777777]">
                        <x-heroicon-o-x-mark class="size-4"/>
                    </button>
                    <a href="{{ route('page-home') }}" @if(app()->environment('mobiledev')) wire:navigate @endif
                        x-cloak x-show="!query.length" aria-label="Закрыть поиск"
                        class="tris-mobile-press grid size-7 shrink-0 place-items-center rounded-full bg-[#EDEDED] text-[#777777]">
                        <x-heroicon-o-x-mark class="size-4"/>
                    </a>
                </div>
            </div>
        </x-mobile.page-action-bar>

        <div x-ref="resultsScroll" class="tris-global-search-scroll flex min-h-0 min-w-0 flex-1 flex-col gap-5"
            x-on:scroll.passive="updateScrollFade()"
            :style="{ '--tris-search-edge-top': String(fadeTop), '--tris-search-edge-bottom': String(fadeBottom) }">
        <div x-cloak x-show="focused && !query.trim()" class="min-w-0 space-y-5">
            <template x-if="history.length">
                <section class="space-y-2">
                    <div class="flex items-center justify-between">
                        <h2 class="text-[13px] font-medium text-[#777777]">Недавние запросы</h2>
                        <button type="button" class="text-[13px] text-[#777777]" x-on:pointerdown.prevent x-on:click="clearQueries()">Очистить</button>
                    </div>
                    <div class="space-y-1">
                        <template x-for="value in history" :key="value">
                            <div class="flex min-h-10 items-center gap-3">
                                <button type="button" class="flex min-w-0 flex-1 items-center gap-3 text-left" x-on:pointerdown.prevent x-on:click="choose(value)">
                                    <x-heroicon-o-clock class="size-5 shrink-0 text-[#999999]"/>
                                    <span class="truncate text-[14px]" x-text="value"></span>
                                </button>
                                <button type="button" aria-label="Удалить запрос" class="grid size-8 shrink-0 place-items-center text-[#999999]" x-on:pointerdown.prevent x-on:click="removeQuery(value)">
                                    <x-heroicon-o-x-mark class="size-4"/>
                                </button>
                            </div>
                        </template>
                    </div>
                </section>
            </template>
            <template x-if="opened.length">
                <section class="space-y-2">
                    <div class="flex items-center justify-between">
                        <h2 class="text-[13px] font-medium text-[#777777]">Недавно открывали</h2>
                        <button type="button" class="text-[13px] text-[#777777]" x-on:pointerdown.prevent x-on:click="clearOpened()">Очистить</button>
                    </div>
                    <div x-show="recentPending" class="h-[64px] animate-pulse rounded-[24px] bg-white"></div>
                    <p x-show="recentError" class="text-[13px] text-[#777777]">Не удалось загрузить историю. <button type="button" class="underline" x-on:pointerdown.prevent x-on:click="loadRecent()">Повторить</button></p>
                    <div x-show="recent.length && !recentPending" class="overflow-hidden rounded-[24px] bg-white divide-y divide-[#F2F2F2]">
                        <template x-for="item in recent" :key="item.url">
                            <button type="button" x-on:pointerdown.prevent x-on:click="openRecent(item)" class="tris-mobile-press flex min-h-[80px] w-full items-center gap-4 px-4 py-4 text-left">
                                <template x-if="item.image"><img :src="item.image" alt="" :class="['users','quality'].includes(item.kind) ? 'size-9 rounded-full object-cover' : 'size-9 rounded-[9px] object-cover'" class="shrink-0" x-on:error="$el.style.display='none'"></template>
                                <template x-if="!item.image"><x-heroicon-o-clock class="size-6 shrink-0 text-[#555555]"/></template>
                                <div class="min-w-0 flex-1">
                                    <p class="break-words text-[16px] font-semibold leading-[22px]" x-text="item.title"></p>
                                    <p class="mt-1 break-words text-[14px] leading-5 text-[#777777]" x-text="item.subtitle"></p>
                                </div>
                                <span class="shrink-0 text-[11px] text-[#999999]" x-text="recentTime(item)"></span>
                            </button>
                        </template>
                    </div>
                    <p x-show="!recentPending && !recentError && !recent.length" class="text-[13px] text-[#777777]">Нет доступных недавних записей.</p>
                </section>
            </template>
            <p x-show="!history.length && !opened.length" class="pt-4 text-center text-[14px] text-[#999999]">Начните вводить название или ключевое слово.</p>
        </div>

        <div x-cloak x-show="!focused && !query.trim()" data-global-search-shortcuts class="mt-auto grid gap-2 pt-6">
            @foreach($this->directoryCards as $item)
                @php
                    $isPeople = in_array($item['title'], ['Пользователи', 'Отдел качества'], true);
                    $count = $item['count'];
                    $noun = $item['title'] === 'Отдел качества' ? ['супервайзер', 'супервайзера', 'супервайзеров'] : ($isPeople ? ['сотрудник', 'сотрудника', 'сотрудников'] : ['объект', 'объекта', 'объектов']);
                    $form = $count === null ? 2 : (in_array($count % 100, [11,12,13,14], true) ? 2 : match ($count % 10) { 1 => 0, 2,3,4 => 1, default => 2 });
                    $subtitle = $count === null ? ($isPeople ? 'Сотрудники Академии' : 'Доступные объекты') : $count.' '.$noun[$form];
                @endphp
                <a href="{{ $item['url'] }}" wire:navigate class="tris-mobile-press flex min-h-[80px] min-w-0 items-center gap-4 overflow-hidden rounded-[24px] bg-white px-4 py-4">
                    <div class="min-w-0 flex-1">
                        <span class="block break-words text-[16px] font-semibold leading-[22px]">{{ $item['title'] }}</span>
                        <span class="mt-1 block text-[14px] leading-5 text-[#777777]">{{ $subtitle }}</span>
                    </div>
                    <div class="flex w-[106px] shrink-0 items-center justify-end" aria-hidden="true">
                        @foreach($item['photos'] as $photo)
                            <div @class([
                                'relative shrink-0 overflow-hidden border-[2px] border-white bg-[#E4E4E4]',
                                'size-[44px] rounded-full' => $isPeople,
                                'h-[48px] w-[42px] rounded-[9px]' => !$isPeople,
                                '-ml-[15px]' => !$loop->first,
                                'rotate-[-7deg]' => !$isPeople && $loop->first && $loop->count > 1,
                                'rotate-[7deg]' => !$isPeople && $loop->last && $loop->count > 1,
                            ])>
                                <div class="absolute inset-0 grid place-items-center text-[#858585]">
                                    <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-5"/>
                                </div>
                                <img src="{{ $photo }}" alt="" loading="lazy" decoding="async" class="relative h-full w-full object-cover" x-on:error="$el.style.display = 'none'">
                            </div>
                        @endforeach
                        @if(empty($item['photos']))
                            <div class="grid size-[48px] place-items-center text-[#555555]">
                                <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-8"/>
                            </div>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>

        <p x-cloak x-show="query.trim().length === 1" class="py-5 text-center text-[14px] text-[#858585]">Введите хотя бы два символа.</p>
        <div wire:key="global-search-loading-{{ md5($search.'|'.$expandedGroup) }}" data-search-query="{{ trim($search) }}" data-search-group="{{ $expandedGroup }}" x-cloak x-show="query.trim().length >= 2 && pending && showLoading && !canShowResults($el.dataset.searchQuery, $el.dataset.searchGroup)" class="space-y-2 motion-safe:animate-pulse" aria-label="Поиск" aria-busy="true">
            @foreach(range(1,3) as $placeholder)
                <div class="flex min-h-[72px] items-center gap-3 rounded-[24px] bg-white p-3">
                    <div class="size-10 shrink-0 rounded-full bg-[#EEEEEE]"></div>
                    <div class="flex-1 space-y-2"><div class="h-3 w-3/4 rounded-full bg-[#EEEEEE]"></div><div class="h-2 w-1/2 rounded-full bg-[#F2F2F2]"></div></div>
                </div>
            @endforeach
        </div>
        <div x-cloak x-show="query.trim().length >= 2 && !pending && error" class="flex flex-col items-center gap-3 py-12 text-center" role="status">
            <x-heroicon-o-wifi class="size-9 text-[#999999]"/>
            <p class="text-[18px] font-semibold">Поиск недоступен</p>
            <p class="max-w-[260px] text-[14px] text-[#777777]">Проверьте подключение и попробуйте ещё раз.</p>
            <button type="button" x-on:click="runSearch(group)" class="tris-mobile-press rounded-full bg-[#2A1F1A] px-5 py-2.5 text-[14px] text-white">Повторить</button>
        </div>
        <div wire:key="global-search-results-{{ md5($search.'|'.$expandedGroup) }}" data-search-query="{{ trim($search) }}" data-search-group="{{ $expandedGroup }}" x-cloak x-show="canShowResults($el.dataset.searchQuery, $el.dataset.searchGroup)" :inert="pending" :aria-busy="pending ? 'true' : 'false'" class="min-w-0 space-y-5" aria-live="polite" aria-atomic="false">
            @if(mb_strlen(trim($search)) >= 2)
                @php
                    $best = $expandedGroup === '' ? AcademySearch::bestMatch($groups, $search) : null;
                    $suggestions = $expandedGroup === '' && !$best ? AcademySearch::suggestions($groups, $search) : [];
                    $visibleGroups = $expandedGroup === '' ? $groups : array_intersect_key($groups, [$expandedGroup => true]);
                    if ($best) {
                        $identity = fn ($row) => $row['url'].'#'.($row['anchor'] ?? '');
                        foreach ($visibleGroups as $key => &$resultGroup) {
                            $before = count($resultGroup['items']);
                            $resultGroup['items'] = array_values(array_filter($resultGroup['items'], fn ($row) => $identity($row) !== $identity($best['item'])));
                            $resultGroup['total'] -= $before - count($resultGroup['items']);
                        }
                        unset($resultGroup);
                        $visibleGroups = array_filter($visibleGroups, fn ($resultGroup) => $resultGroup['items'] !== []);
                    }
                @endphp
                @if($groups && (reset($groups)['concept_match'] ?? false))
                    <p class="text-[13px] text-[#777777]">Связанные результаты по теме <strong class="font-semibold">{{ reset($groups)['matched_query'] }}</strong></p>
                @elseif($groups && filled(reset($groups)['matched_query'] ?? null))
                    <p class="text-[13px] text-[#777777]">Результаты по запросу <strong class="font-semibold">{{ reset($groups)['matched_query'] }}</strong></p>
                @elseif($groups && (reset($groups)['approximate'] ?? false))
                    <p class="text-[13px] text-[#777777]">Похожие совпадения</p>
                @endif
                @if($suggestions !== [])
                    <section wire:key="global-query-suggestions" data-search-query="{{ trim($search) }}" x-cloak x-show="focused && query.trim() === $el.dataset.searchQuery" class="space-y-1">
                        <h2 class="px-1 text-[13px] font-medium text-[#777777]">Подсказки</h2>
                        @foreach($suggestions as $suggestion)
                            <button type="button" wire:key="global-suggestion-{{ md5($suggestion) }}" x-on:pointerdown.prevent x-on:click="choose(@js($suggestion))"
                                class="tris-mobile-press flex min-h-10 w-full items-center gap-3 px-1 text-left text-[14px]">
                                <x-heroicon-o-magnifying-glass class="size-4 shrink-0 text-[#999999]"/>
                                <span class="min-w-0 flex-1 truncate">{{ $suggestion }}</span>
                                <x-heroicon-o-arrow-up-left class="size-4 shrink-0 text-[#999999]"/>
                            </button>
                        @endforeach
                    </section>
                @endif
                @if($best)
                    <section class="space-y-2" wire:key="global-best">
                        <h2 class="text-[13px] font-medium text-[#777777]">Лучшее совпадение</h2>
                        <x-mobile.search-result :item="$best['item']" :group="$best['group']" :query="$search" :contextual="true" class="rounded-[24px] bg-white"/>
                    </section>
                @endif
                @forelse($visibleGroups as $key => $group)
                    <section wire:key="global-group-{{ $key }}" class="min-w-0 space-y-3">
                        <div class="flex items-center justify-between gap-2 px-1">
                            <h2 class="text-[13px] font-medium text-[#777777]">{{ $group['label'] }}@if($expandedGroup !== '' || $group['total'] <= count($group['items'])) <span class="ml-1 text-[#999999]">{{ $group['total'] }}</span>@endif</h2>
                            @if($expandedGroup === '' && $group['total'] > count($group['items']))
                                <button type="button" x-on:click="runSearch(@js($key))" class="shrink-0 text-[13px] text-[#555555]">Все {{ $group['total'] }}</button>
                            @endif
                        </div>
                        <div @class(['min-w-0', 'overflow-hidden rounded-[24px] bg-white divide-y divide-[#F2F2F2]' => in_array($key,['pages','actions','admin']), 'space-y-[12px]' => !in_array($key,['pages','actions','admin'])])>
                            @foreach($group['items'] as $item)
                                <x-mobile.search-result :item="$item" :group="$key" :query="$search" :contextual="in_array($key, ['apartments','users'])"
                                    wire:key="global-result-{{ $key }}-{{ md5($item['url'].($item['anchor'] ?? '')) }}"
                                    :class="!in_array($key, ['pages','actions','admin']) ? 'rounded-[24px] bg-white' : ''"/>
                            @endforeach
                        </div>
                        @if($expandedGroup === $key && $group['total'] > count($group['items']))
                            <p class="text-center text-[13px] text-[#858585]">Первые {{ count($group['items']) }} результатов. Уточните запрос.</p>
                        @endif
                    </section>
                @empty
                    @unless($best)
                    <div class="flex flex-col items-center gap-3 py-12 text-center">
                        <x-heroicon-o-magnifying-glass class="size-9 text-[#AAAAAA]"/>
                        <p class="text-[18px] font-semibold">Ничего не нашли</p>
                        <p class="max-w-[240px] text-[14px] text-[#858585]">Попробуйте изменить запрос.</p>
                    </div>
                    @endunless
                @endforelse
            @endif
        </div>
        </div>
    </div>
</section>

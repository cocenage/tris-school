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

<x-slot:header><span class="sr-only">Меню</span></x-slot:header>

<section class="flex min-h-full flex-col bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]" data-tris-global-search data-menu-layout="v5" aria-label="Меню Академии"
    x-bind:data-menu-idle="!focused && !query.trim() ? 'true' : null"
    x-on:tris:menu-entry.window="resetMenu()"
    x-data="academySearch({
        words: @js(app(RolePreviewContext::class)->isActive() ? ['Найти инструкцию', 'Поиск по Академии'] : array_merge(['Найти квартиру', 'Найти инструкцию', 'Найти заявку на отпуск', 'Найти нужный раздел'], auth()->user()->canViewAllStaffActivity() ? ['Найти сотрудника'] : ['Найти супервайзера'], ['Найти нужный файл', 'Поиск по Академии'])),
        historyKey: @js('tris-global-search-v2-' . auth()->id() . '-' . auth()->user()->role),
        allowHistory: @js(app(RolePreviewContext::class)->displayRole() === null)
    })"
    x-on:keydown.escape.prevent="clearQuery(); $refs.searchInput.blur()"
    x-on:keydown.window.ctrl.k.prevent="$refs.searchInput.focus()"
    x-on:keydown.window.meta.k.prevent="$refs.searchInput.focus()">
    @if(app()->environment('mobiledev') && ! app(RolePreviewContext::class)->isActive())
        <tris-menu-atmosphere wire:ignore data-endpoint="{{ route('menu.atmosphere', [], false) }}"
            x-bind:data-active="!focused && !query.trim() ? 'true' : 'false'"></tris-menu-atmosphere>
    @endif
    <div class="mx-auto flex w-full max-w-[640px] flex-1 flex-col gap-5" :data-no-page-swipe="focused || query.trim() ? '' : null">
        <h1 class="sr-only">Меню Академии</h1>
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
                    <x-heroicon-o-magnifying-glass class="tris-menu-search-icon size-5 shrink-0" aria-hidden="true"/>
                    <input x-ref="searchInput" type="search" maxlength="200" x-model="query"
                        x-on:focus="focusSearch()" x-on:blur="blurSearch()" x-on:input="queueSearch($event.target.value)"
                        x-on:keydown.enter.prevent="enter()"
                        placeholder="Найти в Академии" x-bind:placeholder="focused ? 'Найти в Академии' : hint"
                        aria-label="Глобальный поиск по Академии"
                        >
                    <button type="button" x-cloak x-show="query.length" x-on:pointerdown.prevent x-on:click="clearQuery()" aria-label="Очистить поиск" class="tris-mobile-press grid size-7 shrink-0 place-items-center rounded-full bg-[#EDEDED] text-[#777777]">
                        <x-heroicon-o-x-mark class="size-4"/>
                    </button>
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

        <div x-show="!focused && !query.trim()" data-global-search-shortcuts class="tris-menu-landing min-w-0 space-y-2 pb-4">
            @php
                $menuCards = collect($this->directoryCards);
                // Keep the authorized people/quality entry and apartments. No new access grants.
                $primaryCards = $menuCards->whereIn('title', ['Пользователи', 'Отдел качества'])->take(1)
                    ->concat($menuCards->where('title', 'Квартиры')->take(1))->values();
                $otherCards = $menuCards->reject(fn ($item) => $primaryCards->contains('url', $item['url']));
            @endphp
            <div class="tris-menu-tiles grid grid-cols-2 gap-2">
                @foreach($primaryCards as $item)
                    @php
                        $isPeople = in_array($item['title'], ['Пользователи', 'Отдел качества'], true);
                    @endphp
                    <a href="{{ $item['url'] }}" wire:navigate class="tris-menu-tile tris-mobile-press flex aspect-square min-w-0 flex-col items-center justify-between overflow-hidden rounded-[24px] p-4 text-center">
                        <div class="tris-menu-tile-photos flex h-[48px] max-w-full items-center justify-center" aria-hidden="true">
                            @foreach($item['photos'] as $photo)
                                <div @class([
                                    'relative shrink-0 overflow-hidden bg-[#E4E4E4]',
                                    'size-[44px] rounded-full' => $isPeople,
                                    'h-[44px] w-[40px] rounded-[9px]' => !$isPeople,
                                    '-ml-[13px]' => !$loop->first,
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
                                <div class="grid size-[44px] place-items-center text-[#777777]">
                                    <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-8"/>
                                </div>
                            @endif
                        </div>
                        <span class="tris-menu-tile-title break-words text-[16px] font-semibold leading-5">{{ $item['title'] }}</span>
                    </a>
                @endforeach
            </div>

                @foreach($otherCards as $item)
                    <a href="{{ $item['url'] }}" wire:navigate class="tris-menu-extra tris-mobile-press">
                        <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="size-5 shrink-0"/>
                        <span class="min-w-0 flex-1">{{ $item['title'] }}</span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0"/>
                    </a>
                @endforeach




            @if((app()->environment('mobiledev', 'testing') || \App\Services\MobilePreview::active(request())) && app(RolePreviewContext::class)->displayRole() === null && in_array(auth()->user()->role, ['cleaner', 'supervisor', 'admin'], true))
                <div wire:ignore class="tris-menu-journal tris-menu-feed min-w-0"
                    data-journal-url="{{ route('focus.journal', [], false) }}"
                    data-read-url="{{ route('focus.journal.read', ['event' => 0], false) }}"
                    data-csrf="{{ csrf_token() }}"
                    x-data="{
                        items: [], before: null, today: '', yesterday: '', loading: false, failed: false,
                        async load(more = false) {
                            if (this.loading || (more && !this.before)) return;
                            this.loading = true; this.failed = false;
                            try {
                                const url = new URL(this.$el.dataset.journalUrl, window.location.origin);
                                if (more) url.searchParams.set('before', String(this.before));
                                const response = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store'});
                                if (!response.ok) throw new Error('journal');
                                const data = await response.json();
                                const rows = Array.isArray(data.items) ? data.items : [];
                                this.items = more ? [...this.items, ...rows.filter(row => !this.items.some(item => item.id === row.id))] : rows;
                                this.before = data.before || null; this.today = data.today; this.yesterday = data.yesterday;
                            } catch { this.failed = true; }
                            finally { this.loading = false; }
                        },
                        dateLabel(item) {
                            if (item.date === this.today) return 'Сегодня';
                            if (item.date === this.yesterday) return 'Вчера';
                            return new Date(item.date + 'T12:00:00').toLocaleDateString('ru-RU', {day:'numeric', month:'long'});
                        },
                        async open(item) {
                            if (!item.read) {
                                try {
                                    const response = await fetch(this.$el.dataset.readUrl.replace('/0/read', '/' + Number(item.id) + '/read'), {
                                        method: 'POST', credentials: 'same-origin',
                                        headers: {Accept:'application/json', 'X-CSRF-TOKEN': this.$el.dataset.csrf}
                                    });
                                    if (response.ok) item.read = true;
                                } catch {}
                            }
                            if (typeof item.url !== 'string' || !item.url.startsWith('/')) return;
                            try {
                                const url = new URL(item.url, window.location.origin);
                                if (url.origin !== window.location.origin) return;
                                if (window.Livewire?.navigate) window.Livewire.navigate(url.pathname + url.search + url.hash);
                                else window.location.assign(url.href);
                            } catch {}
                        }
                    }" x-init="load()">
                    <div class="tris-menu-journal-list" aria-label="Уведомления" :aria-busy="loading">
                        <template x-for="item in items" :key="item.id">
                            <article class="tris-menu-event" :data-unread="!item.read ? 'true' : null">
                                <button type="button" class="tris-menu-event-button w-full text-left" x-on:click="open(item)">
                                    <span class="tris-menu-event-icon" aria-hidden="true">
                                        <span x-show="item.type === 'request'"><x-heroicon-o-clipboard-document class="size-5"/></span>
                                        <span x-show="item.type === 'academy' || item.type === 'news'"><x-heroicon-o-megaphone class="size-5"/></span>
                                        <span x-show="item.type === 'schedule'"><x-heroicon-o-calendar-days class="size-5"/></span>
                                        <span x-show="item.type === 'control'"><x-heroicon-o-check-circle class="size-5"/></span>
                                        <span x-show="!['request','academy','news','schedule','control'].includes(item.type)"><x-heroicon-o-bell class="size-5"/></span>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="flex items-center justify-between gap-2 text-[12px] text-[#777777]">
                                            <span x-text="dateLabel(item) + ' · ' + item.time"></span>
                                            <span x-show="!item.read" class="size-2 shrink-0 rounded-full bg-[#2878D8]" aria-label="Непрочитанное"></span>
                                        </span>
                                        <span class="mt-1 block break-words text-[15px] font-semibold leading-5" x-text="item.title"></span>
                                        <span x-show="item.body" class="mt-1 block whitespace-pre-line break-words text-[13px] leading-5 text-[#777777]" x-text="item.body"></span>
                                    </span>
                                    <x-heroicon-o-chevron-right x-show="item.url" class="size-4 shrink-0 text-[#999999]"/>
                                </button>
                            </article>
                        </template>
                    </div>
                    <p x-show="!loading && !failed && !items.length" class="py-4 text-[14px] text-[#777777]">Новых уведомлений пока нет.</p>
                    <p x-show="loading" role="status" class="px-2 py-3 text-center text-[13px] text-[#777777]">Загрузка…</p>
                    <button x-show="failed" type="button" x-on:click="load(items.length > 0)" class="w-full py-3 text-center text-[14px] font-medium">Не удалось загрузить. Повторить</button>
                    <button x-show="before && !failed && !loading" type="button" x-on:click="load(true)" class="w-full py-3 text-center text-[14px] font-medium">Показать ещё</button>
                </div>
            @endif

            <section class="tris-menu-news tris-menu-feed min-w-0" aria-label="Обновление TRIS Academy">
                <article class="tris-menu-release">
                    <header class="tris-menu-release-hero">
                        <div class="tris-menu-release-symbol" aria-hidden="true"><x-mobile.dock-icon name="tris" /></div>
                        <p class="tris-menu-release-kicker">Большое обновление</p>
                        <h2 class="tris-menu-release-version">TRIS Academy <span>1.0!</span></h2>
                        <p class="tris-menu-release-intro">Знакомьтесь с новой Академией: Фокус, Пульс и Планер помогают начать день, увидеть главное и организовать работу.</p>
                    </header>
                    <details class="tris-menu-release-details">
                        <summary>Что изменилось <x-heroicon-o-chevron-down class="size-4 shrink-0" /></summary>
                        <div class="tris-menu-release-sections">
                            <section>
                                <h3>Фокус</h3>
                                <p>У каждого сотрудника теперь есть собственный рабочий экран. Здесь сегодняшняя дата, персональное приветствие, актуальная информация и задачи на день. Не нужно открывать несколько разделов, чтобы понять, с чего начать работу.</p>
                                <a href="{{ route('page-home') }}" wire:navigate>Открыть Фокус <span aria-hidden="true">↗</span></a>
                            </section>
                            <section>
                                <h3>Пульс</h3>
                                <p>Пульс — персональная сводка рабочего дня внутри Фокуса. Он собирает важную информацию из Академии в короткий, понятный текст: график, рабочие события, заявки, проверки, праздники, погоду и транспортные забастовки. Содержание зависит от роли сотрудника, доступных данных и текущей ситуации. Выделенные фразы помогают сразу перейти к связанному разделу.</p>
                            </section>
                            <section>
                                <h3>Планер</h3>
                                <p>Потяните нижнюю панель Фокуса вверх, чтобы открыть Планер. Выбирайте дату, просматривайте задачи и события, отмечайте выполненное свайпом вправо. Сотрудники с соответствующими правами могут также просматривать календарь команды.</p>
                            </section>
                            <section>
                                <h3>Android-приложение и виджеты</h3>
                                <p>Вход через Telegram, быстрые действия и три виджета для рабочего стола: Фокус, Планер и Фокус + Планер. Погодный фон виджета можно включить в профиле. Динамическая атмосфера доступна в меню при наличии данных о погоде.</p>
                                <a href="{{ route('page-profile') }}" wire:navigate>Открыть профиль <span aria-hidden="true">↗</span></a>
                            </section>
                            <section>
                                <h3>Заявки и планирование</h3>
                                <p>Обновили формы заявок на инвентарь, выходные, отпуск, зарплату, график и обратную связь. Добавили удобный выбор дат, поиск и фильтры, корзину инвентаря и отдельное планирование смены.</p>
                                <a href="{{ route('page-applications') }}" wire:navigate>Открыть заявки <span aria-hidden="true">↗</span></a>
                            </section>
                            <section>
                                <h3>Контроли и качество</h3>
                                <p>Обновили интерфейс контролей, коучинга и антикапли: навигацию по комнатам, историю, результаты, фильтры и просмотр материалов. Продолжаем тестировать восстановление черновиков и фоновую загрузку фото и видео.</p>
                                <a href="{{ route('page-checks') }}" wire:navigate>Открыть контроли <span aria-hidden="true">↗</span></a>
                            </section>
                            <section>
                                <h3>База знаний и обучение</h3>
                                <p>Обновили категории, чтение инструкций и поиск по материалам. Вводное знакомство с Академией помогает освоить новые разделы, а доступ к обучению учитывает роль сотрудника.</p>
                                <a href="{{ route('page-home.instructions') }}" wire:navigate>Открыть базу знаний <span aria-hidden="true">↗</span></a>
                            </section>
                            <section>
                                <h3>Меню, уведомления и TRIS Atmosphere</h3>
                                <p>Справочники сотрудников и квартир, глобальный поиск и рабочие события собраны в одном меню. Новые уведомления появляются сверху, а живой градиент меняется вместе с погодой.</p>
                            </section>
                            <section>
                                <h3>Под капотом</h3>
                                <p>Обновили интерфейс, работу с сессиями и устройствами, навигацию и инфраструктуру приложения. Продолжаем проверять стабильность рабочих сценариев перед выпуском.</p>
                                <a href="{{ route('page-applications.feedback') }}" wire:navigate>Оставить обратную связь <span aria-hidden="true">↗</span></a>
                            </section>
                        </div>
                    </details>
                </article>
            </section>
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

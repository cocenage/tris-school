<?php

use App\Services\RolePreviewContext;
use App\Services\UnifiedChecksHistory;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url] public string $search = '';
    #[Url] public string $type = 'all';
    #[Url] public string $zone = 'all';
    #[Url] public string $dateFrom = '';
    #[Url] public string $dateTo = '';
    #[Url] public string $apartment = '';
    #[Url] public string $author = '';
    #[Url] public string $apartmentId = '';
    #[Url] public string $checkerId = '';
    #[Url] public string $fillerId = '';
    #[Url] public string $employee = '';
    #[Url] public string $employeeId = '';
    #[Url] public string $completed = '';
    #[Url] public string $fromApartment = '';
    #[Url] public string $fromProfile = '';

    public function boot(): void
    {
        abort_unless(auth()->user()?->isApproved(), 403);
        abort_if(app(RolePreviewContext::class)->isActive(), 403);
    }

    public function updated(string $property): void
    {
        if ($property === 'type') {
            if (in_array($this->type, ['coaching', 'anti', 'tea'], true)) {
                $this->zone = 'all';
            }
            if ($this->type === 'anti') {
                $this->checkerId = '';
            } elseif (in_array($this->type, ['control', 'coaching', 'tea'], true)) {
                $this->fillerId = '';
            }
        }
        if ($property === 'apartmentId') {
            $this->apartment = '';
        }
        if (in_array($property, ['checkerId', 'fillerId'], true)) {
            $this->author = '';
        }
        if ($property === 'employeeId') {
            $this->employee = '';
        }
        if ($property === 'employee') {
            $this->employeeId = '';
        }
        if (in_array($property, ['search', 'type', 'zone', 'dateFrom', 'dateTo', 'apartment', 'author', 'employee', 'employeeId', 'apartmentId', 'checkerId', 'fillerId', 'completed'], true)) {
            $this->resetPage();
        }
    }

    public function filters(): array
    {
        return array_filter([
            'completed' => $this->completed === '1' ? '1' : '',
            'search' => $this->search, 'type' => $this->type !== 'all' ? $this->type : '',
            'zone' => in_array($this->type, ['coaching', 'anti', 'tea'], true) ? '' : ($this->zone === 'red' && ! auth()->user()->canViewAllStaffActivity() ? 'yellow' : ($this->zone !== 'all' ? $this->zone : '')), 'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo, 'apartment' => $this->apartment, 'author' => $this->author,
            'apartmentId' => ctype_digit($this->apartmentId) ? $this->apartmentId : '',
            'checkerId' => $this->type !== 'anti' && ctype_digit($this->checkerId) ? $this->checkerId : '',
            'fillerId' => ! in_array($this->type, ['control', 'coaching', 'tea'], true) && ctype_digit($this->fillerId) ? $this->fillerId : '',
            'employee' => auth()->user()->canViewAllStaffActivity() ? $this->employee : '',
            'employeeId' => auth()->user()->canViewAllStaffActivity() && ctype_digit($this->employeeId) ? $this->employeeId : '',
        ], fn ($value) => $value !== '');
    }

    public function removeFilter(string $filter): void
    {
        $fields = match ($filter) {
            'zone' => ['zone'],
            'period' => ['dateFrom', 'dateTo'],
            'apartment' => ['apartment', 'apartmentId'],
            'checker' => ['checkerId'],
            'filler' => ['fillerId'],
            'employee' => ['employee', 'employeeId'],
            'author' => ['author'],
            'completed' => ['completed'],
            default => [],
        };
        if ($fields) {
            $this->reset(...$fields);
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset('zone', 'dateFrom', 'dateTo', 'apartment', 'author', 'employee', 'employeeId', 'apartmentId', 'checkerId', 'fillerId', 'completed');
        $this->resetPage();
    }

    public function clearHistoryPeriod(): void
    {
        $this->reset('dateFrom', 'dateTo');
        $this->resetPage();
    }

    public function resetList(): void
    {
        $this->reset('search', 'type');
        $this->resetFilters();
    }

    public function getFilterOptionsProperty(): array
    {
        return app(UnifiedChecksHistory::class)->filterOptions(auth()->user());
    }

    public function getItemsProperty()
    {
        return app(UnifiedChecksHistory::class)->paginate(auth()->user(), $this->filters());
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $items = $this->items;
    $today = \Carbon\Carbon::now('Europe/Rome')->startOfDay();
    $yesterday = $today->copy()->subDay()->toDateString();
    $previousCheckDay = null;
    $manager = auth()->user()->canViewAllStaffActivity();
    $filters = $this->filters();
    $choices = $this->filterOptions;
    $applied = [];
    $addFilter = function ($key, $label, $aria = null) use (&$applied) {
        $applied[$key] = ['label' => $label, 'action' => "removeFilter('".$key."')", 'aria' => $aria];
    };
    $formatDate = fn ($value) => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? implode('.', array_reverse(explode('-', $value))) : $value;
    if (isset($filters['dateFrom']) || isset($filters['dateTo'])) {
        $from = isset($filters['dateFrom']) ? $formatDate($filters['dateFrom']) : '';
        $to = isset($filters['dateTo']) ? $formatDate($filters['dateTo']) : '';
        $addFilter('period', $from && $to ? $from.' – '.$to : ($from ? 'С '.$from : 'По '.$to));
    }
    if (isset($filters['zone'])) {
        $addFilter('zone', 'Результат: '.(['green' => 'Зелёный', 'yellow' => 'Жёлтый', 'red' => 'Красный'][$filters['zone']] ?? $filters['zone']));
    }
    foreach ([
        ['apartment', 'apartmentId', 'apartment', 'apartments', 'Квартира', 'Снять фильтр квартиры'],
        ['checker', 'checkerId', null, 'checkers', 'Кто проверил', null],
        ['filler', 'fillerId', null, 'fillers', 'Кто заполнил', null],
        ['employee', 'employeeId', 'employee', 'employees', 'Кого проверили', 'Снять фильтр сотрудника'],
    ] as [$key, $field, $legacy, $group, $label, $aria]) {
        $id = $filters[$field] ?? null;
        $name = $id !== null ? (collect($choices[$group])->firstWhere('id', $id)['name'] ?? '#'.$id) : ($legacy ? ($filters[$legacy] ?? null) : null);
        if (filled($name)) $addFilter($key, $label.': '.$name, $aria);
    }
    if (isset($filters['author'])) $addFilter('author', 'Автор: '.$filters['author']);
    if (isset($filters['completed'])) $addFilter('completed', 'Только завершённые');
    $filterCount = count($applied);
    $originApartment = \App\Services\Apartments\ApartmentReturn::resolve($fromApartment);
    $profileBack = null;
    if (ctype_digit($fromProfile)) {
        if ((int) $fromProfile === (int) auth()->id()) {
            $profileBack = route('page-profile');
        } elseif ($manager && app(\App\Services\StaffDirectory::class)->query(auth()->user())->whereKey((int) $fromProfile)->exists()) {
            $profileBack = route('page-users.show', (int) $fromProfile);
        }
    }
    $apartmentBack = $originApartment ? route('page-apartments.show', $originApartment) : $profileBack;
    $listState = $filters + ($originApartment ? ['fromApartment' => (string) $originApartment->id] : []) + ($profileBack ? ['fromProfile' => $fromProfile] : []) + ($items->currentPage() > 1 ? ['page' => (string) $items->currentPage()] : []);
    $controlRoute = config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus';
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    @php
        $total = $items->total();
        $totalLabel = $total.' '.match(true) {
            $total % 10 === 1 && $total % 100 !== 11 => 'запись',
            in_array($total % 10, [2,3,4]) && !in_array($total % 100, [12,13,14]) => 'записи',
            default => 'записей',
        };
    @endphp
    <x-mobile.page-header :title="match($type) { 'tea' => 'Чаепития', 'coaching' => 'Коучинги', 'anti' => 'Антикапля', default => 'Контроли' }" :subtitle="$totalLabel" class="mb-5" />
    <div class="flex items-center gap-2.5">
        <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск контролей" maxlength="160" />
        <x-mobile.filter-button data-sheet-open="tris-sheet-checkFilters" onclick="document.getElementById('tris-sheet-checkFilters').showModal(); this.setAttribute('aria-expanded', 'true')" aria-expanded="false" aria-controls="tris-sheet-checkFilters" aria-haspopup="dialog" :count="$filterCount" label="Фильтры контролей" />
    </div>
    <x-mobile.segmented-tabs :options="['all' => 'Все', 'control' => 'Контроли', 'coaching' => 'Коучинги', 'anti' => 'Антикапля'] + ($manager ? ['tea'=>'Чаепития'] : [])" :selected="$type" model="type" label="Тип проверки" class="mt-[15px] mb-[26px]" />

    <x-mobile.applied-filters :items="$applied" reset-action="resetFilters" class="-mt-3 mb-4" />
    @if($profileBack && ($dateFrom !== '' || $dateTo !== ''))
        <button type="button" wire:click="clearHistoryPeriod" class="tris-mobile-press mb-4 text-[14px] font-medium text-[#555555]">За всё время</button>
    @endif
    <div wire:key="checks-tab-{{ $type }}" class="tris-mobile-tab-panel space-y-[12px]" aria-live="polite">
        @forelse($items as $item)
            @php
                $checkDate = $item->history_date;
                $checkDay = $checkDate?->toDateString() ?? 'unknown';
                $showDayHeading = $checkDay !== $previousCheckDay;
                $previousCheckDay = $checkDay;
                $dayHeading = match (true) {
                    $checkDate === null => 'Дата не указана',
                    $checkDay === $today->toDateString() => 'Сегодня',
                    $checkDay === $yesterday => 'Вчера',
                    default => $checkDate->translatedFormat($checkDate->year === $today->year ? 'j F' : 'j F Y'),
                };
            @endphp
            @if($showDayHeading)
                <h2 wire:key="check-day-{{ $checkDay }}" class="{{ $loop->first ? 'pt-0' : 'pt-3' }} px-1 text-[14px] font-medium text-[#777777]">{{ $dayHeading }}</h2>
            @endif
            <x-controls.history-card wire:key="check-{{ $item->history_type }}-{{ $item->id }}" :record="$item" :list-state="$listState" />
        @empty
            <x-mobile.empty-state :title="$filters ? 'Ничего не найдено' : 'Пока нет контролей'" :description="$filters ? 'Попробуйте другой запрос или измените фильтры.' : 'Здесь появится история проверок.'">
                @if($filters)
                    <button type="button" wire:click="resetList" class="tris-mobile-press rounded-full bg-white px-4 py-2.5 text-[13px] font-semibold text-[#2A1F1A]">Сбросить фильтры</button>
                @endif
            </x-mobile.empty-state>
        @endforelse
    </div>
    @if($items->hasPages())
        <div class="mt-5"><x-mobile.pagination :paginator="$items" /></div>
    @endif

    <x-mobile.page-action-bar :back="$apartmentBack" class="tris-request-actions">
        @if($manager)
            <button type="button" class="tris-action-primary" data-sheet-open="tris-sheet-checkCreate" onclick="document.getElementById('tris-sheet-checkCreate').showModal(); this.setAttribute('aria-expanded', 'true')" aria-controls="tris-sheet-checkCreate" aria-expanded="false" aria-haspopup="dialog">
                Новый контроль
            </button>
        @else
            <a href="{{ route('antigoccia.index') }}" class="tris-action-primary">Антикапля</a>
        @endif
    </x-mobile.page-action-bar>

    @if($manager)
        <x-mobile.bottom-sheet title="Новый контроль" ref="checkCreate" wire:ignore.self>
            <div class="divide-y divide-[#EAEAEA]">
                @foreach([['control', $controlRoute, 'Контроль'], ['coaching', 'page-coachings.create', 'Коучинг'], ['tea', 'tea.create', 'Чаепитие'], ['anti', 'antigoccia.index', 'Антикапля']] as [$kind, $route, $label])
                    <a href="{{ route($route) }}" class="tris-mobile-press flex min-h-16 items-center gap-3 py-3 text-[#2A1F1A]">
                        <x-controls.history-icon :type="$kind" />
                        <span class="flex-1 text-[15px] font-medium">{{ $label }}</span>
                        <x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                    </a>
                @endforeach
            </div>
        </x-mobile.bottom-sheet>
    @endif

    <x-mobile.bottom-sheet title="Фильтры" ref="checkFilters" compact-typography wire:ignore.self>
        <x-slot:actions>
            <button type="button" wire:click="resetFilters" class="text-[13px] font-medium text-[#777777]">Сбросить</button>
        </x-slot:actions>
        <div class="space-y-5 pb-3">
            <section>
                <h3 class="mb-2.5 text-[13px] font-medium leading-5 text-[#777777]">Период</h3>
                <div class="grid grid-cols-2 gap-2">
                    @foreach(['dateFrom' => 'С', 'dateTo' => 'По'] as $field => $label)
                        @php
                            $dateValue = $this->{$field};
                        @endphp
                        <label class="tris-check-date relative flex min-h-12 min-w-0 items-center gap-2 rounded-full bg-[#F2F2F2] px-3">
                            <span class="shrink-0 text-[12px] text-[#777777]">{{ $label }}</span>
                            <span class="min-w-0 flex-1 truncate text-[14px] {{ $dateValue ? 'text-[#2A1F1A]' : 'text-[#999999]' }}">{{ preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dateValue) ? implode('.', array_reverse(explode('-', $dateValue))) : 'Дата' }}</span>
                            <x-heroicon-o-calendar-days class="size-[18px] shrink-0 text-[#777777]" />
                            <input type="date" wire:model.live="{{ $field }}" aria-label="{{ $field === 'dateFrom' ? 'Дата начала' : 'Дата окончания' }}" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" />
                        </label>
                    @endforeach
                </div>
                @if($dateFrom && $dateTo && $dateFrom > $dateTo)<p class="mt-2 text-xs text-[#C53B32]">Дата окончания должна быть не раньше даты начала.</p>@endif
            </section>
            <section>
                <h3 class="mb-2.5 text-[13px] font-medium leading-5 text-[#777777]">Результат контроля</h3>
                <div class="flex flex-wrap gap-[5px]" role="group" aria-label="Результат контроля">
                    @foreach((['all' => 'Все', 'green' => 'Зелёный', 'yellow' => 'Жёлтый'] + ($manager ? ['red' => 'Красный'] : [])) as $value => $label)
                        <button type="button" wire:click="$set('zone', '{{ $value }}')" aria-pressed="{{ ($filters['zone'] ?? 'all') === $value ? 'true' : 'false' }}"
                            @class(['tris-mobile-press inline-flex h-9 items-center gap-2 rounded-full px-[14px] text-[14px] font-medium leading-none', 'bg-[#2A1F1A] text-white' => ($filters['zone'] ?? 'all') === $value, 'bg-[#F2F2F2] text-[#555555]' => ($filters['zone'] ?? 'all') !== $value])>
                            @if($value !== 'all')<span class="size-2.5 rounded-full {{ match($value) { 'green' => 'bg-[#60A779]', 'red' => 'bg-[#C53B32]', default => 'bg-[#D8AD55]' } }}"></span>@endif
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </section>
            @if($completed === '1')
                <button type="button" wire:click="$set('completed','')" class="tris-mobile-press flex w-full items-center justify-between rounded-full bg-[#F2F2F2] px-4 py-3 text-[14px]">Только завершённые<x-heroicon-o-x-mark class="size-4"/></button>
            @endif
            <x-mobile.filter-select label="Квартира" model="apartmentId" :options="$choices['apartments']" :value="$apartmentId" :legacy="$apartment" placeholder="Все квартиры" />
            <x-mobile.filter-select label="Кто проверил" model="checkerId" :options="$choices['checkers']" :value="$checkerId" placeholder="Все проверяющие" />
            <x-mobile.filter-select label="Кто заполнил" model="fillerId" :options="$choices['fillers']" :value="$fillerId" placeholder="Все сотрудники" hint="Антикапля" />
            @if($manager)
                <x-mobile.filter-select label="Кого проверили" model="employeeId" :options="$choices['employees']" :value="$employeeId" :legacy="$employee" placeholder="Все сотрудники" />
            @endif
            @if(filled($author))
                <button type="button" wire:click="$set('author','')" class="tris-mobile-press flex w-full items-center justify-between rounded-full bg-[#F2F2F2] px-4 py-3 text-[14px]">Автор: {{ $author }}<x-heroicon-o-x-mark class="size-4"/></button>
            @endif
        </div>
    </x-mobile.bottom-sheet>
</div>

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
    #[Url] public string $employee = '';
    #[Url] public string $employeeId = '';

    public function boot(): void
    {
        abort_unless(auth()->user()?->isApproved(), 403);
        abort_if(app(RolePreviewContext::class)->isActive(), 403);
    }

    public function updated(string $property): void
    {
        if ($property === 'employee') {
            $this->employeeId = '';
        }
        if (in_array($property, ['search', 'type', 'zone', 'dateFrom', 'dateTo', 'apartment', 'author', 'employee', 'employeeId'], true)) {
            $this->resetPage();
        }
    }

    public function filters(): array
    {
        return array_filter([
            'search' => $this->search, 'type' => $this->type !== 'all' ? $this->type : '',
            'zone' => $this->zone !== 'all' ? $this->zone : '', 'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo, 'apartment' => $this->apartment, 'author' => $this->author,
            'employee' => auth()->user()->canViewAllStaffActivity() ? $this->employee : '',
            'employeeId' => auth()->user()->canViewAllStaffActivity() && ctype_digit($this->employeeId) ? $this->employeeId : '',
        ], fn ($value) => $value !== '');
    }

    public function resetFilters(): void
    {
        $this->reset('zone', 'dateFrom', 'dateTo', 'apartment', 'author', 'employee', 'employeeId');
        $this->resetPage();
    }

    public function resetList(): void
    {
        $this->reset('search', 'type');
        $this->resetFilters();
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
    $manager = auth()->user()->canViewAllStaffActivity();
    $filters = $this->filters();
    $selectedEmployee = $manager && filled($filters['employeeId'] ?? null) ? \App\Models\User::query()->find((int) $filters['employeeId']) : null;
    $filterCount = count(array_diff_key($filters, array_flip(['search', 'type'])));
    $listState = $filters + ($items->currentPage() > 1 ? ['page' => $items->currentPage()] : []);
    $controlRoute = config('focus-v2.enabled') ? 'page-checks.control.focus-v2' : 'page-checks.control.focus';
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <x-mobile.page-header title="Контроли" :subtitle="$items->total().' записей'" class="mb-5" />
    <div class="flex items-center gap-2.5">
        <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск контролей" maxlength="160" />
        <x-mobile.filter-button data-sheet-open="tris-sheet-checkFilters" onclick="document.getElementById('tris-sheet-checkFilters').showModal(); this.setAttribute('aria-expanded', 'true')" aria-expanded="false" aria-controls="tris-sheet-checkFilters" aria-haspopup="dialog" :count="$filterCount" label="Фильтры контролей" />
    </div>
    <x-mobile.segmented-tabs :options="['all' => 'Все', 'control' => 'Контроли', 'coaching' => 'Коучинги', 'anti' => 'Антикапля']" :selected="$type" model="type" label="Тип проверки" class="mt-[15px] mb-[26px]" />

    @if($manager && filled($filters['employeeId'] ?? null))
        <div class="-mt-3 mb-4 flex">
            <button type="button" wire:click="$set('employeeId','')" class="tris-mobile-press flex max-w-full items-center gap-2 rounded-full bg-white px-3 py-2 text-[13px] text-[#2A1F1A]" aria-label="Снять фильтр сотрудника">
                <x-heroicon-o-user-circle class="size-4 shrink-0" /><span class="truncate">{{ $selectedEmployee?->name ?? 'Сотрудник #'.$filters['employeeId'] }}</span><x-heroicon-o-x-mark class="size-4 shrink-0 text-[#777777]" />
            </button>
        </div>
    @endif
    <div wire:key="checks-tab-{{ $type }}" class="tris-mobile-tab-panel space-y-[12px]" aria-live="polite">
        @forelse($items as $item)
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
        <div class="mt-5">{{ $items->links() }}</div>
    @endif

    <x-mobile.page-action-bar class="tris-request-actions">
        @if($manager)
            <button type="button" class="tris-action-primary" data-sheet-open="tris-sheet-checkCreate" onclick="document.getElementById('tris-sheet-checkCreate').showModal(); this.setAttribute('aria-expanded', 'true')" aria-controls="tris-sheet-checkCreate" aria-expanded="false" aria-haspopup="dialog">
                <x-heroicon-o-plus class="size-4" /> Создать
            </button>
        @else
            <a href="{{ route('antigoccia.index') }}" class="tris-action-primary"><x-heroicon-o-plus class="size-4" /> Антикапля</a>
        @endif
    </x-mobile.page-action-bar>

    @if($manager)
        <x-mobile.bottom-sheet title="Создать" ref="checkCreate" wire:ignore.self>
            <div class="divide-y divide-[#EAEAEA]">
                @foreach([['control', $controlRoute, 'Контроль'], ['coaching', 'page-coachings.create', 'Коучинг'], ['anti', 'antigoccia.index', 'Антикапля']] as [$kind, $route, $label])
                    <a href="{{ route($route) }}" class="tris-mobile-press flex min-h-16 items-center gap-3 py-3 text-[#2A1F1A]">
                        <x-controls.history-icon :type="$kind" />
                        <span class="flex-1 text-[15px] font-medium">{{ $label }}</span>
                        <x-heroicon-o-chevron-right class="size-4 text-[#777777]" />
                    </a>
                @endforeach
            </div>
        </x-mobile.bottom-sheet>
    @endif

    <x-mobile.bottom-sheet title="Фильтры" ref="checkFilters" wire:ignore.self>
        <x-slot:actions>
            <button type="button" wire:click="resetFilters" class="text-sm text-[#777777]">Сбросить</button>
        </x-slot:actions>
        <div class="space-y-5 pb-3">
            <div>
                <div class="mb-2 text-sm text-[#777777]">Период</div>
                <div class="grid grid-cols-2 gap-2">
                    <label class="min-w-0 text-xs text-[#777777]">С даты<input type="date" wire:model.live="dateFrom" class="mt-1 h-11 w-full min-w-0 rounded-xl border-0 bg-[#F5F5F5] text-sm text-[#171717]" /></label>
                    <label class="min-w-0 text-xs text-[#777777]">По дату<input type="date" wire:model.live="dateTo" class="mt-1 h-11 w-full min-w-0 rounded-xl border-0 bg-[#F5F5F5] text-sm text-[#171717]" /></label>
                </div>
            </div>
            <div>
                <div class="mb-2 text-sm text-[#777777]">Результат контроля</div>
                <x-mobile.segmented-tabs :options="['all'=>'Все', 'green'=>'GREEN', 'yellow'=>'YELLOW']" :selected="$zone" model="zone" label="Результат контроля" />
                @if($zone !== 'all')<p class="mt-2 text-xs text-[#777777]">Только контроли качества с выбранным результатом.</p>@endif
            </div>
            @if($manager && filled($filters['employeeId'] ?? null))
                <div class="flex items-center justify-between gap-3 rounded-xl bg-[#F5F5F5] p-3 text-sm">
                    <span class="min-w-0 break-words">Сотрудник: {{ $selectedEmployee?->name ?? '#'.$filters['employeeId'] }}</span>
                    <button type="button" wire:click="$set('employeeId','')" class="shrink-0 text-[#777777]" aria-label="Снять фильтр сотрудника"><x-heroicon-o-x-mark class="size-5" /></button>
                </div>
            @endif
            @foreach(['apartment' => 'Квартира', 'author' => 'Кто проверил / заполнил'] + ($manager ? ['employee' => 'Кого проверили'] : []) as $field => $label)
                <label class="block text-sm text-[#777777]">{{ $label }}
                    <input type="search" wire:model.live.debounce.250ms="{{ $field }}" maxlength="160" placeholder="Все" class="mt-2 h-11 w-full rounded-xl border-0 bg-[#F5F5F5] px-3 text-sm text-[#171717]" />
                </label>
            @endforeach
        </div>
        <x-slot:footer>
            <button type="button" data-sheet-close onclick="this.closest('dialog').close()" class="tris-mobile-press min-h-12 w-full rounded-2xl bg-[#2A1F1A] text-[15px] font-semibold text-white">Показать результаты</button>
        </x-slot:footer>
    </x-mobile.bottom-sheet>
</div>

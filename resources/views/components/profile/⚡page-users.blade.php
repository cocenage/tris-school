<?php

use App\Services\AcademySearch;
use App\Services\StaffDirectory;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $tab = 'all';

    #[Url(except: [])]
    public array $categories = [];

    public function boot(): void
    {
        app(StaffDirectory::class)->query(auth()->user());
    }

    #[Computed]
    public function employees()
    {
        return app(StaffDirectory::class)->query(auth()->user())->orderBy('name')->orderBy('id')->get();
    }

    public function categoryLabels(): array
    {
        return $this->employees->map(fn ($employee) => StaffDirectory::city($employee))
            ->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->mapWithKeys(fn ($city) => ['city:'.$city => $city])->all();
    }

    public function toggleCategory(string $category): void
    {
        $options = $this->categoryLabels();
        if (! array_key_exists($category, $options)) {
            return;
        }
        $selected = array_values(array_intersect(array_keys($options), $this->categories));
        $this->categories = in_array($category, $selected, true)
            ? array_values(array_diff($selected, [$category]))
            : [...$selected, $category];
        if (count($this->categories) === count($options)) {
            $this->categories = [];
        }
    }

    public function resetCategories(): void
    {
        $this->reset('categories');
    }

    public function resetListFilters(): void
    {
        $this->reset('search', 'tab', 'categories');
    }

    public function tabs(): array
    {
        $roles = ['all' => 'Все', 'cleaner' => 'Клинеры', 'supervisor' => 'Супервайзеры'];
        if (auth()->user()->isAdmin()) {
            $roles['admin'] = 'Админы';
        }

        return $roles;
    }

    #[Computed]
    public function visible()
    {
        $tab = array_key_exists($this->tab, $this->tabs()) ? $this->tab : 'all';
        $categories = array_values(array_intersect(array_keys($this->categoryLabels()), $this->categories));
        $words = preg_split('/\s+/u', AcademySearch::normalize(mb_substr($this->search, 0, 200)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $this->employees->filter(function ($employee) use ($tab, $categories, $words) {
            if ($tab !== 'all' && $employee->role !== $tab) {
                return false;
            }
            if ($categories && ! in_array('city:'.StaffDirectory::city($employee), $categories, true)) {
                return false;
            }
            $haystack = AcademySearch::normalize($employee->name.' '.StaffDirectory::roleLabel($employee->role).' '.StaffDirectory::city($employee));
            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    return false;
                }
            }

            return true;
        })->values();
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $employees = $this->employees;
    $visible = $this->visible;
    $cities = $this->categoryLabels();
    $selectedCities = array_values(array_intersect(array_keys($cities), $categories));
    $statuses = app(StaffDirectory::class)->todayStatuses($visible);
    $total = $visible->count();
    $totalLabel = $total.' '.match(true) {
        $total % 10 === 1 && $total % 100 !== 11 => 'сотрудник',
        in_array($total % 10, [2,3,4]) && !in_array($total % 100, [12,13,14]) => 'сотрудника',
        default => 'сотрудников',
    };
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <x-mobile.page-header title="Пользователи" :subtitle="$totalLabel" class="mb-5" />
    <div class="flex items-center gap-2.5">
        <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск пользователей" />
        <x-mobile.filter-button data-sheet-open="tris-sheet-userFilters" onclick="document.getElementById('tris-sheet-userFilters').showModal(); this.setAttribute('aria-expanded', 'true')" aria-expanded="false" aria-controls="tris-sheet-userFilters" aria-haspopup="dialog" :count="count($selectedCities)" label="Фильтры пользователей" />
    </div>
    <x-mobile.segmented-tabs :options="$this->tabs()" :selected="$tab" model="tab" label="Роль сотрудника" class="mt-[15px] mb-[26px]" />

    <x-mobile.applied-filters :options="$cities" :selected="$selectedCities" reset-action="resetCategories" class="-mt-3 mb-4" />

    <div wire:key="users-tab-{{ $tab }}" class="tris-mobile-tab-panel space-y-[12px]" aria-live="polite">
        @forelse($visible as $employee)
            @php($city = StaffDirectory::city($employee))
            <a wire:key="user-{{ $employee->id }}" href="{{ $employee->id === (int) auth()->id() ? route('page-profile') : route('page-users.show', $employee) }}" wire:navigate
                class="tris-mobile-card-press flex min-h-[80px] items-center gap-4 rounded-[24px] bg-white px-4 py-4 text-left text-[#171717]">
                <x-mobile.user-avatar :employee="$employee" :status="$statuses->get($employee->id, 'unknown')" />
                <span class="min-w-0 flex-1">
                    <span class="block break-words text-[16px] font-semibold leading-[22px]">{{ $employee->name ?: 'Сотрудник' }}</span>
                    <span class="mt-1 block break-words text-[14px] font-normal leading-5 text-[#777777]">{{ StaffDirectory::roleLabel($employee->role) }}@if($city !== '') · {{ $city }}@endif</span>
                </span>
                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" aria-hidden="true" />
            </a>
        @empty
            <x-mobile.empty-state :title="$employees->isEmpty() ? 'Пока нет сотрудников' : 'Ничего не найдено'" :description="$employees->isEmpty() ? 'Здесь появятся активные сотрудники.' : 'Попробуйте другой запрос или измените фильтры.'">
                @if($employees->isNotEmpty())
                    <button type="button" wire:click="resetListFilters" class="tris-mobile-press rounded-full bg-white px-4 py-2.5 text-[13px] font-semibold text-[#2A1F1A]">Сбросить фильтры</button>
                @endif
            </x-mobile.empty-state>
        @endforelse
    </div>

    <x-mobile.bottom-sheet title="Город" ref="userFilters" wire:ignore.self>
        @if($cities)
            <x-mobile.category-filter :options="$cities" :selected="$selectedCities" class="pb-[max(12px,env(safe-area-inset-bottom))]" />
        @else
            <p class="pb-4 text-sm text-[#777777]">В профилях пока не указаны города.</p>
        @endif
    </x-mobile.bottom-sheet>
</div>

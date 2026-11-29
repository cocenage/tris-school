<?php

use App\Models\Apartment;
use App\Services\Apartments\ApartmentAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $tab = 'all';

    #[Url(except: 'all')]
    public string $publication = 'all';

    #[Url(except: [])]
    public array $categories = [];

    protected function visibleQuery(): Builder
    {
        $user = auth()->user();

        return app(ApartmentAccessService::class)->visibleQuery($user)
            ->when(! $user?->isAdmin(), fn (Builder $query) => $query->where('information_status', 'published'));
    }

    public function tabs(): array
    {
        return ['all' => 'Все'] + Apartment::districtOptions();
    }

    public function publicationOptions(): array
    {
        return ['all' => 'Все', 'published' => 'Опубликованные', 'draft' => 'Черновики', 'archived' => 'Архив'];
    }

    public function categoryLabels(): array
    {
        return ['with_sections' => 'С инструкциями', 'without_sections' => 'Без инструкций'];
    }

    public function selectedCategories(): array
    {
        return array_values(array_unique(array_intersect(array_keys($this->categoryLabels()), $this->categories)));
    }

    public function toggleCategory(string $category): void
    {
        if (! array_key_exists($category, $this->categoryLabels())) {
            return;
        }
        $selected = $this->selectedCategories();
        $this->categories = in_array($category, $selected, true)
            ? array_values(array_diff($selected, [$category]))
            : [...$selected, $category];
        if (count($this->categories) === count($this->categoryLabels())) {
            $this->categories = [];
        }
        $this->resetPage();
    }

    public function resetCategories(): void
    {
        $this->reset('categories');
        $this->resetPage();
    }

    public function resetListFilters(): void
    {
        $this->reset('search', 'tab', 'categories', 'publication');
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedTab(): void
    {
        $this->resetPage();
    }

    public function updatedPublication(): void
    {
        $this->resetPage();
    }

    public function updatedCategories(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function total(): int
    {
        return $this->visibleQuery()->count();
    }

    #[Computed]
    public function apartments()
    {
        $query = $this->visibleQuery();
        $tab = array_key_exists($this->tab, $this->tabs()) ? $this->tab : 'all';
        if ($tab !== 'all') {
            $query->where('district', $tab);
        }
        if (auth()->user()?->isAdmin() && $this->publication !== 'all' && array_key_exists($this->publication, $this->publicationOptions())) {
            $query->where('information_status', $this->publication);
        }

        $selected = $this->selectedCategories();
        $visibleSections = function (Builder $sections): void {
            if (! auth()->user()?->isAdmin()) {
                $sections->where('is_visible', true);
            }
        };

        if ($selected === ['with_sections']) {
            $query->whereHas('informationSections', $visibleSections);
        } elseif ($selected === ['without_sections']) {
            $query->whereDoesntHave('informationSections', $visibleSections);
        }

        $words = preg_split('/\s+/u', mb_strtolower(trim(mb_substr($this->search, 0, 200))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $word) {
            // Use an explicit portable escape character for literal % and _.
            $pattern = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $nested) use ($pattern): void {
                $nested->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(address, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(code, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(district, '')) LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        return $query->orderBy('name')->orderBy('id')->paginate(12);
    }

    public function imageUrl(?string $path): ?string
    {
        return filled($path) ? Storage::disk('public')->url($path) : null;
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $apartments = $this->apartments;
    $total = $this->total;
    $selected = $this->selectedCategories();
    $tabs = $this->tabs();
    $totalLabel = $total.' '.match(true) {
        $total % 10 === 1 && $total % 100 !== 11 => 'квартира',
        in_array($total % 10, [2,3,4]) && !in_array($total % 100, [12,13,14]) => 'квартиры',
        default => 'квартир',
    };
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <x-mobile.page-header title="Квартиры" :subtitle="$totalLabel" class="mb-5" />
    <div class="flex items-center gap-2.5">
        <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск квартир" />
        <x-mobile.filter-button data-sheet-open="tris-sheet-apartmentFilters" onclick="document.getElementById('tris-sheet-apartmentFilters').showModal(); this.setAttribute('aria-expanded', 'true')" aria-expanded="false" aria-controls="tris-sheet-apartmentFilters" aria-haspopup="dialog" :count="count($selected) + (auth()->user()?->isAdmin() && $publication !== 'all' ? 1 : 0)" label="Фильтры квартир" />
    </div>

    @if(count($tabs) > 1)
        <x-mobile.segmented-tabs :options="$tabs" :selected="array_key_exists($tab, $tabs) ? $tab : 'all'" model="tab" label="Район квартиры" class="mt-[15px] mb-[26px]" />
    @endif

    <div wire:key="apartments-tab-{{ $tab }}" @class(['tris-mobile-tab-panel space-y-[12px]', 'mt-[26px]' => count($tabs) === 1]) aria-live="polite">
        @forelse($apartments as $apartment)
            <a wire:key="apartment-{{ $apartment->id }}" href="{{ route('page-apartments.show', $apartment) }}" wire:navigate
                class="tris-mobile-card-press flex min-h-[80px] items-center gap-4 rounded-[24px] bg-white px-4 py-4 text-left text-[#171717]">
                <span class="relative grid size-12 shrink-0 place-items-center overflow-hidden rounded-[14px] bg-[#E4E4E4] text-[#858585]">
                    <x-heroicon-o-home-modern class="size-6" aria-hidden="true" />
                    @if($this->imageUrl($apartment->image))
                        <img src="{{ $this->imageUrl($apartment->image) }}" alt="" loading="lazy" decoding="async" class="absolute inset-0 size-full object-cover" onerror="this.hidden=true">
                    @endif
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block break-words text-[16px] font-semibold leading-[22px]">{{ $apartment->name }}</span>
                    <span class="mt-1 block break-words text-[14px] font-normal leading-5 text-[#777777]">{{ $apartment->address ?: 'Адрес пока не указан' }}</span>
                    <span class="mt-1 block text-[12px] font-medium text-[#777777]">{{ $apartment->district_label ?? 'Район не указан' }}</span>
                    @if(auth()->user()?->isAdmin() && $apartment->information_status !== 'published')
                        <span class="mt-1 block text-[12px] text-[#777777]">{{ $apartment->information_status === 'archived' ? 'Архив' : 'Черновик' }}</span>
                    @endif
                </span>
                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" aria-hidden="true" />
            </a>
        @empty
            <x-mobile.empty-state :title="$total === 0 ? 'Пока нет доступных квартир' : 'Ничего не найдено'" :description="$total === 0 ? 'Обратитесь к руководителю, если вам нужен доступ к квартире.' : 'Попробуйте другой запрос или измените фильтры.'">
                @if($total > 0)
                    <button type="button" wire:click="resetListFilters" class="tris-mobile-press rounded-full bg-white px-4 py-2.5 text-[13px] font-semibold text-[#2A1F1A]">Сбросить фильтры</button>
                @endif
            </x-mobile.empty-state>
        @endforelse
    </div>

    @if($apartments->hasPages())
        <div class="mt-5">{{ $apartments->links() }}</div>
    @endif

    <x-mobile.bottom-sheet title="Фильтры" ref="apartmentFilters" wire:ignore.self>
        @if(auth()->user()?->isAdmin())
            <div class="mb-4">
                <p class="mb-2 text-[13px] font-medium text-[#777777]">Статус публикации</p>
                <x-mobile.segmented-tabs :options="$this->publicationOptions()" :selected="$publication" model="publication" label="Статус публикации" />
            </div>
        @endif
        <p class="mb-2 text-[13px] font-medium text-[#777777]">Инструкции</p>
        <x-mobile.category-filter :options="$this->categoryLabels()" :selected="$selected" class="pb-[max(12px,env(safe-area-inset-bottom))]" />
    </x-mobile.bottom-sheet>
</div>

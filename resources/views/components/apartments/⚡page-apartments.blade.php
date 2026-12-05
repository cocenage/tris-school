<?php

use App\Models\Apartment;
use App\Services\Apartments\ApartmentAccessService;
use App\Services\Apartments\ApartmentAccessRequests;
use App\Models\ApartmentAccessRequest;
use Livewire\Attributes\Locked;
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

    #[Url(except: true)]
    public bool $onlyAccessible = true;

    #[Locked]
    public ?int $requestApartmentId = null;
    public string $reasonType = 'cleaning';
    public string $reason = '';

    public function prepareRequest(int $id): void
    {
        $service = app(ApartmentAccessRequests::class);
        abort_unless($service->canRequest(auth()->user()), 403);
        $apartment = $service->catalog(auth()->user())->findOrFail($id);
        abort_if(app(ApartmentAccessService::class)->canView(auth()->user(), $apartment), 409);
        $this->requestApartmentId = $id;
        $this->reset('reasonType', 'reason');
        $this->resetValidation();
        $this->dispatch('apartment-request-open');
    }

    public function submitAccessRequest(): void
    {
        $this->validate(['reasonType' => 'required|in:cleaning,replacement,other', 'reason' => 'required_if:reasonType,other|nullable|string|max:600']);
        abort_unless($this->requestApartmentId !== null, 422);
        $reason = match ($this->reasonType) {
            'cleaning' => 'Назначена уборка',
            'replacement' => 'Подменяю сотрудника',
            default => $this->reason,
        };
        app(ApartmentAccessRequests::class)->submit(auth()->user(), $this->requestApartmentId, $reason);
        $this->reset('requestApartmentId', 'reasonType', 'reason');
        $this->dispatch('apartment-request-close');
        $this->dispatch('toast', type: 'success', title: 'Запрос отправлен', message: 'Решение появится в заявках.', duration: 3500);
    }

    public function toggleAccessCatalog(): void
    {
        abort_unless($this->canRequestAccess(), 403);
        $this->onlyAccessible = ! $this->onlyAccessible;
        $this->reset('categories');
        $this->resetPage();
    }

    public function updatedOnlyAccessible(): void
    {
        $this->resetPage();
    }

    public function accessibleIds()
    {
        return app(ApartmentAccessService::class)->visibleQuery(auth()->user())->select('apartments.id');
    }

    public function canRequestAccess(): bool
    {
        return ApartmentAccessRequests::available() && app(ApartmentAccessRequests::class)->canRequest(auth()->user());
    }

    protected function visibleQuery(): Builder
    {
        $user = auth()->user();

        return app(ApartmentAccessRequests::class)->catalog($user);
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

    public function resetSheetFilters(): void
    {
        $this->reset('categories', 'publication');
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
        if ($this->canRequestAccess()) {
            if ($this->onlyAccessible) {
                $query->whereIn('apartments.id', $this->accessibleIds());
            } else {
                $query->whereNotIn('apartments.id', $this->accessibleIds());
            }
        }
        $tab = array_key_exists($this->tab, $this->tabs()) ? $this->tab : 'all';
        if ($tab !== 'all') {
            $query->where('district', $tab);
        }
        if (auth()->user()?->isAdmin() && $this->publication !== 'all' && array_key_exists($this->publication, $this->publicationOptions())) {
            $query->where('information_status', $this->publication);
        }

        $selected = $this->canRequestAccess() && ! $this->onlyAccessible ? [] : $this->selectedCategories();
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
                    ->orWhereRaw("LOWER(COALESCE(district, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhere(fn (Builder $allowed) => $allowed->whereIn('apartments.id', $this->accessibleIds())
                        ->where(fn (Builder $fields) => $fields->whereRaw("LOWER(COALESCE(address, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(code, '')) LIKE ? ESCAPE '!'", [$pattern])));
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
    $canRequest = $this->canRequestAccess();
    $accessible = $this->accessibleIds()->whereIn('apartments.id', $apartments->getCollection()->modelKeys())->pluck('apartments.id')->all();
    $pending = $canRequest ? ApartmentAccessRequest::query()->where('user_id', auth()->id())->where('status', 'pending')->whereIn('apartment_id', $apartments->getCollection()->modelKeys())->pluck('apartment_id')->all() : [];
    $requestApartment = $canRequest && $requestApartmentId ? app(ApartmentAccessRequests::class)->catalog(auth()->user())->find($requestApartmentId) : null;
    $total = $apartments->total();
    $selected = $canRequest && !$onlyAccessible ? [] : $this->selectedCategories();
    $tabs = $this->tabs();
    $applied = [];
    if (auth()->user()?->isAdmin() && $publication !== 'all' && array_key_exists($publication, $this->publicationOptions())) {
        $applied['publication'] = ['label' => $this->publicationOptions()[$publication], 'action' => "\$set('publication','all')"];
    }

    $totalLabel = $total.' '.match(true) {
        $total % 10 === 1 && $total % 100 !== 11 => 'квартира',
        in_array($total % 10, [2,3,4]) && !in_array($total % 100, [12,13,14]) => 'квартиры',
        default => 'квартир',
    };
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <x-mobile.page-header :title="$canRequest && !$onlyAccessible ? 'Запрос доступа' : 'Квартиры'" :subtitle="$totalLabel" class="mb-5" />
    @if($canRequest && !$onlyAccessible)
        <p class="mb-4 text-[14px] leading-5 text-[#777777]">Найдите квартиру и укажите причину. Информация об объекте откроется после одобрения.</p>
    @endif
    <div class="flex items-center gap-2.5">
        <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск квартир" />
        <x-mobile.filter-button data-sheet-open="tris-sheet-apartmentFilters" onclick="document.getElementById('tris-sheet-apartmentFilters').showModal(); this.setAttribute('aria-expanded', 'true')" aria-expanded="false" aria-controls="tris-sheet-apartmentFilters" aria-haspopup="dialog" :count="count($selected) + (auth()->user()?->isAdmin() && $publication !== 'all' ? 1 : 0)" label="Фильтры квартир" />
    </div>

    @if(count($tabs) > 1)
        <x-mobile.segmented-tabs :options="$tabs" :selected="array_key_exists($tab, $tabs) ? $tab : 'all'" model="tab" label="Район квартиры" :scrollable="true" class="mt-[15px] mb-[26px]" />
    @endif

    <x-mobile.applied-filters :items="$applied" :options="$this->categoryLabels()" :selected="$selected" reset-action="resetSheetFilters" :class="count($tabs) > 1 ? '-mt-3 mb-4' : 'mt-4'" />

    <div wire:key="apartments-tab-{{ $tab }}" @class(['tris-mobile-tab-panel space-y-[12px]', 'mt-[26px]' => count($tabs) === 1]) aria-live="polite">
        @forelse($apartments as $apartment)
            @php
                $allowed = in_array($apartment->id, $accessible);
                $waiting = in_array($apartment->id, $pending);
            @endphp
            <div wire:key="apartment-{{ $apartment->id }}">
                @if($allowed)
                    <a href="{{ route('page-apartments.show', $apartment) }}" wire:navigate class="tris-mobile-card-press flex min-h-[80px] items-center gap-4 rounded-[24px] bg-white px-4 py-4 text-left text-[#171717]">
                @else
                    <button type="button" @disabled($waiting) wire:click="prepareRequest({{ $apartment->id }})" class="tris-mobile-card-press flex w-full min-h-[80px] items-center gap-4 rounded-[24px] bg-white px-4 py-4 text-left text-[#171717]">
                @endif
                    <span class="relative grid size-12 shrink-0 place-items-center overflow-hidden rounded-[14px] bg-[#E4E4E4] text-[#858585]">
                        <x-heroicon-o-home-modern class="size-6" aria-hidden="true" />
                        @if($allowed && $this->imageUrl($apartment->image))
                            <img src="{{ $this->imageUrl($apartment->image) }}" alt="" loading="lazy" decoding="async" class="absolute inset-0 size-full object-cover" onerror="this.hidden=true">
                        @endif
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block break-words text-[16px] font-semibold leading-[22px]">{{ $apartment->name }}</span>
                        @if($allowed)
                            <span class="mt-1 block break-words text-[14px] leading-5 text-[#777777]">{{ $apartment->address ?: 'Адрес пока не указан' }}</span>
                        @endif
                        <span class="mt-1 block text-[12px] font-medium text-[#777777]">{{ $apartment->district_label ?? 'Район не указан' }}</span>
                        @if($waiting && !$allowed)
                            <span class="mt-1 block text-[12px] font-medium text-[#926B20]">На рассмотрении</span>
                        @elseif(!$allowed)
                            <span class="mt-1 block text-[12px] text-[#777777]">Запросить доступ</span>
                        @elseif(auth()->user()?->isAdmin() && $apartment->information_status !== 'published')
                            <span class="mt-1 block text-[12px] text-[#777777]">{{ $apartment->information_status === 'archived' ? 'Архив' : 'Черновик' }}</span>
                        @endif
                    </span>
                    @if($allowed)
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
                    @elseif($waiting)
                        <x-heroicon-o-clock class="size-5 shrink-0 text-[#926B20]" />
                    @else
                        <x-heroicon-o-lock-closed class="size-5 shrink-0 text-[#999999]" />
                    @endif
                @if($allowed)</a>@else</button>@endif
            </div>
        @empty
            <x-mobile.empty-state title="Ничего не найдено" :description="$canRequest && $onlyAccessible ? 'Если вам нужна другая квартира, нажмите «Запросить доступ».' : 'Попробуйте другой запрос или измените фильтры.'">
                @if($search !== '' || $tab !== 'all' || $selected || $publication !== 'all')
                    <button type="button" wire:click="resetListFilters" class="tris-mobile-press rounded-full bg-white px-4 py-2.5 text-[13px] font-semibold text-[#2A1F1A]">Сбросить фильтры</button>
                @endif
            </x-mobile.empty-state>
        @endforelse
    </div>

    @if($canRequest)
        <x-mobile.page-action-bar class="tris-request-actions">
            <button type="button" wire:click="toggleAccessCatalog" class="tris-action-primary">{{ $onlyAccessible ? 'Запросить доступ' : 'Мои квартиры' }}</button>
        </x-mobile.page-action-bar>
    @endif

    @if($apartments->hasPages())
        <div class="mt-5"><x-mobile.pagination :paginator="$apartments" /></div>
    @endif

    <x-mobile.bottom-sheet title="Фильтры" ref="apartmentFilters" wire:ignore.self>
        @if(auth()->user()?->isAdmin())
            <div class="mb-4">
                <p class="mb-2 text-[13px] font-medium text-[#777777]">Статус публикации</p>
                <x-mobile.segmented-tabs :options="$this->publicationOptions()" :selected="$publication" model="publication" label="Статус публикации" />
            </div>
        @endif
        @if(!$canRequest || $onlyAccessible)
            <p class="mb-2 text-[13px] font-medium text-[#777777]">Инструкции</p>
            <x-mobile.category-filter :options="$this->categoryLabels()" :selected="$selected" class="pb-[max(12px,env(safe-area-inset-bottom))]" />
        @else
            <p class="text-[14px] text-[#777777]">Выберите район в списке квартир.</p>
        @endif
    </x-mobile.bottom-sheet>
    @if($canRequest)
        <x-mobile.bottom-sheet title="Запросить доступ" ref="apartmentAccess" compact-typography wire:ignore.self
            x-data x-on:apartment-request-open.window="$nextTick(() => { if (!$el.open) $el.showModal() })"
            x-on:apartment-request-close.window="if ($el.open) $el.close()">
            @if($requestApartment)
                <form id="apartment-access-form" wire:submit="submitAccessRequest" class="space-y-4 pb-2">
                    <div class="flex min-h-[72px] items-center gap-3 rounded-[18px] bg-[#F5F5F5] p-3">
                        <span class="grid size-12 shrink-0 place-items-center rounded-[16px] bg-[#E4E4E4] text-[#777777]"><x-heroicon-o-home-modern class="size-6" /></span>
                        <div class="min-w-0 flex-1">
                            <p class="text-[12px] text-[#777777]">Квартира</p>
                            <p class="mt-1 break-words text-[16px] font-medium">{{ $requestApartment->name }}</p>
                        </div>
                    </div>
                    <p class="text-[14px] leading-5 text-[#777777]">После одобрения будут доступны инструкции по квартире.</p>
                    <section class="space-y-2" aria-label="Причина запроса">
                        <h3 class="px-1 text-[16px] font-semibold tracking-[-0.02em]">Причина запроса</h3>
                        <div class="grid gap-1" role="group" aria-label="Выберите причину">
                            @foreach(['cleaning' => 'Назначена уборка', 'replacement' => 'Подменяю сотрудника', 'other' => 'Другая причина'] as $value => $label)
                                <button type="button" wire:click="$set('reasonType', '{{ $value }}')" aria-pressed="{{ $reasonType === $value ? 'true' : 'false' }}"
                                    class="tris-mobile-press flex min-h-12 w-full items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] font-medium leading-[1.4] {{ $reasonType === $value ? 'bg-[#E4E4E4]' : 'bg-transparent' }}">
                                    <span class="flex-1">{{ $label }}</span>
                                    @if($reasonType === $value)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                </button>
                            @endforeach
                        </div>
                    </section>
                    @if($reasonType === 'other')
                        <textarea wire:model="reason" maxlength="600" rows="3" required aria-label="Причина запроса" class="block w-full resize-none rounded-[18px] border-0 bg-[#F5F5F5] px-3 py-3 text-[16px] leading-5 outline-none focus:ring-0" placeholder="Написать причину…"></textarea>
                    @endif
                    @error('reason')<p role="alert" class="text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                    @error('reasonType')<p role="alert" class="text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                    <button type="submit" class="tris-action-primary w-full !min-h-[50px]"
                        x-bind:disabled="$wire.reasonType === 'other' && !($wire.reason || '').trim()"
                        wire:loading.attr="disabled" wire:target="submitAccessRequest">
                        <span wire:loading.remove wire:target="submitAccessRequest">Запросить доступ</span>
                        <span wire:loading wire:target="submitAccessRequest">Отправляем…</span>
                    </button>
                </form>
            @endif
        </x-mobile.bottom-sheet>
    @endif
</div>

<?php

use App\Models\InventoryItem;
use App\Models\InventoryRequest;
use App\Models\InventoryRequestLine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithPagination;
use App\Support\CollectionPagination;
use App\Services\Forms\InventoryRequestTelegramService;

new class extends Component
{
    use WithPagination;

    #[\Livewire\Attributes\Locked]
    public array $catalog = [];
    #[\Livewire\Attributes\Locked]
    public array $selected = [];
    public string $search = '';
    public string $tab = 'all';
    public string $sort = 'default';

    public bool $successSheetOpen = false;
    public ?string $successMessage = null;

    public function mount(): void
    {
        $this->catalog = $this->buildCatalog();
        $this->restoreDraft();
        $target = request()->query('product');
        if (is_string($target) && ctype_digit($target) && collect($this->catalog)->contains(fn ($item) => (string) $item['id'] === $target)) {
            // Show the requested item without modifying the existing cart.
            $this->search = '';
            $this->tab = 'all';
            $index = collect($this->filteredCatalog)->search(fn ($item) => (string) $item['id'] === $target);
            if ($index !== false) {
                $this->setPage(intdiv($index, 12) + 1);
            }
        }
    }

    protected function toast(
        string $type,
        string $title,
        string $message = '',
        int $duration = 3500,
    ): void {
        $this->dispatch(
            'toast',
            type: $type,
            title: $title,
            message: $message,
            duration: $duration,
        );
    }

    protected function draftKey(): string
    {
        return 'inventory_request_draft_' . (Auth::id() ?: 'guest');
    }

    protected function persistDraft(): void
    {
        session()->put($this->draftKey(), [
            'version' => 2,
            'selected' => $this->selected,
            'search' => $this->search,
        ]);
    }

    protected function restoreDraft(): void
    {
        $draft = session()->get($this->draftKey());

        if (! is_array($draft)) {
            return;
        }

        $saved = is_array($draft['selected'] ?? null) ? $draft['selected'] : [];
        $this->search = (string) ($draft['search'] ?? '');
        $this->selected = [];

        foreach ($this->catalog as $product) {
            foreach ($product['variants'] as $variant) {
                $key = $variant['key'];
                $entry = $saved[$key] ?? null;
                // Old positional keys cannot be safely restored after a catalog reorder.
                $qty = min(999, max(0, (int) ($entry['requested_qty'] ?? 0)));
                if ($qty > 0) {
                    $this->selected[$key] = ['requested_qty' => $qty];
                }
            }
        }

        if (count($saved) !== count($this->selected)) {
            $this->toast('warning', 'Корзина обновилась', 'Проверьте позиции: некоторые прежние варианты больше не удалось определить.');
        }
        $this->persistDraft();
    }

    protected function clearDraft(): void
    {
        session()->forget($this->draftKey());
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->persistDraft();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'sort'], true)) {
            $this->resetPage();
        }
    }


    protected function buildSuccessMessage(): string
    {
        $now = now()->setTimezone(config('app.timezone'));

        $start = $now->copy()->setTime(10, 0);
        $end = $now->copy()->setTime(18, 0);

        if ($now->between($start, $end)) {
            return 'Ответ ожидайте сегодня с 10:00 до 18:00';
        }

        if ($now->greaterThan($end)) {
            return 'Мы получили её после окончания рабочего дня. Ответ ожидайте завтра с 10:00 до 18:00';
        }

        return 'Ответ ожидайте сегодня с 10:00 до 18:00';
    }

    protected function itemMain(InventoryItem $item): array
    {
        $main = $item->main;

        if (is_string($main)) {
            $decoded = json_decode($main, true);
            $main = is_array($decoded) ? $decoded : [];
        }

        return is_array($main) ? $main : [];
    }

    protected function buildCatalog(): array
    {
        return InventoryItem::query()
            ->where('active', true)
            ->latest('id')
            ->get()
            ->map(function (InventoryItem $item) {
                $main = $this->itemMain($item);

                $productName = trim((string) (
                    $main['name']
                    ?? $main['title']
                    ?? $main['product_name']
                    ?? 'Без названия'
                ));

                $variants = collect($main['variants'] ?? [])
                    ->filter(fn ($variant) => is_array($variant))
                    ->map(function (array $variant) use ($item, $productName) {
                        $type = filled($variant['type'] ?? null)
                            ? trim((string) $variant['type'])
                            : (filled($variant['type_name'] ?? null) ? trim((string) $variant['type_name']) : null);

                        $size = filled($variant['size'] ?? null)
                            ? trim((string) $variant['size'])
                            : (filled($variant['size_name'] ?? null) ? trim((string) $variant['size_name']) : null);

                        $attributes = array_filter([
                            'Тип' => $type,
                            'Материал' => trim((string) ($variant['material'] ?? '')),
                            'Размер' => $size,
                        ], fn ($value) => filled($value));

                        foreach ((array) ($variant['attributes'] ?? []) as $name => $value) {
                            if (is_string($name) && is_scalar($value) && filled(trim($name)) && filled(trim((string) $value))) {
                                $attributes[trim($name)] = trim((string) $value);
                            }
                        }

                        $parts = array_values($attributes);
                        $identity = $attributes;
                        ksort($identity, SORT_STRING);

                        return [
                            'key' => $item->id . '_v_' . hash('sha256', json_encode([$type, $size, $identity], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                            'inventory_item_id' => $item->id,
                            'item_name' => $productName,
                            'type_name' => $type,
                            'size_name' => $size,
                            'attributes' => $attributes,
                            'variant_label' => ! empty($parts) ? implode(' • ', $parts) : 'Стандартный вариант',
                        ];
                    })
                    ->unique('key')
                    ->values()
                    ->all();

                if (empty($variants)) {
                    $variants[] = [
                        'key' => $item->id . '_base',
                        'inventory_item_id' => $item->id,
                        'item_name' => $productName,
                        'type_name' => null,
                        'size_name' => null,
                        'attributes' => [],
                        'variant_label' => 'Стандартный вариант',
                    ];
                }

                return [
                    'id' => $item->id,
                    'name' => $productName,
                    'category' => trim((string) ($main['category'] ?? '')),
                    'photo' => filled($main['photo'] ?? null) ? \Illuminate\Support\Facades\Storage::disk('public')->url($main['photo']) : null,
                    'description' => (string) ($main['description'] ?? ''),
                    'unit' => (string) ($main['unit'] ?? 'шт.'),
                    'variants' => $variants,
                ];
            })
            ->values()
            ->all();
    }

    protected function cartVariantExists(string $key): bool
    {
        return collect($this->catalog)->pluck('variants')->flatten(1)->contains('key', $key);
    }

    public function addToCart(string $key, int $quantity): bool
    {
        if (! $this->cartVariantExists($key) || $quantity < 1 || $quantity > 999) {
            return false;
        }

        $this->setQuantity($key, (int) ($this->selected[$key]['requested_qty'] ?? 0) + $quantity);

        return true;
    }

    public function selectOne(string $key): void
    {
        $this->setQuantity($key, 1);
    }

    public function setQuantity(string $key, mixed $quantity): void
    {
        if (! $this->cartVariantExists($key) || ! is_numeric($quantity)) {
            return;
        }

        $qty = min(999, max(0, (int) $quantity));
        if ($qty === 0) {
            unset($this->selected[$key]);
        } else {
            $this->selected[$key] = ['requested_qty' => $qty];
        }

        $this->persistDraft();
    }

    public function increment(string $key): void
    {
        $this->setQuantity($key, (int) ($this->selected[$key]['requested_qty'] ?? 0) + 1);
    }

    public function decrement(string $key): void
    {
        $this->setQuantity($key, (int) ($this->selected[$key]['requested_qty'] ?? 0) - 1);
    }

    public function removeSelected(string $key): void
    {
        $this->setQuantity($key, 0);
    }

    protected function selectedLines(): array
    {
        $lines = [];

        foreach ($this->catalog as $product) {
            foreach (($product['variants'] ?? []) as $variant) {
                $key = $variant['key'];
                $requestedQty = (int) ($this->selected[$key]['requested_qty'] ?? 0);

                if ($requestedQty <= 0) {
                    continue;
                }

                $lines[] = [
                    'key' => $key,
                    'inventory_item_id' => (int) $variant['inventory_item_id'],
                    'item_name' => (string) $variant['item_name'],
                    'type_name' => $variant['type_name'],
                    'size_name' => $variant['size_name'],
                    'variant_label' => $variant['variant_label'],
                    'requested_qty' => $requestedQty,
                ];
            }
        }

        return $lines;
    }

    public function getCategoryTabsProperty(): array
    {
        $options = ['all' => 'Все'];
        $categories = collect($this->catalog)->pluck('category')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($categories as $category) {
            $options['category_'.sha1($category)] = $category;
        }

        return $options;
    }

    public function getFilteredCatalogProperty(): array
    {
        $search = mb_strtolower(trim($this->search));
        $products = collect($this->catalog)->filter(function (array $product) use ($search): bool {
            if (str_starts_with($this->tab, 'category_') && 'category_'.sha1($product['category']) !== $this->tab) {
                return false;
            }

            if ($search === '') {
                return true;
            }

            return str_contains(mb_strtolower($product['name'].' '.$product['category']), $search)
                || collect($product['variants'])->contains(fn ($variant) => str_contains(mb_strtolower($variant['variant_label']), $search));
        });

        $products = match ($this->sort) {
            'name' => $products->sortBy(fn ($product) => mb_strtolower($product['name']), SORT_NATURAL),
            'name_desc' => $products->sortByDesc(fn ($product) => mb_strtolower($product['name']), SORT_NATURAL),
            default => $products,
        };

        return $products->values()->all();
    }

    public function getSelectedSummaryProperty(): array
    {
        return $this->selectedLines();
    }

    public function getTotalSelectedQtyProperty(): int
    {
        return collect($this->selectedSummary)->sum('requested_qty');
    }

    public function getTotalSelectedLinesProperty(): int
    {
        return count($this->selectedSummary);
    }

    public function resetForm(): void
    {
        $this->selected = [];
        $this->search = '';
        $this->tab = 'all';
        $this->sort = 'default';
        $this->resetPage();

        $this->resetErrorBag();
        $this->resetValidation();

        $this->clearDraft();
    }

    public function closeSuccessSheet(): void
    {
        $this->successSheetOpen = false;
        $this->successMessage = null;
    }

   public function submit(): void
{
    $lines = $this->selectedLines();
    $this->catalog = $this->buildCatalog();
    $freshLines = $this->selectedLines();
    $before = collect($lines)->keyBy('key')->sortKeys()->all();
    $after = collect($freshLines)->keyBy('key')->sortKeys()->all();

    if ($before !== $after) {
        // Preserve valid variants and require review instead of resetting the whole cart.
        $this->selected = array_intersect_key($this->selected, $after);
        $this->persistDraft();
        $this->toast('warning', 'Каталог обновился', 'Проверьте оставшиеся позиции перед отправкой.');
        return;
    }

    $lines = $freshLines;

    if (empty($lines)) {
        $this->toast(
            'warning',
            'Ничего не выбрано',
            'Добавьте хотя бы одну позицию'
        );
        return;
    }

    try {
        $request = DB::transaction(function () use ($lines) {
            $request = InventoryRequest::create([
                'user_id' => Auth::id(),
                'status' => 'pending',
                'submitted_at' => now(),
            ]);

            foreach ($lines as $line) {
                InventoryRequestLine::create([
                    'inventory_request_id' => $request->id,
                    'inventory_item_id' => $line['inventory_item_id'],
                    'user_id' => Auth::id(),
                    'item_name' => $line['item_name'],
                    'type_name' => $line['type_name'],
                    'size_name' => $line['size_name'],
                    'variant_label' => $line['variant_label'],
                    'requested_qty' => (int) $line['requested_qty'],
                    'issued_qty' => 0,
                    'status' => 'pending',
                ]);
            }

            activity()
                ->causedBy(Auth::user())
                ->performedOn($request)
                ->event('inventory_request_created')
                ->withProperties([
                    'lines_count' => count($lines),
                    'total_qty' => collect($lines)->sum('requested_qty'),
                    'items' => collect($lines)
                        ->map(fn (array $line): array => [
                            'name' => $line['item_name'],
                            'variant' => $line['variant_label'],
                            'qty' => (int) $line['requested_qty'],
                        ])
                        ->values()
                        ->all(),
                ])
                ->log('Пользователь отправил заявку на инвентарь');

            return $request;
        });

        try {
            app(InventoryRequestTelegramService::class)
                ->sendNewRequest($request->fresh(['user', 'lines']));
        } catch (\Throwable $e) {
            Log::error('Inventory request telegram send error', [
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->selected = [];
        $this->search = '';
        $this->tab = 'all';
        $this->sort = 'default';

        $this->resetErrorBag();
        $this->resetValidation();
        $this->clearDraft();

        $this->successMessage = $this->buildSuccessMessage();
        $this->successSheetOpen = true;
    } catch (\Throwable $e) {
        Log::error('Inventory request submit error', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
            'user_id' => Auth::id(),
        ]);

        $this->addError('form', 'Произошла ошибка при отправке. Пожалуйста, попробуйте позже.');

        $this->toast(
            'error',
            'Не получилось отправить',
            'Попробуйте ещё раз через пару минут',
            5000
        );
    }
}
};

?>

@push('meta')
<title>Инвентарь • Tris Service Academy</title>
<meta name="description" content="">
<meta name="keywords" content="">
@endpush

<x-slot:header><div class="hidden"></div></x-slot:header>

<div class="tris-inventory min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]"
    data-back-url="{{ route('page-applications') }}"
    data-inventory-cart-count="{{ $this->totalSelectedLines }}"
    x-data="trisInventory">
    <section :hidden="screen === 'cart' && cartCount > 0" data-inventory-panel="catalog" class="mx-auto max-w-[640px]" :class="{ 'tris-inventory-catalog-expanded': catalogMuted }" :inert="busy">
        @php
            $catalogPage = CollectionPagination::make($this->filteredCatalog, $this->getPage(), 12);
        @endphp
        <div data-inventory-background :inert="openId !== null">
        <x-mobile.page-header title="Инвентарь" class="mb-5" />
        <div class="flex items-center gap-2.5" data-guide-target="inventory-search">
            <x-mobile.search-bar model="search" wire:model.live.debounce.250ms="search" placeholder="Поиск инвентаря" maxlength="200" />
            <x-mobile.filter-button data-sheet-open="tris-sheet-inventoryFilters"
                aria-expanded="false" aria-controls="tris-sheet-inventoryFilters" aria-haspopup="dialog"
                :count="$sort === 'default' ? 0 : 1" />
        </div>
        <x-mobile.segmented-tabs :options="$this->categoryTabs" :selected="$tab" model="tab" label="Категории инвентаря" :scrollable="true" class="mt-[15px] mb-5" />
        @php
            $sortLabels = ['name' => 'По названию А–Я', 'name_desc' => 'По названию Я–А'];
            $appliedSort = isset($sortLabels[$sort]) ? ['sort' => ['label' => $sortLabels[$sort], 'action' => "\$set('sort','default')"]] : [];
        @endphp
        <x-mobile.applied-filters :items="$appliedSort" class="-mt-2 mb-4" />
        </div>
        <div wire:key="inventory-grid-{{ $tab }}" class="grid grid-cols-2 gap-3" data-guide-target="inventory-catalog">
            @forelse($catalogPage as $product)
                <div wire:key="inventory-product-{{ $product['id'] }}" data-inventory-slot class="min-w-0"
                    :class="{ 'tris-inventory-slot-active': isOpen(@js((string) $product['id'])) }"
                    :style="isOpen(@js((string) $product['id'])) ? slotStyle : null" :inert="openId !== null && !isOpen(@js((string) $product['id']))">
                    <article data-inventory-card="{{ $product['id'] }}"
                        data-inventory-product="{{ json_encode($product, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}"
                        class="tris-inventory-card rounded-[24px] bg-white text-[#171717]"
                        :class="{ 'tris-inventory-card-open': isOpen(@js((string) $product['id'])), 'tris-inventory-card-moving': isOpen(@js((string) $product['id'])) && busy }"
                        :style="isOpen(@js((string) $product['id'])) ? cardStyle : null">
                        <button type="button" class="tris-inventory-card-trigger" @click="openProduct($el.closest('[data-inventory-card]'))"
                            :aria-expanded="isOpen(@js((string) $product['id']))" :tabindex="openId !== null ? -1 : 0">
                            <div class="tris-inventory-card-photo" data-inventory-photo :style="isOpen(@js((string) $product['id'])) ? artStyle : null">
                                @if($product['photo'])
                                    <img src="{{ $product['photo'] }}" alt="" class="h-full w-full object-contain" loading="lazy">
                                @else
                                    <x-heroicon-o-archive-box class="size-12 text-[#B7B7B7]" />
                                @endif
                            </div>
                            <div class="tris-inventory-card-title" data-inventory-title>{{ $product['name'] }}</div>
                        </button>
                        <template x-if="isOpen(@js((string) $product['id']))">
                <div data-inventory-details class="tris-inventory-product-details" :class="{ 'tris-inventory-details-hidden': !detailsVisible }" :inert="!detailsVisible">
                    <p x-show="product.description" class="whitespace-pre-line text-[14px] leading-5 text-[#777777]" x-text="product.description"></p>
                <div class="mt-5 space-y-4" x-show="groups.length > 0">
                    <template x-for="group in groups" :key="group.key">
                        <div>
                            <div class="mb-2 text-[13px] font-medium leading-5 text-[#777777]" x-text="group.key"></div>
                            <div class="flex flex-wrap gap-[5px]">
                                <template x-for="value in group.values" :key="value">
                                    <button type="button" @click="changeOption(group.key,value)"
                                        :aria-pressed="(currentVariant?.attributes?.[group.key] === value).toString()"
                                        :class="currentVariant?.attributes?.[group.key] === value ? 'bg-[#2A1F1A] text-white' : 'bg-[#EAEAEA] text-[#666666]'"
                                        class="tris-mobile-press inline-flex h-9 items-center rounded-full px-[14px] text-[14px] font-medium leading-none" x-text="value"></button>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
                <div class="mt-5 flex items-center justify-between gap-2 border-t border-[#EEEEEE] pt-4">
                    <div><div class="text-[15px] font-semibold">Количество</div><div class="text-[13px] text-[#777777]" x-text="product.unit"></div></div>
                    <div class="flex items-center gap-2 rounded-full bg-[#EAEAEA] p-1">
                        <button type="button" aria-label="Уменьшить" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-white" @click="quantity=Math.max(1,quantity-1)">−</button>
                        <span class="min-w-8 text-center text-[15px] tabular-nums" x-text="quantity"></span>
                        <button type="button" aria-label="Увеличить" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-white" @click="quantity=Math.min(999,quantity+1)">+</button>
                    </div>
                </div>
                </div>

                        </template>
                    </article>
                </div>
            @empty
                <div class="col-span-2">
                    <x-mobile.empty-state title="Ничего не найдено" description="Попробуйте изменить запрос или выбрать другую категорию." />
                </div>
            @endforelse
        </div>
        <div data-inventory-background :inert="openId !== null"><x-mobile.pagination :paginator="$catalogPage" class="mt-5" /></div>
    </section>

    <section x-cloak :hidden="screen !== 'cart' || cartCount === 0" hidden data-inventory-panel="cart" class="mx-auto max-w-[640px]" :inert="busy">
        @php
            $cartCount = $this->totalSelectedLines;
            $cartSubtitle = $cartCount.' '.match(true) {
                $cartCount % 10 === 1 && $cartCount % 100 !== 11 => 'позиция',
                in_array($cartCount % 10, [2,3,4], true) && !in_array($cartCount % 100, [12,13,14], true) => 'позиции',
                default => 'позиций',
            };
            $cartQty = $this->totalSelectedQty;
            $cartSubtitle .= ' · '.$cartQty.' '.match(true) {
                $cartQty % 10 === 1 && $cartQty % 100 !== 11 => 'единица',
                in_array($cartQty % 10, [2,3,4], true) && !in_array($cartQty % 100, [12,13,14], true) => 'единицы',
                default => 'единиц',
            };
        @endphp
        <div class="mb-5 flex flex-nowrap items-baseline justify-between gap-2">
            <h1 class="shrink-0 text-[32px] max-[360px]:text-[28px] font-semibold leading-[1.2] tracking-[-0.045em] text-[#2A1F1A]">Корзина</h1>
            <span class="whitespace-nowrap text-[14px] max-[360px]:text-[12px] font-medium text-[#777777]">{{ $cartSubtitle }}</span>
        </div>
        <div class="space-y-3">
            @forelse($this->selectedSummary as $line)
                @php($item = collect($catalog)->firstWhere('id', $line['inventory_item_id']))
                <article wire:key="inventory-cart-{{ $line['key'] }}" class="flex gap-3 rounded-[24px] bg-white p-4">
                    <div class="grid size-[76px] shrink-0 place-items-center overflow-hidden rounded-[18px] bg-[#F5F5F5]">
                        @if($item['photo'] ?? null)<img src="{{ $item['photo'] }}" alt="" class="size-full object-contain">@else<x-heroicon-o-archive-box class="size-8 text-[#B7B7B7]"/>@endif
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-start justify-between gap-2">
                            <div class="text-[15px] font-semibold">{{ $line['item_name'] }}</div>
                            <button type="button" aria-label="Удалить" wire:click="removeSelected('{{ $line['key'] }}')" class="tris-mobile-press text-[#777777]"><x-heroicon-o-x-mark class="size-5"/></button>
                        </div>
                        @if($line['variant_label'] !== 'Стандартный вариант')<p class="mt-1 text-[13px] text-[#777777]">{{ $line['variant_label'] }}</p>@endif
                        <div class="mt-3 flex items-center gap-1">
                            <button type="button" aria-label="Уменьшить" wire:click="decrement('{{ $line['key'] }}')" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-[#EAEAEA]">−</button>
                            <input type="number" min="1" max="999" aria-label="Количество" wire:key="inventory-qty-{{ $line['key'] }}-{{ $line['requested_qty'] }}" value="{{ $line['requested_qty'] }}" wire:change="setQuantity('{{ $line['key'] }}', $event.target.value)" class="w-12 rounded-full border-0 bg-[#F5F5F5] p-2 text-center text-sm tabular-nums">
                            <button type="button" aria-label="Увеличить" wire:click="increment('{{ $line['key'] }}')" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-[#EAEAEA]">+</button>
                            <span class="ml-1 text-xs text-[#777777]">{{ $item['unit'] ?? 'шт.' }}</span>
                        </div>
                    </div>
                </article>
            @empty
                {{-- When the last position is removed, the catalog is restored automatically. --}}
            @endforelse
        </div>

        @error('form')<p role="alert" class="mt-4 text-sm text-[#C53B32]">{{ $message }}</p>@enderror
    </section>

    <x-mobile.page-action-bar class="tris-inventory-actions">
        <button type="button" @click="back()" class="tris-action-back tris-inventory-back" :disabled="busy" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5"/></button>
        <button type="button" class="tris-action-primary tris-inventory-primary" data-guide-target="inventory-submit"
            @click="primaryAction()" :disabled="(actionMode !== 'product' && cartCount === 0) || (actionMode === 'product' && !currentVariant)"
            :aria-disabled="busy || (actionMode !== 'product' && cartCount === 0) || (actionMode === 'product' && !currentVariant) ? 'true' : null"
            :aria-busy="submitting ? 'true' : null"
            :aria-label="actionMode === 'catalog' ? 'Корзина, позиций: ' + cartCount : (actionMode === 'product' ? 'В корзину, количество: ' + quantity : actionText)">
            <span class="tris-inventory-primary-content"  aria-hidden="true">
                <span class="tris-inventory-primary-label">
                    <span x-text="actionText">Корзина</span>
                    <span x-show="actionCount > 0" x-text="actionCount" class="tris-inventory-action-count" style="display:none"></span>
                </span>
            </span>
        </button>
    </x-mobile.page-action-bar>




    <x-mobile.bottom-sheet title="Фильтры" ref="inventoryFilters" compact-typography wire:ignore.self>
        <div class="mb-2.5 text-[13px] font-medium leading-5 text-[#777777]">Сортировка</div>
        <x-mobile.segmented-tabs :options="['default' => 'По умолчанию', 'name' => 'А–Я', 'name_desc' => 'Я–А']"
            :selected="$sort" model="sort" label="Порядок товаров" :scrollable="false" />
        <x-slot:footer>
            <button type="button" data-sheet-close class="tris-mobile-press h-11 w-full rounded-full bg-[#2A1F1A] text-[14px] font-medium text-white">Готово</button>
        </x-slot:footer>
    </x-mobile.bottom-sheet>

    <x-mobile.request-success :message="$successMessage" />

    <x-ui.guide
        guide-key="inventory-request-guide-v2"
        mode="spotlight"
        :steps="[
            
            ['target' => 'inventory-catalog', 'title' => 'Выберите товар и количество', 'text' => 'Откройте карточку, выберите характеристики и количество, затем добавьте товар в корзину.'],
            ['target' => 'inventory-submit', 'title' => 'Отправка', 'text' => 'Откройте корзину, проверьте позиции и отправьте заявку.'],
        ]"
    />
</div>

<?php

use App\Models\InventoryItem;
use App\Models\InventoryRequest;
use App\Models\InventoryRequestLine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use App\Services\Forms\InventoryRequestTelegramService;

new class extends Component
{
    #[\Livewire\Attributes\Locked]
    public array $catalog = [];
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

        $this->selected = is_array($draft['selected'] ?? null) ? $draft['selected'] : [];
        $this->search = (string) ($draft['search'] ?? '');
    }

    protected function clearDraft(): void
    {
        session()->forget($this->draftKey());
    }

    public function updatedSearch(): void
    {
        $this->persistDraft();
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
                    ->map(function (array $variant, int $index) use ($item, $productName) {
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

                        return [
                            'key' => $item->id . '_' . $index,
                            'inventory_item_id' => $item->id,
                            'item_name' => $productName,
                            'type_name' => $type,
                            'size_name' => $size,
                            'attributes' => $attributes,
                            'variant_label' => ! empty($parts) ? implode(' • ', $parts) : 'Стандартный вариант',
                        ];
                    })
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

    public function addToCart(string $key, int $quantity): void
    {
        $valid = collect($this->catalog)->pluck('variants')->flatten(1)->contains('key', $key);
        if (! $valid || $quantity < 1 || $quantity > 999) {
            return;
        }

        $this->selected[$key]['requested_qty'] = min(999, (int) ($this->selected[$key]['requested_qty'] ?? 0) + $quantity);
        $this->persistDraft();
    }

    public function selectOne(string $key): void
    {
        $this->selected[$key]['requested_qty'] = 1;
        $this->persistDraft();
    }

    public function increment(string $key): void
    {
        $current = (int) ($this->selected[$key]['requested_qty'] ?? 0);
        $this->selected[$key]['requested_qty'] = min(999, $current + 1);
        $this->persistDraft();
    }

    public function decrement(string $key): void
    {
        $current = (int) ($this->selected[$key]['requested_qty'] ?? 0);
        $next = max($current - 1, 0);

        if ($next <= 0) {
            unset($this->selected[$key]);
            $this->persistDraft();
            return;
        }

        $this->selected[$key]['requested_qty'] = $next;
        $this->persistDraft();
    }

    public function removeSelected(string $key): void
    {
        unset($this->selected[$key]);
        $this->persistDraft();
    }

    public function updatedSelected($value, string $name): void
    {
        if (! str_ends_with($name, '.requested_qty')) {
            return;
        }

        $key = explode('.', $name)[0] ?? null;

        if (! $key) {
            return;
        }

        $qty = min(999, max(0, (int) $value));

        if ($qty <= 0) {
            unset($this->selected[$key]);
        } else {
            $this->selected[$key]['requested_qty'] = $qty;
        }

        $this->persistDraft();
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
        $options = ['all' => 'Все', 'cart' => 'В корзине'];
        $categories = collect($this->catalog)->pluck('category')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($categories as $category) {
            $options['category_'.sha1($category)] = $category;
        }
        if ($categories->isNotEmpty() && collect($this->catalog)->contains(fn ($product) => blank($product['category']))) {
            $options['uncategorized'] = 'Без категории';
        }

        return $options;
    }

    public function getFilteredCatalogProperty(): array
    {
        $search = mb_strtolower(trim($this->search));
        $products = collect($this->catalog)->filter(function (array $product) use ($search): bool {
            if ($this->tab === 'cart' && ! collect($product['variants'])->contains(fn ($variant) => (int) ($this->selected[$variant['key']]['requested_qty'] ?? 0) > 0)) {
                return false;
            }
            if ($this->tab === 'uncategorized' && filled($product['category'])) {
                return false;
            }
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
    if ($freshLines !== $lines) {
        $this->catalog = $this->buildCatalog();
        $this->resetForm();
        $this->toast('warning', 'Каталог обновился', 'Пожалуйста, выберите позиции заново.');
        return;
    }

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
    x-data="{
        screen: 'catalog', product: null, choice: null, quantity: 1, busy: false, scrollPosition: 0,
        get variants() { return this.product?.variants ?? [] },
        get groups() {
            const keys = [...new Set(this.variants.flatMap(v => Object.keys(v.attributes || {})))];
            return keys.map(key => ({key, values: [...new Set(this.variants.map(v => v.attributes?.[key]).filter(Boolean))]}));
        },
        get currentVariant() { return this.variants.find(v => v.key === this.choice) },
        changeOption(key, value) {
            const candidates = this.variants.filter(v => v.attributes?.[key] === value);
            if (!candidates.length) return;
            const previous = this.currentVariant?.attributes || {};
            const score = v => Object.keys(previous).filter(k => k !== key && previous[k] === v.attributes?.[k]).length;
            candidates.sort((a,b) => score(b) - score(a));
            this.choice = candidates[0].key;
        },
        async move(next, item = null) {
            if (this.busy || this.screen === next) return;
            this.busy = true;
            const previous = this.screen;
            const main = this.$el.closest('main');
            const id = item?.id ?? this.product?.id;
            const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
            const shared = !reduced && id && ((previous === 'catalog' && next === 'product') || (previous === 'product' && next === 'catalog'));
            const findCard = screen => {
                const panel = this.$el.querySelector('[data-inventory-panel=' + screen + ']');
                return [...(panel?.querySelectorAll('[data-inventory-card]') || [])].find(node => node.dataset.inventoryCard === String(id));
            };
            let flight = null, target = null, panel = null;
            const waitFrame = () => new Promise(resolve => requestAnimationFrame(resolve));
            const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
            if (previous === 'catalog') this.scrollPosition = main?.scrollTop || 0;
            try {
                const source = shared ? findCard(previous) : null;
                const sourceRect = source?.getBoundingClientRect();
                if (sourceRect?.width && sourceRect?.height) {
                    flight = source.cloneNode(true);
                    for (const element of [flight, ...flight.querySelectorAll('*')]) {
                        for (const attr of [...element.attributes]) {
                            if (/^(wire:|x-|x:|@|:|on)/i.test(attr.name) || ['id','data-inventory-card','data-inventory-product','tabindex'].includes(attr.name)) element.removeAttribute(attr.name);
                        }
                        if (element.tagName === 'IMG') element.loading = 'eager';
                    }
                    flight.classList.add('tris-inventory-flight');
                    flight.classList.toggle('tris-inventory-flight-expanded',previous === 'product');
                    flight.setAttribute('aria-hidden','true');
                    flight.inert = true;
                    Object.assign(flight.style,{left:sourceRect.left+'px',top:sourceRect.top+'px',width:sourceRect.width+'px',height:sourceRect.height+'px'});
                    document.body.appendChild(flight);
                }
                if (item) { this.product = item; this.choice = item.variants[0]?.key; this.quantity = 1; }
                this.screen = next;
                await this.$nextTick();
                await waitFrame();
                await waitFrame();
                if (main) main.scrollTop = next === 'catalog' ? this.scrollPosition : 0;
                panel = this.$el.querySelector('[data-inventory-panel=' + next + ']');
                target = shared ? findCard(next) : null;
                const rect = target?.getBoundingClientRect();
                const duration = next === 'catalog' ? 350 : 450;
                if (flight && rect?.width && rect?.height) {
                    target.style.visibility = 'hidden';
                    const detail = panel?.querySelector('[data-inventory-details]');
                    const others = next === 'catalog' ? [...panel.querySelectorAll('[data-inventory-card]')].filter(el=>el!==target) : detail ? [detail] : [];
                    for (const element of others) element.animate?.([{opacity:0,transform:'translateY(7px)'},{opacity:1,transform:'translateY(0)'}],{duration:300,delay:next==='product'?120:0,easing:'ease-out',fill:'backwards'});
                    flight.classList.toggle('tris-inventory-flight-expanded',next === 'product');
                    flight.style.transition = 'left '+duration+'ms cubic-bezier(.22,.75,.22,1),top '+duration+'ms cubic-bezier(.22,.75,.22,1),width '+duration+'ms cubic-bezier(.22,.75,.22,1),height '+duration+'ms cubic-bezier(.22,.75,.22,1)';
                    await waitFrame();
                    Object.assign(flight.style,{left:rect.left+'px',top:rect.top+'px',width:rect.width+'px',height:rect.height+'px'});
                    await pause(duration+35);
                } else if (!reduced && panel) {
                    const animation = panel.animate?.([{opacity:0,transform:'translateY(9px)'},{opacity:1,transform:'translateY(0)'}],{duration:280,easing:'ease-out'});
                    if (animation) await animation.finished.catch(()=>{});
                }
            } catch (error) {
                console.warn('TRIS inventory animation skipped', error);
                if (item) { this.product = item; this.choice = item.variants[0]?.key; this.quantity = 1; }
                this.screen = next;
                await this.$nextTick();
                if (main) main.scrollTop = next === 'catalog' ? this.scrollPosition : 0;
            } finally {
                if (target) target.style.visibility = '';
                flight?.remove();
                this.busy = false;
            }
        },
        async add() {
            if (!this.currentVariant || this.busy) return;
            this.busy = true;
            try { await this.$wire.addToCart(this.choice, this.quantity); }
            finally { this.busy = false; }
            await this.move('catalog');
        },
        back() { if (this.screen !== 'catalog') this.move('catalog'); else window.location.href = this.$el.dataset.backUrl; }
    }">
    <section x-show.immediate="screen === 'catalog'" data-inventory-panel="catalog" class="mx-auto max-w-[640px]">
        @php
            $total = count($catalog);
            $countLabel = $total.' '.match(true) {
                $total % 10 === 1 && $total % 100 !== 11 => 'товар',
                in_array($total % 10,[2,3,4]) && !in_array($total % 100,[12,13,14]) => 'товара',
                default => 'товаров',
            };
        @endphp
        <x-mobile.page-header title="Инвентарь" :subtitle="$countLabel" class="mb-5" />
        <div class="flex items-center gap-2.5" data-guide-target="inventory-search">
            <x-mobile.search-bar model="search" wire:model.live.debounce.250ms="search" placeholder="Поиск инвентаря" maxlength="200" />
            <x-mobile.filter-button data-sheet-open="tris-sheet-inventoryFilters"
                aria-expanded="false" aria-controls="tris-sheet-inventoryFilters" aria-haspopup="dialog"
                :count="$sort === 'default' ? 0 : 1" label="Сортировка" />
        </div>
        <x-mobile.segmented-tabs :options="$this->categoryTabs" :selected="$tab" model="tab" label="Категории инвентаря" class="mt-[15px] mb-[26px]" />
        <div class="grid grid-cols-2 gap-3" data-guide-target="inventory-catalog">
            @forelse($this->filteredCatalog as $product)
                <button type="button" wire:key="inventory-product-{{ $product['id'] }}" data-inventory-product="{{ json_encode($product, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}" @click="move('product', JSON.parse($event.currentTarget.dataset.inventoryProduct))"
                    data-inventory-card="{{ $product['id'] }}" class="tris-mobile-press tris-inventory-card relative min-w-0 overflow-hidden rounded-[24px] bg-white text-[#171717]">
                    <div class="tris-inventory-card-photo">
                        @if($product['photo'])
                            <img src="{{ $product['photo'] }}" alt="" class="h-full w-full object-contain" loading="lazy">
                        @else
                            <x-heroicon-o-archive-box class="size-12 text-[#B7B7B7]" />
                        @endif
                    </div>
                    <div class="tris-inventory-card-title">{{ $product['name'] }}</div>
                </button>
            @empty
                <div class="col-span-2">
                    <x-mobile.empty-state :title="$tab === 'cart' && blank($search) ? 'В корзине пока пусто' : 'Ничего не найдено'" :description="$tab === 'cart' && blank($search) ? 'Добавьте нужные товары из каталога.' : 'Попробуйте изменить запрос или выбрать другую категорию.'" />
                </div>
            @endforelse
        </div>
    </section>

    <section x-cloak x-show.immediate="screen === 'product'" data-inventory-panel="product" class="mx-auto max-w-[640px]">
        <template x-if="product">
            <div>
                <div :data-inventory-card="product.id" class="tris-inventory-card tris-inventory-card-expanded overflow-hidden rounded-[24px] bg-white text-[#171717]">
                    <div class="tris-inventory-card-photo">
                        <template x-if="product.photo"><img :src="product.photo" alt="" class="h-full w-full object-contain"></template>
                        <template x-if="!product.photo"><x-heroicon-o-archive-box class="size-20 text-[#B7B7B7]" /></template>
                    </div>
                    <h1 class="tris-inventory-card-title" x-text="product.name"></h1>
                </div>
                <div data-inventory-details>
                <p x-show="product.description" class="mt-2 whitespace-pre-line text-[15px] text-[#777777]" x-text="product.description"></p>
                <div class="mt-5 space-y-4 rounded-[24px] bg-white p-4" x-show="groups.length > 0">
                    <template x-for="group in groups" :key="group.key">
                        <div>
                            <div class="mb-2 text-[14px] text-[#777777]" x-text="group.key"></div>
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
                <div class="mt-3 flex items-center justify-between rounded-[24px] bg-white p-4">
                    <div><div class="text-[15px] font-semibold">Количество</div><div class="text-[13px] text-[#777777]" x-text="product.unit"></div></div>
                    <div class="flex items-center gap-2 rounded-full bg-[#EAEAEA] p-1">
                        <button type="button" aria-label="Уменьшить" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-white" @click="quantity=Math.max(1,quantity-1)">−</button>
                        <span class="min-w-8 text-center text-[15px] tabular-nums" x-text="quantity"></span>
                        <button type="button" aria-label="Увеличить" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-white" @click="quantity=Math.min(999,quantity+1)">+</button>
                    </div>
                </div>
                </div>
            </div>
        </template>
    </section>

    <section x-cloak x-show.immediate="screen === 'cart'" data-inventory-panel="cart" class="mx-auto max-w-[640px]">
        <x-mobile.page-header title="Корзина" :subtitle="$this->totalSelectedLines.' поз.'" class="mb-5"/>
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
                            <input type="number" min="1" max="999" aria-label="Количество" wire:model.change="selected.{{ $line['key'] }}.requested_qty" class="w-12 rounded-full border-0 bg-[#F5F5F5] p-2 text-center text-sm tabular-nums">
                            <button type="button" aria-label="Увеличить" wire:click="increment('{{ $line['key'] }}')" class="tris-mobile-press grid size-9 place-items-center rounded-full bg-[#EAEAEA]">+</button>
                            <span class="ml-1 text-xs text-[#777777]">{{ $item['unit'] ?? 'шт.' }}</span>
                        </div>
                    </div>
                </article>
            @empty
                <p class="rounded-[24px] bg-white p-6 text-center text-sm text-[#777777]">Корзина пока пуста</p>
            @endforelse
        </div>
        <button type="button" @click="move('catalog')" class="tris-mobile-press mt-4 flex items-center gap-2 text-[15px] font-medium"><x-heroicon-o-plus class="size-4"/> Добавить ещё</button>
        @error('form')<p role="alert" class="mt-4 text-sm text-[#C53B32]">{{ $message }}</p>@enderror
    </section>

    <x-mobile.page-action-bar class="tris-inventory-actions">
        <button type="button" @click="back()" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5"/></button>
        <button x-show.immediate="screen === 'catalog'" type="button" @click="move('cart')" class="tris-action-primary" data-guide-target="inventory-submit">
            <x-heroicon-o-shopping-bag class="size-5"/> Корзина · {{ $this->totalSelectedLines }}
        </button>
        <button x-cloak x-show.immediate="screen === 'product'" type="button" @click="add()" :disabled="busy || !currentVariant" class="tris-action-primary">
            В корзину <span x-text="'· ' + quantity"></span>
        </button>
        <button x-cloak x-show.immediate="screen === 'cart'" type="button" wire:click="submit" wire:loading.attr="disabled" wire:target="submit"
            @disabled(empty($this->selectedSummary)) class="tris-action-primary">
            <span wire:loading.remove wire:target="submit">Отправить заявку</span><span wire:loading wire:target="submit">Отправляем…</span>
        </button>
    </x-mobile.page-action-bar>

    <x-mobile.bottom-sheet title="Фильтры" ref="inventoryFilters" wire:ignore.self>
        <div class="mb-3 text-[14px] font-medium text-[#777777]">Сортировка</div>
        <x-mobile.segmented-tabs :options="['default' => 'По умолчанию', 'name' => 'По названию А–Я', 'name_desc' => 'По названию Я–А']"
            :selected="$sort" model="sort" label="Порядок товаров" />
        <x-slot:footer>
            <button type="button" data-sheet-close class="tris-mobile-press h-11 w-full rounded-full bg-[#2A1F1A] text-[14px] font-medium text-white">Готово</button>
        </x-slot:footer>
    </x-mobile.bottom-sheet>

    <style>
        .tris-inventory-card { display:flex; flex-direction:column; width:100%; padding:12px 14px 14px; text-align:center; box-sizing:border-box; }
        .tris-inventory-card-photo { display:grid; place-items:center; width:100%; aspect-ratio:1/1; min-height:0; overflow:hidden; }
        .tris-inventory-card-title { font-size:16px; font-weight:600; line-height:22px; overflow-wrap:anywhere; padding-top:8px; }
        .tris-inventory-card-expanded { padding:20px; }
        .tris-inventory-card-expanded .tris-inventory-card-photo { aspect-ratio:5/3; }
        .tris-inventory-card-expanded .tris-inventory-card-title { font-size:32px; line-height:1.2; letter-spacing:-.045em; }
        .tris-inventory-flight { position:fixed!important; z-index:1000; margin:0!important; pointer-events:none!important; transform:none!important; overflow:hidden; will-change:left,top,width,height; }
        .tris-inventory-flight .tris-inventory-card-photo { flex:1; aspect-ratio:auto; }
        .tris-inventory-flight .tris-inventory-card-title { transition:font-size 300ms ease,line-height 300ms ease; }
        .tris-inventory-flight:not(.tris-inventory-flight-expanded) .tris-inventory-card-title { font-size:16px; line-height:22px; }
        .tris-inventory-flight-expanded .tris-inventory-card-title { font-size:32px; line-height:1.2; letter-spacing:-.045em; }
        .tris-inventory-actions .tris-action-primary { white-space:nowrap; }
        body:not(:has(.tris-app-shell)) .tris-inventory-actions { position:sticky; bottom:0; margin-top:24px; background:#F5F5F5; padding:12px 0; }
        body:not(:has(.tris-app-shell)) .tris-inventory-actions .tris-page-actions-content { display:flex; gap:8px; }
        body:not(:has(.tris-app-shell)) .tris-inventory-actions :is(.tris-action-back,.tris-action-primary) { min-height:44px; border-radius:999px; padding:0 16px; display:inline-flex; align-items:center; justify-content:center; gap:5px; }
    </style>
    <div x-data="{ sheetOpen: @entangle('successSheetOpen').live }">
        <x-ui.bottom-sheet x-model="sheetOpen">
            <div class="p-5 text-center">
                <img
                    class="mt-[28px] h-[135px] w-full object-contain"
                    src="{{ asset('images/success.webp') }}"
                    alt="success"
                >

                <h1 class="mt-[28px] text-[22px] font-semibold tracking-[-0.02em] text-[#111111]">
                    Заявка на инвентарь успешно отправлена
                </h1>

                <p class="pt-[18px] text-[15px] leading-[1.5] text-black/55">
                    {{ $successMessage }}
                </p>

                <div class="flex gap-[10px] pt-[32px]">
                    <x-ui.button
                        variant="secondary"
                        href="{{ route('page-profile.applications') }}"
                    >
                        К заявкам
                    </x-ui.button>

                    <x-ui.button
                        variant="primary"
                        @click="sheetOpen = false"
                    >
                        Понятно
                    </x-ui.button>
                </div>
            </div>
        </x-ui.bottom-sheet>
    </div>

    <x-ui.guide
        guide-key="inventory-request-guide-v2"
        mode="spotlight"
        :steps="[
            
            ['target' => 'inventory-catalog', 'title' => 'Выберите товар и количество', 'text' => 'Откройте карточку, выберите характеристики и количество, затем добавьте товар в корзину.'],
            ['target' => 'inventory-submit', 'title' => 'Отправка', 'text' => 'Откройте корзину, проверьте позиции и отправьте заявку.'],
        ]"
    />
</div>

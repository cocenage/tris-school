<?php

use App\Models\Instruction;
use App\Models\InstructionCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public ?string $categorySlug = null;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'tab', except: '')]
    public string $tab = '';

    public function mount(?string $categorySlug = null): void
    {
        $this->categorySlug = $categorySlug;
        if ($categorySlug !== null) {
            abort_unless($this->category, 404);
        }
    }

    #[Computed]
    public function category(): ?InstructionCategory
    {
        if ($this->categorySlug === null) {
            return null;
        }

        return InstructionCategory::query()->whereNull('parent_id')
            ->where('is_active', true)->where('slug', $this->categorySlug)->firstOrFail();
    }

    #[Computed]
    public function articles()
    {
        $query = Instruction::query()->with('category')
            ->where('status', 'published')->where('is_public', true)
            ->where(fn (Builder $query) => $query->whereNull('instruction_category_id')
                ->orWhereHas('category', fn (Builder $category) => $category->where('is_active', true)
                    ->where(fn (Builder $category) => $category->whereNull('parent_id')
                        ->orWhereHas('parent', fn (Builder $parent) => $parent->where('is_active', true)))))
            ->orderByDesc('is_featured')->orderBy('sort_order')->orderByDesc('published_at');

        if ($this->category) {
            $ids = $this->category->children()->where('is_active', true)->pluck('id')->push($this->category->id);
            $query->whereIn('instruction_category_id', $ids);
        }

        return $query->get();
    }

    #[Computed]
    public function collections()
    {
        return InstructionCategory::query()->whereNull('parent_id')->where('is_active', true)
            ->with(['children' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->orderBy('sort_order')->orderBy('id')->get()->map(function ($category) {
                $ids = $category->children->pluck('id')->push($category->id);
                return ['category' => $category, 'articles' => $this->articles->whereIn('instruction_category_id', $ids)->values()];
            })->filter(fn ($group) => $group['articles']->isNotEmpty())->values();
    }

    #[Computed]
    public function subcategories()
    {
        return $this->category
            ? $this->category->children()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
                ->filter(fn ($child) => $this->articles->contains('instruction_category_id', $child->id))
            : collect();
    }

    #[Computed]
    public function results()
    {
        $articles = $this->articles;
        if ($this->category && $this->tab !== '') {
            $child = $this->subcategories->firstWhere('slug', $this->tab);
            if ($child) {
                $articles = $articles->where('instruction_category_id', $child->id);
            }
        }

        $needle = Str::lower(trim(Str::limit($this->search, 200, '')));
        if ($needle === '') {
            return $articles->values();
        }

        $normalize = fn ($value) => str_replace('ё', 'е', Str::lower(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $needle = $normalize($needle);
        if ($needle === '') {
            return $articles->values();
        }

        return $articles->map(function ($article) use ($normalize, $needle) {
            $score = 0;
            foreach ([[$article->title, 10], [$article->telegram_keywords, 8], [$article->short_description, 4], [$article->category?->title, 2]] as [$value, $weight]) {
                if (str_contains($normalize($value), $needle)) {
                    $score += $weight;
                }
            }
            foreach ($article->blocks ?? [] as $block) {
                $texts = collect($block['data'] ?? [])->flatten()->filter(fn ($value) => is_string($value));
                if ($texts->contains(fn ($value) => str_contains($normalize($value), $needle))) {
                    $score += 3;
                    break;
                }
            }
            return ['article' => $article, 'score' => $score];
        })->filter(fn ($row) => $row['score'] > 0)->sortByDesc('score')->pluck('article')->values();
    }
};
?>

<x-slot:header><span class="sr-only">База знаний</span></x-slot:header>

<section data-tris-knowledge class="min-h-full bg-[#F2F2F2] px-5 pt-7 pb-8 text-[#2A1F1A]">
    <div class="mx-auto max-w-[640px] space-y-4">
        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
            <h1 class="text-[32px] font-semibold leading-[38px] tracking-[-0.02em]">{{ $this->category?->title ?? 'База знаний' }}</h1>
            @if (!$this->category)
                <span class="text-[13px] text-[#858585]">{{ $this->collections->count() }} кат.</span>
            @elseif ($this->subcategories->isNotEmpty())
                <span class="text-[13px] text-[#858585]">{{ $this->subcategories->count() }} подкат.</span>
            @endif
        </div>

        <label class="flex min-h-12 items-center gap-3 rounded-full bg-white px-4">
            <x-heroicon-o-magnifying-glass class="size-5 shrink-0 text-[#858585]" />
            <input type="search" maxlength="200" wire:model.live.debounce.300ms="search" placeholder="Поиск инструкций"
                aria-label="Поиск инструкций" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[15px] outline-none placeholder:text-[#858585] focus:ring-0">
            @if ($search !== '')
                <button type="button" wire:click="$set('search', '')" aria-label="Очистить поиск"><x-heroicon-o-x-mark class="size-5 text-[#858585]" /></button>
            @endif
        </label>

        @if ($this->category && $this->subcategories->isNotEmpty())
            <div class="flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none]" aria-label="Подкатегории" data-no-page-swipe>
                <button type="button" wire:click="$set('tab', '')" @class(['shrink-0 rounded-full px-4 py-2 text-[13px] font-medium', 'bg-[#2A1F1A] text-white' => $tab === '', 'bg-[#E4E4E4] text-[#777777]' => $tab !== ''])>Все</button>
                @foreach ($this->subcategories as $child)
                    <button type="button" wire:key="tab-{{ $child->id }}" wire:click="$set('tab', @js($child->slug))" @class(['shrink-0 rounded-full px-4 py-2 text-[13px] font-medium', 'bg-[#2A1F1A] text-white' => $tab === $child->slug, 'bg-[#E4E4E4] text-[#777777]' => $tab !== $child->slug])>{{ $child->title }}</button>
                @endforeach
            </div>
        @endif

        @if (trim($search) !== '')
            <p class="text-[13px] text-[#858585]">Найдено: {{ $this->results->count() }}</p>
            <div class="space-y-3">
                @forelse ($this->results as $instruction)
                    <a wire:key="search-{{ $instruction->id }}" wire:navigate href="{{ route('page-home.instructions.single', $instruction->slug) }}" class="flex items-center gap-3 rounded-[22px] bg-white p-3 transition-transform active:scale-[.985]">
                        <div class="h-[76px] w-[58px] shrink-0 rounded-[10px] bg-[#F2F2F2] p-1"><x-knowledge.document-preview :instruction="$instruction" :compact="true" /></div>
                        <div class="min-w-0 flex-1">
                            <p class="text-[16px] font-semibold leading-[22px]">{{ $instruction->title }}</p>
                            <p class="mt-1 text-[12px] text-[#858585]">{{ $instruction->category?->title }}</p>
                            @if ($instruction->short_description)<p class="mt-1 line-clamp-2 text-[13px] leading-[18px] text-[#777777]">{{ strip_tags($instruction->short_description) }}</p>@endif
                        </div>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#858585]" />
                    </a>
                @empty
                    <div class="rounded-[24px] bg-white p-6 text-center"><p class="font-semibold">Ничего не найдено</p><p class="mt-2 text-[14px] text-[#858585]">Попробуйте изменить запрос.</p></div>
                @endforelse
            </div>
        @elseif ($this->category)
            <div class="grid grid-cols-2 gap-3">
                @forelse ($this->results as $instruction)
                    <a wire:key="record-{{ $instruction->id }}" wire:navigate href="{{ route('page-home.instructions.single', $instruction->slug) }}" class="flex min-w-0 flex-col rounded-[24px] bg-white p-3 transition-transform active:scale-[.985]">
                        <h2 class="text-[16px] font-semibold leading-[22px] break-words">{{ $instruction->title }}</h2>
                        @if ($instruction->category && $instruction->category->id !== $this->category->id)<p class="mt-1 text-[12px] leading-4 text-[#858585]">{{ $instruction->category->title }}</p>@endif
                        <div class="mt-auto pt-3">
                            <div class="flex aspect-[1.08] items-center justify-center overflow-hidden rounded-[14px] bg-[#F2F2F2] p-3">
                                <div class="h-full w-full"><x-knowledge.document-preview :instruction="$instruction" /></div>
                            </div>
                        </div>
                    </a>
                @empty
                    <p class="col-span-2 py-8 text-center text-[14px] text-[#858585]">В этой категории пока нет записей.</p>
                @endforelse
            </div>
        @else
            @foreach ($this->collections as $group)
                <a wire:key="collection-{{ $group['category']->id }}" wire:navigate href="{{ route('page-home.instructions.category', $group['category']->slug) }}"
                    class="block rounded-[24px] bg-white p-3 text-center transition-transform active:scale-[.985]">
                    <h2 class="px-1 text-[20px] font-semibold leading-[26px]">{{ $group['category']->title }}</h2>
                    <div class="mt-3 flex h-[106px] items-center justify-center overflow-hidden rounded-[16px] bg-[#F2F2F2] px-4">
                        @foreach ($group['articles']->take(3) as $instruction)
                            <div @class(['h-[85px] w-[79px] shrink-0 overflow-hidden rounded-[8px] shadow-sm', '-rotate-[8deg] translate-y-1' => $loop->count > 1 && $loop->first, 'rotate-[8deg] translate-y-1' => $loop->count > 1 && $loop->last, 'z-10 -mx-2' => !$loop->first && !$loop->last])>
                                <x-knowledge.document-preview :instruction="$instruction" :compact="true" />
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-2 text-[13px] leading-[18px] text-[#858585]">Записей: {{ $group['articles']->count() }}</p>
                </a>
            @endforeach
            @if ($this->articles->whereNull('instruction_category_id')->isNotEmpty())
                <h2 class="text-[20px] font-semibold">Без категории</h2>
                <div class="grid grid-cols-2 gap-3">
                    @foreach ($this->articles->whereNull('instruction_category_id') as $instruction)
                        <a wire:key="uncategorized-{{ $instruction->id }}" wire:navigate href="{{ route('page-home.instructions.single', $instruction->slug) }}" class="rounded-[24px] bg-white p-3">
                            <p class="text-[16px] font-semibold leading-[22px]">{{ $instruction->title }}</p>
                            <div class="mt-3 aspect-[1.08] rounded-[14px] bg-[#F2F2F2] p-3"><x-knowledge.document-preview :instruction="$instruction" /></div>
                        </a>
                    @endforeach
                </div>
            @endif
            @if ($this->articles->isEmpty())
                <p class="rounded-[24px] bg-white p-6 text-center text-[14px] text-[#858585]">В базе знаний пока нет опубликованных материалов.</p>
            @endif
        @endif
    </div>
</section>

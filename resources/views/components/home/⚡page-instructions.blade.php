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

    #[Locked]
    public bool $favoritesPage = false;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'tab', except: '')]
    public string $tab = '';

    #[Url(as: 'sort', except: 'default')]
    public string $sort = 'default';

    #[Url(as: 'audience', except: 'all')]
    public string $audience = 'all';

    #[Computed]
    public function canOpenSupervisorTab(): bool
    {
        return in_array(app(\App\Services\RolePreviewContext::class)->effectiveUiRole(), ['admin', 'supervisor'], true);
    }

    #[Computed]
    public function selectedAudience(): string
    {
        if ($this->favoritesPage) return 'favorites';
        return match ($this->audience) {
            'favorites' => !app(\App\Services\RolePreviewContext::class)->isActive() ? 'favorites' : 'all',
            'cleaner' => 'cleaner',
            'supervisor' => $this->canOpenSupervisorTab ? 'supervisor' : 'all',
            default => 'all',
        };
    }

    public function mount(?string $categorySlug = null): void
    {
        $this->favoritesPage = request()->routeIs('page-home.instructions.favorites');
        abort_if($this->favoritesPage && app(\App\Services\RolePreviewContext::class)->isActive(), 403);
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
        $query = app(\App\Services\AcademySearch::class)->instructions();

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
            })->filter(fn ($group) => $group['articles']->isNotEmpty())
            ->when($this->sort === 'name', fn ($groups) => $groups->sortBy(fn ($group) => Str::lower($group['category']->title)))
            ->when($this->sort === 'newest', fn ($groups) => $groups->sortByDesc(fn ($group) => $group['articles']->max('updated_at')))
            ->values();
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
    public function favoriteArticles()
    {
        if (app(\App\Services\RolePreviewContext::class)->isActive()) {
            return collect();
        }
        $ids = \Illuminate\Support\Facades\DB::table('instruction_favorites')->where('user_id', auth()->id())->orderByDesc('created_at')->pluck('instruction_id');
        return $this->articles->whereIn('id', $ids->all())->sortBy(fn ($article) => $ids->search($article->id))->values();
    }

    public function removeFavorite(int $id): void
    {
        app(\App\Services\RolePreviewContext::class)->assertWritable();
        abort_unless($this->selectedAudience === 'favorites', 403);
        \Illuminate\Support\Facades\DB::table('instruction_favorites')->where('user_id', auth()->id())->where('instruction_id', $id)->delete();
        unset($this->favoriteArticles, $this->results);
    }

    #[Computed]
    public function results()
    {
        $articles = $this->articles;
        if (!$this->category && $this->selectedAudience === 'favorites') {
            $articles = $this->favoriteArticles;
        }
        if ($this->category && $this->tab !== '') {
            $child = $this->subcategories->firstWhere('slug', $this->tab);
            if ($child) {
                $articles = $articles->where('instruction_category_id', $child->id);
            }
        }

        $results = app(\App\Services\AcademySearch::class)->rankInstructions($articles, $this->search);

        return match ($this->sort) {
            'name' => $results->sortBy(fn ($article) => Str::lower($article->title))->values(),
            'newest' => $results->sortByDesc('updated_at')->values(),
            default => $results,
        };
    }
};
?>

<x-slot:header><span class="sr-only">База знаний</span></x-slot:header>

<section data-tris-knowledge @if($this->category) data-tris-knowledge-category="{{ $this->category->slug }}" @else @if($this->selectedAudience === 'favorites') data-tris-knowledge-category="__favorites" @else data-tris-knowledge-root @endif @endif class="tris-mobile-knowledge min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]">
    <div class="mx-auto max-w-[640px]">
        @php
            $count = $this->category ? $this->articles->count() : $this->collections->count();
            $words = $this->category ? ['запись', 'записи', 'записей'] : ['категория', 'категории', 'категорий'];
            $countLabel = $count.' '.match (true) {
                $count % 10 === 1 && $count % 100 !== 11 => $words[0],
                in_array($count % 10, [2, 3, 4]) && !in_array($count % 100, [12, 13, 14]) => $words[1],
                default => $words[2],
            };
        @endphp
        @if(!$this->category && $this->selectedAudience === 'favorites')
            <x-mobile.page-header title="Избранное" :subtitle="$this->favoriteArticles->count() . ' · Сохранённые статьи'" class="mb-5" />
        @else
            <x-mobile.page-header :title="$this->category?->title ?? 'База знаний'" :subtitle="$this->category ? null : $countLabel" class="mb-5" />
        @endif

        <div class="flex items-center gap-2.5">
            <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск инструкций" maxlength="200" />
            <x-mobile.filter-button data-sheet-open="tris-sheet-knowledgeFilters"
                onclick="document.getElementById('tris-sheet-knowledgeFilters').showModal(); this.setAttribute('aria-expanded', 'true')"
                aria-expanded="false" aria-controls="tris-sheet-knowledgeFilters" aria-haspopup="dialog"
                :count="in_array($sort, ['name', 'newest'], true) ? 1 : 0" label="Сортировка" />
        </div>

        @if (!$this->category && $this->selectedAudience !== 'favorites')
            <x-mobile.segmented-tabs :options="['all' => 'Все', 'cleaner' => 'Клинерам', 'supervisor' => 'Суперам']"
                :selected="$this->selectedAudience" model="audience" label="Материалы для сотрудников"
                :disabled-options="$this->canOpenSupervisorTab ? [] : ['supervisor']" class="mt-[15px] mb-[26px]" />
        @elseif ($this->subcategories->isNotEmpty())
            <x-mobile.segmented-tabs :options="['' => 'Все'] + $this->subcategories->pluck('title', 'slug')->all()"
                :selected="$tab" model="tab" label="Подкатегории" class="mt-[15px] mb-[26px]" />
        @else
            <div class="h-[26px]"></div>
        @endif

        <div class="space-y-[12px]">
        @if (!$this->category && $this->selectedAudience === 'supervisor')
            <x-mobile.empty-state title="Пока нет материалов" description="Отдельные инструкции для супервайзеров ещё не выделены." />
        @elseif (trim($search) !== '')
            <p class="text-[13px] text-[#858585]">Найдено: {{ $this->results->count() }}</p>
            <div class="space-y-3">
                @forelse ($this->results as $instruction)
                    <a wire:key="search-{{ $instruction->id }}" wire:navigate href="{{ route('page-home.instructions.single', ['instruction' => $instruction->slug] + ($this->selectedAudience === 'favorites' ? ['from' => 'favorites'] : [])) }}" class="flex items-center gap-3 rounded-[22px] bg-white p-3 transition-transform active:scale-[.985]">
                        <div class="h-[76px] w-[58px] shrink-0 rounded-[10px] bg-[#F2F2F2] p-1"><x-knowledge.document-preview :instruction="$instruction" :compact="true" /></div>
                        <div class="min-w-0 flex-1">
                            <div class="text-[16px] font-semibold leading-[22px]">{{ $instruction->title }}</div>
                            <div class="mt-1 text-[14px] leading-5 text-[#777777]">{{ $instruction->category?->title }}</div>
                            @if ($instruction->short_description)<div class="mt-1 line-clamp-2 text-[14px] leading-5 text-[#777777]">{{ strip_tags($instruction->short_description) }}</div>@endif
                        </div>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#858585]" />
                    </a>
                @empty
                    <div class="rounded-[24px] bg-white p-6 text-center"><p class="font-semibold">Ничего не найдено</p><p class="mt-2 text-[14px] text-[#858585]">Попробуйте изменить запрос.</p></div>
                @endforelse
            </div>
        @elseif ($this->category || $this->selectedAudience === 'favorites')
            <div class="grid grid-cols-2 gap-3">
                @forelse ($this->results as $instruction)
                    @if($this->selectedAudience === 'favorites')
                        <div class="relative min-w-0" wire:key="favorite-{{ $instruction->id }}">
                            <x-knowledge.article-card :instruction="$instruction" :from-favorites="true" />
                            <button type="button" wire:click="removeFavorite({{ $instruction->id }})" wire:loading.attr="disabled" wire:target="removeFavorite({{ $instruction->id }})" class="absolute right-2 top-2 grid size-10 place-items-center rounded-full bg-[#F5F5F5] text-[#2A1F1A]" aria-label="Убрать из избранного"><x-heroicon-s-bookmark class="size-5" /></button>
                        </div>
                    @else
                        <x-knowledge.article-card :instruction="$instruction" :category="$this->category" wire:key="record-{{ $instruction->id }}" />
                    @endif
                @empty
                    <p class="col-span-2 py-8 text-center text-[14px] text-[#858585]">{{ $this->selectedAudience === 'favorites' && !$this->category ? 'В избранном пока ничего нет.' : 'В этой категории пока нет записей.' }}</p>
                @endforelse
            </div>
        @else
            @unless(app(\App\Services\RolePreviewContext::class)->isActive())
                <x-knowledge.collection-card :group="['category' => (object) ['title' => 'Избранное', 'slug' => '__favorites'], 'articles' => $this->favoriteArticles]" :href="route('page-home.instructions.favorites')" wire:key="collection-favorites" />
            @endunless
            @foreach ($this->collections as $group)
                <x-knowledge.collection-card :group="$group" wire:key="collection-{{ $group['category']->id }}" />
            @endforeach
            @if ($this->articles->whereNull('instruction_category_id')->isNotEmpty())
                <h2 class="text-[20px] font-semibold">Без категории</h2>
                <div class="grid grid-cols-2 gap-3">
                    @foreach ($this->articles->whereNull('instruction_category_id') as $instruction)
                        <x-knowledge.article-card :instruction="$instruction" wire:key="uncategorized-{{ $instruction->id }}" />
                    @endforeach
                </div>
            @endif
            @if ($this->articles->isEmpty())
                <x-mobile.empty-state title="Пока нет материалов" description="Здесь появятся опубликованные инструкции." />
            @endif
        @endif
        </div>
    </div>

    <x-mobile.bottom-sheet title="Сортировка" ref="knowledgeFilters" wire:ignore.self>
        <x-mobile.segmented-tabs :options="['default' => 'По умолчанию', 'name' => 'По названию', 'newest' => 'Недавно обновлённые']"
            :selected="$sort" model="sort" label="Порядок записей" />
    </x-mobile.bottom-sheet>
</section>

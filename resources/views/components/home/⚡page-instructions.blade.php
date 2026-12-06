<?php

use App\Models\Instruction;
use App\Models\InstructionCategory;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use App\Support\CollectionPagination;

new class extends Component {
    use WithPagination;

    #[Locked]
    public ?string $categorySlug = null;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'tag', except: '')]
    public string $tag = '';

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
        return match ($this->audience) {
            'cleaner' => 'cleaner',
            'supervisor' => $this->canOpenSupervisorTab ? 'supervisor' : 'all',
            default => 'all',
        };
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'tag', 'tab', 'sort', 'audience'], true)) {
            $this->resetPage();
            $this->resetPage('uncategorizedPage');
        }
    }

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
    public function selectedTag(): ?Tag
    {
        if ($this->tag === '') {
            return null;
        }

        return Tag::query()->where('slug', $this->tag)
            ->whereIn('id', \Illuminate\Support\Facades\DB::table('taggables')
                ->where('taggable_type', (new Instruction)->getMorphClass())
                ->whereIn('taggable_id', app(\App\Services\AcademySearch::class)->instructions()->reorder()->select('instructions.id'))
                ->select('tag_id'))
            ->first();
    }

    #[Computed]
    public function articles()
    {
        $query = app(\App\Services\AcademySearch::class)->instructions()
            ->with(['tags', 'additionalCategories' => fn ($query) => $query->where('instruction_categories.is_active', true)
                ->where(fn ($query) => $query->whereNull('parent_id')
                    ->orWhereHas('parent', fn ($parent) => $parent->where('is_active', true)))]);

        if ($this->tag !== '') {
            $query->whereHas('tags', fn ($tags) => $tags->where('tags.slug', $this->tag));
        }

        if ($this->category) {
            $ids = $this->category->children()->where('is_active', true)->pluck('id')->push($this->category->id);
            $query->where(fn ($query) => $query->whereIn('instruction_category_id', $ids)
                ->orWhereHas('additionalCategories', fn ($categories) => $categories->whereIn('instruction_categories.id', $ids)));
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
                return ['category' => $category, 'articles' => $this->articles->filter(fn ($article) => $article->matchesCategoryIds($ids))->values()];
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
                ->filter(fn ($child) => $this->articles->contains(fn ($article) => $article->matchesCategoryIds([$child->id])))
            : collect();
    }

    #[Computed]
    public function results()
    {
        $articles = $this->articles;
        if ($this->category && $this->tab !== '') {
            $child = $this->subcategories->firstWhere('slug', $this->tab);
            if ($child) {
                $articles = $articles->filter(fn ($article) => $article->matchesCategoryIds([$child->id]));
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

<section data-tris-knowledge @if($this->category) data-tris-knowledge-category="{{ $this->category->slug }}" @else data-tris-knowledge-root @endif class="tris-mobile-knowledge min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]">
    <div class="mx-auto max-w-[640px]">
        @php
            $isTagView = $tag !== '';
            $count = ($this->category || $isTagView) ? $this->results->count() : $this->collections->count();
            $words = ($this->category || $isTagView) ? ['запись', 'записи', 'записей'] : ['категория', 'категории', 'категорий'];
            $countLabel = $count.' '.match (true) {
                $count % 10 === 1 && $count % 100 !== 11 => $words[0],
                in_array($count % 10, [2, 3, 4]) && !in_array($count % 100, [12, 13, 14]) => $words[1],
                default => $words[2],
            };
        @endphp
            <x-mobile.page-header :title="$isTagView ? ($this->selectedTag ? '#'.$this->selectedTag->name : 'Материалы по тегу') : ($this->category?->title ?? 'База знаний')" :subtitle="$this->category && ! $isTagView ? null : $countLabel" class="mb-5" />

        <div class="flex items-center gap-2.5">
            <x-mobile.search-bar wire:model.live.debounce.250ms="search" placeholder="Поиск инструкций" maxlength="200" />
            <x-mobile.filter-button data-sheet-open="tris-sheet-knowledgeFilters"
                onclick="document.getElementById('tris-sheet-knowledgeFilters').showModal(); this.setAttribute('aria-expanded', 'true')"
                aria-expanded="false" aria-controls="tris-sheet-knowledgeFilters" aria-haspopup="dialog"
                :count="in_array($sort, ['name', 'newest'], true) ? 1 : 0" label="Сортировка" />
        </div>

        @if ($isTagView)
            <div class="mt-4 mb-5">
                <a wire:navigate href="{{ route('page-home.instructions') }}" class="tris-mobile-press inline-flex items-center gap-2 text-[14px] font-medium text-[#777777]">
                    <x-heroicon-o-arrow-left class="size-4" /> Все знания
                </a>
            </div>
        @elseif (!$this->category)
            <x-mobile.segmented-tabs :options="['all' => 'Все', 'cleaner' => 'Клинерам', 'supervisor' => 'Суперам']"
                :selected="$this->selectedAudience" model="audience" label="Материалы для сотрудников"
                :disabled-options="$this->canOpenSupervisorTab ? [] : ['supervisor']" class="mt-[15px] mb-[26px]" />
        @elseif ($this->subcategories->isNotEmpty())
            <x-mobile.segmented-tabs :options="['' => 'Все'] + $this->subcategories->pluck('title', 'slug')->all()"
                :selected="$tab" model="tab" label="Подкатегории" class="mt-[15px] mb-[26px]" />
        @else
            <div class="h-[26px]"></div>
        @endif

        @php
            $sortLabels = ['name' => 'По названию', 'newest' => 'Недавно обновлённые'];
            $appliedSort = isset($sortLabels[$sort]) ? ['sort' => ['label' => $sortLabels[$sort], 'action' => "\$set('sort','default')"]] : [];
        @endphp
        <x-mobile.applied-filters :items="$appliedSort" class="-mt-3 mb-4" />

        @php
            $isArticleList = $this->category || $isTagView || trim($search) !== '';
            $knowledgeItems = $isArticleList ? $this->results : $this->collections;
            $knowledgePage = CollectionPagination::make($knowledgeItems, $this->getPage(), $isArticleList ? 12 : 8);
        @endphp
        <div class="space-y-[12px]">
        @if (!$isTagView && !$this->category && $this->selectedAudience === 'supervisor')
            <x-mobile.empty-state title="Пока нет материалов" description="Отдельные инструкции для супервайзеров ещё не выделены." />
        @elseif ($isTagView || trim($search) !== '')
            <p class="text-[13px] text-[#858585]">Найдено: {{ $this->results->count() }}</p>
            <div class="space-y-3">
                @forelse ($knowledgePage as $instruction)
                    <a wire:key="search-{{ $instruction->id }}" wire:navigate href="{{ route('page-home.instructions.single', $instruction->slug) }}" class="flex items-center gap-3 rounded-[22px] bg-white p-3 transition-transform active:scale-[.985]">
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
        @elseif ($this->category)
            <div class="grid grid-cols-2 gap-3">
                @forelse ($knowledgePage as $instruction)
                        <x-knowledge.article-card :instruction="$instruction" :category="$this->category" wire:key="record-{{ $instruction->id }}" />
                @empty
                    <p class="col-span-2 py-8 text-center text-[14px] text-[#858585]">В этой категории пока нет записей.</p>
                @endforelse
            </div>
        @else
            <div class="grid grid-cols-2 gap-3" data-tris-collection-grid>
                @foreach ($knowledgePage as $group)
                    <x-knowledge.collection-card :group="$group" wire:key="collection-{{ $group['category']->id }}"
                        :class="$group['category']->card_size === 'compact' ? 'col-span-1' : 'col-span-2'" />
                @endforeach
            </div>
            <x-mobile.pagination :paginator="$knowledgePage" class="mt-5" />
            @php
                $uncategorized = $this->articles->filter(fn ($article) => $article->instruction_category_id === null && $article->additionalCategories->isEmpty());
                $uncategorizedPage = CollectionPagination::make($uncategorized, $this->getPage('uncategorizedPage'), 12, 'uncategorizedPage');
            @endphp
            @if ($uncategorized->isNotEmpty())
                <h2 id="tris-uncategorized" class="text-[20px] font-semibold">Без категории</h2>
                <div class="grid grid-cols-2 gap-3">
                    @foreach ($uncategorizedPage as $instruction)
                        <x-knowledge.article-card :instruction="$instruction" wire:key="uncategorized-{{ $instruction->id }}" />
                    @endforeach
                </div>
                <x-mobile.pagination :paginator="$uncategorizedPage" scroll-target="tris-uncategorized" class="mt-5" />
            @endif
            @if ($this->articles->isEmpty())
                <x-mobile.empty-state title="Пока нет материалов" description="Здесь появятся опубликованные инструкции." />
            @endif
        @endif
        </div>
        @if($isArticleList && ($isTagView || $this->category || $this->selectedAudience !== 'supervisor'))
            <x-mobile.pagination :paginator="$knowledgePage" class="mt-5" />
        @endif
    </div>

    <x-mobile.bottom-sheet title="Сортировка" ref="knowledgeFilters" wire:ignore.self>
        <x-mobile.segmented-tabs :options="['default' => 'По умолчанию', 'name' => 'По названию', 'newest' => 'Недавно обновлённые']"
            :selected="$sort" model="sort" label="Порядок записей" />
    </x-mobile.bottom-sheet>
</section>

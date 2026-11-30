@props(['instruction'])
@php
    $resolveImageUrl = function ($image) {
        if (is_array($image)) {
            $image = collect($image)->first();
        }
        return $image ? \Illuminate\Support\Facades\Storage::disk('public')->url($image) : null;
    };
@endphp
<x-ui.protected-content>
<section
    x-data="{
        toc: [], active: '', compact: false, scrollRoot: null, onScroll: null, frame: 0,
        searchOpen: false, query: '', searchBlocks: [],
        normalize(value) { return String(value || '').toLocaleLowerCase('ru').replaceAll('ё', 'е').replace(/\s+/g, ' ').trim(); },
        get matches() {
            const needle = this.normalize(this.query);
            if (!needle) return [];
            return this.searchBlocks.filter(item => this.normalize(item.text).includes(needle)).map(item => {
                const index = this.normalize(item.text).indexOf(needle);
                return { ...item, excerpt: (index > 35 ? '…' : '') + item.text.slice(Math.max(0, index - 35), index + needle.length + 70) + (item.text.length > index + needle.length + 70 ? '…' : '') };
            });
        },
        init() {
            this.$nextTick(() => {
                this.scrollRoot = this.$el.closest('main');
                this.toc = Array.from(this.$el.querySelectorAll('.article-body h2')).map((heading, index) => {
                    const section = heading.closest('.article-section');
                    const id = heading.id || (section && section.querySelector('h2') === heading ? section.id : 'article-heading-' + index);
                    if (!heading.id && (!section || section.id !== id)) heading.id = id;
                    return { id, title: heading.textContent.trim() };
                }).filter(item => item.title && item.id);
                this.searchBlocks = Array.from(this.$el.querySelectorAll('.article-body > *')).map((block, index) => {
                    if (!block.id) block.id = 'article-block-' + index;
                    return { id: block.id, title: block.querySelector('h2,h3,strong')?.textContent.trim() || 'Фрагмент статьи', text: block.textContent.replace(/\s+/g, ' ').trim() };
                }).filter(item => item.text);
                this.onScroll = () => {
                    if (!this.frame) this.frame = requestAnimationFrame(() => { this.frame = 0; this.syncToc(); });
                };
                (this.scrollRoot || window).addEventListener('scroll', this.onScroll, { passive: true });
                window.addEventListener('resize', this.onScroll, { passive: true });
                this.syncToc();
                if (location.hash) {
                    const id = location.hash.slice(1);
                    if (this.toc.some(item => item.id === id)) this.goTo(id, false);
                }
            });
        },
        destroy() {
            if (this.onScroll) {
                (this.scrollRoot || window).removeEventListener('scroll', this.onScroll);
                window.removeEventListener('resize', this.onScroll);
            }
            if (this.frame) cancelAnimationFrame(this.frame);
        },
        offset() { return 52 + (this.toc.length > 1 ? 44 : 0) + 12; },
        syncToc() {
            const top = this.scrollRoot?.getBoundingClientRect().top || 0;
            this.compact = this.$el.querySelector('[data-article-header]')?.getBoundingClientRect().bottom <= top;
            if (!this.toc.length) return;
            const line = top + this.offset();
            let current = this.toc[0].id;
            for (const item of this.toc) {
                const node = document.getElementById(item.id);
                if (node && node.getBoundingClientRect().top <= line + 2) current = item.id;
            }
            if (this.active === current) return;
            this.active = current;
            this.$nextTick(() => {
                const tabs = this.$el.querySelector('[data-article-tabs]');
                const tab = Array.from(tabs?.children || []).find(node => node.dataset.section === current);
                if (tab && (tab.offsetLeft < tabs.scrollLeft || tab.offsetLeft + tab.offsetWidth > tabs.scrollLeft + tabs.clientWidth)) {
                    tabs.scrollTo({ left: Math.max(0, tab.offsetLeft - 20), behavior: 'instant' });
                }
            });
        },
        goTo(id, smooth = true) {
            for (const ref of [this.$refs.contentsSheet, this.$refs.menuSheet]) if (ref?.open) ref.close();
            const node = document.getElementById(id);
            if (!node || !this.$el.contains(node)) return;
            const behavior = smooth && !window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'smooth' : 'instant';
            if (this.scrollRoot) {
                this.scrollRoot.scrollTo({ top: this.scrollRoot.scrollTop + node.getBoundingClientRect().top - this.scrollRoot.getBoundingClientRect().top - this.offset(), behavior });
            } else { node.scrollIntoView({ behavior, block: 'start' }); }
            this.active = id;
        },
        showSearch() {
            this.searchOpen = true;
            this.$nextTick(() => this.$refs.searchInput?.focus({preventScroll:true}));
        },
        resetMenu() { this.searchOpen = false; this.query = ''; }
    }"
    :data-compact="compact ? 'true' : 'false'"
    class="instruction-reader"
>
    <article data-tris-doc-reader="{{ $instruction->id }}" class="article-page" x-data="controlMediaGallery" data-media-group="instruction-{{ $instruction->id }}" data-media-title="{{ $instruction->title }}">
        <header data-article-header>
            @if ($instruction->instruction_category_id && $instruction->category)
                <p class="mb-2 text-[13px] text-[#858585]">{{ $instruction->category->parent?->title ? $instruction->category->parent->title.' / ' : '' }}{{ $instruction->category->title }}</p>
            @endif


            <h1 class="article-title">
                {{ $instruction->title }}
            </h1>

            @if ($instruction->short_description)
                <p class="article-lead">
                    {{ $instruction->short_description }}
                </p>
            @endif
            @if ($instruction->updated_at)
                <div class="article-date">Обновлено {{ $instruction->updated_at->locale('ru')->translatedFormat('j F Y') }}</div>
            @endif
        </header>
        <x-mobile.floating-header :title="$instruction->title" x-bind:data-visible="compact ? 'true' : 'false'" />

        @if ($instruction->cover_image)
            @php
                $coverUrl = $resolveImageUrl($instruction->cover_image);
            @endphp

            @if ($coverUrl)
                <figure class="article-cover">
                    <button
                        type="button"
                        class="article-cover-button"
                        data-control-media data-kind="image" data-url="{{ $coverUrl }}" data-caption="{{ $instruction->title }}"
                        @click="open($el)" aria-label="Открыть обложку"
                    >
                        <img src="{{ $coverUrl }}" decoding="async" alt="{{ $instruction->title }}">
                    </button>
                </figure>
            @endif
        @endif

        <div class="article-toc-mobile" x-show="toc.length > 1" x-cloak data-article-toc :data-heading-count="toc.length">
            <nav data-article-tabs aria-label="Разделы статьи" data-no-page-swipe>
                <template x-for="item in toc" :key="item.id">
                    <a :href="'#' + item.id" :data-section="item.id" :aria-current="active === item.id ? 'location' : null" @click.prevent="goTo(item.id)" x-text="item.title"></a>
                </template>
            </nav>
        </div>

        <div class="article-body">
            @forelse (($instruction->blocks ?? []) as $index => $block)
                @php
                    $type = $block['type'] ?? null;
                    $data = $block['data'] ?? [];
                    $sectionId = 'section-' . $index;
                    $title = trim($data['title'] ?? '');
                @endphp

                @if ($type === 'hero')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        @if (!empty($data['description']))
                            <p>{{ $data['description'] }}</p>
                        @endif
                    </section>
                @endif

                @if ($type === 'text')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        @if (!empty($data['content']))
                            <div class="article-content {{ $title ? '' : 'article-no-title' }}">
                                {!! $data['content'] !!}
                            </div>
                        @endif
                    </section>
                @endif

                @if ($type === 'warning')
                    <x-ui.instruction-callout
                        :type="$data['type'] ?? 'warning'"
                        :title="$data['title'] ?? ''"
                        :content="$data['content'] ?? ''"
                        :id="$sectionId"
                    />
                @endif

                @if ($type === 'steps')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        <div class="{{ $title ? 'article-steps' : 'article-steps article-no-title' }}">
                            @foreach (($data['items'] ?? []) as $stepIndex => $item)
                                @php
                                    $stepTitle = trim($item['title'] ?? '');
                                @endphp

                                <div class="article-step">
                                    <span class="article-step-number" aria-hidden="true">{{ str_pad((string) ($stepIndex + 1), 2, '0', STR_PAD_LEFT) }}</span>
                                    <div class="article-step-copy">
                                    @if ($stepTitle)
                                        <h3>{{ $stepTitle }}</h3>
                                    @endif

                                    @if (!empty($item['text']))
                                        <p class="{{ $stepTitle ? '' : 'article-step-no-title' }}">
                                            {{ $item['text'] }}
                                        </p>
                                    @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                @if ($type === 'checklist')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        <ul class="article-checklist {{ $title ? '' : 'article-no-title' }}">
                            @foreach (($data['items'] ?? []) as $item)
                                <li>{{ $item['text'] ?? '' }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if ($type === 'tips')
                    <aside id="{{ $sectionId }}" class="article-note article-note-info">
                        @if ($title)
                            <strong>{{ $title }}</strong>
                        @endif

                        <ul class="{{ $title ? '' : 'article-note-no-title' }}">
                            @foreach (($data['items'] ?? []) as $item)
                                <li>{{ $item['text'] ?? '' }}</li>
                            @endforeach
                        </ul>
                    </aside>
                @endif

                @if ($type === 'faq')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        <div class="{{ $title ? 'article-faq' : 'article-faq article-no-title' }}">
                            @foreach (($data['items'] ?? []) as $item)
                                <details>
                                    <summary>{{ $item['question'] ?? '' }}</summary>

                                    @if (!empty($item['answer']))
                                        <p>{{ $item['answer'] }}</p>
                                    @endif
                                </details>
                            @endforeach
                        </div>
                    </section>
                @endif

                @if ($type === 'image' && !empty($data['image']))
                    @php
                        $imageUrl = $resolveImageUrl($data['image']);
                    @endphp

                    @if ($imageUrl)
                        <figure class="article-image-block">
                            <button
                                type="button"
                                class="article-image-frame"
                                data-control-media data-kind="image" data-url="{{ $imageUrl }}" data-caption="{{ $data['caption'] ?? '' }}"
                                @click="open($el)" aria-label="Открыть изображение"
                            >
                                <img
                                    loading="lazy" decoding="async"
                                    src="{{ $imageUrl }}"
                                    alt="{{ $data['caption'] ?? $instruction->title }}"
                                >

                                <span class="article-image-open">↗</span>
                            </button>

                            @if (!empty($data['caption']))
                                <figcaption>
                                    {{ $data['caption'] }}
                                </figcaption>
                            @endif
                        </figure>
                    @endif
                @endif

                @if ($type === 'video')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        @if (!empty($data['url']))
                            <a href="{{ $data['url'] }}" target="_blank" class="article-button">
                                Открыть видео →
                            </a>
                        @endif
                    </section>
                @endif

                @if ($type === 'links')
                    <section id="{{ $sectionId }}" class="article-section">
                        @if ($title)
                            <h2>{{ $title }}</h2>
                        @endif

                        <div class="{{ $title ? 'article-links' : 'article-links article-no-title' }}">
                            @foreach (($data['items'] ?? []) as $item)
                                <a href="{{ $item['url'] ?? '#' }}">
                                    {{ $item['label'] ?? 'Ссылка' }}
                                    <span>→</span>
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endif

            @empty
                <p>Контент появится после заполнения в админке.</p>
            @endforelse
        </div>
        <x-mobile.media-viewer label="Фотографии инструкции" :download="false" />
    </article>
    <x-mobile.bottom-sheet title="Содержание" ref="articleContents" :compact-typography="true" x-ref="contentsSheet">
        <div class="article-sheet-list">
            <template x-for="(item, index) in toc" :key="item.id">
                <button type="button" class="article-sheet-row" @click="goTo(item.id)" :aria-current="active === item.id ? 'location' : null">
                    <span class="article-sheet-index" x-text="String(index + 1).padStart(2, '0')"></span>
                    <span class="flex-1 text-left" x-text="item.title"></span>
                    <span x-show="active === item.id" class="size-1.5 shrink-0 rounded-full bg-[#2A1F1A]"></span>
                </button>
            </template>
        </div>
    </x-mobile.bottom-sheet>
    <x-mobile.bottom-sheet title="Статья" ref="articleMenu" :compact-typography="true" x-ref="menuSheet" x-on:close="resetMenu()">
        <div x-show="!searchOpen" class="article-sheet-list">
            <button type="button" class="article-sheet-row" @click="showSearch()"><x-heroicon-o-magnifying-glass class="size-5 shrink-0 text-[#777777]"/> Поиск по статье</button>
            <button type="button" class="article-sheet-row" @click="$refs.menuSheet.close()" data-tris-copy-page><x-heroicon-o-link class="size-5 shrink-0 text-[#777777]"/> Скопировать ссылку</button>
            <a class="article-sheet-row" href="{{ route('page-applications.feedback', ['instruction' => $instruction->slug]) }}" wire:navigate><x-heroicon-o-flag class="size-5 shrink-0 text-[#777777]"/> Сообщить об ошибке</a>
        </div>
        <div x-show="searchOpen" x-cloak>
            <div class="flex items-center gap-2 rounded-full bg-[#F5F5F5] px-4">
                <x-heroicon-o-magnifying-glass class="size-5 shrink-0 text-[#777777]"/>
                <input x-ref="searchInput" data-article-search x-model="query" type="search" maxlength="160" placeholder="Найти в статье" aria-label="Найти в статье" class="min-h-12 min-w-0 flex-1 border-0 bg-transparent text-[15px] outline-none" />
                <button type="button" @click="searchOpen = false; query = ''" class="min-h-11 text-sm text-[#777777]">Назад</button>
            </div>
            <p class="py-3 text-xs text-[#777777]" x-show="query.trim()" aria-live="polite" x-text="'Найдено фрагментов: ' + matches.length"></p>
            <div class="article-sheet-list">
                <template x-for="item in matches" :key="item.id">
                    <button type="button" class="article-sheet-row flex-col items-start text-left" @click="goTo(item.id)">
                        <span class="font-semibold" x-text="item.title"></span>
                        <span class="text-sm text-[#666666]" x-text="item.excerpt"></span>
                    </button>
                </template>
            </div>
        </div>
    </x-mobile.bottom-sheet>
    @unless(app()->environment('mobiledev'))
        <div class="mt-4 flex flex-wrap gap-3 text-sm text-[#777777]">
            <button type="button" x-show="toc.length" data-sheet-open="tris-sheet-articleContents" aria-controls="tris-sheet-articleContents" aria-expanded="false">Содержание</button>
            <button type="button" data-sheet-open="tris-sheet-articleMenu" aria-controls="tris-sheet-articleMenu" aria-expanded="false">Действия</button>
        </div>
    @endunless
</section>
</x-ui.protected-content>
<style>
    [x-cloak] { display: none !important; }

    /* Keep the scroll container and the protected wrapper at viewport width. */
    main:has(.instruction-reader) { min-width: 0; background: #FFFFFF; overflow-x: hidden; }
    div:has(> .protected-content-area > .instruction-reader) { overflow: visible; min-width: 0; max-width: 100%; }
    .protected-content-area:has(> .instruction-reader) { min-width: 0; max-width: 100%; }
    .instruction-reader {
        --article-gutter: 20px;
        --article-ink: #2A1F1A;
        --article-muted: #505050;
        box-sizing: border-box;
        width: 100%;
        min-width: 0;
        max-width: 100%;
        padding: 42px var(--article-gutter) 48px;
        background: #FFFFFF;
        font-family: "Manrope", "Akt", sans-serif;
        color: var(--article-ink);
        overflow-wrap: anywhere;
    }
    .instruction-reader *, .instruction-reader *::before, .instruction-reader *::after { box-sizing: border-box; }
    .article-page { width: 100%; max-width: 640px; min-width: 0; margin-inline: auto; }
    .article-page > header { margin-bottom: 28px; }
    .article-title {
        margin: 0;
        color: var(--article-ink);
        font-size: clamp(30px, 8.5vw, 38px);
        line-height: 1.12;
        font-weight: 600;
        letter-spacing: -.035em;
        overflow-wrap: anywhere;
    }
    .article-lead { margin: 14px 0 0; color: #777777; font-size: 16px; line-height: 1.6; }
    .article-cover { margin: 0 0 24px; overflow: hidden; border-radius: 24px; }
    .article-cover-button, .article-image-frame {
        position: relative; display: block; width: 100%; min-width: 0; max-width: 100%;
        padding: 0; border: 0; background: #E4E4E4; overflow: hidden;
        border-radius: 24px; cursor: pointer;
    }
    .article-cover img { display: block; width: 100%; max-height: 480px; height: auto; object-fit: contain; }
    .article-date { margin-top: 16px; color: #858585; font-size: 12px; line-height: 18px; }
    .article-page > header { margin-bottom: 22px; }
    .article-toc-mobile {
        position: sticky; top: 0; z-index: 15;
        margin: 0 calc(-1 * var(--article-gutter)) 24px;
        min-width: 0; background: #fff;
        border-top: 1px solid #EAEAEA;
        transition: top 180ms cubic-bezier(.22,.75,.22,1);
    }
    .instruction-reader[data-compact="true"] .article-toc-mobile { top: 52px; border-top-color: transparent; }
    .article-toc-mobile nav {
        position: relative; display: flex; align-items: stretch; gap: 20px;
        min-width: 0; padding: 0 var(--article-gutter);
        overflow-x: auto; overscroll-behavior-x: contain; scrollbar-width: none;
    }
    .article-toc-mobile nav::-webkit-scrollbar { display: none; }
    .article-toc-mobile a {
        display: flex; align-items: center; flex: none; max-width: min(75vw, 300px);
        min-height: 43px; padding: 0 0 2px; border-bottom: 2px solid transparent;
        overflow: hidden; white-space: nowrap; text-overflow: ellipsis;
        color: #858585; font-size: 14px; line-height: 20px; font-weight: 500; text-decoration: none;
        touch-action: manipulation; transition: color 160ms ease-out, border-color 160ms ease-out;
    }
    .article-toc-mobile a[aria-current="location"] { color: #2A1F1A; border-bottom-color: #2A1F1A; font-weight: 600; }
    .article-sheet-list { display: grid; }
    .article-sheet-row { display: flex; align-items: center; gap: 12px; min-height: 48px; padding: 10px 0; color: #2A1F1A; font-size: 15px; border-bottom: 1px solid #F0F0F0; text-decoration: none; }
    .article-sheet-row:last-child { border-bottom: 0; }
    .article-sheet-row[aria-current="location"] { font-weight: 600; }
    .article-sheet-index { color: #858585; font-size: 12px; font-variant-numeric: tabular-nums; }
    .article-sheet-row.flex-col { align-items: flex-start; gap: 4px; }
    .instruction-reader [data-article-search] { user-select: text !important; -webkit-user-select: text !important; }
    @media(prefers-reduced-motion: reduce) { .article-toc-mobile, .article-toc-mobile a { transition: none; } }
    .article-body {
        min-width: 0; max-width: 100%; margin-top: 24px;
        color: var(--article-muted); font-size: 16px; line-height: 26px;
        overflow-wrap: anywhere; word-break: normal;
    }
    .article-content { min-width: 0; max-width: 100%; }
    .article-section { margin-bottom: 32px; scroll-margin-top: 72px; min-width: 0; }
    .article-body h1, .article-body h2, .article-body h3, .article-body h4 {
        color: var(--article-ink); font-weight: 600; overflow-wrap: anywhere;
    }
    .article-body h1 { font-size: 30px; line-height: 1.2; margin: 32px 0 18px; letter-spacing: -.03em; }
    .article-body h2 { font-size: 24px; line-height: 1.25; margin: 0 0 14px; letter-spacing: -.025em; }
    .article-content h2:not(:first-child) { margin-top: 32px; }
    .article-body h3 { font-size: 20px; line-height: 1.35; margin: 28px 0 12px; letter-spacing: -.015em; }
    .article-body h4 { font-size: 16px; line-height: 1.5; margin: 22px 0 10px; }
    .article-body p { margin: 0 0 18px; color: inherit; }
    .article-body strong { color: var(--article-ink); font-weight: 600; }
    .article-body ul, .article-body ol { margin: 16px 0 22px; padding-left: 24px; }
    .article-body ul { list-style: disc; }
    .article-body ol { list-style: decimal; }
    .article-body li { margin: 8px 0; padding-left: 2px; }
    .article-body li::marker { color: #8A8A8A; }
    .article-body a { color: var(--article-ink); text-decoration: underline; text-underline-offset: 4px; overflow-wrap: anywhere; }
    .article-no-title { margin-top: 0 !important; }
    .article-section p:last-child, .article-step p:last-child, .article-note p:last-child { margin-bottom: 0; }
    .article-note {
        margin: 28px 0 32px; padding: 18px; background: #F5F5F5;
        border-radius: 24px; color: #555555; line-height: 26px;
    }
    .article-note strong { display: block; font-size: 20px; line-height: 1.3; margin-bottom: 14px; }
    .article-note ul { margin: 0; padding-left: 20px; }
    .article-body [data-callout-type] { margin: 32px 0 40px; border-radius: 24px; border-left-width: 0; padding: 20px; gap: 12px; }
    .article-body [data-callout-type] strong { font-size: 17px; margin-bottom: 8px; }
    .article-body [data-callout-type="info"] { background: #F5F5F5; color: #555555; }
    .article-body [data-callout-type="info"] svg { color: #555555; }
    .article-steps { display: grid; gap: 22px; }
    .article-step { display: grid; grid-template-columns: 34px minmax(0,1fr); gap: 12px; align-items: start; }
    .article-step-number { color: #777777; font-size: 25px; line-height: 1.1; font-weight: 500; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    .article-step-copy { min-width: 0; }
    .article-step h3 { margin: 0 0 8px; font-size: 17px; line-height: 1.4; }
    .article-body .article-checklist { list-style: none; padding: 0; margin: 16px 0 0; display: grid; gap: 14px; }
    .article-body .article-checklist li { display: flex; gap: 12px; align-items: baseline; margin: 0; padding: 0; }
    .article-checklist li::before { content: "✓"; color: #777777; font-weight: 600; flex: none; }
    .article-image-block { margin: 32px 0 40px; min-width: 0; }
    .article-image-frame img { display: block; width: 100%; max-width: 100%; max-height: 620px; height: auto; object-fit: contain; }
    .article-image-open {
        position: absolute; right: 10px; bottom: 10px; display: grid; place-items: center;
        width: 34px; height: 34px; border-radius: 50%; background: rgba(34,34,34,.65); color: white; font-size: 18px;
    }
    .article-image-block figcaption { margin-top: 12px; color: #777777; font-size: 13px; line-height: 20px; }
    .article-faq { display: grid; gap: 8px; }
    .article-faq details { padding: 15px 16px; background: #F5F5F5; border-radius: 18px; }
    .article-faq summary { display: flex; align-items: center; gap: 12px; justify-content: space-between; cursor: pointer; list-style: none; color: var(--article-ink); font-weight: 500; line-height: 1.5; }
    .article-faq summary::-webkit-details-marker { display: none; }
    .article-faq summary::after { content: "+"; font-size: 20px; line-height: 1; flex: none; color: #777; }
    .article-faq details[open] summary::after { content: "−"; }
    .article-faq p { margin: 12px 0 0; color: var(--article-muted); }
    .article-links { display: grid; gap: 8px; }
    .article-links a, .article-button {
        display: flex; align-items: center; justify-content: space-between; gap: 12px;
        background: #F5F5F5; border-radius: 18px; padding: 14px 16px; min-width: 0;
        color: var(--article-ink); text-decoration: none; line-height: 1.5;
    }
    .article-links a span { flex: none; color: #777; }
    .article-body blockquote { margin: 28px 0; padding: 0 0 0 18px; border-left: 2px solid #A5A5A5; color: #555; }
    .article-body hr { margin: 32px 0; border: 0; border-top: 1px solid #D9D9D9; }
    .article-body img, .article-body video, .article-body iframe { display: block; max-width: 100%; height: auto; margin-inline: auto; }
    .article-body table { display: block; width: 100%; max-width: 100%; overflow-x: auto; border-collapse: collapse; overscroll-behavior-x: contain; }
    .article-body th, .article-body td { min-width: 88px; padding: 12px 10px; text-align: left; vertical-align: top; border-bottom: 1px solid #D9D9D9; font-size: 14px; line-height: 21px; overflow-wrap: anywhere; }
    .article-body th { color: var(--article-ink); font-weight: 600; }
    .article-body pre { max-width: 100%; overflow-x: auto; white-space: pre; }

    .article-cover-button, .article-image-frame, .article-faq summary, .article-links a, .article-button {
        touch-action: manipulation;
        transition: transform 180ms cubic-bezier(.2,.8,.2,1);
    }
    .article-cover-button:active, .article-image-frame:active, .article-links a:active, .article-button:active { transform: scale(.985); }
    .instruction-reader :is(button, a, summary):focus-visible { outline: 2px solid #8B817A; outline-offset: 3px; }
    @media (prefers-reduced-motion: reduce) {
        .instruction-reader :is(button, a, summary, .article-toc-panel) { transition: none !important; }
        .instruction-reader :is(button, a, summary):active { transform: none; }
    }
    @media (max-width: 360px) {
        .instruction-reader { --article-gutter: 20px; padding-top: 28px; }
        .article-title { font-size: 30px; }
        .article-step { grid-template-columns: 30px minmax(0,1fr); gap: 10px; }
    }
</style>

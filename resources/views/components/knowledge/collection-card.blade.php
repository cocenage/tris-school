@props(['group'])
@php
    $category = $group['category'];
    $articles = $group['articles'];
    $hasPhoto = fn ($article) => filled($article->cover_image)
        || collect($article->blocks ?? [])->contains(fn ($block) => ($block['type'] ?? '') === 'image' && filled($block['data']['image'] ?? null));
    $visual = $articles->filter($hasPhoto);
    $previews = $visual->isNotEmpty()
        ? $visual->concat($articles->reject($hasPhoto))->take(4)->values()
        : $articles->take(3)->values();
    $total = $previews->count();
    $variant = abs(crc32($category->slug)) % 3;
    $rotations = match ($total) {
        1 => [0],
        2 => [-9, 7],
        3 => match ($variant) { 0 => [-9, 2, 8], 1 => [7, -5, 3], default => [-5, 0, -8] },
        default => [9, -7, 6, -9],
    };
    $offsets = match ($total) {
        1 => [0],
        2 => [4, -3],
        3 => match ($variant) { 0 => [5, -4, 3], 1 => [-4, 5, -3], default => [6, -7, 0] },
        default => [5, -3, 3, -5],
    };
@endphp
<a href="{{ route('page-home.instructions.category', $category->slug) }}" wire:navigate
    {{ $attributes->class(['tris-mobile-press relative isolate block overflow-hidden rounded-[28px] bg-white px-4 pt-5 pb-4 text-center text-[#2A1F1A]']) }}>
    <h2 class="relative z-10 text-[20px] font-semibold leading-[26px] tracking-[-0.025em]">{{ $category->title }}</h2>
    <div class="relative mx-auto flex h-[140px] max-w-[320px] items-center justify-center" aria-hidden="true">
        <div class="pointer-events-none absolute inset-x-0 inset-y-2 -z-10 opacity-50"
            style="background-image:radial-gradient(circle,#D4D4D4 .8px,transparent .9px);background-size:13px 13px;mask-image:radial-gradient(ellipse,black 30%,transparent 78%)"></div>
        @foreach ($previews as $instruction)
            @php
                $width = match ($total) { 1 => 'w-[90px]', 2 => 'w-[86px]', 3 => 'w-[29%] max-w-[86px]', default => 'w-[25%] max-w-[78px]' };
            @endphp
            <div class="relative {{ $width }} {{ $total === 1 ? 'h-[112px]' : 'h-[104px]' }} {{ $total > 1 && !$loop->first ? '-ml-1' : '' }} shrink-0 overflow-hidden rounded-[10px] border-[2px] border-white bg-white outline outline-1 outline-[#EDEDED]"
                style="transform:translateY({{ $offsets[$loop->index] }}px) rotate({{ $rotations[$loop->index] }}deg)">
                <x-knowledge.document-preview :instruction="$instruction" :compact="true" />
            </div>
        @endforeach
    </div>
    <p class="text-[19px] font-medium tabular-nums leading-6 text-[#858585]"><span class="sr-only">Записей: </span>{{ $articles->count() }}</p>
</a>

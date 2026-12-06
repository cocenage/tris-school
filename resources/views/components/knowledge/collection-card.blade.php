@props(['group', 'href' => null])
@php
    $category = $group['category'];
    $compact = $category->card_size === 'compact';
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
<a href="{{ $href ?? route('page-home.instructions.category', $category->slug) }}" wire:navigate data-tris-collection="{{ $category->slug }}" data-tris-collection-size="{{ $compact ? 'compact' : 'full' }}"
    {{ $attributes->class(['tris-mobile-press relative isolate overflow-hidden rounded-[24px] bg-white px-4 pt-4 pb-[14px] text-center text-[#171717]', 'flex min-w-0 flex-col' => $compact, 'block' => ! $compact]) }}>
    <div @class(['relative z-10 text-[16px] font-semibold leading-[22px]', 'break-words' => $compact])>{{ $category->title }}</div>
    <div @class(['relative mx-auto flex max-w-[320px] items-center justify-center', 'h-[140px]' => ! $compact, 'h-[108px] w-full shrink-0' => $compact]) aria-hidden="true">
        <div class="pointer-events-none absolute inset-x-0 inset-y-2 -z-10 opacity-50"
            style="background-image:radial-gradient(circle,#D4D4D4 .8px,transparent .9px);background-size:13px 13px;mask-image:radial-gradient(ellipse,black 30%,transparent 78%)"></div>
        @if($previews->isEmpty())
            <x-heroicon-o-bookmark class="size-12 text-[#B9B2AE]" />
        @endif
        @foreach ($previews as $instruction)
            @php
                $width = $compact
                    ? match ($total) { 1 => 'w-[64px] max-w-full', 2 => 'w-[44%] max-w-[64px]', 3 => 'w-[29%] max-w-[60px]', default => 'w-[25%] max-w-[54px]' }
                    : match ($total) { 1 => 'w-[84px]', 2 => 'w-[80px]', 3 => 'w-[29%] max-w-[78px]', default => 'w-[25%] max-w-[70px]' };
            @endphp
            <div class="relative {{ $width }} {{ $total > 1 && !$loop->first ? '-ml-1' : '' }} shrink-0"
                data-tris-doc-angle="{{ $rotations[$loop->index] }}"
                style="transform:translateY({{ $offsets[$loop->index] }}px) rotate({{ $rotations[$loop->index] }}deg)">
                <x-knowledge.document-sheet :instruction="$instruction" mode="collection" />
            </div>
        @endforeach
    </div>
    <div @class(['text-[14px] font-normal tabular-nums leading-5 text-[#777777]', 'mt-auto' => $compact])><span class="sr-only">Записей: </span>{{ $articles->count() }}</div>
</a>

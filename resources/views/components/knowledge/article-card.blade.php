@props(['instruction', 'category' => null])
<a href="{{ route('page-home.instructions.single', $instruction->slug) }}" wire:navigate
    {{ $attributes->class(['tris-mobile-card-press flex min-w-0 flex-col rounded-[24px] bg-white p-3 text-[#171717]']) }}>
    <div class="min-w-0 px-[2px]">
        <div class="line-clamp-2 break-words text-[16px] font-semibold leading-[22px]">{{ $instruction->title }}</div>
        @if ($instruction->category && (!$category || $instruction->category->id !== $category->id))
            <div class="mt-1 truncate text-[13px] font-normal leading-[18px] text-[#777777]">{{ $instruction->category->title }}</div>
        @endif
    </div>
    <div class="mt-auto pt-[10px]">
        <div class="aspect-[1.05] w-full overflow-hidden rounded-[14px]">
            <x-knowledge.document-preview :instruction="$instruction" :card="true" />
        </div>
    </div>
</a>

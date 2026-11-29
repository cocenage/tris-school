@props(['instruction', 'category' => null])
<a href="{{ route('page-home.instructions.single', $instruction->slug) }}" wire:navigate
    aria-label="{{ $instruction->title }}"
    {{ $attributes->class(['tris-mobile-card-press block min-w-0 rounded-[14px]']) }}>
    <x-knowledge.document-sheet :instruction="$instruction" mode="card" />
</a>

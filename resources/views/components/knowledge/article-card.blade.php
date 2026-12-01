@props(['instruction', 'category' => null, 'fromFavorites' => false])
<a href="{{ route('page-home.instructions.single', ['instruction' => $instruction->slug] + ($fromFavorites ? ['from' => 'favorites'] : [])) }}" wire:navigate
    aria-label="{{ $instruction->title }}"
    {{ $attributes->class(['tris-mobile-card-press block min-w-0 rounded-[14px]']) }}>
    <x-knowledge.document-sheet :instruction="$instruction" mode="card" />
</a>

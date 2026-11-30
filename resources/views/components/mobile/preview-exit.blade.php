@props(['label'])
<form method="POST" action="{{ route('role-preview.clear') }}" class="shrink-0" data-tris-preview-exit>
    @csrf
    <button type="submit" class="tris-preview-exit-button" aria-label="Выйти из предпросмотра">
        <x-heroicon-o-arrow-right-on-rectangle class="size-4 shrink-0" />
        <span class="truncate">{{ $label }} · Выйти</span>
    </button>
</form>

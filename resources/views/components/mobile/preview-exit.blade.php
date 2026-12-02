@props(['label'])
<button type="submit" form="tris-role-preview-exit-form" class="tris-preview-exit-button shrink-0" aria-label="Выйти из предпросмотра" data-tris-preview-exit>
    <x-mobile.profile-data-icon name="arrow-right-on-rectangle" class="size-4" />
    <span class="truncate">{{ $label }} · Выйти</span>
</button>

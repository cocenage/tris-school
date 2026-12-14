@props(['back' => null])
<div {{ $attributes->class(['tris-page-actions']) }} data-tris-page-actions>
    <div class="tris-page-actions-inner">
        @if($back)
            <a href="{{ $back }}" @if(\App\Services\MobilePreview::usesShell(request())) wire:navigate @endif class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></a>
        @endif
        <div class="tris-page-actions-content">{{ $slot }}
            @php($previewRole = app(\App\Services\RolePreviewContext::class)->displayRole())
            @if($previewRole)
                <x-mobile.preview-exit :label="\App\Services\StaffDirectory::roleLabel($previewRole)" />
            @endif
        </div>
    </div>
</div>

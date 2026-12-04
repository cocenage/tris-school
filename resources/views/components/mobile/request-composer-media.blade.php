@props(['attachments'])
<div x-data="controlMediaGallery" data-media-group="composer-media" data-media-title="Вложения"
    class="mt-3 min-w-0">
    @if(count($attachments) > 0)
    <div class="tris-scroll-tabs flex items-center gap-2 overflow-x-auto py-1" data-no-page-swipe>
        @foreach($attachments as $index => $file)
            @php
                $mime = (string) $file->getMimeType();
                $name = $file->getClientOriginalName();
                $kind = str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : 'file');
                $preview = null;
                if ($kind !== 'file') {
                    try {
                        $preview = $file->temporaryUrl();
                    } catch (\Throwable) {
                        // Not every MIME type has an allowed temporary preview.
                    }
                }
            @endphp
            <div wire:key="composer-media-{{ sha1($file->getFilename()) }}-{{ $index }}" class="relative size-[88px] shrink-0">
                <button type="button" @if($preview) data-control-media data-kind="{{ $kind }}" data-url="{{ $preview }}" data-caption="{{ $name }}" x-on:click="open($el)" @else disabled @endif
                    aria-label="{{ $preview ? 'Открыть '.$name : $name }}" class="tris-mobile-press grid size-full place-items-center overflow-hidden rounded-[16px] bg-[#F5F5F5] text-[#777777]">
                    @if($kind === 'image' && $preview)
                        <span class="relative block size-full" x-data="{ failed: false }">
                            <img src="{{ $preview }}" alt="{{ $name }}" x-show="!failed" x-on:error="failed = true" class="size-full object-cover" decoding="async" />
                            <span x-cloak x-show="failed" class="absolute inset-0 grid place-items-center"><x-heroicon-o-photo class="size-7" /></span>
                        </span>
                    @elseif($kind === 'video')
                        <x-heroicon-o-play-circle class="size-8" />
                    @else
                        <x-heroicon-o-photo class="size-7" />
                    @endif
                </button>
                <button type="button" wire:click="removeAttachment({{ $index }})" wire:loading.attr="disabled" wire:target="submit,newAttachments"
                    aria-label="Удалить {{ $name }}" class="tris-mobile-press absolute right-1 top-1 grid size-8 place-items-center rounded-full bg-white text-[#2A1F1A]">
                    <x-heroicon-o-x-mark class="size-4" />
                </button>
            </div>
        @endforeach
    </div>
    @endif
    <div class="mt-2 flex min-h-11 items-center gap-3">
        <button type="button" class="tris-mobile-press grid size-11 shrink-0 place-items-center rounded-full bg-[#F0F0F0] text-[#2A1F1A]"
            aria-label="Прикрепить фото или видео" wire:loading.attr="disabled" wire:target="newAttachments,submit"
            x-on:click="if (!$refs.composerUpload.disabled) { $refs.composerUpload.value = ''; $refs.composerUpload.click(); }">
            <span wire:loading.remove wire:target="newAttachments"><x-heroicon-o-paper-clip class="size-6" /></span>
            <span wire:loading wire:target="newAttachments" role="status"><x-heroicon-o-arrow-path class="size-5 animate-spin" /><span class="sr-only">Загрузка…</span></span>
        </button>
        <input type="file" x-ref="composerUpload" wire:model="newAttachments" wire:loading.attr="disabled" wire:target="newAttachments,submit"
            multiple accept="image/*,video/*" hidden tabindex="-1" aria-hidden="true" />
    </div>
    <p wire:loading wire:target="newAttachments" class="mt-1 text-[13px] text-[#777777]" role="status">Загружаем вложения…</p>
    @error('newAttachments')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
    @error('newAttachments.*')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
    <x-mobile.media-viewer label="Вложения заявки" :download="false" />
</div>

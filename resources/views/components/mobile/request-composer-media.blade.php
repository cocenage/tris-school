@props(['attachments'])
<div x-data="controlMediaGallery" x-on:livewire-upload-error.stop="window.dispatchEvent(new CustomEvent('toast', {detail: {type: 'error', title: 'Не удалось загрузить файл', message: 'Попробуйте ещё раз или выберите файл меньшего размера.', duration: 5000}}))" data-media-group="composer-media" data-media-title="Вложения"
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
                <button type="button" wire:click="removeAttachment({{ $index }})" wire:loading.attr="disabled" wire:target="submit,attachments"
                    aria-label="Удалить {{ $name }}" class="tris-mobile-press absolute right-1 top-1 grid size-8 place-items-center rounded-full bg-white text-[#2A1F1A]">
                    <x-heroicon-o-x-mark class="size-4" />
                </button>
            </div>
        @endforeach
    </div>
    @endif
    <div class="mt-2 flex min-h-11 items-center gap-3"
        x-data="{ uploading: false }"
        x-on:livewire-upload-start="uploading = true"
        x-on:livewire-upload-finish="uploading = false"
        x-on:livewire-upload-error="uploading = false"
        x-on:livewire-upload-cancel="uploading = false">
        <label class="tris-mobile-press relative grid size-11 shrink-0 cursor-pointer place-items-center rounded-full bg-[#F0F0F0] text-[#2A1F1A] focus-within:ring-2 focus-within:ring-[#2A1F1A]"
            x-bind:aria-busy="uploading ? 'true' : 'false'">
            <span x-show="!uploading" aria-hidden="true"><x-mobile.request-icon type="attachment" class="size-6" /></span>
            <span x-cloak x-show="uploading" role="status"><x-heroicon-o-arrow-path class="size-5 animate-spin" /><span class="sr-only">Загрузка…</span></span>
            <input type="file" wire:key="request-composer-upload" wire:model="attachments"
                x-bind:disabled="uploading" multiple accept="image/*,video/*"
                aria-label="Прикрепить фото или видео"
                class="absolute inset-0 z-10 size-full cursor-pointer opacity-0 disabled:cursor-wait" />
        </label>
    </div>
    <x-mobile.media-viewer label="Вложения заявки" :download="false" />
</div>

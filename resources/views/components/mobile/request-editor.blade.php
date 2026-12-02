@props(['comment', 'label' => 'Сообщение', 'placeholder' => 'Напишите сообщение…', 'limit' => 2000, 'attachments' => null, 'rows' => 5, 'debounce' => 400, 'compact' => false, 'embedded' => false])
<section>
    <label for="tris-request-comment" @class(['sr-only' => $embedded, 'mb-3 block text-[16px] font-semibold tracking-[-0.02em] text-[#2A1F1A]' => !$embedded])>{{ $label }}</label>
    <div @class(['min-w-0' => $embedded, 'rounded-[24px] bg-white px-4 pb-3 pt-4 focus-within:ring-1 focus-within:ring-[#D0CBC8]' => !$embedded])>
        <textarea id="tris-request-comment" x-ref="reasonInput" wire:model.live.debounce.{{ $debounce }}ms="comment"
            rows="{{ $rows }}" maxlength="{{ $limit }}" placeholder="{{ $placeholder }}"
            @class(['block w-full border-0 bg-transparent p-0 text-[15px] leading-6 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:ring-0', 'min-h-[180px] resize-none' => $embedded, 'min-h-[152px] resize-none' => !$embedded && $compact, 'min-h-[112px] resize-none' => !$embedded && !$compact])></textarea>
        <div @class(['flex min-h-8 items-center justify-between gap-2 mt-3', 'border-t border-[#EAEAEA] pt-2' => $attachments !== null && !$embedded])>
            @if($attachments !== null)
                <label @class(['tris-mobile-press inline-flex min-h-10 cursor-pointer items-center justify-center gap-2 rounded-full bg-[#F5F5F5] text-[13px] font-medium text-[#2A1F1A] focus-within:ring-2 focus-within:ring-[#D0CBC8]', 'size-11' => $embedded, 'px-3' => !$embedded])>
                    <input type="file" wire:model="attachments" multiple accept="image/*,video/*" aria-label="Прикрепить фото или видео" class="sr-only">
                    <span wire:loading.remove wire:target="attachments" class="inline-flex items-center gap-2">
                        <x-heroicon-o-paper-clip class="size-5 shrink-0 text-[#777777]" />
                        @if(!$embedded)<span>Фото или видео</span>@endif
                    </span>
                    @if($embedded)
                        <span wire:loading wire:target="attachments" role="status"><x-heroicon-o-arrow-path class="size-5 animate-spin" /><span class="sr-only">Загружаем…</span></span>
                    @else
                        <span wire:loading wire:target="attachments">Загружаем…</span>
                    @endif
                </label>
            @endif
                            <span @class(['ml-auto shrink-0 text-[12px] tabular-nums', 'text-[#C53B32]' => mb_strlen($comment) >= $limit, 'text-[#777777]' => mb_strlen($comment) < $limit])>{{ mb_strlen($comment) }}/{{ $limit }}</span>
        </div>
        @if($attachments !== null && !empty($attachments))
            <div class="mt-2 flex gap-2 overflow-x-auto tris-scroll-tabs">
                @foreach($attachments as $index => $file)
                    <figure wire:key="request-upload-{{ $index }}-{{ sha1($file->getClientOriginalName()) }}" class="relative w-[104px] shrink-0 overflow-hidden rounded-[16px] bg-[#F5F5F5]">
                        @if(str_starts_with((string) $file->getMimeType(), 'image/'))
                            <img src="{{ $file->temporaryUrl() }}" alt="" class="h-[96px] w-full object-cover">
                        @else
                            <div class="grid h-[96px] place-items-center text-[#777777]"><x-heroicon-o-video-camera class="size-8"/></div>
                        @endif
                        <figcaption class="truncate px-2 py-1.5 text-[11px] text-[#777777]">{{ $file->getClientOriginalName() }}</figcaption>
                        <button type="button" wire:click="removeAttachment({{ $index }})" aria-label="Удалить вложение" class="tris-mobile-press absolute right-1.5 top-1.5 grid size-7 place-items-center rounded-full bg-white"><x-heroicon-o-x-mark class="size-4"/></button>
                    </figure>
                @endforeach
            </div>
        @endif
    </div>
    @error('comment')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
    @if($attachments !== null)
        @error('attachments')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
        @error('attachments.*')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
    @endif
</section>

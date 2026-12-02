@props(['comment', 'label' => 'Сообщение', 'placeholder' => 'Напишите сообщение…', 'limit' => 2000, 'attachments' => null, 'rows' => 5, 'debounce' => 400, 'compact' => false])
<section>
    <label for="tris-request-comment" @class(['sr-only' => $compact, 'mb-2.5 block text-[13px] font-medium leading-5 text-[#777777]' => !$compact])>{{ $label }}</label>
    <div class="rounded-[24px] bg-white px-4 pb-3 pt-4 focus-within:ring-1 focus-within:ring-[#D0CBC8]">
        <textarea id="tris-request-comment" x-ref="reasonInput" wire:model.live.debounce.{{ $debounce }}ms="comment"
            rows="{{ $rows }}" maxlength="{{ $limit }}" placeholder="{{ $placeholder }}"
            @class(['block w-full border-0 bg-transparent p-0 text-[15px] leading-6 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:ring-0', 'min-h-[152px] resize-none' => $compact, 'min-h-[112px] resize-y' => !$compact])></textarea>
        <div @class(['flex min-h-8 items-center justify-between gap-2', 'mt-3 border-t border-[#EAEAEA] pt-2' => $compact])>
            @if($attachments !== null)
                <label class="tris-mobile-press inline-flex min-h-10 cursor-pointer items-center gap-2 text-[13px] font-medium text-[#555555]">
                    <input type="file" wire:model="attachments" multiple accept="image/*,video/*" class="sr-only">
                    <x-heroicon-o-paper-clip class="size-5 shrink-0 text-[#777777]" />
                    <span wire:loading.remove wire:target="attachments">{{ $compact ? 'Прикрепить' : 'Фото или видео' }}</span>
                    <span wire:loading wire:target="attachments">Загружаем…</span>
                </label>
            @endif
            @if(!$compact || mb_strlen($comment) >= $limit * 0.9)
                <span @class(['ml-auto shrink-0 text-[12px] tabular-nums', 'text-[#C53B32]' => mb_strlen($comment) >= $limit, 'text-[#777777]' => mb_strlen($comment) < $limit])>{{ mb_strlen($comment) }}/{{ $limit }}</span>
            @endif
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

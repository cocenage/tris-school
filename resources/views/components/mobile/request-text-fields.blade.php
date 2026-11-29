@props(['options', 'selected', 'comment', 'attachments', 'subject', 'commentLabel', 'placeholder'])

<section class="mb-[26px]">
    <h2 class="mb-3 text-[16px] font-semibold">{{ $subject }}</h2>
    <div role="group" aria-label="{{ $subject }}" class="flex flex-wrap gap-[5px]">
        @foreach($options as $option)
            <button type="button" wire:key="request-topic-{{ sha1($option) }}" wire:click="$set('type', @js($option))" aria-pressed="{{ $selected === $option ? 'true' : 'false' }}"
                @class(['tris-mobile-press min-h-9 rounded-full px-[14px] py-2 text-[14px] font-medium leading-5', 'bg-[#2A1F1A] text-white' => $selected === $option, 'bg-[#EAEAEA] text-[#666666]' => $selected !== $option])>{{ $option }}</button>
        @endforeach
    </div>
    @error('type')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
</section>

<section class="mb-[26px]">
    <label for="tris-request-comment" class="mb-3 block text-[16px] font-semibold">{{ $commentLabel }}</label>
    <textarea id="tris-request-comment" wire:model.live.debounce.400ms="comment" rows="6" maxlength="2000" placeholder="{{ $placeholder }}" class="tris-form-textarea"></textarea>
    <p class="mt-2 text-right text-[12px] text-[#777777]">{{ mb_strlen($comment) }}/2000</p>
    @error('comment')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
</section>

<section>
    <div class="mb-3 flex items-baseline gap-2"><h2 class="text-[16px] font-semibold">Вложения</h2><span class="text-[13px] text-[#777777]">Необязательно</span></div>
    <label class="tris-mobile-press flex min-h-16 cursor-pointer items-center gap-3 rounded-[24px] bg-white p-4">
        <input type="file" wire:model="attachments" multiple accept="image/*,video/*" class="sr-only">
        <span class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5]"><x-heroicon-o-paper-clip class="size-5"/></span>
        <span class="min-w-0 flex-1 text-[15px]">
            <span wire:loading.remove wire:target="attachments">Добавить фото или видео</span>
            <span wire:loading wire:target="attachments">Загружаем…</span>
        </span>
        <x-heroicon-o-plus class="size-5 shrink-0 text-[#777777]"/>
    </label>
    @if(!empty($attachments))
        <div class="mt-3 flex gap-2 overflow-x-auto pb-2 tris-scroll-tabs">
            @foreach($attachments as $index => $file)
                <div wire:key="request-upload-{{ $index }}-{{ sha1($file->getClientOriginalName()) }}" class="relative w-[104px] shrink-0 overflow-hidden rounded-[18px] bg-white">
                    @if(str_starts_with((string) $file->getMimeType(), 'image/'))
                        <img src="{{ $file->temporaryUrl() }}" alt="" class="h-[96px] w-full object-cover">
                    @else
                        <div class="grid h-[96px] place-items-center text-[#777777]"><x-heroicon-o-video-camera class="size-8"/></div>
                    @endif
                    <div class="truncate px-2 py-2 text-[11px] text-[#777777]">{{ $file->getClientOriginalName() }}</div>
                    <button type="button" wire:click="removeAttachment({{ $index }})" aria-label="Удалить вложение" class="tris-mobile-press absolute right-1.5 top-1.5 grid size-7 place-items-center rounded-full bg-white"><x-heroicon-o-x-mark class="size-4"/></button>
                </div>
            @endforeach
        </div>
    @endif
    @error('attachments')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
    @error('attachments.*')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
</section>

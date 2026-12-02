@props(['options', 'selected', 'comment', 'attachments', 'subject', 'commentLabel', 'placeholder', 'compact' => false])
<div @class(['space-y-4' => $compact, 'space-y-5' => !$compact])>
    <section>
        <h2 @class(['sr-only' => $compact, 'mb-2.5 text-[13px] font-medium leading-5 text-[#777777]' => !$compact])>{{ $subject }}</h2>
        <div role="group" aria-label="{{ $subject }}" class="flex flex-wrap gap-[5px]">
            @foreach($options as $option)
                <button type="button" wire:key="request-topic-{{ sha1($option) }}" wire:click="$set('type', @js($option))" aria-pressed="{{ $selected === $option ? 'true' : 'false' }}"
                    @class(['tris-mobile-press inline-flex min-h-9 items-center rounded-full px-[14px] py-2 text-[14px] font-medium leading-5', 'bg-[#2A1F1A] text-white' => $selected === $option, 'bg-[#EAEAEA] text-[#666666]' => $selected !== $option])>{{ $option }}</button>
            @endforeach
        </div>
        @error('type')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
    </section>
    <x-mobile.request-editor :comment="$comment" :attachments="$attachments" :label="$commentLabel" :placeholder="$placeholder" :compact="$compact" />
</div>

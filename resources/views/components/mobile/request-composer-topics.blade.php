@props(['options', 'selected'])
<div class="border-b border-[#EEEEEE] py-3">
    <div role="group" aria-label="Тема" class="flex flex-wrap gap-1.5">
        @foreach($options as $option)
            <button type="button" wire:key="composer-topic-{{ sha1($option) }}" wire:click="$set('type', @js($option))"
                aria-pressed="{{ $selected === $option ? 'true' : 'false' }}"
                @class(['tris-mobile-press min-h-10 rounded-full px-3 py-2 text-left text-[14px] font-medium leading-5', 'bg-[#2A1F1A] text-white' => $selected === $option, 'bg-[#F5F5F5] text-[#555555]' => $selected !== $option])>{{ $option }}</button>
        @endforeach
    </div>
    @error('type')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
</div>

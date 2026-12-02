@props(['options', 'selected', 'label' => 'Тема'])
<section>
    <h2 class="mb-3 text-[16px] font-semibold tracking-[-0.02em] text-[#2A1F1A]">{{ $label }}</h2>
    <div role="group" aria-label="{{ $label }}" class="flex flex-wrap gap-2">
        @foreach($options as $option)
            <button type="button" wire:key="request-topic-{{ sha1($option) }}" wire:click="$set('type', @js($option))" aria-pressed="{{ $selected === $option ? 'true' : 'false' }}"
                @class(['tris-mobile-press inline-flex min-h-10 items-center rounded-full px-4 py-2.5 text-left text-[14px] font-medium leading-[19px]', 'bg-[#2A1F1A] text-white' => $selected === $option, 'bg-white text-[#2A1F1A]' => $selected !== $option])>{{ $option }}</button>
        @endforeach
    </div>
    @error('type')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
</section>

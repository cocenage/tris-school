@props(['options', 'selected', 'model', 'label' => 'Разделы', 'disabledOptions' => []])
<div role="group" aria-label="{{ $label }}" {{ $attributes->class(['flex flex-wrap gap-[5px]']) }}>
    @foreach($options as $value => $text)
        @php($locked = in_array($value, $disabledOptions, true))
        <button type="button" wire:click="$set('{{ $model }}', '{{ $value }}')" @disabled($locked) aria-pressed="{{ $selected === $value ? 'true' : 'false' }}"
            @class(['tris-mobile-press inline-flex h-9 items-center rounded-full px-[14px] text-[14px] font-medium leading-none', 'bg-[#2A1F1A] text-white' => $selected === $value, 'bg-[#EAEAEA] text-[#666666]' => $selected !== $value, 'gap-1 opacity-60 cursor-not-allowed' => $locked])>{{ $text }}@if($locked)<x-heroicon-o-link class="size-3.5" aria-hidden="true" />@endif</button>
    @endforeach
</div>

@props(['label', 'model', 'options', 'placeholder' => 'Все', 'hint' => null, 'legacy' => '', 'value' => ''])
<div x-data="{ open:false, query:'' }" @click.outside="open=false"
    @keydown.escape="if(open){$event.stopPropagation();$event.preventDefault();open=false;$refs.trigger.focus()}"
    class="min-w-0">
    <div class="mb-2 flex items-baseline gap-2">
        <h3 class="text-[15px] font-semibold text-[#2A1F1A]">{{ $label }}</h3>
        @if($hint)<span class="text-[12px] text-[#777777]">{{ $hint }}</span>@endif
    </div>
    @php($selected = collect($options)->firstWhere('id', (string) $value))
    <button type="button" x-ref="trigger" :aria-expanded="open" aria-label="{{ $label }}"
        @click="open=!open; if(open){query='';$nextTick(()=>$refs.query.focus())}"
        class="tris-mobile-press flex min-h-12 w-full items-center gap-3 rounded-full bg-[#F2F2F2] px-4 py-2 text-left text-[14px]">
        <span class="min-w-0 flex-1 truncate {{ $selected || $legacy || filled($value) ? 'text-[#2A1F1A]' : 'text-[#777777]' }}">{{ $selected['name'] ?? ($legacy ?: ($value ? '#'.$value : $placeholder)) }}</span>
        <x-heroicon-o-chevron-down class="size-4 shrink-0 text-[#777777]" />
    </button>
    <div x-cloak x-show="open" x-transition.opacity.duration.150ms class="mt-2 rounded-[24px] bg-[#F5F5F5] p-2">
        <div class="flex h-11 items-center gap-2 rounded-full bg-white px-3">
            <x-heroicon-o-magnifying-glass class="size-[18px] shrink-0 text-[#777777]"/>
            <input type="search" x-ref="query" x-model="query" aria-label="Поиск: {{ $label }}" placeholder="Поиск" maxlength="160" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[14px] outline-none focus:ring-0" />
        </div>
        <div class="mt-1 max-h-48 overflow-y-auto overscroll-contain">
            <button type="button" @click="$wire.$set(@js($model),''); @if($model === 'apartmentId') $wire.$set('apartment',''); @elseif($model === 'employeeId') $wire.$set('employee',''); @endif open=false;$refs.trigger.focus()"
                class="flex min-h-11 w-full items-center gap-2 rounded-xl px-3 text-left text-[14px]">{{ $placeholder }} @if(blank($value) && blank($legacy))<x-heroicon-o-check class="ml-auto size-4 shrink-0"/>@endif</button>
            @foreach($options as $option)
                <button type="button" wire:key="check-filter-{{ $model }}-{{ $option['id'] }}"
                    x-show="@js(mb_strtolower($option['name'])).includes(query.trim().toLocaleLowerCase())"
                    @click="$wire.$set(@js($model),@js($option['id']));open=false;$refs.trigger.focus()"
                    class="flex min-h-11 w-full items-center gap-2 rounded-xl px-3 py-2 text-left text-[14px]">
                    <span class="min-w-0 flex-1 break-words">{{ $option['name'] }}</span>
                    @if((string) $value === (string) $option['id'])<x-heroicon-o-check class="size-4 shrink-0"/>@endif
                </button>
            @endforeach
            <p x-show="!@js(array_map(fn($option)=>mb_strtolower($option['name']),$options)).some(name=>name.includes(query.trim().toLocaleLowerCase()))" class="px-3 py-2 text-[13px] text-[#777777]">Ничего не найдено</p>
        </div>
    </div>
</div>

@php
    $data = $this->dossier;
@endphp

<div class="space-y-3 text-[#171717]">
    @if($dossierKind !== '')
        <form wire:submit="saveDossierEntry" class="space-y-3 rounded-[24px] bg-white p-4">
            <h2 class="text-[16px] font-semibold leading-[22px] tracking-[-0.02em] text-[#2A1F1A]">{{ match($dossierKind) { 'portrait' => 'Профессиональный портрет', 'attention' => 'Новая точка внимания', default => 'Новая запись' } }}</h2>
            @if($dossierKind === 'note')
                <label class="block text-[13px] text-[#777777]">Тип записи
                    <select wire:model="dossierNoteType" class="mt-1 min-h-11 w-full rounded-[20px] border-0 bg-[#F5F5F5] px-3 text-[#171717]">
                        @foreach(\App\Services\EmployeeDossier::NOTE_TYPES as $kind => $label)
                            <option value="{{ $kind }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="block text-[13px] text-[#777777]">Описание
                <textarea wire:model="dossierBody" rows="4" maxlength="4000" class="mt-1 w-full rounded-[20px] border-0 bg-[#F5F5F5] p-3 text-[16px] leading-6 text-[#171717]" placeholder="Рабочее наблюдение, факты и рекомендации"></textarea>
            </label>
            @if($dossierKind === 'note')
                <label class="block text-[13px] text-[#777777]">Фотографии (до 5)
                    <input type="file" wire:model="dossierPhotos" multiple accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-[13px]"/>
                </label>
                <p wire:loading wire:target="dossierPhotos" class="text-[13px] text-[#777777]">Загрузка фотографий…</p>
                @error('dossierPhotos') <p role="alert" class="text-sm text-[#C53B32]">{{ $message }}</p> @enderror
                @foreach($errors->get('dossierPhotos.*') as $messages)
                    @foreach($messages as $message)<p role="alert" class="text-sm text-[#C53B32]">{{ $message }}</p>@endforeach
                @endforeach
            @endif
            @error('dossierBody') <p role="alert" class="text-sm text-[#C53B32]">{{ $message }}</p> @enderror
            @error('dossierNoteType') <p role="alert" class="text-sm text-[#C53B32]">{{ $message }}</p> @enderror
            <div class="flex items-center justify-end gap-4">
                <button type="button" wire:click="cancelDossierEntry" class="min-h-11 px-2 text-[14px] text-[#777777]">Отмена</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveDossierEntry,dossierPhotos" class="min-h-11 rounded-full bg-[#2A1F1A] px-5 text-[14px] font-semibold text-white">Сохранить</button>
            </div>
        </form>
    @endif

    <section class="space-y-3 rounded-[24px] bg-white p-4">
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-[20px] font-semibold leading-7 tracking-[-0.035em] text-[#2A1F1A]">Профессиональный портрет</h2>
            <button type="button" wire:click="startDossierEntry('portrait')" class="grid size-11 shrink-0 place-items-center text-[#777777]" aria-label="Редактировать портрет">
                <x-heroicon-o-pencil-square class="size-5"/>
            </button>
        </div>
        @if($data['portrait'])
            <p class="whitespace-pre-wrap break-words [overflow-wrap:anywhere] text-[15px] leading-6">{{ $data['portrait']->body }}</p>
            <p class="text-[12px] text-[#777777]">{{ $data['portrait']->author_name ?? 'Автор недоступен' }} · {{ \Carbon\Carbon::parse($data['portrait']->created_at)->locale('ru')->translatedFormat('j M Y') }}</p>
        @else
            <p class="text-[14px] text-[#777777]">Портрет пока не составлен.</p>
        @endif
    </section>

    <section class="space-y-3 rounded-[24px] bg-white p-4">
        <div class="flex items-center gap-2">
            <h2 class="flex-1 text-[20px] font-semibold leading-7 tracking-[-0.035em] text-[#2A1F1A]">Точки внимания</h2>
            <span class="text-[13px] text-[#777777]">{{ $data['attention']->count() }} активных</span>
            <button type="button" wire:click="startDossierEntry('attention')" class="grid size-11 shrink-0 place-items-center" aria-label="Добавить точку внимания">
                <x-heroicon-o-plus class="size-5"/>
            </button>
        </div>
        @forelse($data['attention'] as $point)
            <div wire:key="dossier-attention-{{ $point->id }}" class="flex items-start gap-3 py-2">
                <x-heroicon-o-exclamation-circle class="mt-0.5 size-6 shrink-0 text-[#9C5B12]"/>
                <div class="min-w-0 flex-1">
                    <p class="whitespace-pre-wrap break-words [overflow-wrap:anywhere] text-[16px] font-medium leading-6">{{ $point->body }}</p>
                    <p class="mt-1 text-[12px] text-[#777777]">{{ $point->author_name ?? 'Автор недоступен' }} · {{ \Carbon\Carbon::parse($point->created_at)->locale('ru')->translatedFormat('j M') }}</p>
                    <button type="button" wire:click="closeDossierAttention({{ $point->id }})" wire:confirm="Подтверждаете, что исправление проверено?" class="mt-2 min-h-10 text-[13px] font-medium text-[#1F7A45]">Закрыть после проверки</button>
                </div>
            </div>
        @empty
            <p class="text-[14px] text-[#777777]">Активных точек внимания нет.</p>
        @endforelse
    </section>

    <section class="space-y-4 rounded-[24px] bg-white p-4">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-[20px] font-semibold leading-7 tracking-[-0.035em] text-[#2A1F1A]">История работы</h2>
            <button type="button" wire:click="startDossierEntry('note')" aria-label="Добавить запись" class="flex min-h-11 items-center gap-1 text-[14px] font-medium">
                <x-heroicon-o-plus class="size-5"/> Запись
            </button>
        </div>
        <label class="flex items-center justify-between gap-2 text-[13px] text-[#777777]">
            <span class="sr-only">Тип события</span>
            <select wire:model.live="dossierFilter" class="min-h-11 max-w-full rounded-full border-0 bg-[#F5F5F5] px-4 text-[14px] text-[#555555]">
                <option value="all">Все события</option>
                <option value="notes">Наблюдения</option>
                <option value="quality">Контроли и коучинги</option>
                <option value="events">Рабочие события</option>
            </select>
            <x-heroicon-o-funnel class="size-5 shrink-0"/>
        </label>
        @forelse($data['history']->take($dossierLimit)->groupBy(fn ($item) => $item['date']->format('Y-m')) as $month => $items)
            <div wire:key="dossier-month-{{ $month }}" class="space-y-3">
                <h3 class="text-[13px] font-medium capitalize text-[#777777]">{{ $items->first()['date']->translatedFormat('F Y') }}</h3>
                <div>
                    @foreach($items as $item)
                        @php($tone = match($item['tone']) { 'green' => 'text-[#1F7A45]', 'yellow' => 'text-[#9C5B12]', 'red' => 'text-[#C53B32]', default => 'text-[#777777]' })
                        <div wire:key="dossier-{{ $item['key'] }}" class="relative flex items-start gap-3 pb-5 last:pb-0">
                            @unless($loop->last)<span aria-hidden="true" class="absolute bottom-1 left-[12px] top-8 w-px bg-[#EAEAEA]"></span>@endunless
                            <div class="relative grid size-6 shrink-0 place-items-center {{ $tone }}">
                                @if(in_array($item['type'], ['control', 'coaching', 'tea'], true))
                                    <x-controls.history-icon :type="$item['type']" class="size-6"/>
                                @elseif($item['type'] === 'event')
                                    <x-heroicon-o-briefcase class="size-5"/>
                                @else
                                    <x-heroicon-o-chat-bubble-left class="size-5"/>
                                @endif
                            </div>
                            <div class="min-w-0 flex-1">
                                @if($item['url'])
                                    <a href="{{ $item['url'] }}" wire:navigate class="flex items-start justify-between gap-2">
                                        <span class="min-w-0 break-words [overflow-wrap:anywhere] text-[16px] font-semibold leading-[22px]">{{ $item['title'] }}</span>
                                        <span class="flex shrink-0 items-center gap-1 text-[12px] text-[#777777]">{{ $item['date']->translatedFormat('j M') }} <x-heroicon-o-chevron-right class="size-4"/></span>
                                    </a>
                                @else
                                    <div class="flex items-start justify-between gap-2">
                                        <span class="text-[15px] font-semibold leading-5">{{ $item['title'] }}</span>
                                        <time datetime="{{ $item['date']->toDateString() }}" class="shrink-0 text-[12px] text-[#777777]">{{ $item['date']->translatedFormat('j M') }}</time>
                                    </div>
                                @endif
                                @if($item['body'] !== '')<p class="mt-1 whitespace-pre-wrap break-words [overflow-wrap:anywhere] text-[14px] leading-5 {{ $item['type'] === 'control' ? $tone : '' }}">{{ $item['body'] }}</p>@endif
                                @if($item['photos'] !== [])
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @foreach($item['photos'] as $url)
                                            <a href="{{ $url }}" target="_blank" rel="noopener" aria-label="Открыть фотографию"><img src="{{ $url }}" alt="Фото к наблюдению" loading="lazy" class="size-20 rounded-[16px] object-cover"/></a>
                                        @endforeach
                                    </div>
                                @endif
                                @if($item['author'])<p class="mt-1.5 text-[12px] text-[#777777]">{{ $item['author'] }}</p>@endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @empty
            <p class="py-4 text-[14px] text-[#777777]">В истории пока нет таких событий.</p>
        @endforelse
        @if($data['history']->count() > $dossierLimit && $dossierLimit < 999)
            <button type="button" wire:click="loadMoreDossier" class="min-h-11 w-full border-t border-[#EEEEEE] text-[14px] font-medium">Показать ещё</button>
        @endif
    </section>
</div>

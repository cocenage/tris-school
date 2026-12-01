@props(['articleKey', 'guideKey', 'auto' => false, 'inlineOnly' => false])
@php
    $helpService = app(\App\Services\AcademyHelp::class);
    $article = $helpService->article($articleKey);
    $seen = $helpService->seen($guideKey);
    $recordSeen = $helpService->canRecord();
@endphp
<div data-academy-guide="{{ $guideKey }}" class="shrink-0"
    @if($article)
    x-data="{
        seen: @js($seen), record: @js($recordSeen), saving: false,
        init() {
            if (@js($auto) && !this.seen && this.record) this.$nextTick(() => this.showHelp());
        },
        showHelp() { if (this.$refs.help && !this.$refs.help.open) this.$refs.help.showModal(); },
        async markSeen() {
            if (this.seen || !this.record || this.saving) return;
            this.saving = true;
            try {
                const response = await fetch(@js(route('form-guides.seen')), {
                    method:'POST', credentials:'same-origin',
                    headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content ?? ''},
                    body:JSON.stringify({guide_key:@js($guideKey)})
                });
                if (response.ok) this.seen = true;
            } catch (_) {} finally { this.saving = false; }
        }
    }"
    @endif
>
    @if($article)
        <button type="button" @click="showHelp()" class="tris-mobile-press grid size-10 shrink-0 place-items-center rounded-full bg-white text-[#777777]" aria-label="Помощь" aria-haspopup="dialog">
            <x-heroicon-o-question-mark-circle class="size-5"/>
        </button>
        <x-mobile.bottom-sheet :title="$article->title" :ref="'academyHelp-'.$articleKey" compact-typography x-ref="help" x-on:close="markSeen()" wire:ignore.self>
            <x-slot:actions>
                @if(app()->environment('mobiledev'))
                    <button type="button" @click="$refs.help.close()" aria-label="Закрыть" class="tris-mobile-press grid size-9 shrink-0 place-items-center rounded-full bg-[#F2F2F2]"><x-heroicon-o-x-mark class="size-5"/></button>
                @endif
            </x-slot:actions>
            <div class="space-y-4 pb-2 text-[#2A1F1A]">
                <div class="flex items-start gap-3">
                    <img src="{{ asset('images/mascot/journal-calm.webp') }}" alt="" class="size-16 shrink-0 object-contain"/>
                    <p class="min-w-0 flex-1 text-[15px] leading-6">{{ $article->short_description }}</p>
                </div>
                @foreach(($article->blocks ?? []) as $block)
                    @php($data = $block['data'] ?? [])
                    @if(($block['type'] ?? '') === 'steps')
                        @foreach(($data['items'] ?? []) as $step)
                            <div class="border-t border-dashed border-[#DDDDDD] pt-3">
                                @if(filled($step['title'] ?? null))<h3 class="text-[15px] font-semibold">{{ $step['title'] }}</h3>@endif
                                <p class="mt-1 whitespace-pre-line break-words text-[14px] leading-5 text-[#555555]">{{ $step['text'] ?? '' }}</p>
                            </div>
                        @endforeach
                    @elseif(in_array($block['type'] ?? '', ['text','hero','warning'], true))
                        <div class="border-t border-dashed border-[#DDDDDD] pt-3">
                            @if(filled($data['title'] ?? null))<h3 class="text-[15px] font-semibold">{{ $data['title'] }}</h3>@endif
                            <p class="mt-1 whitespace-pre-line break-words text-[14px] leading-5 text-[#555555]">{{ html_entity_decode(strip_tags(preg_replace('/<\/(?:p|li|h[1-6])>|<br\s*\/?>/i', "\n", (string) ($data['content'] ?? $data['description'] ?? '')))) }}</p>
                        </div>
                    @endif
                @endforeach
                @unless($inlineOnly)
                <a href="{{ route('page-home.instructions.single', $article->slug) }}" wire:navigate @click="$refs.help.close()" class="flex min-h-11 items-center gap-2 text-[14px] font-medium">
                    <x-mobile.dock-icon name="book-3"/><span class="flex-1">Открыть в базе знаний</span><x-heroicon-o-arrow-up-right class="size-4"/>
                </a>
                @endunless
            </div>
            <x-slot:footer>
                <button type="button" @click="$refs.help.close()" class="tris-mobile-press h-11 w-full rounded-full bg-[#2A1F1A] text-[14px] font-medium text-white">Понятно</button>
            </x-slot:footer>
        </x-mobile.bottom-sheet>
    @endif
</div>
